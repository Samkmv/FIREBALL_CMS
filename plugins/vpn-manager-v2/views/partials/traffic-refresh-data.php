data-vpn-v2-server-traffic
data-snapshot="<?= htmlSC(json_encode($serverTraffic, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
data-units="<?= htmlSC(json_encode(array_map(static fn($unit) => FireballPluginVpnManagerV2::t('vpn_manager_v2_traffic_unit_' . $unit), ['b', 'kb', 'mb', 'gb', 'tb', 'pb']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
data-live-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_client_live_data')) ?>"
data-saved-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_client_traffic_saved')) ?>"
data-mixed-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_client_traffic_mixed')) ?>"
data-partial-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_client_traffic_partial')) ?>"
data-failed-label="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_client_inspection_failed')) ?>"
