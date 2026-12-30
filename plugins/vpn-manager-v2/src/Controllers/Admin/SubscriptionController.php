<?php

namespace Fireball\VpnManagerV2\Controllers\Admin;

use FBL\Pagination;
use Fireball\VpnManagerV2\DTO\ProvisioningResult;
use Fireball\VpnManagerV2\Exceptions\VpnManagerV2Exception;
use Fireball\VpnManagerV2\Repositories\SubscriptionRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionConfigRepository;
use Fireball\VpnManagerV2\Repositories\PlanReconciliationRepository;
use Fireball\VpnManagerV2\Repositories\SubscriptionItemRepository;
use Fireball\VpnManagerV2\Repositories\VpnAccessRequestRepository;
use Fireball\VpnManagerV2\Repositories\ExternalSourceRepository;
use Fireball\VpnManagerV2\Services\QrCodeService;
use Fireball\VpnManagerV2\Services\SubscriptionProvisioningService;
use Fireball\VpnManagerV2\Services\SubscriptionEditingService;
use Fireball\VpnManagerV2\Services\SubscriptionDeletionService;
use Fireball\VpnManagerV2\Services\SubscriptionClientInfoService;
use Fireball\VpnManagerV2\Services\SubscriptionNamingService;
use Fireball\VpnManagerV2\Services\SubscriptionPresenceService;
use Fireball\VpnManagerV2\Services\VpnSubscriptionUrlService;
use Fireball\VpnManagerV2\Services\VpnSubscriptionRevisionService;
use Fireball\VpnManagerV2\Services\VpnPlanSubscriptionReconciler;
use Fireball\VpnManagerV2\Services\VpnV2SubscriptionDependencyService;
use Fireball\VpnManagerV2\Services\ExternalVpnSourceService;
use Fireball\VpnManagerV2\Support\AdminTableState;
use Fireball\VpnManagerV2\Support\Permissions;
use Fireball\VpnManagerV2\Support\TrafficFormatter;
use Fireball\VpnManagerV2\Support\SubscriptionListFilter;

final class SubscriptionController
{
    public function index(): string
    {
        Permissions::authorize(Permissions::VIEW);

        // FIREBALL_VPN_SUBSCRIPTIONS_LIST_V1
        $query = request()->get('q', '');
        $search = is_string($query) ? mb_substr(trim($query), 0, 120) : '';
        $liveSearch = request()->header('X-VPN-Subscription-Search', '') === '1';
        $requestedStatus = request()->get('status', '');
        $onlineOnly = $requestedStatus === 'online';
        $status = SubscriptionListFilter::normalize($requestedStatus);
        $presence = $onlineOnly ? (new SubscriptionPresenceService())->online((new \Fireball\VpnManagerV2\Services\SettingsService())->current()['statistics_mode'] !== 'manual') : null;
        $onlineIds = $presence['ids'] ?? null;
        $repository = new SubscriptionRepository();
        $total = $repository->countAdminList($search, $status, $onlineIds);
        if ($onlineOnly && (int)request()->get('page', 1) > max(1, (int)ceil($total / 20))) {
            $this->redirect('/admin/plugins/vpn-manager-v2/subscriptions?' . http_build_query(
                ['status' => 'online', 'q' => $search]
            ));
        }
        $pagination = new Pagination($total, 20);

        $requestRepository = new VpnAccessRequestRepository();
        if (!$liveSearch) {
            $requestRepository->reconcilePendingWithActiveSubscriptions($this->adminId());
        }

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/subscriptions', \FireballPluginVpnManagerV2::viewData('subscriptions', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscriptions_title'),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscriptions_subtitle'),
            'subscriptions' => $repository->adminPage($search, 20, $pagination->getOffset(), $status, $onlineIds),
            'subscriptionsTotal' => $total,
            'pagination' => $pagination,
            'searchQuery' => $search,
            'statusFilter' => $onlineOnly ? 'online' : $status,
            'unavailablePresencePanels' => $presence['unavailable'] ?? 0,
            'statusCounts' => $repository->adminStatusCounts(),
            'accessRequests' => $liveSearch ? [] : $requestRepository->pending(),
            'returnQuery' => AdminTableState::capture(),
        ]));
    }

    public function create(): string
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $repository = new SubscriptionRepository();

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/subscription-form', \FireballPluginVpnManagerV2::viewData('subscriptions', [
            'title' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_create_title'),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_create_subtitle'),
            'users' => $repository->usersForForm(),
            'plans' => $repository->activePlansForForm(),
            'defaultStartsAt' => date('Y-m-d\\TH:i'),
            'preselectedUserId' => max(0, (int)request()->get('user_id', 0)),
        ]));
    }

    public function store(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        try {
            $result = (new SubscriptionProvisioningService())->create(request()->getData(), $this->adminId());
            $this->flashResult($result, true);
            $this->redirect('/admin/plugins/vpn-manager-v2/subscriptions/' . $result->subscriptionId);
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('VPN Manager V2 subscription create failed: ' . get_class($exception));
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_subscription_create_generic'));
        }

        $this->redirect('/admin/plugins/vpn-manager-v2/subscriptions/create');
    }

    public function edit(): string
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $repository = new SubscriptionRepository();
        $subscription = $repository->find((int)get_route_param('id'));
        if (!$subscription) {
            abort('', 404);
        }
        $plans = $repository->activePlansForForm();
        if (!in_array((int)$subscription['plan_id'], array_column($plans, 'id'))) {
            $plans[] = [
                'id' => (int)$subscription['plan_id'],
                'name' => (string)$subscription['plan_name'],
                'duration_days' => 0,
                'traffic_limit_bytes' => $subscription['traffic_limit_bytes'] ?? null,
                'device_limit' => (int)$subscription['device_limit'],
                'ip_limit' => (int)($subscription['ip_limit'] ?? 0),
                'node_count' => 0,
                'unavailable' => true,
            ];
        }

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/subscription-edit', \FireballPluginVpnManagerV2::viewData('subscriptions', [
            'title' => sprintf(\FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_edit_title'), (int)$subscription['id']),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_edit_subtitle'),
            'subscription' => $subscription,
            'plans' => $plans,
            'trafficInput' => TrafficFormatter::inputParts(
                isset($subscription['traffic_limit_bytes']) ? (int)$subscription['traffic_limit_bytes'] : null
            ),
            'returnQuery' => AdminTableState::sanitize(request()->get('return_query', '')),
        ]));
    }

    public function update(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));
        try {
            $result = (new SubscriptionEditingService())->update($subscriptionId, request()->getData(), $this->adminId());
            if ($result->failed > 0) {
                session()->setFlash('warning', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_sync_partial'));
            } elseif (!$result->remoteRequest && $result->changed) {
                session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_comment_saved'));
            } elseif ($result->changed) {
                session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_updated'));
            } else {
                session()->setFlash('info', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_no_changes'));
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
            response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/edit/' . $subscriptionId, $returnQuery));
        } catch (\Throwable $exception) {
            error_log('VPN Manager V2 subscription update failed: ' . get_class($exception));
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic'));
            response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/edit/' . $subscriptionId, $returnQuery));
        }

        response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId, $returnQuery));
    }

    public function rename(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $id = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));
        try {
            $result = (new SubscriptionNamingService())->rename($id, request()->post('client_display_name', ''), $this->adminId());
            $key = $result['failed'] > 0 ? 'vpn_manager_v2_client_name_queue_error'
                : ($result['queued'] > 0 ? 'vpn_manager_v2_client_name_queued' : 'vpn_manager_v2_client_name_saved');
            session()->setFlash($result['failed'] > 0 ? 'warning' : 'success', sprintf(\FireballPluginVpnManagerV2::t($key), $result['queued']));
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('VPN Manager V2 client rename failed: ' . get_class($exception));
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic'));
        }
        response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/edit/' . $id, $returnQuery));
    }

    public function show(): string
    {
        Permissions::authorize(Permissions::VIEW);
        $repository = new SubscriptionRepository();
        $subscription = $repository->find((int)get_route_param('id'));
        if (!$subscription) {
            abort('', 404);
        }
        $subscriptionUrl = '';
        $subscriptionQr = '';
        $linkFingerprint = '';
        $dependencies = new VpnV2SubscriptionDependencyService();
        $effectiveStatus = $dependencies->calculateEffectiveStatus($subscription);
        $dependentChild = $dependencies->isDependentChild((int)$subscription['id']);
        if ($dependentChild) {
            $effectiveStatus['effective_status'] = 'inactive';
            $effectiveStatus['inactive_reason'] = 'parent_subscription_required';
        }
        $expiresAt = strtotime((string)($subscription['expires_at'] ?? ''));
        $startsAt = strtotime((string)($subscription['starts_at'] ?? ''));
        if ($effectiveStatus['effective_status'] === 'active'
            && !$dependentChild
            && ($startsAt === false || $startsAt <= time())
            && ($expiresAt === false || $expiresAt > time())) {
            $token = (new SubscriptionConfigRepository())->tokenForSubscription((int)$subscription['id']);
            if ($token !== null) {
                $subscriptionUrl = (new VpnSubscriptionUrlService())->forToken($token);
                $subscriptionQr = (new QrCodeService())->renderForToken($token);
                $linkFingerprint = hash('sha256', $token);
            }
        }

        $reconciler = new VpnPlanSubscriptionReconciler();
        $planRepository = new PlanReconciliationRepository();
        $nodes = $repository->nodesForSubscription((int)$subscription['id']);
        $missing = $reconciler->findMissingNodes((int)$subscription['id']);
        $obsolete = $reconciler->findObsoleteNodes((int)$subscription['id']);
        $nodeKey = static fn(array $node): string => (int)$node['server_id'] . ':' . (int)$node['inbound_id'];
        $planNodes = $planRepository->activePlanNodes((int)$subscription['plan_id']);
        $targets = array_fill_keys(array_map($nodeKey, $planNodes), true);
        $present = $active = [];
        foreach ($nodes as $node) {
            $key = $nodeKey($node);
            if (!isset($targets[$key]) || !empty($node['is_obsolete'])) {
                continue;
            }
            if (in_array($node['status'], ['active', 'disabled'], true)) {
                $present[$key] = true;
            }
            if ($node['status'] === 'active') {
                $active[$key] = true;
            }
        }
        $missingCount = count($targets) - count($present);
        $dependencies->recalculateEffectiveStatuses((int)$subscription['id']);
        $itemRepository = new SubscriptionItemRepository();
        $externalSources = new ExternalVpnSourceService();
        $presetId = (new ExternalSourceRepository())->presetIdForSubscription((int)$subscription['id']);
        $settings = (new \Fireball\VpnManagerV2\Services\SettingsService())->current();
        $xrayDiagnostics = null;
        if ($subscriptionUrl !== '' && !empty($settings['xray_auto']['enabled']) && !empty($settings['xray_auto']['export'])) {
            try {
                $xray = new \Fireball\VpnManagerV2\Services\XrayAutoConfigService();
                $effectiveXrayNodes = $dependencies->collectEffectiveConnections($subscription);
                $builder = new \Fireball\VpnManagerV2\Services\VpnSubscriptionBuilder(dependencies: $dependencies);
                $uris = $xray->subscriptionUris(
                    $subscription, $effectiveXrayNodes, $settings['xray_auto'],
                    $builder, true
                );
                $manualUris = !empty($settings['xray_auto']['manual_servers'])
                    ? $builder->buildFromNodes($subscription, $effectiveXrayNodes, skipInvalid: true) : [];
                $result = $xray->buildProfiles($uris, $settings['xray_auto'], '', $manualUris);
                $xrayDiagnostics = array_intersect_key($result, array_flip(['count', 'skipped', 'manual_count', 'manual_skipped']));
                $groups = (new \Fireball\VpnManagerV2\Services\BalancerProfileService())->profiles(
                    $subscription, $effectiveXrayNodes, $settings['xray_auto'], $settings['xray_auto']['include_external'],
                    $dependencies, $builder
                );
                $xrayDiagnostics['preview'] = $xray->redactedProfiles([...$result['profiles'], ...$groups]);
            } catch (\Throwable) {
                $xrayDiagnostics = ['error' => true];
            }
        }

        return plugin_view(\FireballPluginVpnManagerV2::SLUG, 'admin/subscription-show', \FireballPluginVpnManagerV2::viewData('subscriptions', [
            'title' => sprintf(\FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_show_title'), (int)$subscription['id']),
            'subtitle' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_subscription_show_subtitle'),
            'subscription' => $subscription,
            'nodes' => $nodes,
            'reconciliationSummary' => [
                'plan_count' => count($targets),
                'created_count' => count($active),
                'missing_count' => $missingCount,
                'can_create_missing' => $missing !== [],
                'obsolete_count' => count($obsolete),
                'matches' => $missingCount === 0 && $obsolete === [],
            ],
            'subscriptionUrl' => $subscriptionUrl,
            'linkFingerprint' => $linkFingerprint,
            'smartConnectSettings' => $settings,
            'xrayDiagnostics' => $xrayDiagnostics,
            'subscriptionQr' => $subscriptionQr,
            'effectiveStatus' => $effectiveStatus,
            'dependencyItems' => $itemRepository->itemsForParent((int)$subscription['id']),
            'dependencySubscriptionCandidates' => $itemRepository->subscriptionCandidates((int)$subscription['id']),
            'dependencyConnectionCandidates' => $itemRepository->connectionCandidates((int)$subscription['id']),
            'externalSources' => $externalSources->itemsForParent((int)$subscription['id']),
            'planExternalSources' => $externalSources->planItemsForParent((int)$subscription['id']),
            'presetExternalId' => $presetId,
            'presetExternalSources' => $presetId > 0
                ? (new ExternalVpnSourceService(forPreset: true))->itemsForParent($presetId)
                : [],
            'returnQuery' => AdminTableState::sanitize(request()->get('return_query', '')),
        ]));
    }

    public function clientInfo(): never
    {
        Permissions::authorize(Permissions::VIEW);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        try {
            $data = (new SubscriptionClientInfoService())->read(
                (int)get_route_param('id'), (int)get_route_param('node'), request()->get('traffic') === '1'
            );
        } catch (\Fireball\VpnManagerV2\Exceptions\ValidationException) {
            http_response_code(404);
            $data = ['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_connection_not_found')];
        } catch (\Throwable $exception) {
            http_response_code(502);
            // Panel exceptions may contain addresses/credentials; do not return their text.
            error_log('VPN client inspection failed: ' . get_class($exception));
            $data = ['error' => \FireballPluginVpnManagerV2::t('vpn_manager_v2_client_inspection_failed')];
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    public function attachDependencySubscription(): void
    {
        $this->dependencyAction(function (VpnV2SubscriptionDependencyService $service, int $subscriptionId, array $data): void {
            $service->attachSubscription(
                $subscriptionId,
                (int)($data['child_subscription_id'] ?? 0),
                (string)($data['ownership_type'] ?? 'shared'),
                $this->adminId()
            );
        }, 'vpn_manager_v2_flash_dependency_attached');
    }

    public function attachDependencyConnection(): void
    {
        $this->dependencyAction(function (VpnV2SubscriptionDependencyService $service, int $subscriptionId, array $data): void {
            $service->attachConnection(
                $subscriptionId,
                (int)($data['connection_id'] ?? 0),
                (string)($data['ownership_type'] ?? 'shared'),
                $this->adminId()
            );
        }, 'vpn_manager_v2_flash_dependency_attached');
    }

    public function toggleDependency(): void
    {
        $this->dependencyAction(function (VpnV2SubscriptionDependencyService $service, int $subscriptionId, array $data): void {
            if (!$service->setItemEnabled(
                $subscriptionId,
                (int)get_route_param('item'),
                !empty($data['is_enabled']),
                $this->adminId()
            )) {
                throw new \InvalidArgumentException('dependency_target_missing');
            }
        }, 'vpn_manager_v2_flash_dependency_updated');
    }

    public function detachDependency(): void
    {
        $this->dependencyAction(function (VpnV2SubscriptionDependencyService $service, int $subscriptionId): void {
            if (!$service->detachItem($subscriptionId, (int)get_route_param('item'), $this->adminId())) {
                throw new \InvalidArgumentException('dependency_target_missing');
            }
        }, 'vpn_manager_v2_flash_dependency_detached');
    }

    public function updateDependencyOrder(): void
    {
        $this->dependencyAction(function (VpnV2SubscriptionDependencyService $service, int $subscriptionId, array $data): void {
            $service->reorderItems(
                $subscriptionId,
                is_array($data['dependency_order'] ?? null) ? $data['dependency_order'] : [],
                $this->adminId()
            );
        }, 'vpn_manager_v2_flash_dependency_order_saved');
    }

    public function syncDependencies(): void
    {
        $this->dependencyAction(function (VpnV2SubscriptionDependencyService $service, int $subscriptionId): void {
            $status = $service->effectiveStatusForSubscription($subscriptionId);
            $result = $status['effective_status'] === 'active'
                ? $service->cascadeEnable($subscriptionId, $this->adminId())
                : $service->cascadeDisable(
                    $subscriptionId,
                    (string)($status['inactive_reason'] ?? 'parent_subscription_inactive'),
                    $this->adminId()
                );
            if ((int)($result['failed'] ?? 0) > 0) {
                throw new \RuntimeException('dependency_partial_sync');
            }

            if ((int)($result['processed'] ?? 0) === 0) {
                throw new \RuntimeException(
                    'dependency_nothing_to_sync'
                );
            }
        }, 'vpn_manager_v2_flash_dependency_synced');
    }

    public function attachExternalSubscription(): void
    {
        $this->externalAction(function (ExternalVpnSourceService $service, int $subscriptionId, array $data): void {
            $service->attachSubscription(
                $subscriptionId,
                (string)($data['source_url'] ?? ''),
                (string)($data['name'] ?? ''),
                $this->adminId()
            );
        }, 'vpn_manager_v2_flash_external_attached');
    }

    public function attachExternalConnection(): void
    {
        $this->externalAction(function (ExternalVpnSourceService $service, int $subscriptionId, array $data): void {
            $service->attachConnection(
                $subscriptionId,
                (string)($data['connection_uri'] ?? ''),
                (string)($data['name'] ?? ''),
                $this->adminId()
            );
        }, 'vpn_manager_v2_flash_external_attached');
    }

    public function toggleExternalSource(): void
    {
        $this->externalAction(function (ExternalVpnSourceService $service, int $subscriptionId, array $data): void {
            if (!$service->toggle(
                $subscriptionId,
                (int)get_route_param('source'),
                !empty($data['is_enabled']),
                $this->adminId()
            )) {
                throw new \InvalidArgumentException('external_source_missing');
            }
        }, 'vpn_manager_v2_flash_external_updated');
    }

    public function detachExternalSource(): void
    {
        $this->externalAction(function (ExternalVpnSourceService $service, int $subscriptionId): void {
            if (!$service->detach($subscriptionId, (int)get_route_param('source'), $this->adminId())) {
                throw new \InvalidArgumentException('external_source_missing');
            }
        }, 'vpn_manager_v2_flash_external_detached');
    }

    public function syncExternalSource(): void
    {
        $this->externalAction(function (ExternalVpnSourceService $service, int $subscriptionId): void {
            $service->sync($subscriptionId, (int)get_route_param('source'), $this->adminId());
        }, 'vpn_manager_v2_flash_external_synced');
    }

    public function checkExternalSourceAutoSelect(): void
    {
        $this->externalAction(static function (ExternalVpnSourceService $service, int $subscriptionId): void {
            session()->setFlash('info', $service->describeAutoSelectCompatibility($subscriptionId, (int)get_route_param('source')));
        }, '');
    }

    public function updateExternalSourceOrder(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $data = request()->getData();
        $returnQuery = AdminTableState::sanitize($data['return_query'] ?? '');
        $sourceIds = is_array($data['external_source_order'] ?? null)
            ? $data['external_source_order']
            : [];

        try {
            $changed = (new ExternalVpnSourceService())->reorder(
                $subscriptionId,
                $sourceIds,
                $this->adminId()
            );
            session()->setFlash(
                $changed ? 'success' : 'info',
                \FireballPluginVpnManagerV2::t($changed
                    ? 'vpn_manager_v2_flash_external_order_saved'
                    : 'vpn_manager_v2_flash_no_changes')
            );
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            session()->setFlash('error', \FireballPluginVpnManagerV2::t(
                $exception->getMessage() === 'external_source_order_invalid'
                    ? 'vpn_manager_v2_error_external_order_invalid'
                    : 'vpn_manager_v2_error_external_missing'
            ));
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager V2 external source order update failed', [
                'Subscription' => $subscriptionId,
                'Error Class' => get_class($exception),
            ], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_generic'));
        }

        response()->redirect(AdminTableState::asParameter(
            '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
            $returnQuery
        ));
    }

    public function renew(): void
    {
        // FIREBALL_VPN_RENEW_SYNC_PATCH_V1: renew-by-plan
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));

        try {
            $repository = new SubscriptionRepository();
            $subscription = $repository->find($subscriptionId);
            if (!$subscription) {
                session()->setFlash(
                    'error',
                    \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_subscription_not_found')
                );
                response()->redirect(AdminTableState::asParameter(
                    '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
                    $returnQuery
                ));
                return;
            }

            $plan = $repository->activePlan((int)$subscription['plan_id']);
            if (!$plan) {
                session()->setFlash(
                    'error',
                    \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_subscription_plan_inactive')
                );
                response()->redirect(AdminTableState::asParameter(
                    '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
                    $returnQuery
                ));
                return;
            }

            $now = new \DateTimeImmutable('now');
            $base = $now;
            $currentExpiryRaw = trim((string)($subscription['expires_at'] ?? ''));
            if ($currentExpiryRaw !== '') {
                try {
                    $currentExpiry = new \DateTimeImmutable($currentExpiryRaw);
                    if ($currentExpiry > $now) {
                        $base = $currentExpiry;
                    }
                } catch (\Throwable) {
                    // Broken/legacy date must not prevent renewal from "now".
                }
            }

            $durationDays = max(1, (int)$plan['duration_days']);
            $newExpiry = $base
                ->add(new \DateInterval('P' . $durationDays . 'D'))
                ->format('Y-m-d H:i:s');

            $trafficInput = TrafficFormatter::inputParts(
                isset($subscription['traffic_limit_bytes'])
                    ? (int)$subscription['traffic_limit_bytes']
                    : null
            );

            $result = (new SubscriptionEditingService())->update(
                $subscriptionId,
                [
                    'expires_at' => $newExpiry,
                    'lifetime' => '0',
                    'status' => 'active',
                    'traffic_limit_value' => (string)($trafficInput['value'] ?? '0'),
                    'traffic_unit' => (string)($trafficInput['unit'] ?? 'gb'),
                    'internal_comment' => $subscription['internal_comment'] ?? null,
                ],
                $this->adminId()
            );

            if ($result->failed > 0) {
                session()->setFlash(
                    'warning',
                    \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_sync_partial')
                );
            } else {
                session()->setFlash(
                    'success',
                    sprintf(
                        \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_renewed'),
                        $durationDays
                    )
                );
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details(
                'VPN Manager V2 subscription renewal failed',
                ['Subscription' => $subscriptionId, 'Error Class' => get_class($exception)],
                $exception
            );
            session()->setFlash(
                'error',
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic')
            );
        }

        response()->redirect(AdminTableState::asParameter(
            '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
            $returnQuery
        ));
    }

    public function rotateLink(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $id = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));
        try {
            $fingerprint = request()->post('link_fingerprint', '');
            (new \Fireball\VpnManagerV2\Services\SubscriptionLinkService())->rotate(
                $id, is_string($fingerprint) ? $fingerprint : '', $this->adminId()
            );
            session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_link_rotated'));
        } catch (\InvalidArgumentException $exception) {
            $key = match ($exception->getMessage()) {
                'subscription_not_found' => 'vpn_manager_v2_error_subscription_not_found',
                'subscription_deleting' => 'vpn_manager_v2_error_subscription_deletion_started',
                default => 'vpn_manager_v2_link_changed',
            };
            session()->setFlash('error', \FireballPluginVpnManagerV2::t($key));
        } catch (\Throwable $exception) {
            error_log('VPN Manager access link rotation failed: ' . $exception::class);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_link_rotate_failed'));
        }
        response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/' . $id, $returnQuery));
    }

    public function suspend(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));
        try {
            $result = (new SubscriptionDeletionService())->suspend($subscriptionId, $this->adminId());
            if ($result->failed > 0) {
                session()->setFlash('warning', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_sync_partial'));
            } else {
                session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_suspended'));
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('VPN Manager V2 subscription suspend failed: ' . get_class($exception));
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_sync_generic'));
        }

        response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId, $returnQuery));
    }

    public function delete(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));
        try {
            $result = (new SubscriptionDeletionService())->deleteForever($subscriptionId, $this->adminId());
            if ($result->successful()) {
                session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_deleted'));
                response()->redirect(AdminTableState::append('/admin/plugins/vpn-manager-v2/subscriptions', $returnQuery));
            }
            if ($result->remotePending) {
                session()->setFlash('warning', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_remote_delete_pending'));
                response()->redirect('/admin/plugins/vpn-manager-v2/subscriptions');
            }
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_delete_failed'));
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            error_log('VPN Manager V2 subscription delete failed: ' . get_class($exception));
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_delete_failed'));
        }

        response()->redirect(AdminTableState::asParameter('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId, $returnQuery));
    }

    public function createMissing(): void
    {
        Permissions::authorize(Permissions::CREATE_CONNECTIONS);
        Permissions::authorize(Permissions::RECONCILE);
        $subscriptionId = (int)get_route_param('id');
        try {
            $result = (new VpnPlanSubscriptionReconciler())->reconcileSubscription(
                $subscriptionId,
                ['initiated_by' => $this->adminId()]
            );
            if (!$result->successful()) {
                session()->setFlash('warning', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_create_missing_partial'));
            } elseif ($result->noChanges()) {
                session()->setFlash('info', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_reconcile_already_matches'));
            } else {
                session()->setFlash('success', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_create_missing_success'));
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager V2 missing connection creation failed', ['Subscription' => $subscriptionId], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_create_missing'));
        }

        $this->redirect('/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId);
    }

    public function updateConnectionOrder(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $data = request()->getData();
        $returnQuery = AdminTableState::sanitize($data['return_query'] ?? '');
        $orderedNodeIds = is_array($data['connection_order'] ?? null)
            ? $data['connection_order']
            : [];

        try {
            $repository = new SubscriptionRepository();
            $before = (new SubscriptionConfigRepository())->revisionMetadata($subscriptionId);
            $changed = $repository->reorderNodes($subscriptionId, $orderedNodeIds, $this->adminId());
            if ($changed && is_array($before)) {
                (new \Fireball\VpnManagerV2\Services\VpnSubscriptionCache())->invalidate(
                    (string)$before['subscription_token'],
                    (int)$before['revision']
                );
                (new VpnSubscriptionRevisionService())->touchParents($subscriptionId);
            }
            session()->setFlash(
                $changed ? 'success' : 'info',
                \FireballPluginVpnManagerV2::t($changed
                    ? 'vpn_manager_v2_flash_connection_order_saved'
                    : 'vpn_manager_v2_flash_no_changes')
            );
        } catch (\InvalidArgumentException $exception) {
            $key = $exception->getMessage() === 'subscription_not_found'
                ? 'vpn_manager_v2_error_subscription_not_found'
                : 'vpn_manager_v2_error_connection_order_invalid';
            session()->setFlash('error', \FireballPluginVpnManagerV2::t($key));
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager V2 connection order update failed', [
                'Subscription' => $subscriptionId,
                'User ID' => $this->adminId(),
                'Error Class' => get_class($exception),
            ], $exception);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_connection_order_save'));
        }

        response()->redirect(AdminTableState::asParameter(
            '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
            $returnQuery
        ));
    }

    private function flashResult(ProvisioningResult $result, bool $created): void
    {
        if ($result->status === 'partial_sync') {
            session()->setFlash('warning', \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_available_partial'));
            return;
        }
        if ($result->flowError) {
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_client_flow_not_saved'));
            return;
        }
        if ($result->successful()) {
            session()->setFlash('success', sprintf(
                \FireballPluginVpnManagerV2::t($created
                    ? 'vpn_manager_v2_flash_subscription_created'
                    : 'vpn_manager_v2_flash_connection_retry_success'),
                $result->created,
                $result->reused
            ));
            return;
        }

        session()->setFlash('error', sprintf(
            \FireballPluginVpnManagerV2::t('vpn_manager_v2_flash_subscription_partial'),
            $result->created,
            $result->reused,
            $result->failed + $result->syncErrors
        ));
    }

    private function dependencyAction(\Closure $action, string $successKey): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $data = request()->getData();
        $returnQuery = AdminTableState::sanitize($data['return_query'] ?? '');
        try {
            $action(new VpnV2SubscriptionDependencyService(), $subscriptionId, $data);
            session()->setFlash('success', \FireballPluginVpnManagerV2::t($successKey));
        } catch (\InvalidArgumentException $exception) {
            $key = match ($exception->getMessage()) {
                'dependency_cycle' => 'vpn_manager_v2_error_dependency_cycle',
                'dependency_duplicate' => 'vpn_manager_v2_error_dependency_duplicate',
                'dependency_user_forbidden' => 'vpn_manager_v2_error_dependency_user_forbidden',
                'dependency_order_invalid' => 'vpn_manager_v2_error_dependency_order_invalid',
                default => 'vpn_manager_v2_error_dependency_invalid',
            };
            session()->setFlash('error', \FireballPluginVpnManagerV2::t($key));
        } catch (\Throwable $exception) {

            if ($exception->getMessage() === 'dependency_nothing_to_sync') {

                session()->setFlash(
                    'info',
                    \FireballPluginVpnManagerV2::t(
                        'vpn_manager_v2_flash_no_changes'
                    )
                );

            } else {

                log_error_details(
                    'VPN Manager V2 dependency action failed',
                    [
                        'Subscription' => $subscriptionId,
                        'Error Class' => get_class($exception),
                    ],
                    $exception
                );

                session()->setFlash(
                    $exception->getMessage() === 'dependency_partial_sync'
                        ? 'warning'
                        : 'error',

                    \FireballPluginVpnManagerV2::t(
                        $exception->getMessage() === 'dependency_partial_sync'
                            ? 'vpn_manager_v2_flash_dependency_sync_partial'
                            : 'vpn_manager_v2_error_dependency_generic'
                    )
                );
            }
        }

        response()->redirect(AdminTableState::asParameter(
            '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
            $returnQuery
        ));
    }

    private function externalAction(\Closure $action, string $successKey): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);
        $subscriptionId = (int)get_route_param('id');
        $data = request()->getData();
        $returnQuery = AdminTableState::sanitize($data['return_query'] ?? '');
        try {
            $action(new ExternalVpnSourceService(), $subscriptionId, $data);
            if ($successKey !== '') {
                session()->setFlash('success', \FireballPluginVpnManagerV2::t($successKey));
            }
        } catch (VpnManagerV2Exception $exception) {
            session()->setFlash('error', $exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            session()->setFlash('error', \FireballPluginVpnManagerV2::t(
                $exception->getMessage() === 'external_source_duplicate'
                    ? 'vpn_manager_v2_error_external_duplicate'
                    : 'vpn_manager_v2_error_external_missing'
            ));
        } catch (\Throwable $exception) {
            log_error_details('VPN Manager V2 external source action failed', [
                'Subscription' => $subscriptionId,
                'Error Class' => get_class($exception),
            ]);
            session()->setFlash('error', \FireballPluginVpnManagerV2::t('vpn_manager_v2_error_external_generic'));
        }

        response()->redirect(AdminTableState::asParameter(
            '/admin/plugins/vpn-manager-v2/subscriptions/' . $subscriptionId,
            $returnQuery
        ));
    }

    public function dismissAccessRequest(): void
    {
        Permissions::authorize(Permissions::MANAGE_SUBSCRIPTIONS);

        $requestId = (int)get_route_param('id');
        $returnQuery = AdminTableState::sanitize(request()->post('return_query', ''));

        try {
            $dismissed = (new VpnAccessRequestRepository())->dismiss(
                $requestId,
                $this->adminId()
            );

            session()->setFlash(
                $dismissed ? 'success' : 'info',
                \FireballPluginVpnManagerV2::t(
                    $dismissed
                        ? 'vpn_manager_v2_access_request_dismissed'
                        : 'vpn_manager_v2_access_request_dismiss_not_found'
                )
            );
        } catch (\Throwable $exception) {
            log_error_details(
                'VPN Manager V2 access request dismiss failed',
                [
                    'Request ID' => $requestId,
                    'Error Class' => get_class($exception),
                ],
                $exception
            );
            session()->setFlash(
                'error',
                \FireballPluginVpnManagerV2::t('vpn_manager_v2_access_request_error')
            );
        }

        response()->redirect(
            AdminTableState::append(
                '/admin/plugins/vpn-manager-v2/subscriptions',
                $returnQuery
            )
        );
    }

    private function adminId(): int
    {
        $user = get_user();

        return is_array($user) ? (int)($user['id'] ?? 0) : 0;
    }

    private function redirect(string $path): never
    {
        response()->redirect(base_href($path));
    }
}
