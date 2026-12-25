-- Krushi Kendra Retailer ERP — MySQL 8.0 / MariaDB 11.4 InnoDB Schema
-- Every table carries shop_id for tenant isolation and future central merge.

CREATE TABLE IF NOT EXISTS shops (
    shop_id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    owner_name VARCHAR(160) NOT NULL DEFAULT '',
    gstin VARCHAR(32) NOT NULL DEFAULT '',
    licences_json LONGTEXT NULL,
    address TEXT NULL,
    phone VARCHAR(32) NOT NULL DEFAULT '',
    last_job_drain_at DATETIME NULL,
    last_backup_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    user_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    username VARCHAR(80) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(160) NOT NULL DEFAULT '',
    role ENUM('owner', 'staff') NOT NULL DEFAULT 'owner',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    KEY idx_users_shop (shop_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
    product_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    name VARCHAR(200) NOT NULL,
    brand VARCHAR(120) NOT NULL DEFAULT '',
    category VARCHAR(64) NOT NULL,
    sku VARCHAR(64) NOT NULL,
    barcode VARCHAR(64) NULL,
    unit VARCHAR(32) NOT NULL DEFAULT 'unit',
    gst_rate DECIMAL(5,4) NOT NULL DEFAULT 0.0500,
    mrp DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    sale_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    reorder_level INT NOT NULL DEFAULT 10,
    crop_tags VARCHAR(255) NOT NULL DEFAULT '',
    is_published TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_products_sku (shop_id, sku),
    UNIQUE KEY uq_products_barcode (shop_id, barcode),
    FULLTEXT KEY ft_products_search (name, crop_tags),
    KEY idx_products_shop_cat (shop_id, category, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS batches (
    batch_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    product_id VARCHAR(64) NOT NULL,
    batch_no VARCHAR(80) NOT NULL,
    expiry_date DATE NOT NULL,
    qty_on_hand INT NOT NULL DEFAULT 0,
    mrp DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    purchase_rate DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_batches_no (shop_id, product_id, batch_no),
    KEY idx_batches_fefo (shop_id, product_id, expiry_date, qty_on_hand),
    CONSTRAINT chk_qty CHECK (qty_on_hand >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_movements (
    movement_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    product_id VARCHAR(64) NOT NULL,
    batch_id VARCHAR(64) NOT NULL,
    type ENUM('opening', 'purchase', 'sale', 'return', 'adjustment') NOT NULL,
    qty_delta INT NOT NULL,
    ref_type VARCHAR(32) NULL,
    ref_id VARCHAR(64) NULL,
    reason VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_movements_shop_date (shop_id, created_at),
    KEY idx_movements_batch (shop_id, batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS farmers (
    farmer_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    name VARCHAR(160) NOT NULL,
    mobile VARCHAR(20) NOT NULL DEFAULT '',
    village VARCHAR(120) NOT NULL DEFAULT '',
    preferred_language ENUM('en', 'hi') NOT NULL DEFAULT 'en',
    crops VARCHAR(255) NOT NULL DEFAULT '',
    acreage DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    consent_whatsapp TINYINT(1) NOT NULL DEFAULT 0,
    credit_limit DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    udhaar_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    credit_hold TINYINT(1) NOT NULL DEFAULT 0,
    pin_hash VARCHAR(255) NULL,
    pin_set_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_farmers_mobile (shop_id, mobile),
    KEY idx_farmers_hold (shop_id, credit_hold)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bills (
    bill_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    bill_no VARCHAR(64) NOT NULL,
    client_bill_id VARCHAR(80) NULL,
    counter_id VARCHAR(32) NOT NULL DEFAULT 'c1',
    farmer_id VARCHAR(64) NULL,
    status ENUM('active', 'returned', 'deleted') NOT NULL DEFAULT 'active',
    subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    gst_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    cash_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    upi_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    upi_ref VARCHAR(80) NULL,
    card_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    udhaar_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    payment_json LONGTEXT NULL,
    offline_created_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_bills_no (shop_id, bill_no),
    UNIQUE KEY uq_bills_client_id (shop_id, client_bill_id),
    KEY idx_bills_shop_date (shop_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bill_items (
    item_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    bill_id VARCHAR(64) NOT NULL,
    product_id VARCHAR(64) NOT NULL,
    batch_id VARCHAR(64) NOT NULL,
    qty INT NOT NULL,
    returned_qty INT NOT NULL DEFAULT 0,
    rate DECIMAL(12,2) NOT NULL,
    gst_rate DECIMAL(5,4) NOT NULL,
    gst_amount DECIMAL(12,2) NOT NULL,
    line_total DECIMAL(12,2) NOT NULL,
    cost_rate DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    KEY idx_bill_items_bill (bill_id),
    KEY idx_bill_items_shop (shop_id, bill_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS udhaar_entries (
    entry_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    farmer_id VARCHAR(64) NOT NULL,
    bill_id VARCHAR(64) NULL,
    type ENUM('charge', 'repayment', 'reversal') NOT NULL,
    mode VARCHAR(32) NOT NULL DEFAULT 'udhaar',
    amount DECIMAL(12,2) NOT NULL,
    balance_after DECIMAL(12,2) NOT NULL,
    note VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_udhaar_farmer (shop_id, farmer_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppliers (
    supplier_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    name VARCHAR(160) NOT NULL,
    is_company_depot TINYINT(1) NOT NULL DEFAULT 0,
    phone VARCHAR(32) NOT NULL DEFAULT '',
    payable_balance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_suppliers_shop (shop_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS supplier_quotes (
    quote_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    supplier_id VARCHAR(64) NOT NULL,
    product_id VARCHAR(64) NOT NULL,
    brand VARCHAR(120) NOT NULL DEFAULT '',
    unit_price DECIMAL(12,2) NOT NULL,
    moq INT NOT NULL DEFAULT 1,
    freight DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    delivery_days INT NOT NULL DEFAULT 2,
    scheme_note VARCHAR(255) NOT NULL DEFAULT '',
    KEY idx_quotes_prod (shop_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS purchase_orders (
    po_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    supplier_id VARCHAR(64) NOT NULL,
    status ENUM('draft', 'submitted', 'dispatched', 'received') NOT NULL DEFAULT 'draft',
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    notes VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_po_shop_supplier (shop_id, supplier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS po_lines (
    po_line_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    po_id VARCHAR(64) NOT NULL,
    product_id VARCHAR(64) NOT NULL,
    ordered_qty INT NOT NULL,
    unit_price DECIMAL(12,2) NOT NULL,
    KEY idx_po_lines_po (shop_id, po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grns (
    grn_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    po_id VARCHAR(64) NOT NULL,
    supplier_id VARCHAR(64) NOT NULL,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_grns_po (shop_id, po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grn_lines (
    grn_line_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    grn_id VARCHAR(64) NOT NULL,
    product_id VARCHAR(64) NOT NULL,
    batch_no VARCHAR(80) NOT NULL,
    expiry_date DATE NOT NULL,
    received_qty INT NOT NULL,
    unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    KEY idx_grn_lines_grn (shop_id, grn_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expenses (
    expense_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    category VARCHAR(80) NOT NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    amount DECIMAL(12,2) NOT NULL,
    expense_date DATE NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_expenses_shop_date (shop_id, expense_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS idempotency_keys (
    shop_id VARCHAR(64) NOT NULL,
    idempotency_key VARCHAR(128) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    status_code INT NOT NULL,
    response_json LONGTEXT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (shop_id, idempotency_key),
    KEY idx_idem_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS outbox_events (
    event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    event_type VARCHAR(64) NOT NULL,
    payload_json LONGTEXT NOT NULL,
    status ENUM('pending', 'draft_ready', 'processing', 'done', 'failed', 'dlq') NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_error VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_outbox_poll (status, next_attempt_at),
    KEY idx_outbox_shop (shop_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS jobs (
    job_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    job_type VARCHAR(64) NOT NULL,
    dedup_key VARCHAR(160) NOT NULL,
    payload_json LONGTEXT NOT NULL,
    status ENUM('pending', 'leased', 'done', 'failed', 'dlq') NOT NULL DEFAULT 'pending',
    attempts INT NOT NULL DEFAULT 0,
    scheduled_for DATETIME NOT NULL,
    lease_owner VARCHAR(64) NULL,
    lease_until DATETIME NULL,
    last_error VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_jobs_dedup (dedup_key),
    KEY idx_jobs_due (shop_id, status, scheduled_for, lease_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    actor_id VARCHAR(64) NOT NULL,
    entity_type VARCHAR(64) NOT NULL,
    entity_id VARCHAR(64) NOT NULL,
    action VARCHAR(64) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    meta_json LONGTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_entity (shop_id, entity_type, entity_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mini_store_orders (
    order_id VARCHAR(64) NOT NULL PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    farmer_id VARCHAR(64) NULL,
    farmer_name VARCHAR(160) NOT NULL,
    farmer_mobile VARCHAR(20) NOT NULL DEFAULT '',
    items_json LONGTEXT NOT NULL,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    step INT NOT NULL DEFAULT 1,
    step_label VARCHAR(40) NOT NULL DEFAULT 'Order Received',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_ms_orders_shop (shop_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS automation_settings (
    shop_id VARCHAR(64) NOT NULL,
    automation_key VARCHAR(64) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (shop_id, automation_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    mobile VARCHAR(20) NOT NULL,
    ip VARCHAR(45) NOT NULL DEFAULT '',
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_attempts (mobile, ip, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schemes (
    scheme_id VARCHAR(64) NOT NULL PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    scope_type ENUM('brand', 'product') NOT NULL,
    scope_id VARCHAR(64) NOT NULL,
    scheme_type VARCHAR(64) NOT NULL,
    value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    highlight_eligible TINYINT(1) NOT NULL DEFAULT 1,
    audience ENUM('shop', 'farmer') NOT NULL DEFAULT 'shop',
    KEY idx_schemes_scope (scope_type, scope_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
