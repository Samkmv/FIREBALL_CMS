<?php
$editPath = $externalActionBase . '/' . (int)$groupSourceEdit['id'];
$label = static fn(string $key): string => htmlSC($externalT('vpn_manager_v2_external_edit_' . $key));
$cancel = base_href('/admin/plugins/vpn-manager-v2/balancers/' . (int)$externalOwnerId . '#balancer-external-sources');
?>
<div class="border rounded-4 p-3 mb-4" id="balancer-source-edit">
    <h3 class="h6 mb-3"><?= htmlSC($externalT('vpn_manager_v2_external_edit')) ?> · #<?= (int)$groupSourceEdit['id'] ?></h3>
    <?php if (!empty($groupSourcePreview)): ?>
        <?php $changes = $groupSourcePreview['changes']; ?>
        <p><?= htmlSC(sprintf($externalT('vpn_manager_v2_external_edit_changes'), $changes['added'], $changes['removed'], $changes['changed'])) ?></p>
        <form class="d-flex flex-wrap gap-2" method="post" action="<?= htmlSC(base_href($editPath . '/replace')) ?>">
            <?= get_csrf_field() ?>
            <input type="hidden" name="nonce" value="<?= htmlSC($groupSourcePreview['nonce']) ?>">
            <button type="submit" class="btn btn-primary"><?= $label('apply') ?></button>
            <a class="btn btn-outline-secondary" href="<?= htmlSC($cancel) ?>"><?= $label('cancel') ?></a>
        </form>
    <?php else: ?>
        <form method="post" action="<?= htmlSC(base_href($editPath . '/preview')) ?>">
            <?= get_csrf_field() ?>
            <label for="group-source-name" class="form-label"><?= htmlSC($externalT('vpn_manager_v2_col_name')) ?></label>
            <input id="group-source-name" name="name" class="form-control mb-3" required maxlength="160" value="<?= htmlSC($groupSourceEdit['name']) ?>">
            <?php $url = $groupSourceEdit['source_type'] === 'subscription_url'; ?>
            <label for="group-source-new" class="form-label"><?= $label($url ? 'url' : 'uri') ?></label>
            <input id="group-source-new" name="source" class="form-control font-monospace" type="<?= $url ? 'url' : 'text' ?>"
                   maxlength="<?= $url ? 2048 : 16384 ?>" autocomplete="off" spellcheck="false"
                   placeholder="<?= $url ? 'https://example.com/subscription/token' : 'vless://…' ?>">
            <p class="form-text"><?= $label('keep') ?></p>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary"><?= $label('preview') ?></button>
                <a class="btn btn-outline-secondary" href="<?= htmlSC($cancel) ?>"><?= $label('cancel') ?></a>
            </div>
        </form>
    <?php endif; ?>
</div>
