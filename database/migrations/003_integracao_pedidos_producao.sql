-- 003 — Integração loja × controle, encomendas, produção rastreável e pagamento independente.
-- Idempotente (IF NOT EXISTS). Preserva todos os dados existentes. Aplicar com:
--   mariadb -u<user> -p <banco> < database/migrations/003_integracao_pedidos_producao.sql
SET NAMES utf8mb4;

-- 1) Catálogo: linha do tamanho (Zero Lactose é só outra linha de tamanhos, com preço próprio na matriz ctl_prices)
ALTER TABLE ctl_sizes
    ADD COLUMN IF NOT EXISTS line ENUM('tradicional', 'zero_lactose') NOT NULL DEFAULT 'tradicional' AFTER volume_ml;

ALTER TABLE ctl_flavors
    ADD COLUMN IF NOT EXISTS description VARCHAR(255) NOT NULL DEFAULT '' AFTER name,
    ADD COLUMN IF NOT EXISTS image_path VARCHAR(255) NULL AFTER description,
    ADD COLUMN IF NOT EXISTS is_featured TINYINT(1) NOT NULL DEFAULT 0 AFTER image_path,
    ADD COLUMN IF NOT EXISTS allow_preorder TINYINT(1) NOT NULL DEFAULT 1 AFTER is_featured,
    ADD COLUMN IF NOT EXISTS lactose_free_ok TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_preorder;

-- Locais cujo estoque aparece na loja online
ALTER TABLE ctl_locations
    ADD COLUMN IF NOT EXISTS sells_online TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active;
UPDATE ctl_locations SET sells_online = 1
 WHERE is_default = 1 AND NOT EXISTS (SELECT 1 FROM (SELECT id FROM ctl_locations WHERE sells_online = 1) t);

-- 2) Cliente comercial pode (ou não) ter conta na loja
ALTER TABLE ctl_clients
    ADD COLUMN IF NOT EXISTS email VARCHAR(190) NOT NULL DEFAULT '' AFTER phone,
    ADD COLUMN IF NOT EXISTS user_id INT UNSIGNED NULL AFTER email,
    ADD COLUMN IF NOT EXISTS address VARCHAR(255) NOT NULL DEFAULT '' AFTER user_id;
ALTER TABLE ctl_clients ADD UNIQUE KEY IF NOT EXISTS uq_ctl_clients_user (user_id);
SET @ddl = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE ctl_clients ADD CONSTRAINT fk_ctl_clients_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL', 'SELECT 1') FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'ctl_clients' AND constraint_name = 'fk_ctl_clients_user');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) Pedido (cabeçalho único para loja, manual e importado)
ALTER TABLE order_items MODIFY COLUMN product_id INT UNSIGNED NULL;
ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS flavor_id INT UNSIGNED NULL AFTER product_id,
    ADD COLUMN IF NOT EXISTS size_id INT UNSIGNED NULL AFTER flavor_id,
    ADD COLUMN IF NOT EXISTS order_mode ENUM('estoque', 'encomenda') NOT NULL DEFAULT 'estoque' AFTER size_id;
SET @ddl = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE order_items ADD CONSTRAINT fk_items_flavor FOREIGN KEY (flavor_id) REFERENCES ctl_flavors(id) ON DELETE RESTRICT', 'SELECT 1') FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'order_items' AND constraint_name = 'fk_items_flavor');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @ddl = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE order_items ADD CONSTRAINT fk_items_size FOREIGN KEY (size_id) REFERENCES ctl_sizes(id) ON DELETE RESTRICT', 'SELECT 1') FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'order_items' AND constraint_name = 'fk_items_size');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS ctl_orders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_no INT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    channel ENUM('loja', 'manual', 'importado') NOT NULL DEFAULT 'manual',
    location_id INT UNSIGNED NULL,
    order_date DATE NOT NULL,
    pickup_date DATE NULL,
    contact_phone VARCHAR(30) NOT NULL DEFAULT '',
    delivery_method ENUM('retirada', 'entrega') NOT NULL DEFAULT 'retirada',
    delivery_address VARCHAR(255) NOT NULL DEFAULT '',
    delivery_notes VARCHAR(255) NOT NULL DEFAULT '',
    note VARCHAR(500) NOT NULL DEFAULT '',
    online_order_id BIGINT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ctl_orders_no (order_no),
    UNIQUE KEY uq_ctl_orders_online (online_order_id),
    KEY idx_ctl_orders_date (order_date),
    CONSTRAINT fk_ctl_orders_client FOREIGN KEY (client_id) REFERENCES ctl_clients(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_orders_location FOREIGN KEY (location_id) REFERENCES ctl_locations(id) ON DELETE SET NULL,
    CONSTRAINT fk_ctl_orders_online FOREIGN KEY (online_order_id) REFERENCES orders(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Linhas: modalidade, baixa de estoque da encomenda e pagamento independente da entrega
ALTER TABLE ctl_sales
    ADD COLUMN IF NOT EXISTS order_id INT UNSIGNED NULL AFTER order_no,
    ADD COLUMN IF NOT EXISTS order_mode ENUM('estoque', 'encomenda') NOT NULL DEFAULT 'estoque' AFTER size_id,
    ADD COLUMN IF NOT EXISTS stock_applied TINYINT(1) NOT NULL DEFAULT 0 AFTER order_mode,
    ADD COLUMN IF NOT EXISTS paid TINYINT(1) NOT NULL DEFAULT 0 AFTER status,
    ADD COLUMN IF NOT EXISTS paid_at DATETIME NULL AFTER paid;
ALTER TABLE ctl_sales ADD KEY IF NOT EXISTS idx_ctl_sales_paid (paid, status);
ALTER TABLE ctl_sales ADD KEY IF NOT EXISTS idx_ctl_sales_order_id (order_id);

-- Cabeçalhos para o histórico existente (um por número de pedido)
INSERT IGNORE INTO ctl_orders (order_no, client_id, channel, location_id, order_date, created_at)
SELECT order_no, MIN(client_id), 'manual', MIN(location_id), MIN(sale_date), MIN(created_at)
  FROM ctl_sales GROUP BY order_no;
UPDATE ctl_sales s JOIN ctl_orders o ON o.order_no = s.order_no SET s.order_id = o.id WHERE s.order_id IS NULL;
SET @ddl = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE ctl_sales ADD CONSTRAINT fk_ctl_sales_order FOREIGN KEY (order_id) REFERENCES ctl_orders(id) ON DELETE RESTRICT', 'SELECT 1') FROM information_schema.table_constraints WHERE constraint_schema = DATABASE() AND table_name = 'ctl_sales' AND constraint_name = 'fk_ctl_sales_order');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- O status "Pago" legado equivale a entregue + pago
UPDATE ctl_sales SET paid = 1, paid_at = COALESCE(paid_at, updated_at) WHERE status = 'pago' AND paid = 0;

-- 5) Produção ↔ encomenda: quanto de cada lote foi destinado a qual linha de pedido
CREATE TABLE IF NOT EXISTS ctl_batch_allocations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_item_id INT UNSIGNED NOT NULL,
    sale_id BIGINT UNSIGNED NOT NULL,
    qty INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ctl_alloc_sale (sale_id),
    KEY idx_ctl_alloc_item (batch_item_id),
    CONSTRAINT fk_ctl_alloc_item FOREIGN KEY (batch_item_id) REFERENCES ctl_batch_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_ctl_alloc_sale FOREIGN KEY (sale_id) REFERENCES ctl_sales(id) ON DELETE CASCADE,
    CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6) Configurações (prazos em dias úteis, pedido mínimo por linha, feriados)
INSERT IGNORE INTO ctl_settings (setting_key, setting_value) VALUES
    ('lead_days_stock', '1'), ('lead_days_preorder', '5'),
    ('min_order_tradicional', '1'), ('min_order_zero_lactose', '1'), ('holidays', '');
