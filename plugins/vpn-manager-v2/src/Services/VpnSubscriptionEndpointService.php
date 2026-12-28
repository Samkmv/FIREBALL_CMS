<?php

namespace Fireball\VpnManagerV2\Services;

use Fireball\VpnManagerV2\DTO\SubscriptionEndpointResponse;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\SubscriptionConfigRepository;

final class VpnSubscriptionEndpointService
{
    public function __construct(
        private readonly ?SubscriptionConfigRepository $repository = null,
        private readonly ?VpnSubscriptionBuilder $builder = null,
        private readonly ?VpnSubscriptionCache $subscriptionCache = null,
        private readonly ?SettingsService $settings = null,
        private readonly ?VpnV2SubscriptionDependencyService $dependencies = null,
        private readonly ?VpnSubscriptionMetadataService $metadata = null,
        private readonly ?SubscriptionHwidGatewayService $hwidGateway = null,
        private readonly ?ExternalVpnSourceService $externalSources = null,
    ) {
    }

    public function respond(
        string $token,
        string $format = 'base64',
        string $ifNoneMatch = '',
        string $ifModifiedSince = '',
        array $requestHeaders = [],
        bool $refreshExternal = true
    ): SubscriptionEndpointResponse {
        $headers = $this->baseHeaders();
        $token = strtolower(trim($token));
        $format = strtolower(trim($format));
        if (!in_array($format, ['base64', 'plain', 'singbox', 'xray'], true)) {
            return new SubscriptionEndpointResponse(400, '', $headers);
        }
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return new SubscriptionEndpointResponse(404, '', $headers);
        }

        $repository = $this->repository ?? new SubscriptionConfigRepository();
        $subscription = $repository->findByToken($token);
        if (!$subscription) {
            return new SubscriptionEndpointResponse(404, '', $headers);
        }
        $settings = ($this->settings ?? new SettingsService())->current();
        if ($format === 'xray') {
            $headers['Content-Type'] = 'application/json; charset=utf-8';
            $headers['Cache-Control'] = 'private, no-store, must-revalidate';
            if (empty($settings['xray_auto']['enabled']) || empty($settings['xray_auto']['export'])) {
                return new SubscriptionEndpointResponse(404, '', $headers);
            }
        }
        if ($format === 'singbox') {
            $headers['Content-Type'] = 'application/json; charset=utf-8';
            if (empty($settings['smart_connect_enabled']) || empty($settings['smart_connect_singbox_enabled'])) {
                return new SubscriptionEndpointResponse(404, '', $headers);
            }
        }
        if ($this->expired($subscription) || (string)$subscription['status'] === 'expired') {
            return $this->inactiveResponse($subscription, $settings, $format, $headers, 'expired');
        }
        $dependencies = $this->dependencies ?? new VpnV2SubscriptionDependencyService(config: $repository);
        if ($dependencies->isDependentChild((int)$subscription['id'])) {
            return new SubscriptionEndpointResponse(403, '', $headers);
        }
        $effective = $dependencies->calculateEffectiveStatus($subscription);
        if ($effective['effective_status'] !== 'active' || !$this->started($subscription)) {
            return $this->inactiveResponse($subscription, $settings, $format, $headers);
        }

        // FIREBALL_VPN_HWID_GATEWAY_V1
        // Run native 3x-ui HWID registration/enforcement before ETag/cache handling.
        $allNodes = $dependencies->collectEffectiveConnections($subscription);
        $effectiveNodes = array_filter($allNodes, static fn(array $node): bool => empty($node['maintenance_mode']));
        $maintenanceNodes = array_filter($allNodes, static fn(array $node): bool => !empty($node['maintenance_mode']));
        $hasMaintenance = $maintenanceNodes !== [];
        $maintenanceOnly = $hasMaintenance && $effectiveNodes === [];
        if ($effectiveNodes === [] && (new ExternalVpnSourceService())->configCountForSubscriptions(
            $dependencies->collectEffectiveSubscriptionIds($subscription)
        ) === 0 && !($format === 'xray' && !empty($settings['xray_auto']['groups_enabled'])
            && !empty($settings['xray_auto']['include_external'])
            && (new BalancerProfileService())->hasGroupSources((int)($subscription['plan_id'] ?? 0)))) {
            return $this->inactiveResponse(
                $subscription, $settings, $format, $headers,
                $maintenanceOnly ? 'maintenance' : 'no_servers', $maintenanceNodes
            );
        }
        $gate = ($this->hwidGateway ?? new SubscriptionHwidGatewayService())->enforce(
            $subscription,
            $maintenanceOnly ? $allNodes : $effectiveNodes,
            $requestHeaders
        );
        $headers = array_replace($headers, $gate['headers']);
        $partial = isset($gate['verified_targets']);
        // External sources belong to the subscription, independently of its managed nodes.
        $includeExternal = !$partial || !empty($gate['live_confirmation']);
        if ($maintenanceOnly && (!$gate['allowed'] || !$includeExternal)) {
            return $this->inactiveResponse($subscription, $settings, $format, $headers, 'maintenance', $maintenanceNodes);
        }
        if (!$gate['allowed']) {
            return new SubscriptionEndpointResponse((int)$gate['status'], '', $headers);
        }

        if ($partial) {
            $targets = array_fill_keys($gate['verified_targets'], true);
            $effectiveNodes = array_filter($effectiveNodes, static fn(array $node): bool =>
                isset($targets[(int)$node['server_id'] . ':' . trim((string)($node['client_sub_id'] ?? ''))])
            );
            $headers['Cache-Control'] = 'private, no-store, must-revalidate';
        }

        $includeExternal = $includeExternal && ($format !== 'xray' || !empty($settings['xray_auto']['include_external']));
        if ($includeExternal && $refreshExternal) {
            $external = $this->externalSources ?? new ExternalVpnSourceService(fetchTimeout: 2);
            $attempted = false;
            try {
                $planId = (int)($subscription['plan_id'] ?? 0);
                $groupPlans = $format === 'xray' && !empty($settings['xray_auto']['groups_enabled']) && $planId > 0
                    ? [$planId] : [];
                $attempted = $external->syncAll(2, $dependencies->collectEffectiveSubscriptionIds($subscription), $groupPlans)['processed'] > 0;
            } catch (\Throwable $exception) {
                error_log('VPN Manager external source refresh: ' . $exception::class);
            }
            if ($attempted) {
                $latest = $repository->revisionMetadata((int)$subscription['id']);
                if ($latest && (int)$latest['revision'] !== (int)$subscription['revision']) {
                    // Re-read the subscription and re-check access before using the new revision.
                    return $this->respond($token, $format, $ifNoneMatch, '', $requestHeaders, refreshExternal: false);
                }
            }
        }

        if ($format === 'xray') {
            $manualUris = [];
            $groupProfiles = [];
            $builder = $this->builder ?? new VpnSubscriptionBuilder(repository: $repository, dependencies: $dependencies);
            try {
                $uris = (new XrayAutoConfigService())->subscriptionUris(
                    $subscription, $effectiveNodes, $settings['xray_auto'],
                    $builder, $includeExternal
                );
                if (!empty($settings['xray_auto']['manual_servers'])) {
                    $manualUris = $builder->buildFromNodes($subscription, $effectiveNodes, skipInvalid: true);
                }
            } catch (VpnManagerV2Exception) {
                $uris = [];
            }
            if (!empty($settings['xray_auto']['groups_enabled'])) {
                try {
                    $groupProfiles = (new BalancerProfileService())->profiles(
                        $subscription, $effectiveNodes, $settings['xray_auto'], $includeExternal, $dependencies, $builder
                    );
                } catch (\Throwable $exception) {
                    error_log('VPN Manager balancer profiles: ' . $exception::class);
                }
            }
            $incy = strcasecmp(trim((string)($requestHeaders['X-Client'] ?? '')), 'INCY') === 0
                || preg_match('~^INCY/~i', (string)($requestHeaders['User-Agent'] ?? '')) === 1;
            return $this->xrayResponse(
                $subscription, $settings, $headers, $uris, incy: $incy, manualUris: $manualUris, groupProfiles: $groupProfiles
            );
        }

        $incy = $format !== 'singbox' && (
            strcasecmp(trim((string)($requestHeaders['X-Client'] ?? '')), 'INCY') === 0
            || preg_match('~^INCY/~i', (string)($requestHeaders['User-Agent'] ?? '')) === 1
        );
        $headers['Vary'] = 'User-Agent, X-Client';
        $metadata = $this->metadata ?? new VpnSubscriptionMetadataService();
        $subscriptionName = $metadata->profileTitle($subscription, $settings);
        if ($subscriptionName !== '') {
            $headers['profile-title'] = 'base64:' . base64_encode($subscriptionName);
        }
        $headers = array_replace(
            $headers,
            $metadata->headers($subscription, $settings, $repository->trafficBreakdown((int)$subscription['id']))
        );
        if ($incy) {
            unset($headers['routing'], $headers['routing-enable']);
            $headers = array_replace($headers,
                (new \Fireball\VpnManagerV2\Support\HappRoutingProfile())->incyHeaders($settings));
        }
        if ($format === 'singbox') {
            // A full JSON profile is exportable; do not imply Happ UI restrictions apply to it.
            unset($headers['hide-settings']);
        }
        if ($hasMaintenance) {
            $headers['announce'] = 'base64:' . base64_encode(
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_notice_maintenance')
            );
        }
        $revision = max(1, (int)$subscription['revision']);
        $etag = $this->etag($token, $revision, $format . ($incy ? '-incy' : ''));
        $modifiedTimestamp = $this->modifiedTimestamp($subscription);
        $cache = $this->subscriptionCache ?? new VpnSubscriptionCache();
        $cached = null;
        if (!$partial) {
            $headers['ETag'] = $etag;
            $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $modifiedTimestamp) . ' GMT';
            if ($this->etagMatches($ifNoneMatch, $etag)
                || (!$incy && trim($ifNoneMatch) === '' && $this->notModifiedSince($ifModifiedSince, $modifiedTimestamp))) {
                return new SubscriptionEndpointResponse(304, '', $headers);
            }
            $cached = $cache->get($token, $revision, $format);
        }
        if ($cached !== null) {
            return new SubscriptionEndpointResponse(
                200,
                (string)$cached['body'],
                $headers,
                (int)$cached['config_count'],
                true
            );
        }

        $maintenanceEntries = $format === 'singbox' ? [] : $this->maintenanceEntries($maintenanceNodes);
        $orderedNodes = $maintenanceEntries === [] ? $effectiveNodes
            : array_intersect_key($allNodes, $effectiveNodes + $maintenanceNodes);
        try {
            $uris = ($this->builder ?? new VpnSubscriptionBuilder(
                repository: $repository,
                dependencies: $dependencies
            ))->build($subscription, $orderedNodes, includeExternal: $includeExternal, maintenanceEntries: $maintenanceEntries);
        } catch (VpnManagerV2Exception) {
            unset($headers['ETag'], $headers['Last-Modified']);
            $headers['Cache-Control'] = 'private, no-store';
            return new SubscriptionEndpointResponse($partial ? 503 : 422, '', $headers);
        }
        if ($uris === []) {
            if ($hasMaintenance) {
                return $this->inactiveResponse($subscription, $settings, $format, $headers, 'maintenance', $maintenanceNodes);
            }
            unset($headers['ETag'], $headers['Last-Modified']);
            $headers['Cache-Control'] = 'private, no-store';
            return new SubscriptionEndpointResponse($partial ? 503 : 422, '', $headers);
        }

        $plain = implode("\n", $uris) . "\n";
        $body = $format === 'base64' ? base64_encode($plain) : $plain;
        if ($format === 'singbox') {
            try {
                $priorities = [];
                $builder = $this->builder ?? new VpnSubscriptionBuilder(settings: $this->settings);
                foreach ($effectiveNodes as $node) {
                    $id = (int)($node['server_id'] ?? 0);
                    if (isset($settings['smart_connect_server_priorities'][$id])) {
                        foreach ($builder->buildFromNodes($subscription, [$node], skipInvalid: true) as $uri) {
                            $priorities[$uri] = (int)$settings['smart_connect_server_priorities'][$id];
                        }
                    }
                }
                $body = (new SingBoxSubscriptionBuilder())->build($uris, $settings, $priorities);
            } catch (VpnManagerV2Exception) {
                unset($headers['ETag'], $headers['Last-Modified']);
                $headers['Cache-Control'] = 'private, no-store';
                $headers['X-Fireball-VPN-Config'] = 'unsupported';
                return new SubscriptionEndpointResponse(422,
                    json_encode(['error' => 'unsupported_singbox_configuration', 'message' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_export_unsupported')], JSON_UNESCAPED_UNICODE), $headers);
            }
        }
        if (!$partial) {
            $cache->set($token, $revision, $format, $body, count($uris));
        }

        return new SubscriptionEndpointResponse(200, $body, $headers, count($uris), false);
    }

    public function etag(string $token, int $revision, string $format): string
    {
        return '"vpn-v' . VpnSubscriptionCache::PAYLOAD_SCHEMA_VERSION . '-'
            . hash('sha256', hash('sha256', $token) . '|' . max(1, $revision) . '|' . $format) . '"';
    }

    private function baseHeaders(): array
    {
        return [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }

    private function started(array $subscription): bool
    {
        $timestamp = strtotime((string)($subscription['starts_at'] ?? ''));

        return $timestamp === false || $timestamp <= time();
    }

    private function expired(array $subscription): bool
    {
        $expiresAt = trim((string)($subscription['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return false;
        }
        $timestamp = strtotime($expiresAt);

        return $timestamp !== false && $timestamp <= time();
    }

    /**
     * A successful update replaces previously downloaded servers with an
     * inactive placeholder. Empty bodies and HTTP errors may retain old URIs.
     */
    private function inactiveResponse(
        array $subscription,
        array $settings,
        string $format,
        array $headers,
        string $state = 'inactive',
        array $maintenanceNodes = []
    ): SubscriptionEndpointResponse {
        if ($format === 'xray') {
            return $this->xrayResponse($subscription, $settings, $headers, [], $state);
        }
        $metadata = $this->metadata ?? new VpnSubscriptionMetadataService();
        // Preserve the profile identity and real expiration, but do not apply
        // routing rules from a subscription that no longer grants access.
        $inactiveHeaders = $metadata->headers($subscription, $settings);
        unset($inactiveHeaders['routing'], $inactiveHeaders['routing-enable'],
            $inactiveHeaders['subscription-autoconnect-type'], $inactiveHeaders['ping-type'], $inactiveHeaders['check-url-via-proxy']);
        $inactiveHeaders = array_replace($inactiveHeaders,
            (new \Fireball\VpnManagerV2\Support\HappSmartConnect())->headers($settings, false));
        $headers = array_replace($headers, $inactiveHeaders);
        if ($format === 'singbox') {
            unset($headers['hide-settings']);
        }
        $headers['profile-title'] = 'base64:' . base64_encode($metadata->profileTitle($subscription, $settings));
        $headers['Cache-Control'] = 'private, no-store, must-revalidate';
        $headers['X-Fireball-VPN-Status'] = $state;
        unset($headers['ETag'], $headers['Last-Modified']);
        $notice = \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_notice_' . $state);
        $headers['announce'] = 'base64:' . base64_encode($notice);

        $entries = $maintenanceNodes === [] ? [$this->placeholder($notice)] : $this->maintenanceEntries($maintenanceNodes);
        $plain = implode("\n", $entries) . "\n";
        $body = $format === 'singbox' ? (new SingBoxSubscriptionBuilder())->inactive()
            : ($format === 'base64' ? base64_encode($plain) : $plain);

        return new SubscriptionEndpointResponse(
            200,
            $body,
            $headers,
            $format === 'singbox' ? 0 : count($entries),
            false
        );
    }

    private function xrayResponse(
        array $subscription, array $settings, array $headers, array $uris, string $state = 'active',
        bool $incy = false, array $manualUris = [], array $groupProfiles = [],
    ): SubscriptionEndpointResponse
    {
        $name = \FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_name');
        $result = (new XrayAutoConfigService())->buildProfiles($uris, $settings['xray_auto'], $name, $manualUris);
        $hasGroupNodes = array_filter($groupProfiles, static fn(array $profile): bool => !empty($profile['routing']['balancers'])) !== [];
        $roscom = ($settings['xray_auto']['routing'] ?? 'none') === 'roscomvpn'
            && ($result['count'] > 0 || $result['manual_count'] > 0 || $hasGroupNodes);
        $headers['Vary'] = 'User-Agent, X-Client';
        if ($roscom && $incy) {
            $headers['Content-Type'] = 'application/json; charset=utf-8';
            $headers['X-Fireball-VPN-Status'] = 'unsupported-client-dns';
            return new SubscriptionEndpointResponse(409, json_encode([
                'error' => 'incy_roscomvpn_dns_patch',
                'message' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_xray_routing_incy'),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $headers);
        }
        if ($roscom) {
            $headers = array_replace($headers, (new RoscomVpnRouting())->headers($incy));
            $headers['X-Fireball-VPN-Routing'] = 'RoscomVPN';
        }
        if ($result['count'] === 0) {
            $notice = \FireballPluginVpnManagerV2::t($state === 'active'
                ? 'vpn_manager_v2_xray_no_nodes' : 'vpn_manager_v2_subscription_notice_' . $state);
            $result['profile']['remarks'] = $notice;
            $result['profiles'][0]['remarks'] = $notice;
            if (!$hasGroupNodes) {
                $state = $state === 'active' ? 'unsupported' : $state;
                $headers['announce'] = 'base64:' . base64_encode($notice);
            }
        }
        $metadata = $this->metadata ?? new VpnSubscriptionMetadataService();
        $headers += array_intersect_key(
            $metadata->headers($subscription, $settings),
            array_flip(['subscription-userinfo', 'profile-update-interval', 'support-url'])
        );
        $headers['profile-title'] = 'base64:' . base64_encode($metadata->profileTitle($subscription, $settings));
        $headers['X-Fireball-VPN-Status'] = $state;
        $headers['X-Fireball-Xray-Nodes'] = (string)$result['count'];
        $headers['X-Fireball-Xray-Skipped'] = (string)$result['skipped'];
        $headers['X-Fireball-Xray-Manual'] = (string)$result['manual_count'];
        $headers['X-Fireball-Xray-Manual-Skipped'] = (string)$result['manual_skipped'];
        if ($groupProfiles !== []) {
            $names = array_fill_keys(array_column($result['profiles'], 'remarks'), true);
            $profiles = [];
            foreach ($groupProfiles as $profile) {
                $base = $profile['remarks'];
                for ($suffix = 2; isset($names[$profile['remarks']]); $suffix++) {
                    $profile['remarks'] = $base . ' · ' . $suffix;
                }
                $names[$profile['remarks']] = true;
                $profiles[] = $profile;
            }
            array_splice($result['profiles'], 1, 0, $profiles);
        }
        $body = json_encode(
            $result['profiles'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        return new SubscriptionEndpointResponse(200, $body, $headers, $result['count']);
    }

    private function maintenanceEntries(array $nodes): array
    {
        $entries = [];
        $notice = \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_notice_maintenance');
        foreach ($nodes as $node) {
            $id = (int)$node['server_id'];
            $name = trim((string)($node['server_name'] ?? '')) ?: '#' . $id;
            $entries[$id] = $this->placeholder($name . ' · ' . $notice, $id);
        }

        return $entries;
    }

    private function placeholder(string $notice, int $serverId = 0): string
    {
        return 'vless://00000000-0000-4000-8000-' . sprintf('%012x', $serverId)
            . '@192.0.2.1:1?encryption=none&security=none&type=tcp#' . rawurlencode($notice);
    }

    private function modifiedTimestamp(array $subscription): int
    {
        foreach (['config_updated_at', 'updated_at', 'created_at'] as $key) {
            $timestamp = strtotime((string)($subscription[$key] ?? ''));
            if ($timestamp !== false && $timestamp > 0) {
                return $timestamp;
            }
        }

        return 1;
    }

    private function etagMatches(string $header, string $etag): bool
    {
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*') {
                return true;
            }
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate !== '' && hash_equals($etag, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function notModifiedSince(string $header, int $modifiedTimestamp): bool
    {
        if (trim($header) === '') {
            return false;
        }
        $timestamp = strtotime($header);

        // Equality is intentionally not a 304: DATETIME has one-second precision and two
        // different configurations may be confirmed within the same second. ETag remains exact.
        return $timestamp !== false && $timestamp > $modifiedTimestamp;
    }
}
