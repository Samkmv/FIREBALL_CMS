<?php

namespace Fireball\VpnManagerV2\Validators;

use Fireball\VpnManagerV2\DTO\SmartConnectData;
use Fireball\VpnManagerV2\DTO\VpnSettingsData;
use Fireball\VpnManagerV2\Support\HappRoutingProfile;
use Fireball\VpnManagerV2\Support\XrayAutoSettings;
use Fireball\VpnManagerV2\Exceptions\ValidationException;

final class SettingsValidator
{
    public const TEMPLATE_VARIABLES = [
        'flag',
        'service',
        'country',
        'country_code',
        'city',
        'server',
        'protocol',
    ];

    private const CHECKBOXES = [
        'global_show_flags',
        'sync_enabled',
        'retry_failed_operations',
        'notifications_profile_enabled',
        'notifications_email_enabled',
        'notify_expiration_3_days',
        'notify_expiration_day',
        'notify_traffic_80',
        'notify_traffic_100',
        'notify_provisioned',
        'notify_critical_errors',
        'hide_sensitive_data',
        'mask_subscription_links',
        'public_account_enabled',
        'show_qr_in_profile',
        'happ_routing_enabled',
        'incy_routing_enabled',
        'smart_connect_enabled', 'smart_connect_happ_enabled', 'smart_connect_happ_ping_on_open',
        'smart_connect_happ_sort_ping', 'smart_connect_happ_autoconnect',
        'smart_connect_singbox_enabled', 'smart_connect_health_enabled',
    ];

    public function validate(array $input, array $current, bool $manageSmartConnect = true): VpnSettingsData
    {
        $data = array_replace($current, $input);
        // Internal opt-in history: an upgrade must not send routing:off to
        // clients whose routing has never been managed by this installation.
        $data['incy_routing_managed'] = $current['incy_routing_managed'] ?? false;
        foreach (self::CHECKBOXES as $key) {
            $data[$key] = array_key_exists($key, $input) ? $input[$key] : false;
        }

        if (!$manageSmartConnect) {
            foreach (SmartConnectData::defaults() as $key => $default) {
                if (!in_array($key, ['smart_connect_health_enabled', 'smart_connect_happ_provider_id'], true)) {
                    $data[$key] = $current[$key] ?? $default;
                }
            }
            $provider = $data['smart_connect_happ_provider_id'] ?? '';
            if (!is_string($provider)) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_invalid'));
            }
            $provider = trim($provider);
            if ($provider !== '' && preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/D', $provider) !== 1) {
                throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_smart_invalid'));
            }
            if ($provider === '') {
                $data['happ_server_settings_policy'] = 'default';
            }
        }

        return $this->make($data, true, $manageSmartConnect);
    }

    public function validateStored(array $stored): VpnSettingsData
    {
        return $this->make($stored, false);
    }

    private function make(array $data, bool $strict, bool $manageSmartConnect = true): VpnSettingsData
    {
        $serviceName = $this->text(
            $data['service_name'] ?? '',
            120,
            true,
            'vpn_manager_v2_error_settings_service_name',
            $strict
        );
        $subscriptionName = $this->text(
            $data['subscription_name'] ?? '',
            120,
            true,
            'vpn_manager_v2_error_settings_subscription_name',
            $strict
        );
        $template = $this->template((string)($data['server_name_template'] ?? ''), $strict);

        $routingEnabled = $this->boolean($data['happ_routing_enabled'] ?? false);
        try {
            $routingLink = (new HappRoutingProfile())->normalize($data['happ_routing_link'] ?? '');
        } catch (\InvalidArgumentException) {
            $routingLink = $this->invalid($strict, 'vpn_manager_v2_error_happ_routing', '');
        }
        if ($routingEnabled && $routingLink === '') {
            $routingEnabled = $this->invalid($strict, 'vpn_manager_v2_error_happ_routing_required', false);
        }
        try {
            $incyLink = (new HappRoutingProfile())->normalize($data['incy_routing_link'] ?? '', incy: true);
        } catch (\InvalidArgumentException) {
            $incyLink = $this->invalid($strict, 'vpn_manager_v2_incy_routing_invalid', '');
        }
        $incyEnabled = $this->boolean($data['incy_routing_enabled'] ?? false);
        if ($incyEnabled && $incyLink === '' && $routingLink === '') {
            $incyEnabled = $this->invalid($strict, 'vpn_manager_v2_incy_routing_invalid', false);
        }
        $serverSettingsPolicy = $data['happ_server_settings_policy'] ?? 'default';
        if (!is_string($serverSettingsPolicy) || !in_array($serverSettingsPolicy, ['default', 'hide', 'show'], true)) {
            $serverSettingsPolicy = $this->invalid($strict, 'vpn_manager_v2_happ_protection_invalid', 'default');
        }
        $smartConnect = (new SmartConnectValidator())->validate($data, $strict && $manageSmartConnect);
        if ($strict && $serverSettingsPolicy !== 'default' && $smartConnect['smart_connect_happ_provider_id'] === '') {
            throw new ValidationException(\FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_protection_provider_required'));
        }

        return new VpnSettingsData(
            $serviceName,
            $subscriptionName,
            $template,
            $this->boolean($data['global_show_flags'] ?? false),
            $this->text($data['support_name'] ?? '', 120, false, 'vpn_manager_v2_error_settings_support_name', $strict),
            $this->supportUrl((string)($data['support_url'] ?? ''), $strict),
            $this->paragraph($data['profile_info_text'] ?? '', 500, 'vpn_manager_v2_error_settings_profile_info', $strict),
            $this->logo((string)($data['logo'] ?? ''), $strict),
            $this->choice(
                ($data['expired_subscription_behavior'] ?? '') === 'gone'
                    ? 'inactive' : (string)($data['expired_subscription_behavior'] ?? 'inactive'),
                ['inactive', 'not_found'],
                'inactive',
                'vpn_manager_v2_error_settings_expired_behavior',
                $strict
            ),
            $this->integer($data['subscription_cache_ttl_seconds'] ?? 300, 30, 3600, 300, 'vpn_manager_v2_error_settings_subscription_cache', $strict),
            $this->integer($data['qr_cache_ttl_seconds'] ?? 3600, 60, 86400, 3600, 'vpn_manager_v2_error_settings_qr_cache', $strict),
            $this->integer($data['settings_cache_ttl_seconds'] ?? 300, 30, 1800, 300, 'vpn_manager_v2_error_settings_settings_cache', $strict),
            $this->boolean($data['sync_enabled'] ?? false),
            $this->integer($data['sync_interval_minutes'] ?? 15, 1, 1440, 15, 'vpn_manager_v2_error_settings_sync_interval', $strict),
            $this->integer($data['server_check_interval_minutes'] ?? 10, 1, 1440, 10, 'vpn_manager_v2_error_settings_check_interval', $strict),
            $this->boolean($data['retry_failed_operations'] ?? false),
            $this->boolean($data['notifications_profile_enabled'] ?? false),
            $this->boolean($data['notifications_email_enabled'] ?? false),
            $this->boolean($data['notify_expiration_3_days'] ?? false),
            $this->boolean($data['notify_expiration_day'] ?? false),
            $this->boolean($data['notify_traffic_80'] ?? false),
            $this->boolean($data['notify_traffic_100'] ?? false),
            $this->boolean($data['notify_provisioned'] ?? false),
            $this->boolean($data['notify_critical_errors'] ?? false),
            $this->boolean($data['hide_sensitive_data'] ?? false),
            $this->boolean($data['mask_subscription_links'] ?? false),
            $this->boolean($data['public_account_enabled'] ?? false),
            $this->boolean($data['show_qr_in_profile'] ?? false),
            $routingEnabled,
            $routingLink,
            $smartConnect,
            $serverSettingsPolicy,
            $incyEnabled,
            $incyLink,
            XrayAutoSettings::normalize($data['xray_auto'] ?? XrayAutoSettings::defaults(), $strict),
            $incyEnabled || $incyLink !== '' || $this->boolean($data['incy_routing_managed'] ?? false),
            statisticsMode: $this->choice(
                is_string($data['statistics_mode'] ?? null) ? $data['statistics_mode'] : '',
                ['background', 'on_demand', 'manual'],
                'background',
                'vpn_manager_v2_statistics_invalid',
                $strict && array_key_exists('statistics_mode', $data)
            ),
            statisticsIntervalMinutes: $this->integer($data['statistics_interval_minutes'] ?? 10, 1, 1440, 10, 'vpn_manager_v2_statistics_invalid', $strict),
            statisticsCacheSeconds: $this->integer($data['statistics_cache_seconds'] ?? 10, 10, 300, 10, 'vpn_manager_v2_statistics_invalid', $strict),
            expirationAdminRecipientIds: $this->recipientIds($data['expiration_admin_recipient_ids'] ?? [], $strict),
        );
    }

    private function recipientIds(mixed $values, bool $strict): array
    {
        $error = 'vpn_manager_v2_error_expiration_recipients';
        if (!is_array($values)) {
            return $this->invalid($strict, $error, []);
        }
        $ids = [];
        foreach ($values as $value) {
            if ($value === '') {
                continue;
            }
            $id = (is_int($value) || is_string($value))
                ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]])
                : false;
            if ($id === false) {
                if ($strict) {
                    return $this->invalid(true, $error, []);
                }
                continue;
            }
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function template(string $value, bool $strict): string
    {
        $value = trim($value);
        $fallback = '{flag} {service} · {country} {city} · {server} · {protocol}';
        if ($value === '' || mb_strlen($value) > 240 || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            return $this->invalid($strict, 'vpn_manager_v2_error_settings_template', $fallback);
        }

        $withoutAllowed = preg_replace(
            '/\{(?:' . implode('|', array_map('preg_quote', self::TEMPLATE_VARIABLES)) . ')\}/u',
            '',
            $value
        );
        if (!is_string($withoutAllowed) || str_contains($withoutAllowed, '{') || str_contains($withoutAllowed, '}')) {
            return $this->invalid($strict, 'vpn_manager_v2_error_settings_template_variable', $fallback);
        }

        return $value;
    }

    private function supportUrl(string $value, bool $strict): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > 255 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return $this->invalid($strict, 'vpn_manager_v2_error_settings_support_url', '');
        }
        $scheme = strtolower((string)(parse_url($value, PHP_URL_SCHEME) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $this->invalid($strict, 'vpn_manager_v2_error_settings_support_url', '');
        }

        return $value;
    }

    private function logo(string $value, bool $strict): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (mb_strlen($value) > 255 || str_contains($value, '..')
            || preg_match('~^/uploads/[A-Za-z0-9/_.,%+\-=]+\.(?:png|jpe?g|webp|gif)$~i', $value) !== 1) {
            return $this->invalid($strict, 'vpn_manager_v2_error_settings_logo', '');
        }

        return $value;
    }

    private function text(
        mixed $value,
        int $maxLength,
        bool $required,
        string $errorKey,
        bool $strict
    ): string {
        $value = trim((string)$value);
        if (($required && $value === '') || mb_strlen($value) > $maxLength
            || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
            return $this->invalid($strict, $errorKey, $required ? 'VPN V2' : '');
        }

        return $value;
    }

    private function paragraph(mixed $value, int $maxLength, string $errorKey, bool $strict): string
    {
        $value = trim(str_replace(["\r\n", "\r"], "\n", (string)$value));
        if (mb_strlen($value) > $maxLength
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1) {
            return $this->invalid($strict, $errorKey, '');
        }

        return $value;
    }

    private function integer(
        mixed $value,
        int $minimum,
        int $maximum,
        int $fallback,
        string $errorKey,
        bool $strict
    ): int {
        $validated = filter_var($value, FILTER_VALIDATE_INT);
        if ($validated === false || $validated < $minimum || $validated > $maximum) {
            return $this->invalid($strict, $errorKey, $fallback);
        }

        return (int)$validated;
    }

    private function choice(
        string $value,
        array $allowed,
        string $fallback,
        string $errorKey,
        bool $strict
    ): string {
        $value = strtolower(trim($value));
        if (!in_array($value, $allowed, true)) {
            return $this->invalid($strict, $errorKey, $fallback);
        }

        return $value;
    }

    private function boolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function invalid(bool $strict, string $errorKey, mixed $fallback): mixed
    {
        if ($strict) {
            throw new ValidationException(\FireballPluginVpnManagerV2::t($errorKey));
        }

        return $fallback;
    }
}
