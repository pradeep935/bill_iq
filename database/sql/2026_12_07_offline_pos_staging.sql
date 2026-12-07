-- Offline POS prerequisites for an isolated staging schema that already has
-- the BillIQ application tables. Select that schema in the client first.
-- PRECHECK (read-only, repeatable): verify the selected host/schema and inspect
-- existing POS definitions before executing the CREATE statements.
SELECT DATABASE() AS selected_schema, @@hostname AS server_host,
       VERSION() AS server_version, @@sql_mode AS sql_mode;

SELECT table_name, engine, table_collation
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN (
      'companies', 'users', 'company_user_access', 'branches', 'warehouses',
      'products', 'product_variant_items', 'stock_ledgers', 'sales_vouchers',
      'sales_payments', 'payment_methods', 'pos_online_attempts',
      'pos_offline_devices', 'pos_offline_sales', 'pos_offline_stock_events',
      'pos_offline_pilots', 'pos_offline_recovery_grants'
  )
ORDER BY table_name;

-- Stop if the base schema is incomplete or an existing POS table differs.
-- Use SHOW CREATE TABLE for each POS table identified above.
-- DDL below is repeatable for matching tables. IF NOT EXISTS skips them and
-- does not repair drift. DDL implicitly commits. Apply in this order.
CREATE TABLE IF NOT EXISTS pos_online_attempts (
    transaction_uuid CHAR(36) NOT NULL,
    business_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    sales_voucher_id BIGINT UNSIGNED NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL,
    PRIMARY KEY (transaction_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_offline_devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    business_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    warehouse_id BIGINT UNSIGNED NOT NULL,
    device_uuid CHAR(36) NOT NULL,
    secret_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY pos_offline_devices_business_id_device_uuid_unique (business_id, device_uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_offline_sales (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    business_id BIGINT UNSIGNED NOT NULL,
    device_id BIGINT UNSIGNED NOT NULL,
    transaction_uuid CHAR(36) NOT NULL,
    temporary_reference VARCHAR(64) NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    sales_voucher_id BIGINT UNSIGNED NULL,
    invoice_number VARCHAR(255) NULL,
    offline_created_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY pos_offline_sales_business_id_transaction_uuid_unique (business_id, transaction_uuid),
    UNIQUE KEY pos_offline_sales_business_id_temporary_reference_unique (business_id, temporary_reference),
    CONSTRAINT pos_offline_sales_device_id_foreign FOREIGN KEY (device_id) REFERENCES pos_offline_devices (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_offline_stock_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    device_id BIGINT UNSIGNED NOT NULL,
    business_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    warehouse_id BIGINT UNSIGNED NOT NULL,
    transaction_uuid CHAR(36) NOT NULL,
    temporary_reference VARCHAR(64) NOT NULL,
    action VARCHAR(32) NOT NULL,
    outcome VARCHAR(24) NOT NULL,
    reason VARCHAR(48) NULL,
    message TEXT NULL,
    invoice_number VARCHAR(255) NULL,
    stock_before JSON NULL,
    stock_after JSON NULL,
    conflict JSON NULL,
    offline_created_at DATETIME NOT NULL,
    attempted_at DATETIME NOT NULL,
    recorded_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY pos_offline_stock_events_business_id_transaction_uuid_index (business_id, transaction_uuid),
    CONSTRAINT pos_offline_stock_events_device_id_foreign FOREIGN KEY (device_id) REFERENCES pos_offline_devices (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_offline_pilots (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    business_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    branch_id BIGINT UNSIGNED NOT NULL,
    warehouse_id BIGINT UNSIGNED NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    updated_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    UNIQUE KEY pos_pilot_counter_unique (business_id, operator_id, branch_id, warehouse_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pos_offline_recovery_grants (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    target_device_id BIGINT UNSIGNED NOT NULL,
    source_uuid CHAR(36) NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    PRIMARY KEY (id),
    UNIQUE KEY pos_recovery_device_pair_unique (target_device_id, source_uuid),
    CONSTRAINT pos_offline_recovery_grants_target_device_id_foreign
        FOREIGN KEY (target_device_id) REFERENCES pos_offline_devices (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- POSTCHECK (read-only, repeatable): compare definitions to the expected DDL.
SHOW CREATE TABLE pos_online_attempts;
SHOW CREATE TABLE pos_offline_devices;
SHOW CREATE TABLE pos_offline_sales;
SHOW CREATE TABLE pos_offline_stock_events;
SHOW CREATE TABLE pos_offline_pilots;
SHOW CREATE TABLE pos_offline_recovery_grants;

SELECT
    (SELECT COUNT(*) FROM pos_online_attempts) AS uuid_mappings,
    (SELECT COUNT(*) FROM pos_offline_devices) AS devices,
    (SELECT COUNT(*) FROM pos_offline_sales) AS offline_mappings,
    (SELECT COUNT(*) FROM pos_offline_stock_events) AS stock_events,
    (SELECT COUNT(*) FROM pos_offline_pilots WHERE enabled = 1) AS enabled_pilots,
    (SELECT COUNT(*) FROM pos_offline_recovery_grants) AS recovery_grants;
