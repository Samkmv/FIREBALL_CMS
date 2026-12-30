<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Exceptions\ValidationException;
use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Repositories\PlanRepository;
use Fireball\VpnManagerV2\Support\XrayAutoSettings;

final class BalancerGroupService
{
    public const STRATEGIES = ['leastPing', 'leastLoad', 'roundRobin', 'random', 'primaryReserve'];
    public const OPTIONS = ['strategy', 'fallback', 'probe_url', 'interval', 'timeout'];

    public function __construct(private readonly BalancerGroupRepository $groups = new BalancerGroupRepository())
    {
    }

    public function change(int $id, string $action, array $input): int
    {
        $database = db();
        $database->beginTransaction();
        try {
            $stored = $id > 0 ? $this->groups->find($id, true) : null;
            if ($id > 0 && !$stored) {
                $this->invalid();
            }
            $previousPlans = $stored ? $this->groups->plans($id) : [];
            $plans = [];
            if ($action === 'delete' && $stored) {
                $this->groups->delete($id);
            } elseif ($action === 'copy' && $stored) {
                $group = self::unpack($stored);
                $group['members'] = array_values(array_filter($group['members'], static fn(array $member): bool =>
                    $member['kind'] !== 'group_source'));
                if (str_starts_with($group['options']['fallback_member'] ?? '', 'group_source:')) {
                    unset($group['options']['fallback_member']);
                }
                $suffix = ' ' . \FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_copy_suffix');
                $group['name'] = mb_substr($group['name'], 0, 120 - mb_strlen($suffix)) . $suffix;
                $group['is_enabled'] = false;
                $id = $this->groups->save(0, $group, []);
            } elseif ($action === 'save') {
                $group = $this->normalize($input);
                $plans = $this->planIds($input['plans'] ?? []);
                $id = $this->groups->save($id, $group, $plans);
            } else {
                $this->invalid();
            }
            if ($action !== 'copy' && (!empty($stored['is_enabled']) || !empty($group['is_enabled']))) {
                $revisions = new VpnSubscriptionRevisionService();
                foreach (array_unique([...$previousPlans, ...$plans]) as $plan) {
                    $revisions->touchByPlan($plan);
                }
            }
            $database->commit();
            return $id;
        } catch (\Throwable $error) {
            $database->rollBack();
            throw $error;
        }
    }

    public static function unpack(array $group): array
    {
        $group['options'] = json_decode((string)($group['options_json'] ?? ''), true, 16) ?: [];
        $group['members'] = json_decode((string)($group['members_json'] ?? ''), true, 16) ?: [];
        return $group;
    }

    public function normalize(array $input): array
    {
        $name = $this->label($input['name'] ?? '', 120);
        $icon = $this->label($input['icon'] ?? '', 16);
        if ($name === '') {
            $this->invalid();
        }
        $explicitFallback = ($input['fallback'] ?? '') === 'specified';
        $rawOptions = array_intersect_key($input, array_flip(self::OPTIONS));
        $reserveSeries = ($input['fallback'] ?? '') === 'series';
        if ($explicitFallback || $reserveSeries) {
            $rawOptions['fallback'] = 'block';
        }
        $strategy = $rawOptions['strategy'] ?? 'leastPing';
        if (!in_array($strategy, self::STRATEGIES, true)) {
            $this->invalid();
        }
        unset($rawOptions['strategy']);
        $checked = XrayAutoSettings::normalize($rawOptions, true);
        $options = array_intersect_key($checked, array_flip(self::OPTIONS));
        $options['strategy'] = $strategy;
        $routing = $this->integer($input['group_routing_profile_id'] ?? 0, -1, 4294967295);
        if ($routing > 0 && (new \Fireball\VpnManagerV2\Repositories\RoutingProfileRepository())->find($routing) === null) {
            $this->invalid();
        }
        if ($routing !== 0) {
            $options['routing_profile_id'] = $routing;
        }
        if (filter_var($input['flat_vless'] ?? false, FILTER_VALIDATE_BOOL)) {
            $options['flat_vless'] = true;
        }
        if (filter_var($input['preserve_roscom_balancer'] ?? false, FILTER_VALIDATE_BOOL)) {
            $options['preserve_roscom_balancer'] = true;
        }
        if ($strategy === 'leastLoad') {
            $options += [
                'expected' => $this->integer($input['expected'] ?? 1, 1, 50),
                'max_rtt' => $this->integer($input['max_rtt'] ?? 0, 0, 30000),
                'tolerance_percent' => $this->integer($input['tolerance_percent'] ?? 34, 0, 100),
                'sampling' => $this->integer($input['sampling'] ?? 3, 1, 10),
            ];
        }
        $members = $this->members($input['members'] ?? '');
        $fallback = $input['fallback_member'] ?? '';
        if ($strategy === 'primaryReserve' && ($members === [] || ($input['fallback'] ?? '') === 'first')) {
            $this->invalid();
        }
        $keys = array_map(static fn(array $member): string => $member['kind'] . ':' . $member['id'], $members);
        if ($reserveSeries) {
            $requested = $input['reserve_members'] ?? [];
            if (!is_array($requested) || count($requested) < 1 || count($requested) > 5
                || array_filter($requested, static fn($key): bool => !is_string($key))
                || array_diff($requested, $keys) || ($strategy === 'primaryReserve' && in_array($keys[0] ?? '', $requested, true))
                || count(array_diff($keys, $requested)) === 0) {
                $this->invalid();
            }
            $options['reserve_members'] = array_values(array_intersect($keys, $requested));
        }
        foreach (['roscom_route_only', 'roscom_block_quic', 'roscom_force_ip_check', 'roscom_bootstrap', 'roscom_use_extra_rules'] as $optionName) {
            if (filter_var($input[$optionName] ?? false, FILTER_VALIDATE_BOOL)) {
                $options[$optionName] = true;
            }
        }
        if ($explicitFallback) {
            if (!in_array($fallback, $keys, true) || ($strategy === 'primaryReserve' && $fallback === $keys[0])) {
                $this->invalid();
            }
            $options['fallback_member'] = $fallback;
        }
        return [
            'name' => $name, 'icon' => $icon, 'options' => $options,
            'sort_order' => $this->integer($input['sort_order'] ?? 0, 0, 10000),
            'is_enabled' => filter_var($input['is_enabled'] ?? false, FILTER_VALIDATE_BOOL),
            'members' => $members,
        ];
    }

    /** The input order is the administrator's connection order. */
    private function members(mixed $input): array
    {
        if (!is_string($input) || strlen($input) > 16000) {
            $this->invalid();
        }
        $members = [];
        foreach (preg_split('/\R/u', $input) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!preg_match('/\A(server|inbound|preset|source|group_source):([1-9][0-9]{0,9})(?::([0-9]{1,3}(?:\.[0-9]{1,2})?))?\z/D', $line, $match)
                || count($members) >= BalancerGroupRepository::MEMBER_LIMIT) {
                $this->invalid();
            }
            $id = $this->integer($match[2], 1, 4294967295);
            $members[$match[1] . ':' . $id] ??= [
                'kind' => $match[1], 'id' => $id,
                'cost' => isset($match[3]) ? (float)$match[3] : null,
            ];
        }
        return array_values($members);
    }

    private function planIds(mixed $input): array
    {
        if (!is_array($input) || count($input) > 500) {
            $this->invalid();
        }
        $available = array_fill_keys(array_column((new PlanRepository())->choices(), 'id'), true);
        $ids = [];
        foreach ($input as $id) {
            $id = $this->integer($id, 1, 4294967295);
            if (!isset($available[$id])) {
                $this->invalid();
            }
            $ids[$id] = $id;
        }
        return array_values($ids);
    }

    private function label(mixed $value, int $length): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $value) || mb_strlen(trim($value)) > $length) {
            $this->invalid();
        }
        return trim($value);
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) {
            $this->invalid();
        }
        return $number;
    }

    private function invalid(): never
    {
        throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_balancer_invalid'));
    }
}
