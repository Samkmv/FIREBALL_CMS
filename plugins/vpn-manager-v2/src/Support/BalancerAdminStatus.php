<?php

namespace Fireball\VpnManagerV2\Support;

/** Describes the saved policy in Admin UI without resolving or exporting any client connections. */
final class BalancerAdminStatus
{
    public static function effective(array $options, array $settings, array $profiles): array
    {
        $result = array_replace($settings, $options);
        $roscom = ($settings['routing'] ?? '') === 'roscomvpn';
        $compatible = !empty($result['preserve_roscom_balancer']);
        $usesLegacy = $roscom && !$compatible;
        $individual = (int)($options['routing_profile_id'] ?? 0);
        $global = (int)($settings['routing_profile_id'] ?? 0);
        $profileId = ($individual === 0) ? $global : $individual;
        $member = $usesLegacy ? '' : ($result['fallback_member'] ?? '');

        return [
            'roscom' => $roscom,
            'compatible' => $compatible,
            'globalProfile' => $profiles[$global] ?? null,
            'profileId' => $roscom ? 0 : $profileId,
            'profileName' => $roscom ? 'RoscomVPN' : ($profiles[$profileId] ?? null),
            'strategy' => $usesLegacy ? 'leastPing' : ($result['strategy'] ?? 'leastPing'),
            'fallback' => $usesLegacy ? 'block' : (!empty($options['reserve_members']) ? 'series' : ($member !== '' ? 'specified' : ($result['fallback'] ?? 'block'))),
            'fallbackMember' => $member,
            'flat' => !empty($result['flat_vless']),
        ];
    }
}
