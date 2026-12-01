<?php

namespace Fireball\VpnManagerV2\Clients;

final class ThreeXuiCapabilities
{
    private const ROUTES = [
        'legacy_inbound_api' => ['get' => '/panel/api/inbounds/list'],
        'modern_client_api' => ['get' => '/panel/api/clients/get/{email}'],
        'client_list_paged' => ['get' => '/panel/api/clients/list/paged'],
        'client_bulk_create' => ['post' => '/panel/api/clients/bulkCreate'],
        'client_bulk_attach' => ['post' => '/panel/api/clients/bulkAttach', 'get' => '/panel/api/clients/bulkAttach/{id}'],
        'client_export' => ['get' => '/panel/api/clients/export'],
        'client_usage_history' => ['get' => '/panel/api/clients/usageHistory/{email}'],
        'client_groups' => ['get' => '/panel/api/clients/groups'],
        'client_hwid_block' => ['post' => '/panel/api/clients/hwids/{email}/{id}/block'],
        'wireguard_devices' => ['get' => '/panel/api/clients/wireguardDevices'],
        'reality_watch' => ['get' => '/panel/api/realityWatch/list'],
        'panel_backup' => ['get' => '/panel/api/server/getDb'],
        'panel_restore' => ['post' => '/panel/api/server/importDB'],
        'xray_metrics' => ['get' => '/panel/api/server/xrayMetricsState'],
        'xray_restart' => ['post' => '/panel/api/server/restartXrayService'],
        'mcp' => ['post' => '/panel/api/mcp'],
    ];

    public function advertisedMethods(array $document): ?array
    {
        if (!is_string($document['openapi'] ?? null) || !str_starts_with($document['openapi'], '3.')
            || !is_array($document['paths'] ?? null) || $document['paths'] === []) {
            return null;
        }

        $advertised = [];
        foreach (self::ROUTES as $feature => $routes) {
            $advertised[$feature] = true;
            foreach ($routes as $method => $path) {
                if (!is_array($document['paths'][$path][$method] ?? null)) {
                    $advertised[$feature] = false;
                    break;
                }
            }
        }

        return $advertised;
    }

    public function detect(array $inbounds, array $discovery = [], bool $native = false): array
    {
        $protocols = [];
        $transports = [];
        foreach ($inbounds as $inbound) {
            if (!is_array($inbound)) {
                continue;
            }
            $protocol = strtolower(trim((string)($inbound['protocol'] ?? '')));
            if ($protocol !== '') {
                $protocols[$protocol] = true;
            }
            $stream = $inbound['streamSettings'] ?? $inbound['stream_settings'] ?? [];
            if (is_string($stream)) {
                $stream = json_decode($stream, true);
            }
            $network = is_array($stream) ? strtolower(trim((string)($stream['network'] ?? ''))) : '';
            if ($network !== '') {
                $transports[$network] = true;
            }
        }

        return [
            // The manifest documents routes, while token scope governs access.
            'integration' => $native ? 'native_xray' : 'three_x_ui',
            'modern_client_api' => $discovery['advertised']['modern_client_api'] ?? null,
            'legacy_inbound_api' => !$native,
            'discovery' => $discovery,
            'protocols' => array_keys($protocols),
            'transports' => array_keys($transports),
            'detected_at' => date(DATE_ATOM),
        ];
    }
}
