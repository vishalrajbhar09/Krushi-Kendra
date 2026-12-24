-- Krushi Kendra Company Central ERP — MariaDB 11.4 / MySQL 8.0 InnoDB Schema

CREATE TABLE IF NOT EXISTS admin_users (
    admin_id VARCHAR(64) NOT NULL PRIMARY KEY,
    username VARCHAR(80) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(160) NOT NULL DEFAULT '',
    role ENUM('admin', 'viewer') NOT NULL DEFAULT 'admin',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_admin_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shops (
    shop_id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    gstin VARCHAR(32) NOT NULL,
    owner_phone VARCHAR(32) NOT NULL DEFAULT '',
    central_token_hash CHAR(64) NULL,
    status ENUM('pending', 'active', 'suspended') NOT NULL DEFAULT 'pending',
    last_sync_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_shops_gstin (gstin)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    event_id BIGINT UNSIGNED NOT NULL,
    shop_id VARCHAR(64) NOT NULL,
    event_type VARCHAR(64) NOT NULL,
    payload_json LONGTEXT NOT NULL,
    client_bill_id VARCHAR(80) NULL,
    conflict_flag TINYINT(1) NOT NULL DEFAULT 0,
    conflict_reason VARCHAR(64) NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sync (shop_id, event_id),
    KEY idx_conflict (conflict_flag),
    KEY idx_client (shop_id, client_bill_id),
    KEY idx_shop_received (shop_id, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS shop_daily_sales (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    shop_id VARCHAR(64) NOT NULL,
    day DATE NOT NULL,
    category VARCHAR(64) NOT NULL DEFAULT 'General',
    brand VARCHAR(120) NOT NULL DEFAULT 'Other',
    qty INT NOT NULL DEFAULT 0,
    gross DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    gst_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    udhaar_added DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    udhaar_repaid DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    bills_count INT NOT NULL DEFAULT 0,
    UNIQUE KEY uq_daily (shop_id, day, category, brand),
    KEY idx_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS brands (
    brand_id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    is_company_brand TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_products (
    product_id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    brand_id VARCHAR(64) NOT NULL,
    category VARCHAR(64) NOT NULL,
    gst_rate DECIMAL(5,4) NOT NULL DEFAULT 0.0500,
    mrp DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    sale_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    is_company_brand TINYINT(1) NOT NULL DEFAULT 0,
    KEY idx_cp_brand (brand_id)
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
    audience ENUM('shop','farmer') NOT NULL DEFAULT 'shop',
    KEY idx_schemes_scope (scope_type, scope_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS distributors (
    distributor_id VARCHAR(64) NOT NULL PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    type ENUM('company_depot', 'authorized_distributor') NOT NULL,
    region VARCHAR(120) NOT NULL,
    brands_json LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
