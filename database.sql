-- Agriculture Marketplace database structure.
-- Creates the database if needed and defines marketplace and security tables.
-- No user accounts or sample product records are inserted by this file.
-- Initial product categories are seeded below.

CREATE DATABASE IF NOT EXISTS agriculture_marketplace
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE agriculture_marketplace;

-- Login accounts for customers, farmers, and administrators.
CREATE TABLE users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(254) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    phone VARCHAR(30) NULL,
    role ENUM('customer', 'farmer', 'admin') NOT NULL DEFAULT 'customer',
    account_status ENUM('active', 'pending', 'suspended') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_status (role, account_status),
    KEY idx_users_created_at (created_at)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Short-lived hashed login buckets and failures; no email addresses or IPs are stored.
CREATE TABLE login_rate_limit_locks (
    scope ENUM('login_ip', 'ip') NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    last_used_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (scope, subject_hash),
    KEY idx_login_rate_limit_locks_last_used (last_used_at)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_rate_limit_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scope ENUM('login_ip', 'ip') NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY idx_login_rate_limit_attempts_bucket (scope, subject_hash, attempted_at),
    KEY idx_login_rate_limit_attempts_expiry (attempted_at)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Optional one-to-one public farm information for a user with the farmer role.
-- Deleting a user removes their profile, but product references prevent deletion
-- of a farmer who still owns products.
CREATE TABLE farmer_profiles (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    farm_name VARCHAR(150) NOT NULL,
    location VARCHAR(255) NOT NULL,
    description TEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_farmer_profiles_user_id (user_id),
    CONSTRAINT fk_farmer_profiles_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Product classification; categories referenced by products cannot be deleted.
CREATE TABLE categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_name VARCHAR(100) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_name (category_name),
    KEY idx_categories_created_at (created_at)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Initial agricultural product categories. Rerunning this seed preserves
-- existing category IDs and only leaves duplicate names unchanged.
INSERT INTO categories (category_name)
VALUES
    ('Vegetables'),
    ('Fruits'),
    ('Grains'),
    ('Pulses'),
    ('Oilseeds'),
    ('Coffee'),
    ('Spices')
ON DUPLICATE KEY UPDATE category_name = category_name;

-- Farmer listings. Price and available quantity support decimal units.
-- Farmer and category links are restricted from deletion while listings exist.
CREATE TABLE products (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    farmer_id INT UNSIGNED NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    product_name VARCHAR(180) NOT NULL,
    description TEXT NULL,
    price DECIMAL(12, 2) NOT NULL,
    quantity_available DECIMAL(12, 3) NOT NULL DEFAULT 0.000,
    unit VARCHAR(30) NOT NULL,
    image VARCHAR(500) NULL,
    status ENUM('draft', 'available', 'unavailable', 'rejected') NOT NULL DEFAULT 'draft',
    sold_out_auto TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_products_farmer (farmer_id),
    KEY idx_products_category_status (category_id, status),
    KEY idx_products_status_created (status, created_at),
    CONSTRAINT chk_products_price_nonnegative CHECK (price >= 0),
    CONSTRAINT chk_products_quantity_nonnegative CHECK (quantity_available >= 0),
    CONSTRAINT fk_products_farmer
        FOREIGN KEY (farmer_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_products_category
        FOREIGN KEY (category_id) REFERENCES categories (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Customer delivery addresses. Addresses used by orders cannot be removed.
CREATE TABLE addresses (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    region VARCHAR(100) NOT NULL,
    city VARCHAR(100) NOT NULL,
    detailed_address VARCHAR(500) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_addresses_user (user_id),
    CONSTRAINT fk_addresses_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Customer orders. Customer accounts and delivery addresses are retained while
-- delivery snapshots preserve each order if a saved address later changes.
CREATE TABLE orders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id INT UNSIGNED NOT NULL,
    address_id INT UNSIGNED NULL,
    delivery_region VARCHAR(100) NOT NULL,
    delivery_city VARCHAR(100) NOT NULL,
    delivery_address VARCHAR(500) NOT NULL,
    total_amount DECIMAL(14, 2) NOT NULL,
    order_status ENUM('pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled')
        NOT NULL DEFAULT 'pending',
    checkout_token CHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_orders_customer_created (customer_id, created_at),
    KEY idx_orders_address (address_id),
    KEY idx_orders_status_created (order_status, created_at),
    UNIQUE KEY uq_orders_customer_checkout_token (customer_id, checkout_token),
    CONSTRAINT chk_orders_total_nonnegative CHECK (total_amount >= 0),
    CONSTRAINT fk_orders_customer
        FOREIGN KEY (customer_id) REFERENCES users (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,
    CONSTRAINT fk_orders_address
        FOREIGN KEY (address_id) REFERENCES addresses (id)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Purchased product and price snapshots for each order. Deleting an order
-- removes its line items; referenced products cannot be deleted.
CREATE TABLE order_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity DECIMAL(12, 3) NOT NULL,
    unit_price DECIMAL(12, 2) NOT NULL,
    subtotal DECIMAL(14, 2) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_order_items_order (order_id),
    KEY idx_order_items_product (product_id),
    CONSTRAINT chk_order_items_quantity_positive CHECK (quantity > 0),
    CONSTRAINT chk_order_items_unit_price_nonnegative CHECK (unit_price >= 0),
    CONSTRAINT chk_order_items_subtotal_nonnegative CHECK (subtotal >= 0),
    CONSTRAINT fk_order_items_order
        FOREIGN KEY (order_id) REFERENCES orders (id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT fk_order_items_product
        FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
