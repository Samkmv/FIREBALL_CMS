<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\Repositories\BalancerGroupRepository;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Repositories\ServerPresetRepository;

final class BalancerProfileService
{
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
        $profiles = $presetTargets = [];
        foreach ($groups as $row) {
            $group = BalancerGroupService::unpack($row);
            $members = $group['members'];
            $external = $this->externalSources($authorized, $members);
            $managedUris = $externalUris = $costs = [];
            foreach ($members as $member) {
                $id = (int)$member['id'];
                if ($member['kind'] === 'source') {
                    $uris = $external['sources'][$id] ?? [];
                    $externalUris = [...$externalUris, ...$uris];
                } else {
                    $targets = $member['kind'] === 'preset'
                        ? ($presetTargets[$id] ??= array_fill_keys(array_column($presets->nodes($id), 'inbound_id'), true)) : null;
                    $filtered = array_filter($nodes, static fn(array $node): bool => $targets === null
                        ? (int)$node['server_id'] === $id : isset($targets[(int)$node['inbound_id']]));
                    $uris = $builder->buildFromNodes($subscription, $filtered, skipInvalid: true);
                    $managedUris = [...$managedUris, ...$uris];
                    if ($targets !== null) {
                        $presetUris = $external['presets'][$id] ?? [];
                        $externalUris = [...$externalUris, ...$presetUris];
                        $uris = [...$uris, ...$presetUris];
                    }
                }
                foreach ($uris as $uri) {
                    if ($member['cost'] !== null) {
                        $costs[$uri] ??= $member['cost'];
                    }
                }
            }
            $settingsForGroup = array_replace($settings, $group['options']);
            $name = trim($group['icon'] . ' ' . $group['name']);
            $profiles[] = (new XrayAutoConfigService())->build(
                $builder->mergeUris($managedUris, $externalUris), $settingsForGroup, $name, $costs
            )['profile'];
        }
        return $profiles;
    }

    private function externalSources(array $authorized, array $members): array
    {
        $result = ['sources' => [], 'presets' => []];
        if ($authorized === []) {
            return $result;
        }
        $requested = ['source' => [], 'preset' => []];
        foreach ($members as $member) {
            if ($member['kind'] !== 'server') {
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
