CREATE TABLE settings (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB;
INSERT INTO settings (k,v) VALUES ('markup_percent','10');

CREATE TABLE suppliers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  type VARCHAR(20) NOT NULL,              -- rpp | ldash | tmpanel
  base_url VARCHAR(255) NOT NULL,
  token VARCHAR(255) NOT NULL,
  markup_percent DECIMAL(6,2) NULL,       -- NULL = use global markup
  active TINYINT NOT NULL DEFAULT 1,
  last_sync DATETIME NULL,
  last_sync_raw MEDIUMTEXT NULL,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id INT NOT NULL,
  ext_id VARCHAR(100) NOT NULL,           -- supplier's id (ldash: "product_id|days")
  name VARCHAR(150) NOT NULL,
  variant VARCHAR(100) NOT NULL DEFAULT '',
  cost DECIMAL(12,4) NOT NULL,
  stock INT NULL,                         -- NULL = unknown/unlimited
  source ENUM('sync','manual') NOT NULL DEFAULT 'sync',
  active TINYINT NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sup_ext (supplier_id, ext_id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  api_key_hash CHAR(64) NOT NULL UNIQUE,
  balance DECIMAL(12,2) NOT NULL DEFAULT 0,
  active TINYINT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE orders (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  product_id INT NOT NULL,
  supplier_id INT NOT NULL,
  qty INT NOT NULL,
  unit_sell DECIMAL(12,2) NOT NULL,
  total_sell DECIMAL(12,2) NOT NULL,
  total_cost DECIMAL(12,4) NULL,
  status ENUM('pending','done','failed','review') NOT NULL DEFAULT 'pending',
  keys_json MEDIUMTEXT NULL,
  error VARCHAR(255) NULL,
  raw_response MEDIUMTEXT NULL,
  client_ref VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ref (user_id, client_ref),
  KEY (user_id, id)
) ENGINE=InnoDB;

CREATE TABLE wallet_tx (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  type ENUM('topup','debit','refund','adjust') NOT NULL,
  amount DECIMAL(12,2) NOT NULL,
  order_id BIGINT NULL,
  note VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY (user_id, id)
) ENGINE=InnoDB;

CREATE TABLE api_log (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  ts INT NOT NULL,
  KEY (user_id, ts)
) ENGINE=InnoDB;
