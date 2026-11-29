<?php
$isAdminNotifications = !empty($admin);
$triggerClass = $isAdminNotifications
    ? 'fb-icon-button fb-topbar-action position-relative'
    : 'btn btn-icon fs-xl btn-outline-secondary border-0 rounded-circle animate-scale position-relative';
?>
<div
    class="dropdown"
    data-notifications-center
    data-feed-url="<?= htmlSC(base_href('/notifications/feed')) ?>"
    data-read-url="<?= htmlSC(base_href('/notifications/read')) ?>"
    data-clear-url="<?= htmlSC(base_href('/notifications/clear')) ?>"
    data-clear-confirm="<?= htmlSC(return_translation('notification_clear_confirm')) ?>"
    data-clear-success="<?= htmlSC(return_translation('notification_cleared')) ?>"
    data-empty-text="<?= htmlSC(return_translation('notification_empty')) ?>"
    data-chat-source-label="<?= htmlSC(return_translation('notification_source_chat')) ?>"
    data-open-label="<?= htmlSC(return_translation('notification_open')) ?>"
    data-mark-read-label="<?= htmlSC(return_translation('notification_mark_read')) ?>"
    data-load-error="<?= htmlSC(return_translation('notification_load_error')) ?>"
    data-retry-label="<?= htmlSC(return_translation('notification_retry')) ?>"
>
    <button
        type="button"
        class="<?= $triggerClass ?>"
        data-bs-toggle="dropdown"
        data-bs-display="static"
        data-bs-auto-close="outside"
        aria-controls="notification-feed-panel"
        aria-expanded="false"
        aria-label="<?= htmlSC(return_translation('tpl_notifications')) ?>"
        <?= $isAdminNotifications ? 'data-fb-notifications-toggle' : '' ?>
    >
        <i class="ci-bell animate-target" aria-hidden="true"></i>
        <?php if ($isAdminNotifications): ?>
            <span class="fb-notification-badge d-none" data-notifications-badge>0</span>
        <?php else: ?>
            <span class="position-absolute top-0 start-100 badge fs-xs text-bg-danger rounded-pill ms-n3 z-2 d-none" style="--cz-badge-padding-y: .25em; --cz-badge-padding-x: .42em" data-notifications-badge>0</span>
        <?php endif; ?>
    </button>
    <div id="notification-feed-panel" class="dropdown-menu dropdown-menu-end p-0 notification-feed-panel<?= $isAdminNotifications ? ' fb-notifications-menu' : '' ?>">
        <div class="notification-feed-header <?= $isAdminNotifications ? 'fb-dropdown-heading fb-notifications-heading' : 'px-3 py-3 border-bottom bg-body d-flex align-items-center justify-content-between gap-3' ?>">
            <strong id="notification-feed-title"><?= print_translation('tpl_notifications') ?></strong>
            <button type="button" class="<?= $isAdminNotifications ? 'fb-notifications-clear' : 'btn btn-sm btn-link text-decoration-none p-0' ?> d-none" data-notifications-clear>
                <i class="ci-trash<?= $isAdminNotifications ? '' : ' me-1' ?>" aria-hidden="true"></i><span><?= print_translation('notification_clear_all') ?></span>
            </button>
        </div>
        <div class="list-group list-group-flush notification-feed-list" data-notifications-list tabindex="0" role="region" aria-labelledby="notification-feed-title" aria-busy="true">
            <div class="px-3 py-3 text-body-secondary small"><?= print_translation('notification_loading') ?></div>
        </div>
    </div>
</div>
