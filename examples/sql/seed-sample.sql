-- 精简样例数据（完整 12 条见 scripts/e2e-fixtures.php / composer test:e2e）
-- 覆盖：主商品、父子、nested 参数、软删、精确筛选目标 P-CHAIR-001

SET NAMES utf8mb4;

INSERT INTO esqb_product
  (id, uniqid, parent_uniqid, name_cn, name_en, status, basic_dept_id, category_id,
   supply_info, supply_uniqid, group_key, deleted_at, created_at)
VALUES
  (1, 'P-SOFA-001', NULL, '红色布艺沙发', 'Red Fabric Sofa', 1, 10, 101, 'NSK', 'P-SOFA-001', 'A', NULL, '2026-08-01 10:00:00'),
  (2, 'P-SOFA-002', 'P-SOFA-001', '红色沙发脚凳', 'Red Sofa Ottoman', 1, 10, 102, 'NSK', 'P-SOFA-002', 'A', NULL, '2026-08-01 10:00:00'),
  (3, 'P-CHAIR-001', NULL, '蓝色实木餐椅', 'Blue Wood Dining Chair', 1, 10, 100, 'NSK', 'P-CHAIR-001', 'B', NULL, '2026-08-01 10:00:00'),
  (4, 'P-TABLE-001', NULL, '橡木餐桌', 'Oak Dining Table', 1, 10, 101, 'NSK', 'P-TABLE-001', 'B', NULL, '2026-08-01 10:00:00'),
  (7, 'P-DESK-EN', NULL, '办公书桌 Pro', 'Office Desk Pro', 1, 10, 101, 'NSK', 'P-DESK-EN', 'D', NULL, '2026-08-01 10:00:00'),
  (8, 'P-SOFA-DEL', NULL, '已删除绿色沙发', 'Deleted Green Sofa', 1, 10, 102, 'NSK', 'P-SOFA-DEL', 'A', '2026-01-01 00:00:00', '2026-08-01 10:00:00');

INSERT INTO esqb_product_param (product_id, type, name_cn, value_cn, value_en) VALUES
  (1, 1, '颜色', '红色', 'Red'),
  (1, 1, '材质', '布艺', 'Fabric'),
  (1, 1, '长度', '200', '200'),
  (2, 1, '颜色', '红色', 'Red'),
  (2, 1, '材质', '布艺', 'Fabric'),
  (3, 1, '颜色', '蓝色', 'Blue'),
  (3, 1, '材质', '实木', 'Solid Wood'),
  (3, 1, '长度', '45', '45'),
  (4, 1, '材质', '橡木', 'Oak'),
  (4, 1, '长度', '160', '160'),
  (7, 1, '材质', '金属', 'Metal'),
  (7, 1, '长度', '120', '120'),
  (8, 1, '颜色', '绿色', 'Green');

INSERT INTO esqb_product_attr (product_id, name_cn, options_cn, options_en) VALUES
  (1, '颜色', '["红色","米色"]', '["Red","Beige"]'),
  (3, '颜色', '["蓝色"]', '["Blue"]');

INSERT INTO esqb_product_price (product_id, profit, sales_price) VALUES
  (1, 20.00, 1280.00),
  (1, 25.00, 1580.00),
  (2, 15.00, 320.00),
  (3, 30.00, 560.00),
  (4, 18.00, 2200.00),
  (7, 28.00, 899.00),
  (8, 10.00, 999.00);

-- 宽表拼装示例（同步到 ES 前可在应用层 JOIN，或见 ProductDocument.php）
-- SELECT p.*, pp.name_cn AS param_name, pp.value_cn AS param_value
-- FROM esqb_product p
-- LEFT JOIN esqb_product_param pp ON pp.product_id = p.id
-- WHERE p.deleted_at IS NULL;
