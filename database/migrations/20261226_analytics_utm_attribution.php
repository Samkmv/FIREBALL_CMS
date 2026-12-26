<?php

return static function (): void {
    $columns = array_column(db()->query('SHOW COLUMNS FROM analytics_visits')->get(), 'Field');
    $add = [];
    foreach ([
        'utm_id' => 'VARCHAR(255) NULL',
        'utm_entry' => 'TINYINT UNSIGNED NULL DEFAULT NULL',
        'utm_landing_page' => 'VARCHAR(2048) NULL',
    ] as $column => $definition) {
        if (!in_array($column, $columns, true)) {
            $add[] = "ADD COLUMN {$column} {$definition}";
        }
    }
    if ($add !== []) {
        db()->query('ALTER TABLE analytics_visits ' . implode(', ', $add));
    }

    // The old tracker saved tags directly from the page URL and did not inherit them.
    // NULL is distinct from 0, the explicit marker for an inherited view.
    $lastId = (string)db()->query('SELECT MAX(id) FROM analytics_visits')->getColumn();
    $cursor = '0';
    while ($lastId !== '' && $cursor !== $lastId) {
        $boundary = db()->query('SELECT id FROM analytics_visits
            WHERE id > ? AND id <= ? ORDER BY id LIMIT 1 OFFSET 9999', [$cursor, $lastId])->getColumn();
        $end = $boundary === false ? $lastId : (string)$boundary;
        // Walk the primary key in bounded batches to keep individual updates short.
        db()->query("UPDATE analytics_visits SET utm_entry = 1
            WHERE id > ? AND id <= ? AND utm_entry IS NULL AND (
                NULLIF(TRIM(utm_source), '') IS NOT NULL OR NULLIF(TRIM(utm_medium), '') IS NOT NULL
                OR NULLIF(TRIM(utm_campaign), '') IS NOT NULL OR NULLIF(TRIM(utm_content), '') IS NOT NULL
                OR NULLIF(TRIM(utm_term), '') IS NOT NULL OR NULLIF(TRIM(utm_id), '') IS NOT NULL
            )", [$cursor, $end]);
        $cursor = $end;
    }

    $indexes = array_column(db()->query('SHOW INDEX FROM analytics_visits')->get(), 'Key_name');
    if (!in_array('idx_utm_entry_created', $indexes, true)) {
        db()->query('ALTER TABLE analytics_visits ADD INDEX idx_utm_entry_created (utm_entry, created_at)');
    }
};
