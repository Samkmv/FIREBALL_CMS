<?php

$settingsT = static fn(string $key): string => htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_' . $key));
$settings = is_array($settings ?? null) ? $settings : [];
$templateVariables = is_array($templateVariables ?? null) ? $templateVariables : [];
$mailEnabled = !empty($mailEnabled);
$reminderAdministrators = $reminderAdministrators ?? [];
$reminderRecipientIds = $settings['expiration_admin_recipient_ids'] ?? [];
$checked = static fn(string $key): string => !empty($settings[$key]) ? ' checked' : '';
$switch = static function (string $key, string $label, string $help = '') use ($checked): string {
    return '<div class="form-check form-switch">'
        . '<input type="hidden" name="' . htmlSC($key) . '" value="0">'
        . '<input class="form-check-input" type="checkbox" role="switch" id="vpnV2Setting-'
        . htmlSC($key) . '" name="' . htmlSC($key) . '" value="1"' . $checked($key) . '>'
        . '<label class="form-check-label fw-semibold" for="vpnV2Setting-' . htmlSC($key) . '">'
        . htmlSC($label) . '</label>'
        . ($help !== '' ? '<div class="small text-body-secondary">' . htmlSC($help) . '</div>' : '')
        . '</div>';
};
?>

<?= view()->renderPartial('admin/shell_open', [
    'title' => $title ?? FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_title'),
    'subtitle' => $subtitle ?? '',
]) ?>

<?php require __DIR__ . '/partials/tabs.php'; ?>

<form action="<?= base_href('/admin/plugins/vpn-manager-v2/settings') ?>" method="post" data-vpn-v2-settings-form>
    <?= get_csrf_field() ?>

    <section class="fb-vpn-settings-group" aria-labelledby="vpn-settings-subscriptions">
        <h2 class="h6 fb-vpn-settings-heading" id="vpn-settings-subscriptions"><?= $settingsT('settings_group_subscriptions') ?></h2>
        <details class="fb-card fb-vpn-settings-panel">
            <summary><i class="ci-image text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_branding')) ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <div class="row g-3">
                <div class="col-12 col-lg-6">
                    <label class="form-label" for="vpnV2ServiceName"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_service_name')) ?></label>
                    <input class="form-control" id="vpnV2ServiceName" type="text" name="service_name" maxlength="120" required
                           value="<?= htmlSC((string)($settings['service_name'] ?? 'VPN V2')) ?>">
                </div>
                <div class="col-12 col-lg-6">
                    <label class="form-label" for="vpnV2Logo"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_logo')) ?></label>
                    <input class="form-control" id="vpnV2Logo" type="text" name="logo" maxlength="255" placeholder="/uploads/vpn/logo.png"
                           value="<?= htmlSC((string)($settings['logo'] ?? '')) ?>">
                    <div class="form-text"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_logo_help')) ?></div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="vpnV2ServerNameTemplate"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_server_name_template')) ?></label>
                    <input class="form-control font-monospace" id="vpnV2ServerNameTemplate" type="text" name="server_name_template" maxlength="240" required
                           value="<?= htmlSC((string)($settings['server_name_template'] ?? '')) ?>">
                    <div class="form-text">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_template_help')) ?>
                        <span class="font-monospace"><?= htmlSC(implode(' ', array_map(static fn(string $item): string => '{' . $item . '}', $templateVariables))) ?></span>
                    </div>
                </div>
                <div class="col-12">
                    <?= $switch(
                        'global_show_flags',
                        FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_global_show_flags'),
                        FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_global_show_flags_help')
                    ) ?>
                </div>
            </div>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel">
            <summary><i class="ci-link text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_subscription')) ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label" for="vpnV2SubscriptionName"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_subscription_name')) ?></label>
                    <input class="form-control" id="vpnV2SubscriptionName" type="text" name="subscription_name" maxlength="120" required
                           value="<?= htmlSC((string)($settings['subscription_name'] ?? 'VPN V2')) ?>">
                    <div class="form-text"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_subscription_name_help')) ?></div>
                </div>
                <input type="hidden" name="expired_subscription_behavior" value="inactive">
                <div class="col-12 col-lg-4">
                    <label class="form-label" for="vpnV2SubscriptionCache"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_subscription_cache_ttl')) ?></label>
                    <input class="form-control" id="vpnV2SubscriptionCache" type="number" name="subscription_cache_ttl_seconds" min="30" max="3600" step="1"
                           value="<?= (int)($settings['subscription_cache_ttl_seconds'] ?? 300) ?>">
                </div>
                <div class="col-12 col-lg-4">
                    <label class="form-label" for="vpnV2QrCache"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_qr_cache_ttl')) ?></label>
                    <input class="form-control" id="vpnV2QrCache" type="number" name="qr_cache_ttl_seconds" min="60" max="86400" step="1"
                           value="<?= (int)($settings['qr_cache_ttl_seconds'] ?? 3600) ?>">
                </div>
            </div>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel">
            <summary><i class="ci-user text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_profile')) ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <div class="row g-3">
                <div class="col-12"><?= $switch('public_account_enabled', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_public_account')) ?></div>
                <div class="col-12"><?= $switch('show_qr_in_profile', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_profile_qr')) ?></div>
                <div class="col-12 col-lg-6">
                    <label class="form-label" for="vpnV2SupportName"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_support_name')) ?></label>
                    <input class="form-control" id="vpnV2SupportName" type="text" name="support_name" maxlength="120"
                           value="<?= htmlSC((string)($settings['support_name'] ?? '')) ?>">
                </div>
                <div class="col-12 col-lg-6">
                    <label class="form-label" for="vpnV2SupportUrl"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_support_url')) ?></label>
                    <input class="form-control" id="vpnV2SupportUrl" type="url" name="support_url" maxlength="255" placeholder="https://support.example.com"
                           value="<?= htmlSC((string)($settings['support_url'] ?? '')) ?>">
                </div>
                <div class="col-12">
                    <label class="form-label" for="vpnV2ProfileInfoText"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_profile_info_text')) ?></label>
                    <textarea class="form-control" id="vpnV2ProfileInfoText" name="profile_info_text" maxlength="500" rows="3"
                              placeholder="<?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_profile_info_default')) ?>"><?= htmlSC((string)($settings['profile_info_text'] ?? '')) ?></textarea>
                    <div class="form-text"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_profile_info_text_help')) ?></div>
                </div>
            </div>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel">
            <summary><i class="ci-bell text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_notifications')) ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <div class="row g-3">
                <?php if (!$mailEnabled): ?>
                    <div class="col-12">
                        <div class="alert alert-warning rounded-4 mb-0 d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                            <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_notifications_mail_unavailable')) ?></span>
                            <a class="btn btn-sm btn-outline-warning rounded-pill flex-shrink-0" href="<?= base_href('/admin/settings/mail') ?>">
                                <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_notifications_configure_mail')) ?>
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="col-12 col-lg-6"><?= $switch(
                    'notifications_profile_enabled',
                    FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notifications_profile'),
                    FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notifications_profile_help')
                ) ?></div>
                <div class="col-12 col-lg-6"><?= $switch(
                    'notifications_email_enabled',
                    FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notifications_email'),
                    FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notifications_email_help')
                ) ?></div>
                <div class="col-12 col-md-6"><?= $switch('notify_expiration_3_days', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notify_expiration_3_days')) ?></div>
                <div class="col-12 col-md-6"><?= $switch('notify_expiration_day', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notify_expiration_day')) ?></div>
                <div class="col-12 col-md-6"><?= $switch('notify_traffic_80', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notify_traffic_80')) ?></div>
                <div class="col-12 col-md-6"><?= $switch('notify_traffic_100', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notify_traffic_100')) ?></div>
                <div class="col-12 col-md-6"><?= $switch('notify_provisioned', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notify_provisioned')) ?></div>
                <div class="col-12 col-md-6"><?= $switch('notify_critical_errors', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_notify_critical_errors')) ?></div>
                <div class="col-12"><?= $switch('retry_failed_operations', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_retry_failed_operations')) ?></div>
            </div>
            <div class="border-top mt-4 pt-3">
                <label for="vpnV2ExpirationAdministrators" class="form-label fw-semibold">
                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_expiration_recipients')) ?>
                </label>
                <input type="hidden" name="expiration_admin_recipient_ids[]" value="">
                <select id="vpnV2ExpirationAdministrators" name="expiration_admin_recipient_ids[]" class="form-select" multiple
                        data-select='{"removeItemButton":true,"searchEnabled":true}' data-select-floating
                        aria-describedby="vpnV2ExpirationAdministratorsHelp">
                    <?php foreach ($reminderAdministrators as $administrator): ?>
                        <?php
                        $id = (int)$administrator['id'];
                        $name = trim((string)$administrator['name']);
                        $login = (string)$administrator['login'];
                        $label = $name !== '' && $name !== $login ? $name . ' · ' . $login : $login;
                        ?>
                        <option value="<?= $id ?>" <?= in_array($id, $reminderRecipientIds, true) ? 'selected' : '' ?>>
                            <?= htmlSC($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text" id="vpnV2ExpirationAdministratorsHelp">
                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_expiration_recipients_help')) ?>
                </div>
            </div>
            </div>
        </details>
    </section>

    <section class="fb-vpn-settings-group" aria-labelledby="vpn-settings-routing">
        <h2 class="h6 fb-vpn-settings-heading" id="vpn-settings-routing"><?= $settingsT('settings_group_routing') ?></h2>
        <?php require __DIR__ . '/partials/xray-auto-settings.php'; ?>

        <details class="fb-card fb-vpn-settings-panel" id="happ-routing">
            <summary><i class="ci-share-2 text-body-secondary" aria-hidden="true"></i><span class="fw-semibold"><?= $settingsT('happ_title') ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <div class="vstack gap-3">
                <?= $switch('happ_routing_enabled',
                    FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_enabled'),
                    FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_enabled_help')) ?>
                <div>
                    <label class="form-label" for="vpnV2HappRoutingLink"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_link')) ?></label>
                    <textarea class="form-control font-monospace" id="vpnV2HappRoutingLink" name="happ_routing_link"
                              rows="4" maxlength="65536" spellcheck="false" aria-describedby="vpnV2HappRoutingHelp"
                              placeholder="happ://routing/onadd/…"><?= htmlSC((string)($settings['happ_routing_link'] ?? '')) ?></textarea>
                    <div class="form-text" id="vpnV2HappRoutingHelp"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_link_help')) ?></div>
                </div>
                <div>
                    <a href="https://routing.happ.su/" target="_blank" rel="noopener noreferrer">
                        <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_editor')) ?>
                    </a>
                </div>
                <?php $routingLink = (new \Fireball\VpnManagerV2\Support\HappRoutingProfile())->activeLink($settings); ?>
                <?php if ($routingLink !== ''): ?>
                    <div class="small text-body-secondary"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_saved_link')) ?></div>
                    <?php require __DIR__ . '/../partials/happ-routing-link.php'; ?>
                <?php endif; ?>
            </div>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel" id="incy-routing">
            <summary><i class="ci-share-2 text-body-secondary" aria-hidden="true"></i><span class="fw-semibold"><?= $settingsT('incy_routing_title') ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <?= $switch('incy_routing_enabled', FireballPluginVpnManagerV2::t('vpn_manager_v2_incy_routing_enabled')) ?>
            <label class="form-label mt-3" for="vpnV2IncyRouting"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_incy_routing_field')) ?></label>
            <textarea class="form-control font-monospace" id="vpnV2IncyRouting" name="incy_routing_link"
                      rows="4" maxlength="65536" spellcheck="false" placeholder="incy://routing/onadd/…"><?= htmlSC((string)($settings['incy_routing_link'] ?? '')) ?></textarea>
            <div class="form-text"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_incy_routing_help')) ?></div>
            </div>
        </details>
    </section>

    <section class="fb-vpn-settings-group" aria-labelledby="vpn-settings-maintenance">
        <h2 class="h6 fb-vpn-settings-heading" id="vpn-settings-maintenance"><?= $settingsT('settings_group_maintenance') ?></h2>
        <details class="fb-card fb-vpn-settings-panel" id="server-health">
            <summary><i class="ci-activity text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= $settingsT('smart_health_title') ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
                <?php $healthSettingsOnly = true; require __DIR__ . '/partials/server-health-settings.php'; ?>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel" id="statistics">
            <summary><i class="ci-refresh-cw text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= $settingsT('statistics_title') ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body vstack gap-3">
                <div class="row g-3">
                    <div class="col-12 col-lg-4">
                        <label class="form-label" for="vpnV2StatisticsMode"><?= $settingsT('statistics_mode') ?></label>
                        <select class="form-select" id="vpnV2StatisticsMode" name="statistics_mode" aria-describedby="vpnV2StatisticsHelp">
                            <?php foreach (['background', 'on_demand', 'manual'] as $mode): ?>
                                <option value="<?= $mode ?>" <?= ($settings['statistics_mode'] ?? 'background') === $mode ? 'selected' : '' ?>><?= $settingsT('statistics_' . $mode) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="form-label" for="vpnV2StatisticsInterval"><?= $settingsT('statistics_interval') ?></label>
                        <input class="form-control" id="vpnV2StatisticsInterval" type="number" name="statistics_interval_minutes" min="1" max="1440"
                               value="<?= (int)($settings['statistics_interval_minutes'] ?? 10) ?>">
                    </div>
                    <div class="col-12 col-sm-6 col-lg-4">
                        <label class="form-label" for="vpnV2StatisticsCache"><?= $settingsT('statistics_cache') ?></label>
                        <input class="form-control" id="vpnV2StatisticsCache" type="number" name="statistics_cache_seconds" min="10" max="300"
                               value="<?= (int)($settings['statistics_cache_seconds'] ?? 10) ?>">
                    </div>
                </div>
                <div class="form-text" id="vpnV2StatisticsHelp"><?= $settingsT('statistics_help') ?></div>
                <?= $switch('sync_enabled', FireballPluginVpnManagerV2::t('vpn_manager_v2_statistics_full_traffic')) ?>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel">
            <summary><i class="ci-clock text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= $settingsT('statistics_automation') ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
                <p class="text-body-secondary mb-3"><?= $settingsT('statistics_automation_help') ?></p>
                <div class="row g-3">
                    <div class="col-12 col-lg-6">
                        <label class="form-label" for="vpnV2SyncInterval"><?= $settingsT('statistics_client_interval') ?></label>
                        <input class="form-control" id="vpnV2SyncInterval" type="number" name="sync_interval_minutes" min="1" max="1440"
                               value="<?= (int)($settings['sync_interval_minutes'] ?? 15) ?>">
                    </div>
                    <div class="col-12 col-lg-6">
                        <label class="form-label" for="vpnV2SettingsCache"><?= $settingsT('setting_settings_cache_ttl') ?></label>
                        <input class="form-control" id="vpnV2SettingsCache" type="number" name="settings_cache_ttl_seconds" min="30" max="1800"
                               value="<?= (int)($settings['settings_cache_ttl_seconds'] ?? 300) ?>">
                    </div>
                </div>
            </div>
        </details>

        <details class="fb-card fb-vpn-settings-panel">
            <summary><i class="ci-shield text-body-secondary" aria-hidden="true"></i>
                <span class="fw-semibold"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_security')) ?></span><i class="ci-chevron-down" aria-hidden="true"></i></summary>
            <div class="fb-vpn-settings-panel-body">
            <div class="vstack gap-3">
                <?= $switch('hide_sensitive_data', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_hide_sensitive_data')) ?>
                <?= $switch('mask_subscription_links', FireballPluginVpnManagerV2::t('vpn_manager_v2_setting_mask_subscription_links')) ?>
                <div class="border rounded-4 p-3 p-md-4" id="happ-connection-protection" data-vpn-v2-happ-protection>
                    <h3 class="h6 mb-3"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_protection_title')) ?></h3>
                    <label class="form-label" for="vpnV2HappServerSettingsPolicy"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_protection_policy')) ?></label>
                    <select class="form-select" id="vpnV2HappServerSettingsPolicy" name="happ_server_settings_policy" aria-describedby="vpnV2HappProtectionHelp">
                        <?php foreach (['default', 'hide', 'show'] as $policy): ?>
                            <option value="<?= $policy ?>" <?= ($settings['happ_server_settings_policy'] ?? 'default') === $policy ? 'selected' : '' ?>><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_protection_' . $policy)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text" id="vpnV2HappProtectionHelp"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_protection_help')) ?></div>
                    <label class="form-label mt-3" for="vpnV2HappProvider">Provider ID</label>
                    <input class="form-control font-monospace" id="vpnV2HappProvider" name="smart_connect_happ_provider_id"
                           type="text" maxlength="128" autocomplete="off" spellcheck="false"
                           value="<?= htmlSC((string)($settings['smart_connect_happ_provider_id'] ?? '')) ?>">
                    <p class="small text-body-secondary mt-3 mb-0"><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_happ_protection_limit')) ?></p>
                </div>
                <div class="alert alert-info rounded-4 mb-0 small">
                    <?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_secrets_unchanged')) ?>
                </div>
            </div>
            </div>
        </details>
    </section>

    <div class="fb-vpn-settings-actions">
        <button class="btn btn-dark rounded-pill d-inline-flex align-items-center gap-2" type="submit">
            <i class="ci-save" aria-hidden="true"></i>
            <span><?= htmlSC(FireballPluginVpnManagerV2::t('vpn_manager_v2_settings_save')) ?></span>
        </button>
    </div>
</form>

<?php require __DIR__ . '/partials/tabs-close.php'; ?>
<?= view()->renderPartial('admin/shell_close') ?>
