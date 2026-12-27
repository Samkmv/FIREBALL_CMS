CREATE TABLE IF NOT EXISTS vpn_v2_balancer_groups (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    icon VARCHAR(16) NOT NULL DEFAULT '',
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    is_enabled TINYINT(1) NOT NULL DEFAULT 0,
    options_json TEXT NOT NULL,
    members_json MEDIUMTEXT NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vpn_v2_balancer_group_plans (
    group_id INT UNSIGNED NOT NULL,
    plan_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (group_id, plan_id),
    KEY idx_v2_balancer_plan (plan_id, group_id),
    CONSTRAINT fk_v2_balancer_group FOREIGN KEY (group_id) REFERENCES vpn_v2_balancer_groups(id) ON DELETE CASCADE,
    CONSTRAINT fk_v2_balancer_plan FOREIGN KEY (plan_id) REFERENCES vpn_v2_plans(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
