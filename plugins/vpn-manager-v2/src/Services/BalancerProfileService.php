<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;

final class BalancerProfileService
{
    public function hasGroupSources(int $planId): bool
    {
        if ($planId <= 0) {
            return false;
        }
        $sources = new ExternalSourceRepository(forBalancer: true);
        foreach ((new BalancerGroupRepository())->forPlan($planId) as $row) {
            $group = BalancerGroupService::unpack($row);
            if ($sources->activeConfigCount((int)$group['id'], $this->groupSourceIds($group['members'])) > 0) {
                return true;
            }
        }
        return false;
    }

    /** $nodes and $allowExternal are determined by the endpoint's HWID gate. */
    public function profiles(
        array $subscription,
        array $nodes,
        array $settings,
        bool $allowExternal,
        VpnV2SubscriptionDependencyService $dependencies,
        VpnSubscriptionBuilder $builder,
    ): array {
        if (empty($settings['groups_enabled']) || empty($subscription['plan_id'])) {
            return [];
        }
        $groups = (new BalancerGroupRepository())->forPlan((int)$subscription['plan_id']);
        if ($groups === []) {
            return [];
        }
        $nodes = XrayAutoConfigService::eligibleNodes($nodes, $settings);
        $authorized = $allowExternal ? $dependencies->collectEffectiveSubscriptionIds($subscription) : [];
        $presets = new ServerPresetRepository();
        $groupSources = new ExternalSourceRepository(forBalancer: true);
        $xray = new XrayAutoConfigService();
        $profiles = $presetTargets = [];
        foreach ($groups as $row) {
            $group = BalancerGroupService::unpack($row);
            $members = $group['members'];
            $external = $this->externalSources($authorized, $members);
            $privateSources = $authorized === [] ? [] : $groupSources->activeByIds((int)$group['id'], $this->groupSourceIds($members));
            $settingsForGroup = array_replace($settings, $group['options']);
            $ordered = $preferred = $fallbackIds = [];
            foreach ($members as $member) {
                $id = (int)$member['id'];
                $isFallback = ($settingsForGroup['fallback_member'] ?? '') === $member['kind'] . ':' . $id;
                if (in_array($member['kind'], ['source', 'group_source'], true)) {
                    $externalUris = ($member['kind'] === 'group_source' ? $privateSources : $external['sources'])[$id] ?? [];
                    $managedUris = [];
                } else {
                    $kind = $member['kind'];
                    $targets = $kind === 'preset'
                        ? ($presetTargets[$id] ??= array_fill_keys(array_column($presets->nodes($id), 'inbound_id'), true)) : [];
                    $filtered = array_filter($nodes, static fn(array $node): bool => match ($kind) {
                        'server' => (int)$node['server_id'] === $id,
                        'inbound' => (int)$node['inbound_id'] === $id,
                        'preset' => isset($targets[(int)$node['inbound_id']]),
                        default => false,
                    });
                    $managedUris = $builder->buildFromNodes($subscription, $filtered, skipInvalid: true);
                    $externalUris = $kind === 'preset' ? ($external['presets'][$id] ?? []) : [];
                }
                foreach ([$managedUris, $externalUris] as $externalIndex => $uris) {
                    foreach ($uris as $uri) {
                        $key = $xray->peerIdentity($uri, $settingsForGroup);
                        if ($key === null) {
                            continue;
                        }
                        $entry = ['uri' => $uri, 'cost' => $member['cost']];
                        $ordered[$key] ??= $entry;
                        if ($externalIndex === 0) {
                            $preferred[$key] ??= $entry;
                        }
                        if ($isFallback) {
                            $fallbackIds[$key] = true;
                        }
                    }
                }
            }
            $ordered = array_replace($ordered, $preferred);
            $costs = array_column($ordered, 'cost', 'uri');
            $settingsForGroup['fallback_uris'] = array_column(array_intersect_key($ordered, $fallbackIds), 'uri');
            $name = trim($group['icon'] . ' ' . $group['name']);
            $profiles[] = $xray->build(array_column($ordered, 'uri'), $settingsForGroup, $name, $costs)['profile'];
        }
        return $profiles;
    }

    private function groupSourceIds(array $members): array
    {
        return array_column(array_filter($members, static fn(array $member): bool => $member['kind'] === 'group_source'), 'id');
    }

    private function externalSources(array $authorized, array $members): array
    {
        $result = ['sources' => [], 'presets' => []];
        if ($authorized === []) {
            return $result;
        }
        $requested = ['source' => [], 'preset' => []];
        foreach ($members as $member) {
            if (isset($requested[$member['kind']])) {
                $requested[$member['kind']][] = (int)$member['id'];
            }
        }
        $subscriptions = new ExternalSourceRepository();
        $planSources = new ExternalSourceRepository(forPlan: true);
        $presetSources = new ExternalSourceRepository(forPreset: true);
        $seenPlans = $seenPresets = [];
        foreach ($authorized as $id) {
            $result['sources'] += $subscriptions->activeByIds($id, $requested['source']);
            $plan = $subscriptions->planIdForSubscription($id);
            if ($plan > 0 && !isset($seenPlans[$plan])) {
                $result['sources'] += $planSources->activeByIds($plan, $requested['source']);
                $seenPlans[$plan] = true;
            }
            $preset = $subscriptions->presetIdForSubscription($id);
            if ($preset > 0 && !isset($seenPresets[$preset])) {
                $all = in_array($preset, $requested['preset'], true);
                $snapshots = $presetSources->activeByIds($preset, $requested['source'], $all);
                $result['sources'] += $snapshots;
                if ($all) {
                    $result['presets'][$preset] = array_merge([], ...array_values($snapshots));
                }
                $seenPresets[$preset] = true;
            }
        }
        return $result;
    }
}
