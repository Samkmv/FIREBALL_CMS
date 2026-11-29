<?php

namespace Fireball\Subscriptions\Services;

use Fireball\Subscriptions\Support\SubscriptionStatus;

final class SubscriptionService
{
    public function syncUtilityAccess(int $userId, array $eligibility, ?int $preferredPlanId = null, ?int $actorId = null): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $isExcluded = empty($eligibility['eligible']) && (int)($eligibility['matched_exception_id'] ?? 0) > 0;
        $exclusionId = $isExcluded ? (int)$eligibility['matched_exception_id'] : null;
        $now = date('Y-m-d H:i:s');

        db()->beginTransaction();
        try {
            $user = db()->query('SELECT id FROM users WHERE id = ? LIMIT 1 FOR UPDATE', [$userId])->getOne();
            if (!$user) {
                db()->commit();

                return null;
            }

            $managed = db()->query(
                'SELECT * FROM subscriptions WHERE user_id = ? AND utility_managed = 1 AND archived_at IS NULL ORDER BY id DESC FOR UPDATE',
                [$userId]
            )->get() ?: [];

            if (!$isExcluded) {
                foreach ($managed as $subscription) {
                    if ((string)$subscription['status'] === 'disabled' && !empty($subscription['ends_at'])) {
                        continue;
                    }
                    db()->query(
                        "UPDATE subscriptions SET status = 'disabled', ends_at = ?, grace_ends_at = NULL, cancelled_at = ?, next_billing_at = NULL, auto_renew = 0, updated_at = ? WHERE id = ?",
                        [$now, $now, $now, (int)$subscription['id']]
                    );
                    $this->event(
                        'subscription.utility_access_disabled',
                        (int)$subscription['id'], null, $userId, (string)$subscription['status'], 'disabled',
                        ['address_exclusion_id' => (int)($subscription['address_exclusion_id'] ?? 0)],
                        $actorId
                    );
                }
                db()->commit();

                return null;
            }

            $current = $managed[0] ?? null;
            $planId = $this->resolveUtilityPlanId($userId, $preferredPlanId, $current);
            if ($planId <= 0) {
                throw new \RuntimeException(\FireballPluginSubscriptions::t('subscriptions_error_utility_plan_missing'));
            }

            foreach (array_slice($managed, 1) as $duplicate) {
                db()->query(
                    "UPDATE subscriptions SET status = 'disabled', ends_at = ?, grace_ends_at = NULL, cancelled_at = ?, next_billing_at = NULL, auto_renew = 0, updated_at = ? WHERE id = ?",
                    [$now, $now, $now, (int)$duplicate['id']]
                );
                $this->event(
                    'subscription.utility_access_duplicate_disabled',
                    (int)$duplicate['id'], null, $userId, (string)$duplicate['status'], 'disabled',
                    ['address_exclusion_id' => (int)($duplicate['address_exclusion_id'] ?? 0)],
                    $actorId
                );
            }

            if ($current) {
                $subscriptionId = (int)$current['id'];
                $startsAt = (string)$current['status'] === 'active' && !empty($current['starts_at'])
                    ? (string)$current['starts_at']
                    : $now;
                $changed = (string)$current['status'] !== 'active'
                    || (int)$current['plan_id'] !== $planId
                    || !empty($current['ends_at'])
                    || (int)($current['address_exclusion_id'] ?? 0) !== $exclusionId
                    || (string)$current['source'] !== 'external';
                db()->query(
                    "UPDATE subscriptions
                     SET plan_id = ?, status = 'active', starts_at = ?, ends_at = NULL, grace_ends_at = NULL,
                         cancelled_at = NULL, next_billing_at = NULL, auto_renew = 0, parent_payment_id = NULL,
                         source = 'external', utility_managed = 1, address_exclusion_id = ?, updated_at = ?
                     WHERE id = ?",
                    [$planId, $startsAt, $exclusionId, $now, $subscriptionId]
                );
                if ($changed) {
                    $this->event(
                        'subscription.utility_access_activated',
                        $subscriptionId, null, $userId, (string)$current['status'], 'active',
                        ['plan_id' => $planId, 'address_exclusion_id' => $exclusionId],
                        $actorId
                    );
                }
            } else {
                db()->query(
                    "INSERT INTO subscriptions
                        (user_id, plan_id, status, starts_at, ends_at, auto_renew, source, utility_managed, address_exclusion_id, created_at, updated_at)
                     VALUES (?, ?, 'active', ?, NULL, 0, 'external', 1, ?, ?, ?)",
                    [$userId, $planId, $now, $exclusionId, $now, $now]
                );
                $subscriptionId = (int)db()->getInsertId();
                $this->event(
                    'subscription.utility_access_activated',
                    $subscriptionId, null, $userId, null, 'active',
                    ['plan_id' => $planId, 'address_exclusion_id' => $exclusionId],
                    $actorId
                );
            }

            $result = db()->query('SELECT * FROM subscriptions WHERE id = ? LIMIT 1', [$subscriptionId])->getOne();
            db()->commit();

            return is_array($result) ? $result : null;
        } catch (\Throwable $exception) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $exception;
        }
    }

    public function activatePaidOrder(array $order, int $paymentId): array
    {
        $userId = (int)$order['user_id'];
        $planId = (int)$order['plan_id'];
        $plan = db()->query('SELECT * FROM subscription_plans WHERE id = ? LIMIT 1', [$planId])->getOne();
        if (!$plan) {
            throw new \RuntimeException('Subscription plan no longer exists.');
        }
        $planSnapshot = json_decode((string)($order['plan_snapshot'] ?? ''), true);
        if (is_array($planSnapshot) && $planSnapshot !== []) {
            if ((int)($planSnapshot['id'] ?? 0) !== $planId
                || (int)($planSnapshot['price_minor'] ?? -1) !== (int)$order['amount_minor']
                || (string)($planSnapshot['currency'] ?? '') !== (string)$order['currency']) {
                throw new \RuntimeException('Subscription plan snapshot mismatch.');
            }
            $terms = $planSnapshot;
        } else {
            // Compatibility for orders created before plan snapshots were introduced.
            $terms = $plan;
        }

        $now = new \DateTimeImmutable('now');
        $current = db()->query(
            "SELECT * FROM subscriptions
             WHERE user_id = ? AND status IN ('active', 'grace_period', 'past_due', 'cancelled')
               AND archived_at IS NULL
             ORDER BY ends_at DESC, id DESC LIMIT 1 FOR UPDATE",
            [$userId]
        )->getOne();
        $duration = $this->durationInterval((string)$terms['duration_unit'], (int)$terms['duration_value']);
        $consents = json_decode((string)($order['consent_snapshot'] ?? ''), true);
        $autoRenew = !empty($terms['auto_renew_enabled'] ?? $terms['is_recurring'] ?? false)
            && !empty($consents['auto_renew'])
            && !empty($consents['recurring']);
        $payment = db()->query(
            'SELECT payment_type, subscription_id, parent_payment_id FROM subscription_payments WHERE id = ? LIMIT 1',
            [$paymentId]
        )->getOne();
        $paymentType = (string)($payment['payment_type'] ?? 'initial');
        $parentPaymentId = $paymentId;

        if ($paymentType === 'recurring') {
            $renewalTarget = db()->query(
                'SELECT auto_renew, parent_payment_id FROM subscriptions WHERE id = ? AND user_id = ? AND plan_id = ? LIMIT 1 FOR UPDATE',
                [(int)($payment['subscription_id'] ?? 0), $userId, $planId]
            )->getOne();
            // A previously dispatched renewal may finish after opt-out. Honour the latest subscription preference.
            $autoRenew = $autoRenew && !empty($renewalTarget['auto_renew']);
            $parentPaymentId = (int)($renewalTarget['parent_payment_id'] ?? $payment['parent_payment_id'] ?? 0);
        }

        if ($autoRenew && $parentPaymentId <= 0) {
            throw new \RuntimeException('A recurring parent payment is required for automatic renewal.');
        }

        if ($current && (int)$current['plan_id'] === $planId
            && (strtotime((string)$current['ends_at']) > $now->getTimestamp() || in_array((string)$current['status'], ['grace_period', 'past_due'], true))) {
            $startsAt = new \DateTimeImmutable((string)$current['starts_at']);
            $baseEnd = strtotime((string)$current['ends_at']) > $now->getTimestamp()
                ? new \DateTimeImmutable((string)$current['ends_at'])
                : $now;
            $endsAt = $baseEnd->add($duration);
            $subscriptionId = (int)$current['id'];
            $oldStatus = (string)$current['status'];
            $nowValue = $now->format('Y-m-d H:i:s');
            $archiveStart = SubscriptionStatus::archiveContinuesAt($current, $nowValue)
                ? ($current['archive_starts_at'] ?? $current['starts_at'])
                : $nowValue;
            db()->query(
                "UPDATE subscriptions SET status = 'active', source = 'robokassa', ends_at = ?, archive_starts_at = ?, grace_ends_at = NULL, auto_renew = ?, next_billing_at = ?, parent_payment_id = ?, updated_at = ? WHERE id = ?",
                [
                    $endsAt->format('Y-m-d H:i:s'), $archiveStart, $autoRenew ? 1 : 0,
                    $autoRenew ? $endsAt->format('Y-m-d H:i:s') : null,
                    $parentPaymentId, $nowValue, $subscriptionId,
                ]
            );
            $event = 'subscription.renewed';
        } else {
            $futureStart = $current && strtotime((string)$current['ends_at']) > $now->getTimestamp()
                ? new \DateTimeImmutable((string)$current['ends_at'])
                : $now;
            $startsAt = $futureStart;
            $endsAt = $futureStart->add($duration);
            $status = $futureStart > $now ? 'pending' : 'active';
            $oldStatus = null;
            db()->query(
                'INSERT INTO subscriptions (user_id, plan_id, status, starts_at, ends_at, auto_renew, next_billing_at, parent_payment_id, source, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $userId, $planId, $status, $startsAt->format('Y-m-d H:i:s'), $endsAt->format('Y-m-d H:i:s'),
                    $autoRenew ? 1 : 0, $autoRenew ? $endsAt->format('Y-m-d H:i:s') : null,
                    $parentPaymentId, 'robokassa', $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'),
                ]
            );
            $subscriptionId = (int)db()->getInsertId();
            $event = 'subscription.activated';
        }

        db()->query('UPDATE subscription_orders SET subscription_id = ?, updated_at = ? WHERE id = ?', [$subscriptionId, $now->format('Y-m-d H:i:s'), (int)$order['id']]);
        db()->query('UPDATE subscription_payments SET subscription_id = ?, updated_at = ? WHERE id = ?', [$subscriptionId, $now->format('Y-m-d H:i:s'), $paymentId]);
        $this->event($event, $subscriptionId, $paymentId, $userId, $oldStatus, 'active', [
            'order_id' => (int)$order['id'],
            'plan_id' => $planId,
            'starts_at' => $startsAt->format(DATE_ATOM),
            'ends_at' => $endsAt->format(DATE_ATOM),
        ]);

        $subscription = db()->query(
            'SELECT * FROM subscriptions WHERE id = ? LIMIT 1',
            [$subscriptionId]
        )->getOne() ?: [];

        // Postcondition for the parent payment of an auto-renewing subscription.
        // If the order snapshot and explicit consents require auto-renewal, the
        // resulting subscription must keep the paid payment as its parent and
        // schedule the next billing at the end of the paid period.
        if ($paymentType === 'initial' && $autoRenew && $subscription !== []) {
            $endsAtValue = trim((string)($subscription['ends_at'] ?? ''));
            if ($endsAtValue === '') {
                throw new \RuntimeException('Auto-renewing subscription has no paid end date.');
            }

            $needsRepair = empty($subscription['auto_renew'])
                || (int)($subscription['parent_payment_id'] ?? 0) !== $paymentId
                || (string)($subscription['next_billing_at'] ?? '') !== $endsAtValue
                || !empty($subscription['cancelled_at']);

            if ($needsRepair) {
                db()->query(
                    "UPDATE subscriptions
                     SET auto_renew = 1,
                         next_billing_at = ends_at,
                         parent_payment_id = ?,
                         cancelled_at = NULL,
                         updated_at = ?
                     WHERE id = ?
                       AND archived_at IS NULL
                       AND utility_managed = 0",
                    [$paymentId, $now->format('Y-m-d H:i:s'), $subscriptionId]
                );

                $this->event(
                    'subscription.auto_renew_reconciled',
                    $subscriptionId,
                    $paymentId,
                    $userId,
                    (string)($subscription['status'] ?? ''),
                    (string)($subscription['status'] ?? ''),
                    [
                        'reason' => 'paid_initial_postcondition',
                        'next_billing_at' => $endsAtValue,
                    ]
                );

                $subscription = db()->query(
                    'SELECT * FROM subscriptions WHERE id = ? LIMIT 1',
                    [$subscriptionId]
                )->getOne() ?: [];
            }
        }

        return $subscription;
    }

    /**
     * Repairs active Robokassa subscriptions that were paid as recurring
     * subscriptions but were persisted locally with auto_renew = 0.
     *
     * Safety rules:
     * - only paid initial Robokassa payments are considered;
     * - both recurring and auto_renew consents must be present;
     * - the plan snapshot must have auto-renew enabled;
     * - expired/disabled/archived/utility subscriptions are ignored;
     * - a later explicit opt-out or address block always wins.
     */
    public function reconcilePaidAutoRenewals(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));

        $candidates = db()->query(
            "SELECT DISTINCT s.id
             FROM subscriptions s
             INNER JOIN subscription_payments p
                 ON p.subscription_id = s.id
                AND p.provider = 'robokassa'
                AND p.status = 'paid'
                AND p.payment_type = 'initial'
             WHERE s.archived_at IS NULL
               AND s.utility_managed = 0
               AND s.source = 'robokassa'
               AND s.auto_renew = 0
               AND s.cancelled_at IS NULL
               AND s.status IN ('active', 'pending')
               AND s.ends_at IS NOT NULL
               AND s.ends_at > NOW()
             ORDER BY s.id ASC
             LIMIT {$limit}"
        )->get() ?: [];

        $reconciled = 0;

        foreach ($candidates as $candidate) {
            $subscriptionId = (int)($candidate['id'] ?? 0);
            if ($subscriptionId <= 0) {
                continue;
            }

            db()->beginTransaction();
            try {
                $subscription = db()->query(
                    "SELECT *
                     FROM subscriptions
                     WHERE id = ?
                       AND archived_at IS NULL
                     LIMIT 1
                     FOR UPDATE",
                    [$subscriptionId]
                )->getOne();

                if (!$subscription
                    || !empty($subscription['utility_managed'])
                    || (string)($subscription['source'] ?? '') !== 'robokassa'
                    || !empty($subscription['auto_renew'])
                    || !empty($subscription['cancelled_at'])
                    || !in_array((string)$subscription['status'], ['active', 'pending'], true)
                    || empty($subscription['ends_at'])
                    || strtotime((string)$subscription['ends_at']) <= time()) {
                    db()->commit();
                    continue;
                }

                $payment = db()->query(
                    "SELECT p.id, p.paid_at, p.created_at, o.plan_snapshot, o.consent_snapshot
                     FROM subscription_payments p
                     INNER JOIN subscription_orders o ON o.id = p.order_id
                     WHERE p.subscription_id = ?
                       AND p.provider = 'robokassa'
                       AND p.status = 'paid'
                       AND p.payment_type = 'initial'
                     ORDER BY COALESCE(p.paid_at, p.created_at) DESC, p.id DESC
                     LIMIT 1",
                    [$subscriptionId]
                )->getOne();

                if (!$payment) {
                    db()->commit();
                    continue;
                }

                $paymentMoment = trim((string)($payment['paid_at'] ?? ''));
                if ($paymentMoment === '') {
                    $paymentMoment = (string)($payment['created_at'] ?? '');
                }

                $blockingEvent = db()->query(
                    "SELECT id
                     FROM subscription_events
                     WHERE subscription_id = ?
                       AND event_key IN (
                           'subscription.auto_renew_disabled',
                           'subscription.auto_renew_blocked_by_address'
                       )
                       AND created_at >= ?
                     ORDER BY id DESC
                     LIMIT 1",
                    [$subscriptionId, $paymentMoment]
                )->getOne();

                if ($blockingEvent) {
                    db()->commit();
                    continue;
                }

                $terms = json_decode((string)($payment['plan_snapshot'] ?? ''), true);
                $consents = json_decode((string)($payment['consent_snapshot'] ?? ''), true);

                if (!is_array($terms) || !is_array($consents)) {
                    db()->commit();
                    continue;
                }

                $authorized = !empty($terms['auto_renew_enabled'] ?? $terms['is_recurring'] ?? false)
                    && !empty($consents['recurring'])
                    && !empty($consents['auto_renew']);

                if (!$authorized) {
                    db()->commit();
                    continue;
                }

                $now = date('Y-m-d H:i:s');
                $updated = db()->query(
                    "UPDATE subscriptions
                     SET auto_renew = 1,
                         next_billing_at = ends_at,
                         parent_payment_id = ?,
                         updated_at = ?
                     WHERE id = ?
                       AND auto_renew = 0
                       AND cancelled_at IS NULL
                       AND archived_at IS NULL
                       AND utility_managed = 0
                       AND source = 'robokassa'
                       AND status IN ('active', 'pending')
                       AND ends_at IS NOT NULL
                       AND ends_at > ?",
                    [(int)$payment['id'], $now, $subscriptionId, $now]
                )->rowCount();

                if ($updated > 0) {
                    $this->event(
                        'subscription.auto_renew_reconciled',
                        $subscriptionId,
                        (int)$payment['id'],
                        (int)$subscription['user_id'],
                        (string)$subscription['status'],
                        (string)$subscription['status'],
                        [
                            'reason' => 'maintenance_reconciliation',
                            'next_billing_at' => (string)$subscription['ends_at'],
                        ]
                    );
                    $reconciled++;
                }

                db()->commit();
            } catch (\Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $exception;
            }
        }

        return $reconciled;
    }

    public function setAutoRenew(int $userId, bool $enabled): void
    {
        db()->beginTransaction();
        try {
            $subscription = (new AccessService())->activeSubscription($userId, true);
            if (!$subscription) {
                throw new \RuntimeException(\FireballPluginSubscriptions::t('subscriptions_error_no_active_subscription'));
            }
            if (!empty($subscription['utility_managed'])) {
                throw new \DomainException(\FireballPluginSubscriptions::t('subscriptions_error_utility_managed'));
            }
            if ($enabled) {
                (new SubscriptionEligibilityService())->assertEligible($userId, 'auto_renew_enable');
                $parent = db()->query(
                    'SELECT p.id, p.status, o.consent_snapshot, o.plan_snapshot FROM subscription_payments p INNER JOIN subscription_orders o ON o.id = p.order_id WHERE p.id = ? AND p.status = ? LIMIT 1',
                    [(int)$subscription['parent_payment_id'], 'paid']
                )->getOne();
                $consents = json_decode((string)($parent['consent_snapshot'] ?? ''), true);
                $terms = json_decode((string)($parent['plan_snapshot'] ?? ''), true);
                if (!$parent || empty($terms['auto_renew_enabled'] ?? $terms['is_recurring'] ?? false) || empty($consents['recurring']) || empty($consents['auto_renew'])) {
                    throw new \RuntimeException(\FireballPluginSubscriptions::t('subscriptions_error_recurring_checkout_required'));
                }
            }
            $now = date('Y-m-d H:i:s');
            $status = $subscription['status'] === 'cancelled' ? 'active' : $subscription['status'];
            $nextBillingAt = $enabled ? ($subscription['next_billing_at'] ?? $subscription['ends_at']) : null;
            if ((bool)$subscription['auto_renew'] === $enabled && $subscription['next_billing_at'] === $nextBillingAt && $subscription['status'] === $status) {
                db()->commit();
                return;
            }
            db()->query(
                'UPDATE subscriptions SET auto_renew = ?, cancelled_at = ?, next_billing_at = ?, status = ?, updated_at = ? WHERE id = ?',
                [$enabled ? 1 : 0, $enabled ? null : ($subscription['cancelled_at'] ?? $now), $nextBillingAt, $status, $now, (int)$subscription['id']]
            );
            $this->event(
                $enabled ? 'subscription.auto_renew_enabled' : 'subscription.auto_renew_disabled',
                (int)$subscription['id'], null, $userId, (string)$subscription['status'], (string)$status
            );
            db()->commit();
        } catch (\Throwable $exception) {
            if (db()->inTransaction()) db()->rollBack();
            throw $exception;
        }
    }

    public function grant(int $userId, int $planId, int $durationValue, string $durationUnit, int $actorId, string $comment = '', string $source = 'manual'): int
    {
        $plan = db()->query('SELECT id FROM subscription_plans WHERE id = ?', [$planId])->getOne();
        if (!$plan || !db()->query('SELECT id FROM users WHERE id = ?', [$userId])->getOne()) {
            throw new \InvalidArgumentException('Invalid user or plan.');
        }
        $now = new \DateTimeImmutable('now');
        $endsAt = $now->add($this->durationInterval($durationUnit, max(1, $durationValue)));
        $source = in_array($source, ['manual', 'external'], true) ? $source : 'manual';
        db()->query(
            "INSERT INTO subscriptions (user_id, plan_id, status, starts_at, ends_at, auto_renew, admin_comment, source, created_at, updated_at) VALUES (?, ?, 'active', ?, ?, 0, ?, ?, ?, ?)",
            [$userId, $planId, $now->format('Y-m-d H:i:s'), $endsAt->format('Y-m-d H:i:s'), trim($comment), $source, $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]
        );
        $id = (int)db()->getInsertId();
        $this->event('subscription.granted_by_admin', $id, null, $userId, null, 'active', ['comment' => $comment, 'source' => $source], $actorId);

        return $id;
    }

    public function updateManaged(int $subscriptionId, int $planId, string $status, string $endsAt, int $actorId): void
    {
        $status = in_array($status, ['active', 'disabled'], true) ? $status : 'disabled';
        try {
            $end = new \DateTimeImmutable($endsAt);
        } catch (\Throwable) {
            throw new \InvalidArgumentException(\FireballPluginSubscriptions::t('subscriptions_error_end_date'));
        }

        db()->beginTransaction();
        try {
            $subscription = db()->query('SELECT * FROM subscriptions WHERE id = ? AND archived_at IS NULL LIMIT 1 FOR UPDATE', [$subscriptionId])->getOne();
            if (!$subscription || !db()->query('SELECT id FROM subscription_plans WHERE id = ? LIMIT 1', [$planId])->getOne()) {
                throw new \InvalidArgumentException(\FireballPluginSubscriptions::t('subscriptions_error_subscription_not_found'));
            }
            if (!empty($subscription['utility_managed'])) {
                throw new \DomainException(\FireballPluginSubscriptions::t('subscriptions_error_utility_managed'));
            }
            $now = date('Y-m-d H:i:s');
            $archiveStart = $subscription['archive_starts_at'] ?? $subscription['starts_at'];
            if ($status === 'active' && !SubscriptionStatus::archiveContinuesAt($subscription, $now)) {
                $archiveStart = $now;
            }

            db()->query(
                'UPDATE subscriptions SET plan_id = ?, status = ?, ends_at = ?, archive_starts_at = ?, auto_renew = IF(? = \'active\', auto_renew, 0), next_billing_at = IF(? = \'active\', next_billing_at, NULL), updated_at = ? WHERE id = ? AND archived_at IS NULL',
                [$planId, $status, $end->format('Y-m-d H:i:s'), $archiveStart, $status, $status, $now, $subscriptionId]
            );
            $this->event('subscription.updated_by_admin', $subscriptionId, null, (int)$subscription['user_id'], (string)$subscription['status'], $status, [
                'old_plan_id' => (int)$subscription['plan_id'],
                'plan_id' => $planId,
                'ends_at' => $end->format(DATE_ATOM),
            ], $actorId);
            db()->commit();
        } catch (\Throwable $exception) {
            if (db()->inTransaction()) db()->rollBack();
            throw $exception;
        }
    }

    public function archiveDisabledSubscription(int $subscriptionId, int $actorId): bool
    {
        if ($subscriptionId <= 0) {
            throw new \InvalidArgumentException(\FireballPluginSubscriptions::t('subscriptions_error_subscription_not_found'));
        }

        db()->beginTransaction();
        try {
            $subscription = db()->query('SELECT * FROM subscriptions WHERE id = ? LIMIT 1 FOR UPDATE', [$subscriptionId])->getOne();
            if (!$subscription) {
                throw new \RuntimeException(\FireballPluginSubscriptions::t('subscriptions_error_subscription_not_found'));
            }
            // Check the current row, not the status or source submitted by the browser.
            if ((string)$subscription['status'] !== 'disabled') {
                throw new \DomainException(\FireballPluginSubscriptions::t('subscriptions_subscriber_delete_disabled_only'));
            }
            if (!empty($subscription['archived_at'])) {
                db()->commit();
                return false;
            }
            $now = date('Y-m-d H:i:s');
            db()->query(
                "UPDATE subscriptions SET archived_at = ?, auto_renew = 0, next_billing_at = NULL, updated_at = ? WHERE id = ? AND status = 'disabled' AND archived_at IS NULL",
                [$now, $now, $subscriptionId]
            );
            $this->event('subscriber.disabled_archived_by_admin', $subscriptionId, null, (int)$subscription['user_id'], 'disabled', 'archived', [
                'source' => (string)($subscription['source'] ?? ''),
            ], $actorId ?: null);
            db()->commit();
            return true;
        } catch (\Throwable $exception) {
            if (db()->inTransaction()) db()->rollBack();
            throw $exception;
        }
    }

    public function archiveInactiveSubscriber(int $userId, int $actorId): int
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException(\FireballPluginSubscriptions::t('subscriptions_error_subscription_not_found'));
        }

        $now = date('Y-m-d H:i:s');
        db()->beginTransaction();
        try {
            $active = db()->query(
                "SELECT id FROM subscriptions
                 WHERE user_id = ? AND archived_at IS NULL
                   AND (
                        (status IN ('active', 'cancelled') AND starts_at <= ? AND (ends_at IS NULL OR ends_at > ?))
                        OR (status = 'grace_period' AND starts_at <= ? AND COALESCE(grace_ends_at, ends_at) > ?)
                   )
                 LIMIT 1 FOR UPDATE",
                [$userId, $now, $now, $now, $now]
            )->getOne();
            if ($active) {
                throw new \DomainException(\FireballPluginSubscriptions::t('subscriptions_subscriber_delete_active_error'));
            }

            $rows = db()->query(
                'SELECT id FROM subscriptions WHERE user_id = ? AND archived_at IS NULL FOR UPDATE',
                [$userId]
            )->get() ?: [];
            if ($rows === []) {
                throw new \RuntimeException(\FireballPluginSubscriptions::t('subscriptions_error_subscription_not_found'));
            }

            db()->query(
                'UPDATE subscriptions SET archived_at = ?, auto_renew = 0, next_billing_at = NULL, updated_at = ? WHERE user_id = ? AND archived_at IS NULL',
                [$now, $now, $userId]
            );
            $count = count($rows);
            $this->event('subscriber.archived_by_admin', null, null, $userId, null, 'archived', [
                'subscription_count' => $count,
            ], $actorId ?: null);
            db()->commit();
        } catch (\Throwable $exception) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $exception;
        }

        return $count;
    }

    public function event(string $key, ?int $subscriptionId, ?int $paymentId, ?int $userId, ?string $oldStatus, ?string $newStatus, array $metadata = [], ?int $actorId = null): void
    {
        db()->query(
            'INSERT INTO subscription_events (subscription_id, payment_id, user_id, actor_user_id, event_key, old_status, new_status, metadata, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $subscriptionId, $paymentId, $userId, $actorId, $key, $oldStatus, $newStatus,
                json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s'),
            ]
        );
    }

    private function durationInterval(string $unit, int $value): \DateInterval
    {
        $value = max(1, min(1200, $value));

        return new \DateInterval($unit === 'months' ? 'P' . $value . 'M' : 'P' . $value . 'D');
    }

    private function resolveUtilityPlanId(int $userId, ?int $preferredPlanId, ?array $current): int
    {
        if ($preferredPlanId !== null && $preferredPlanId > 0) {
            $preferred = db()->query(
                'SELECT id FROM subscription_plans WHERE id = ? AND is_active = 1 LIMIT 1',
                [$preferredPlanId]
            )->getOne();
            if ($preferred) {
                return (int)$preferred['id'];
            }
        }

        if ($current && (int)($current['plan_id'] ?? 0) > 0) {
            $existing = db()->query('SELECT id FROM subscription_plans WHERE id = ? LIMIT 1', [(int)$current['plan_id']])->getOne();
            if ($existing) {
                return (int)$existing['id'];
            }
        }

        $previous = db()->query(
            'SELECT p.id
             FROM subscriptions s
             INNER JOIN subscription_plans p ON p.id = s.plan_id
             WHERE s.user_id = ? AND s.utility_managed = 0
             ORDER BY s.created_at DESC, s.id DESC LIMIT 1',
            [$userId]
        )->getOne();
        if ($previous) {
            return (int)$previous['id'];
        }

        $fallback = db()->query(
            'SELECT id FROM subscription_plans ORDER BY is_active DESC, is_public DESC, sort_order ASC, id ASC LIMIT 1'
        )->getOne();

        return (int)($fallback['id'] ?? 0);
    }
}
