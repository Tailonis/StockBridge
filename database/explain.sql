SELECT VERSION();
SELECT (SELECT COUNT(*) FROM products) products, (SELECT COUNT(*) FROM inventory_balances) balances,
(SELECT COUNT(*) FROM orders) orders, (SELECT COUNT(*) FROM jobs) jobs;
EXPLAIN SELECT * FROM products WHERE sku LIKE '%Vela%' OR name LIKE '%Vela%' OR category LIKE '%Vela%' OR grade LIKE '%Vela%' OR manufacturer LIKE '%Vela%' OR model LIKE '%Vela%' ORDER BY id DESC LIMIT 15;
EXPLAIN SELECT on_hand-reserved FROM inventory_balances WHERE product_id=11 AND warehouse_id=1;
EXPLAIN SELECT sku,name,COALESCE(SUM(on_hand-reserved),0) available FROM products p LEFT JOIN inventory_balances b ON p.id=b.product_id WHERE p.active=1 GROUP BY p.id HAVING available<10 ORDER BY available,sku LIMIT 5;
EXPLAIN SELECT o.*,COALESCE(a.name,'Direct') channel FROM orders o LEFT JOIN marketplace_accounts a ON a.id=o.account_id ORDER BY o.id DESC LIMIT 15;
EXPLAIN SELECT id FROM orders WHERE status IN ('reserved','confirmed') AND expires_at<=NOW(6) ORDER BY id LIMIT 500;
EXPLAIN SELECT id FROM orders WHERE account_id=1 AND external_id='DM-4001';
EXPLAIN SELECT * FROM jobs WHERE status IN ('pending','retry','processing') AND due<=NOW() AND attempts<3 ORDER BY due,id LIMIT 1 FOR UPDATE SKIP LOCKED;
