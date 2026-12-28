<?php $canCreateBalancer = \Fireball\VpnManagerV2\Support\Permissions::allows(\Fireball\VpnManagerV2\Support\Permissions::MANAGE_PLANS); ?>
<section aria-labelledby="vpn-balancer-directory">
    <div class="fb-balancer-heading">
        <h2 class="h5 mb-0" id="vpn-balancer-directory"><?= $t('balancer_groups') ?></h2>
        <?php if ($canCreateBalancer): ?>
            <a class="btn btn-primary fb-balancer-button" href="<?= htmlSC($base . '?new=1') ?>">
                <i class="ci-plus" aria-hidden="true"></i><?= $t('balancer_add') ?>
            </a>
        <?php endif; ?>
    </div>
    <?php if ($groups === []): ?>
        <p class="fb-card p-3 text-body-secondary mb-0"><?= $t('balancer_empty_groups') ?></p>
    <?php else: ?>
        <div class="fb-vpn-control-card-grid" data-vpn-group-directory>
            <?php foreach ($groups as $item):
                $state = $item['status'];
                $enabled = !empty($item['is_enabled']);
                $strategy = $state['strategy'] === 'primaryReserve' ? $t('balancer_primary_reserve') : htmlSC($state['strategy']);
                ?>
                <a class="fb-card fb-vpn-group-card" href="<?= htmlSC($base . '/' . (int)$item['id']) ?>">
                    <div class="d-flex align-items-center gap-2">
                        <span class="fb-balancer-group-icon" aria-hidden="true">
                            <?php if ($item['icon'] !== ''): ?><?= htmlSC($item['icon']) ?><?php else: ?><i class="ci-sliders"></i><?php endif; ?>
                        </span>
                        <strong class="text-break flex-grow-1"><?= htmlSC($item['name']) ?></strong>
                        <i class="ci-chevron-right text-body-secondary" aria-hidden="true"></i>
                    </div>
                    <div class="d-flex flex-wrap gap-2 mt-3 small">
                        <span class="fb-balancer-status<?= $enabled ? ' is-enabled' : '' ?>"><?= $t($enabled ? 'balancer_enabled' : 'balancer_disabled') ?></span>
                        <span class="badge rounded-pill text-bg-secondary"><?= $strategy ?></span>
                        <span class="badge rounded-pill text-bg-secondary"><?= htmlSC(sprintf(FireballPluginVpnManagerV2::t('vpn_manager_v2_control_member_count'), count($item['members']))) ?></span>
                    </div>
                    <dl class="small mb-0 mt-3">
                        <dt><?= $t('tab_plans') ?></dt>
                        <dd class="text-body-secondary text-break">
                            <?= $item['planNames'] !== [] ? htmlSC(implode(', ', $item['planNames'])) : $t('balancer_empty_plans') ?>
                        </dd>
                        <dt><?= $t('control_effective_routing') ?></dt>
                        <dd class="text-body-secondary text-break mb-0"><?= $state['profileName'] !== null ? htmlSC($state['profileName']) : $t($state['profileId'] > 0 ? 'control_unavailable' : 'route_default') ?></dd>
                    </dl>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
