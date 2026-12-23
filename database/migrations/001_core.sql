CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(40) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin','manager','viewer') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE attempts (
    ip VARCHAR(45) PRIMARY KEY,
    hits INT NOT NULL,
    started DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE api_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    digest CHAR(64) UNIQUE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    actor VARCHAR(60) NOT NULL,
    action VARCHAR(90) NOT NULL,
    reference VARCHAR(150) NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX(actor,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(40) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    manufacturer VARCHAR(60) NOT NULL,
    model VARCHAR(60) NOT NULL,
    category VARCHAR(60) NOT NULL,
    grade ENUM('New','Refurbished','Used') NOT NULL,
    description TEXT NOT NULL,
    cost DECIMAL(11,2) NOT NULL CHECK(cost>=0),
    price DECIMAL(11,2) NOT NULL CHECK(price>=0),
    currency CHAR(3) DEFAULT 'USD' NOT NULL CHECK(currency='USD'),
    active TINYINT NOT NULL DEFAULT 1 CHECK(active IN(0,1)),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(active,category,id),
    INDEX(name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE warehouses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) UNIQUE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE inventory_balances (
    product_id INT NOT NULL REFERENCES products(id),
    warehouse_id INT NOT NULL REFERENCES warehouses(id),
    on_hand INT NOT NULL DEFAULT 0,
    reserved INT NOT NULL DEFAULT 0,
    PRIMARY KEY(product_id,warehouse_id),
    CHECK(on_hand>=reserved AND reserved>=0),
    INDEX(warehouse_id,product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE inventory_movements (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    warehouse_id INT NOT NULL,
    operation VARCHAR(24) NOT NULL,
    physical_delta INT NOT NULL,
    held_delta INT NOT NULL,
    actor VARCHAR(60) NOT NULL,
    reference VARCHAR(100) NOT NULL,
    reason VARCHAR(255),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(product_id,warehouse_id) REFERENCES inventory_balances(product_id,warehouse_id),
    INDEX(created_at),
    INDEX(reference)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TRIGGER immutable_update BEFORE UPDATE ON inventory_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable movement';

CREATE TRIGGER immutable_delete BEFORE DELETE ON inventory_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Immutable movement';

CREATE TABLE marketplace_accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(40) UNIQUE NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE orders (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT REFERENCES marketplace_accounts(id),
    external_id VARCHAR(80),
    customer VARCHAR(80) NOT NULL,
    warehouse_id INT NOT NULL REFERENCES warehouses(id),
    status ENUM('pending','reserved','confirmed','cancelled','expired','shipped','delivered','returned') DEFAULT 'pending' NOT NULL,
    total DECIMAL(18,2) NOT NULL DEFAULT 0,
    expires_at DATETIME(6),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK((account_id IS NULL)=(external_id IS NULL)),
    UNIQUE(account_id,external_id),
    INDEX(status,expires_at),
    INDEX(status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE order_items (
    order_id INT NOT NULL REFERENCES orders(id),
    product_id INT NOT NULL REFERENCES products(id),
    quantity INT NOT NULL CHECK(quantity>0),
    price DECIMAL(11,2) NOT NULL CHECK(price>=0),
    PRIMARY KEY(order_id,product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE stock_reservations (
    order_id INT NOT NULL,
    product_id INT NOT NULL,
    status ENUM('active','released','fulfilled') NOT NULL,
    PRIMARY KEY(order_id,product_id),
    FOREIGN KEY(order_id,product_id) REFERENCES order_items(order_id,product_id),
    INDEX(status,product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE idempotency_keys (
    client VARCHAR(50),
    operation VARCHAR(120),
    request_key VARCHAR(100),
    fingerprint CHAR(64) NOT NULL,
    response JSON,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(client,operation,request_key),
    INDEX(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_bin;

CREATE TABLE shipments (
    order_id INT PRIMARY KEY REFERENCES orders(id),
    tracking VARCHAR(100) UNIQUE NOT NULL,
    status VARCHAR(30) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE marketplace_sync_runs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL REFERENCES marketplace_accounts(id),
    status VARCHAR(24) NOT NULL,
    detail VARCHAR(255),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE import_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    filename CHAR(32) UNIQUE NOT NULL,
    delimiter CHAR(1) NOT NULL,
    dry_run BOOLEAN NOT NULL,
    status VARCHAR(24) DEFAULT 'pending',
    accepted INT DEFAULT 0,
    rejected INT DEFAULT 0,
    last_row INT DEFAULT 1,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE import_rows (
    batch_id INT NOT NULL REFERENCES import_batches(id),
    sku VARCHAR(40) NOT NULL,
    PRIMARY KEY(batch_id,sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE import_errors (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL REFERENCES import_batches(id),
    row_num INT NOT NULL,
    error VARCHAR(255) NOT NULL,
    UNIQUE(batch_id,row_num)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE jobs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(30) NOT NULL,
    argument INT,
    status ENUM('pending','processing','completed','failed','retry') NOT NULL DEFAULT 'pending',
    attempts INT DEFAULT 0,
    due DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    owner CHAR(32),
    schedule_key VARCHAR(80) UNIQUE,
    error VARCHAR(200),
    INDEX(status,due,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;
