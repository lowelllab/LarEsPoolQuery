-- 商品搜索案例：MySQL 表结构（与 tests/Integration/MysqlToEsE2eTest 一致）
-- 库名示例：estest
-- 注意：MySQL 保留字 group → 列名 group_key；写入 ES 时映射为字段 group

CREATE TABLE IF NOT EXISTS esqb_product (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  uniqid VARCHAR(64) NOT NULL,
  parent_uniqid VARCHAR(64) NULL,
  name_cn VARCHAR(255) NOT NULL,
  name_en VARCHAR(255) NULL,
  status TINYINT NOT NULL DEFAULT 1,
  basic_dept_id INT NOT NULL DEFAULT 1,
  category_id INT NOT NULL DEFAULT 100,
  supply_info VARCHAR(64) NULL,
  supply_uniqid VARCHAR(64) NULL,
  group_key VARCHAR(64) NOT NULL,
  deleted_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uk_uniqid (uniqid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS esqb_product_param (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  type TINYINT NOT NULL,
  name_cn VARCHAR(64) NOT NULL,
  value_cn VARCHAR(255) NULL,
  value_en VARCHAR(255) NULL,
  KEY idx_pid (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS esqb_product_attr (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  name_cn VARCHAR(64) NOT NULL,
  options_cn JSON NOT NULL,
  options_en JSON NOT NULL,
  KEY idx_pid (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS esqb_product_price (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  profit DECIMAL(10,2) NOT NULL,
  sales_price DECIMAL(10,2) NOT NULL,
  KEY idx_pid (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
