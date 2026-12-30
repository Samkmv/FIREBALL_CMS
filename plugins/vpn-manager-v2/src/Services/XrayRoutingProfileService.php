<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\RoutingProfileRepository;

final class XrayRoutingProfileService
{
    public const MAX_RULES = 50;
    public const STRATEGIES = ['AsIs', 'IPIfNonMatch', 'IPOnDemand'];
    public const TARGETS = ['vpn', 'direct', 'block', 'reserve'];
    public const PROTOCOLS = ['http', 'tls', 'quic', 'bittorrent'];
    private const NETWORKS = ['tcp', 'udp', 'tcp,udp'];

    public function __construct(private readonly RoutingProfileRepository $repository = new RoutingProfileRepository())
    {
    }

    public function load(int $id): ?array
    {
        $row = $id > 0 ? $this->repository->find($id) : null;
        return $row === null ? null : json_decode($row['configuration_json'], true, 16, JSON_THROW_ON_ERROR);
    }

    public function normalize(array $input): array
    {
        $strategy = $input['domainStrategy'] ?? 'IPIfNonMatch';
        $rules = $input['rules'] ?? [];
        if (!in_array($strategy, self::STRATEGIES, true) || !is_array($rules) || count($rules) > self::MAX_RULES) {
            $this->invalid();
        }
        $normalized = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                $this->invalid();
            }
            $domains = array_map(static fn(string $domain): string => str_contains($domain, ':') ? $domain : 'domain:' . $domain,
                $this->items($rule['domains'] ?? '', $this->validDomain(...)));
            $ips = $this->items($rule['ips'] ?? '', $this->validIp(...));
            $ports = $this->items($rule['ports'] ?? '', $this->validPort(...));
            $protocols = $this->items($rule['protocols'] ?? '', static fn(string $protocol): bool => in_array($protocol, self::PROTOCOLS, true));
            $network = $rule['network'] ?? '';
            $target = $rule['target'] ?? 'vpn';
            if (!in_array($network, ['', ...self::NETWORKS], true) || !$this->validTarget($target)
                || ($domains === [] && $ips === [] && $ports === [] && $protocols === [] && !in_array($network, ['tcp', 'udp'], true))) {
                $this->invalid();
            }
            $normalized[] = [
                'enabled' => filter_var($rule['enabled'] ?? true, FILTER_VALIDATE_BOOL),
                'domains' => $domains, 'ips' => $ips, 'ports' => $ports, 'protocols' => $protocols,
                'network' => $network, 'target' => $target,
            ];
        }
        return ['domainStrategy' => $strategy, 'rules' => $normalized];
    }

    public function save(int $id, array $input): int
    {
        $name = $input['name'] ?? '';
        if (!is_string($name) || trim($name) === '' || !mb_check_encoding($name, 'UTF-8')
            || mb_strlen(trim($name)) > 120 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            $this->invalid();
        }
        $saved = $this->repository->save($id, trim($name), $this->normalize($input), (int)($input['revision'] ?? 0));
        if ($saved === 0) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_route_stale'));
        }
        return $saved;
    }

    public function apply(array $profile, array $configuration, array $availableGroups = [], int $currentGroup = 0): array
    {
        $balancer = $profile['routing']['balancers'][0]['tag'] ?? null;
        if ($balancer === null) {
            return $profile;
        }
        $rules = $links = [];
        $usesDirect = false;
        $hasReserve = in_array('vpn-reserve', array_column($profile['outbounds'], 'tag'), true);
        foreach ($configuration['rules'] as $rule) {
            if (!$rule['enabled']) {
                continue;
            }
            $target = match ($rule['target']) {
                'vpn' => ['balancerTag' => $balancer],
                'direct' => ['outboundTag' => 'vpn-explicit-direct'],
                'reserve' => ['outboundTag' => $hasReserve ? 'vpn-reserve' : 'vpn-block'],
                'block' => ['outboundTag' => 'vpn-block'],
                default => $this->groupTarget($profile, $rule['target'], $availableGroups, $currentGroup, $links),
            };
            $usesDirect = $usesDirect || $rule['target'] === 'direct';
            $rules[] = ['type' => 'field', 'inboundTag' => ['vpn-socks']] + $target + $this->conditions($rule);
        }
        if ($rules === []) {
            return $profile;
        }
        if ($usesDirect) {
            $profile['outbounds'][] = ['tag' => 'vpn-explicit-direct', 'protocol' => 'freedom'];
        }

        // DNS rules take precedence. An IP-only final rule leaves IPIfNonMatch a second pass for domain destinations.
        $base = $profile['routing']['rules'];
        $lastRule = array_pop($base);
        if ($configuration['domainStrategy'] === 'IPIfNonMatch') {
            $lastRule['ip'] = ['0.0.0.0/0', '::/0'];
        }
        $profile['routing']['domainStrategy'] = $configuration['domainStrategy'];
        $profile['routing']['rules'] = [...$base, ...$rules, $lastRule];
        $profile['inbounds'][0]['sniffing'] = ['enabled' => true, 'destOverride' => ['http', 'tls', 'quic'], 'routeOnly' => true];
        return $profile;
    }

    public function roscomRules(array $configuration, array $proxy): array
    {
        $rules = [];
        foreach ($configuration['rules'] ?? [] as $rule) {
            if (empty($rule['enabled']) || !in_array($rule['target'], ['vpn', 'block'], true)) {
                continue;
            }
            $target = $rule['target'] === 'vpn' ? $proxy : ['outboundTag' => 'vpn-block'];
            $rules[] = ['type' => 'field', 'inboundTag' => ['vpn-socks']] + $target + $this->conditions($rule);
        }
        return $rules;
    }

    private function groupTarget(array &$profile, string $target, array $groups, int $currentGroup, array &$links): array
    {
        $id = (int)substr($target, strlen('group:'));
        if ($id === $currentGroup && $id > 0) {
            return ['balancerTag' => $profile['routing']['balancers'][0]['tag']];
        }
        if (!array_key_exists($id, $links)) {
            $links[$id] = isset($groups[$id]) ? $this->mergeBalancer($profile, $groups[$id], $id) : null;
        }
        return $links[$id] === null ? ['outboundTag' => 'vpn-block'] : ['balancerTag' => $links[$id]];
    }

    private function mergeBalancer(array &$profile, array $target, int $id): ?string
    {
        $balancer = $target['routing']['balancers'][0] ?? null;
        $observer = isset($profile['burstObservatory']) ? 'burstObservatory' : 'observatory';
        if ($balancer === null || count($target['routing']['balancers']) > 1 || !isset($target[$observer], $profile[$observer])) {
            return null;
        }

        // Xray has one instance of each observer in a profile. Different probe settings cannot share it.
        $ignored = ['subjectSelector' => true];
        if (array_diff_key($profile[$observer], $ignored) !== array_diff_key($target[$observer], $ignored)) {
            return null;
        }
        $prefix = 'vpn-group-' . $id . '-';
        $tags = ['vpn-block' => 'vpn-block'];
        $outbounds = [];
        foreach ($target['outbounds'] as $outbound) {
            $tag = $outbound['tag'];
            if (!str_starts_with($tag, 'vpn-node-') && $tag !== 'vpn-reserve') {
                continue;
            }
            $tags[$tag] = $outbound['tag'] = $prefix . $tag;
            $outbounds[] = $outbound;
        }
        $linkedOutbounds = count(array_filter($profile['outbounds'], static fn(array $outbound): bool =>
            str_starts_with($outbound['tag'] ?? '', 'vpn-group-')));
        if ($linkedOutbounds + count($outbounds) > 500) {
            return null;
        }
        $select = static fn(string $tag): string => $prefix . $tag;
        $profile['outbounds'] = [...$profile['outbounds'], ...$outbounds];
        $profile[$observer]['subjectSelector'] = array_values(array_unique([
            ...$profile[$observer]['subjectSelector'], ...array_map($select, $target[$observer]['subjectSelector']),
        ]));
        $balancer['tag'] = 'vpn-group-' . $id;
        $balancer['selector'] = array_map($select, $balancer['selector']);
        $balancer['fallbackTag'] = $tags[$balancer['fallbackTag']] ?? 'vpn-block';
        foreach ($balancer['strategy']['settings']['costs'] ?? [] as $index => $cost) {
            $tag = trim($cost['match'], '^$');
            $balancer['strategy']['settings']['costs'][$index]['match'] = '^' . $select($tag) . '$';
        }
        $profile['routing']['balancers'][] = $balancer;
        return $balancer['tag'];
    }

    private function validTarget(mixed $value): bool
    {
        return in_array($value, self::TARGETS, true)
            || (is_string($value) && preg_match('/\Agroup:([1-9][0-9]{0,9})\z/D', $value, $parts) === 1
                && (int)$parts[1] <= 4294967295);
    }

    /** Detect exact conflicts and simple coverage by earlier rules. */
    public function shadowed(array $configuration): array
    {
        $earlier = [];
        $warnings = [];
        foreach ($configuration['rules'] as $position => $rule) {
            if (!$rule['enabled']) {
                continue;
            }
            $conditions = $this->conditions($rule);
            foreach ($earlier as $otherPosition => $other) {
                if ($this->covers($other, $conditions)) {
                    $warnings[] = [$position + 1, $otherPosition + 1];
                    break;
                }
            }
            $earlier[$position] = $conditions;
        }
        return $warnings;
    }

    public function template(string $name): array
    {
        $rules = match ($name) {
            'split' => [['enabled' => false, 'target' => 'direct', 'domains' => 'domain:example.org']],
            'gaming' => [['enabled' => false, 'target' => 'vpn', 'network' => 'udp', 'ports' => '3074']],
            'forced' => [['enabled' => false, 'target' => 'vpn', 'domains' => 'domain:example.org']],
            'custom' => [['enabled' => false, 'target' => 'block', 'domains' => 'full:example.org']],
            default => [],
        };
        return $this->normalize(['rules' => $rules]);
    }

    private function covers(array $earlier, array $later): bool
    {
        foreach ($earlier as $key => $values) {
            if (!isset($later[$key])) {
                return false;
            }
            $previous = is_array($values) ? $values : explode(',', $values);
            $current = is_array($later[$key]) ? $later[$key] : explode(',', $later[$key]);
            if (array_diff($current, $previous) !== []) {
                return false;
            }
        }
        return true;
    }

    private function conditions(array $rule): array
    {
        return array_filter([
            'domain' => $rule['domains'], 'ip' => $rule['ips'], 'port' => implode(',', $rule['ports']),
            'protocol' => $rule['protocols'], 'network' => $rule['network'],
        ]);
    }

    private function items(mixed $value, callable $validate): array
    {
        if (is_string($value)) {
            if (strlen($value) > 2048) {
                $this->invalid();
            }
            $value = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($value) || count($value) > 50) {
            $this->invalid();
        }
        foreach ($value as $item) {
            if (!is_string($item) || strlen($item) > 253 || !$validate($item)) {
                $this->invalid();
            }
        }
        return array_values(array_unique($value));
    }

    private function validDomain(string $value): bool
    {
        if (preg_match('/\Ageosite:[a-z0-9._-]+(?:@[a-z0-9_-]+)?\z/iD', $value)) {
            return true;
        }
        $hostname = preg_replace('/\A(?:domain|full):/', '', $value);
        return (bool)filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
    }

    private function validIp(string $value): bool
    {
        if (preg_match('/\Ageoip:[a-z0-9_-]+\z/iD', $value)) {
            return true;
        }
        [$ip, $prefix] = array_pad(explode('/', $value, 2), 2, null);
        return filter_var($ip, FILTER_VALIDATE_IP) !== false && ($prefix === null
            || (ctype_digit($prefix) && (int)$prefix <= (str_contains($ip, ':') ? 128 : 32)));
    }

    private function validPort(string $value): bool
    {
        return preg_match('/\A([0-9]{1,5})(?:-([0-9]{1,5}))?\z/D', $value, $port) === 1
            && (int)$port[1] > 0 && (int)($port[2] ?? $port[1]) >= (int)$port[1] && (int)($port[2] ?? $port[1]) <= 65535;
    }

    private function invalid(): never
    {
        throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_route_invalid'));
    }
}
