SET @subscription_archive_column = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'subscriptions' AND COLUMN_NAME = 'archive_starts_at'
);
SET @subscription_archive_sql = IF(
    @subscription_archive_column = 0,
    'ALTER TABLE subscriptions ADD COLUMN archive_starts_at DATETIME NULL AFTER starts_at',
    'SELECT 1'
);
PREPARE subscription_archive_statement FROM @subscription_archive_sql;
EXECUTE subscription_archive_statement;
DEALLOCATE PREPARE subscription_archive_statement;

-- Older renewals and admin edits did not store the previous paid end. Use the
-- last possible reactivation time wherever the earlier boundary is uncertain.
UPDATE subscriptions s
INNER JOIN (
    SELECT subscription_id, MAX(created_at) AS restarted_at
    FROM subscription_events
    WHERE (event_key = 'subscription.renewed' AND old_status IN ('past_due', 'grace_period'))
       OR (event_key = 'subscription.updated_by_admin' AND new_status = 'active')
    GROUP BY subscription_id
) history ON history.subscription_id = s.id
SET s.archive_starts_at = history.restarted_at
WHERE s.archive_starts_at IS NULL AND history.restarted_at > s.starts_at;
