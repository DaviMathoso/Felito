SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    phone VARCHAR(30) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('customer', 'admin') NOT NULL DEFAULT 'customer',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description TEXT NOT NULL,
    image_path VARCHAR(255) NULL,
    size_label VARCHAR(80) NOT NULL,
    price DECIMAL(8,2) NOT NULL,
    stock_qty INT UNSIGNED NOT NULL DEFAULT 0,
    min_stock INT UNSIGNED NOT NULL DEFAULT 5,
    is_featured TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK (price >= 0),
    CHECK (is_featured IN (0, 1)),
    CHECK (is_active IN (0, 1)),
    KEY idx_products_active_featured (is_active, is_featured)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    status ENUM('received', 'preparing', 'ready', 'delivered', 'cancelled', 'expired') NOT NULL DEFAULT 'received',
    pickup_date DATE NOT NULL,
    note VARCHAR(500) NULL,
    total DECIMAL(10,2) NOT NULL,
    reserved_until DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    KEY idx_orders_user_created (user_id, created_at),
    KEY idx_orders_status_created (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    product_name VARCHAR(120) NOT NULL,
    size_label VARCHAR(80) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    unit_price DECIMAL(8,2) NOT NULL,
    CONSTRAINT fk_items_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    KEY idx_items_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    admin_user_id INT UNSIGNED NULL,
    movement_type ENUM('initial', 'entry', 'adjustment', 'sale', 'return') NOT NULL,
    quantity_delta INT NOT NULL,
    reason VARCHAR(200) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_movements_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    CONSTRAINT fk_movements_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_movements_admin FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL,
    KEY idx_movements_product_date (product_id, created_at),
    KEY idx_movements_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE consent_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    terms_version VARCHAR(40) NOT NULL,
    privacy_version VARCHAR(40) NOT NULL,
    accepted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_consent_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    KEY idx_consent_user (user_id, accepted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE privacy_requests (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    request_type ENUM('access', 'correction', 'deletion', 'portability') NOT NULL,
    details VARCHAR(1000) NULL,
    status ENUM('open', 'completed', 'rejected') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_privacy_request_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    KEY idx_privacy_requests_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE loyalty_settings (
    id TINYINT UNSIGNED PRIMARY KEY,
    points_per_real DECIMAL(8,2) NOT NULL DEFAULT 1.00,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK (points_per_real >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO loyalty_settings (id, points_per_real) VALUES (1, 1.00);

CREATE TABLE loyalty_rewards (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    points_cost INT UNSIGNED NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (points_cost > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE loyalty_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NULL,
    reward_id INT UNSIGNED NULL,
    points_delta INT NOT NULL,
    reason VARCHAR(200) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_loyalty_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_loyalty_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_loyalty_reward FOREIGN KEY (reward_id) REFERENCES loyalty_rewards(id) ON DELETE RESTRICT,
    UNIQUE KEY uq_loyalty_order_award (order_id),
    KEY idx_loyalty_user_date (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE loyalty_redemptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    reward_id INT UNSIGNED NOT NULL,
    status ENUM('pending', 'delivered', 'cancelled') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_redemption_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_redemption_reward FOREIGN KEY (reward_id) REFERENCES loyalty_rewards(id) ON DELETE RESTRICT,
    KEY idx_redemption_status_date (status, created_at),
    KEY idx_redemption_user_date (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE low_stock_alerts (
    product_id INT UNSIGNED PRIMARY KEY,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL,
    CONSTRAINT fk_low_alert_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE monthly_stock_closures (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    period_month CHAR(7) NOT NULL,
    opening_qty INT NOT NULL,
    entries_qty INT UNSIGNED NOT NULL,
    exits_qty INT UNSIGNED NOT NULL,
    closing_qty INT NOT NULL,
    closed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_monthly_stock_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    UNIQUE KEY uq_monthly_product (product_id, period_month),
    KEY idx_monthly_stock_month (period_month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO products (name, description, image_path, size_label, price, stock_qty, min_stock, is_featured) VALUES
('Baunilha', 'Infusão a frio de favas de baunilha e creme fresco, maturada por 48 horas.', '/assets/products/baunilha.svg', 'Pote de 500 ml', 32.00, 12, 4, 1),
('Doce de Leite', 'Doce de leite mineiro em uma base cremosa, densa e perfeitamente equilibrada.', '/assets/products/doce-de-leite.svg', 'Pote de 500 ml', 34.00, 10, 4, 0),
('Romeu e Julieta', 'Queijo Minas artesanal com coulis de goiabada em uma receita brasileira clássica.', '/assets/products/romeu-e-julieta.svg', 'Pote de 500 ml', 36.00, 8, 3, 0);

INSERT INTO stock_movements (product_id, movement_type, quantity_delta, reason)
SELECT id, 'initial', stock_qty, 'Estoque de demonstração'
FROM products;

-- ---------------------------------------------------------------------------
-- Controle de vendas (módulo do gestor, baseado no sistema atual do cliente)
-- Tabelas com prefixo ctl_ para não se misturar com a loja online.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ctl_locations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL,
    color CHAR(7) NOT NULL DEFAULT '#335b3d',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_ctl_locations_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_flavors (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_ctl_flavors_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_sizes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    volume_ml INT UNSIGNED NOT NULL DEFAULT 0,
    packaging_cost DECIMAL(8,2) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uq_ctl_sizes_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- location_id = 0 significa "preço global" (vale para todos os locais sem preço próprio)
CREATE TABLE IF NOT EXISTS ctl_prices (
    flavor_id INT UNSIGNED NOT NULL,
    size_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL DEFAULT 0,
    price DECIMAL(8,2) NOT NULL,
    PRIMARY KEY (flavor_id, size_id, location_id),
    CONSTRAINT fk_ctl_prices_flavor FOREIGN KEY (flavor_id) REFERENCES ctl_flavors(id) ON DELETE CASCADE,
    CONSTRAINT fk_ctl_prices_size FOREIGN KEY (size_id) REFERENCES ctl_sizes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_clients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    phone VARCHAR(30) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ctl_clients_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cada linha é um item de um pedido (vários itens compartilham o mesmo order_no)
CREATE TABLE IF NOT EXISTS ctl_sales (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_no INT UNSIGNED NOT NULL,
    sale_date DATE NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    flavor_id INT UNSIGNED NOT NULL,
    size_id INT UNSIGNED NOT NULL,
    qty INT UNSIGNED NOT NULL,
    unit_price DECIMAL(8,2) NOT NULL DEFAULT 0,
    status ENUM('a_fazer', 'a_entregar', 'entregue', 'pago', 'cancelado', 'resgate') NOT NULL DEFAULT 'a_fazer',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_ctl_sales_client FOREIGN KEY (client_id) REFERENCES ctl_clients(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_sales_location FOREIGN KEY (location_id) REFERENCES ctl_locations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_sales_flavor FOREIGN KEY (flavor_id) REFERENCES ctl_flavors(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_sales_size FOREIGN KEY (size_id) REFERENCES ctl_sizes(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_sales_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CHECK (qty > 0),
    KEY idx_ctl_sales_date (sale_date),
    KEY idx_ctl_sales_order (order_no),
    KEY idx_ctl_sales_client (client_id, status),
    KEY idx_ctl_sales_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saldo por local, sabor e tamanho (pode ficar negativo quando se vende sem produção registrada)
CREATE TABLE IF NOT EXISTS ctl_stock (
    location_id INT UNSIGNED NOT NULL,
    flavor_id INT UNSIGNED NOT NULL,
    size_id INT UNSIGNED NOT NULL,
    qty INT NOT NULL DEFAULT 0,
    unit_value DECIMAL(10,4) NOT NULL DEFAULT 0,
    PRIMARY KEY (location_id, flavor_id, size_id),
    CONSTRAINT fk_ctl_stock_location FOREIGN KEY (location_id) REFERENCES ctl_locations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_stock_flavor FOREIGN KEY (flavor_id) REFERENCES ctl_flavors(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_stock_size FOREIGN KEY (size_id) REFERENCES ctl_sizes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Histórico: qty é sempre a quantidade movimentada; no ajuste, é o novo saldo (a observação guarda o saldo anterior)
CREATE TABLE IF NOT EXISTS ctl_stock_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    moved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    move_type ENUM('entrada', 'venda', 'estorno', 'transferencia', 'ajuste') NOT NULL,
    from_location_id INT UNSIGNED NULL,
    to_location_id INT UNSIGNED NULL,
    flavor_id INT UNSIGNED NOT NULL,
    size_id INT UNSIGNED NOT NULL,
    qty INT NOT NULL,
    note VARCHAR(200) NOT NULL DEFAULT '',
    sale_id BIGINT UNSIGNED NULL,
    order_no INT UNSIGNED NULL,
    batch_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    KEY idx_ctl_movements_date (moved_at),
    KEY idx_ctl_movements_item (flavor_id, size_id),
    CONSTRAINT fk_ctl_movements_flavor FOREIGN KEY (flavor_id) REFERENCES ctl_flavors(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_movements_size FOREIGN KEY (size_id) REFERENCES ctl_sizes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_batches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_no INT UNSIGNED NOT NULL,
    batch_date DATE NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    total_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
    note VARCHAR(200) NOT NULL DEFAULT '',
    created_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ctl_batches_no (batch_no),
    CONSTRAINT fk_ctl_batches_location FOREIGN KEY (location_id) REFERENCES ctl_locations(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_batch_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_id INT UNSIGNED NOT NULL,
    flavor_id INT UNSIGNED NOT NULL,
    size_id INT UNSIGNED NOT NULL,
    qty INT UNSIGNED NOT NULL,
    unit_price DECIMAL(8,2) NOT NULL DEFAULT 0,
    unit_cost DECIMAL(10,4) NULL,
    CONSTRAINT fk_ctl_batch_items_batch FOREIGN KEY (batch_id) REFERENCES ctl_batches(id) ON DELETE CASCADE,
    CONSTRAINT fk_ctl_batch_items_flavor FOREIGN KEY (flavor_id) REFERENCES ctl_flavors(id) ON DELETE RESTRICT,
    CONSTRAINT fk_ctl_batch_items_size FOREIGN KEY (size_id) REFERENCES ctl_sizes(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_gifts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id INT UNSIGNED NOT NULL,
    voucher VARCHAR(20) NOT NULL,
    status ENUM('pendente', 'resgatado') NOT NULL DEFAULT 'pendente',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    redeemed_at DATETIME NULL,
    UNIQUE KEY uq_ctl_gifts_voucher (voucher),
    KEY idx_ctl_gifts_client (client_id),
    CONSTRAINT fk_ctl_gifts_client FOREIGN KEY (client_id) REFERENCES ctl_clients(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ctl_settings (
    setting_key VARCHAR(60) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dados iniciais (equivalentes aos padrões do sistema do cliente); INSERT IGNORE permite rodar de novo sem duplicar
INSERT IGNORE INTO ctl_locations (name, color, is_default) VALUES
    ('Casa', '#335b3d', 1),
    ('Mercado Delicatto', '#b94e1c', 0),
    ('Eventos', '#125b80', 0);

INSERT IGNORE INTO ctl_flavors (name) VALUES
    ('Doce de Leite'), ('Doce de Leite com Coco'), ('Ovomaltine'), ('Cookies & Cream'), ('Cheesecake de Frutas Vermelhas'),
    ('Romeu & Julieta'), ('Strogonoff de Nozes'), ('Brigadeiro'), ('Pistache'), ('Paçoca');

INSERT IGNORE INTO ctl_sizes (name, volume_ml, packaging_cost) VALUES
    ('240 mL', 240, 0.80), ('480 mL', 480, 1.20), ('1,5 L', 1500, 2.50);

INSERT IGNORE INTO ctl_prices (flavor_id, size_id, location_id, price)
SELECT f.id, s.id, 0,
       CASE WHEN f.name IN ('Romeu & Julieta', 'Doce de Leite com Coco', 'Strogonoff de Nozes')
            THEN CASE s.name WHEN '240 mL' THEN 20.00 WHEN '480 mL' THEN 35.00 ELSE 100.00 END
            ELSE CASE s.name WHEN '240 mL' THEN 17.00 WHEN '480 mL' THEN 30.00 ELSE 85.00 END
       END
FROM ctl_flavors f CROSS JOIN ctl_sizes s;

INSERT IGNORE INTO ctl_settings (setting_key, setting_value) VALUES
    ('next_order_no', '1'), ('next_batch_no', '1'),
    ('fid_stamp_value', '15'), ('fid_stamps_per_gift', '10'), ('fid_period_type', 'days'), ('fid_window_days', '90');

-- ===== Migration 003 (integração loja × controle) =====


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

-- Dados de demonstração do catálogo integrado (apenas em bancos novos)
INSERT IGNORE INTO ctl_flavors (name, description, is_active) VALUES ('Baunilha', 'Infusão a frio de favas de baunilha e creme fresco.', 1);
UPDATE ctl_flavors SET description = 'Doce de leite mineiro em base cremosa e equilibrada.', image_path = '/assets/products/doce-de-leite.svg', is_featured = 1, lactose_free_ok = 1 WHERE name = 'Doce de Leite' AND image_path IS NULL;
UPDATE ctl_flavors SET description = 'Queijo Minas artesanal com goiabada em calda.', image_path = '/assets/products/romeu-e-julieta.svg' WHERE name = 'Romeu & Julieta' AND image_path IS NULL;
UPDATE ctl_flavors SET image_path = '/assets/products/baunilha.svg' WHERE name = 'Baunilha' AND image_path IS NULL;
INSERT IGNORE INTO ctl_sizes (name, volume_ml, packaging_cost, line) VALUES
    ('240 mL Zero Lactose', 240, 0.80, 'zero_lactose'), ('480 mL Zero Lactose', 480, 1.20, 'zero_lactose'), ('1,5 L Zero Lactose', 1500, 2.50, 'zero_lactose');
INSERT IGNORE INTO ctl_prices (flavor_id, size_id, location_id, price)
SELECT f.id, s.id, 0,
       CASE WHEN s.line = 'zero_lactose' THEN CASE s.volume_ml WHEN 240 THEN 22.00 WHEN 480 THEN 38.00 ELSE 105.00 END
            WHEN f.name IN ('Romeu & Julieta', 'Doce de Leite com Coco', 'Strogonoff de Nozes')
            THEN CASE s.volume_ml WHEN 240 THEN 20.00 WHEN 480 THEN 35.00 ELSE 100.00 END
            ELSE CASE s.volume_ml WHEN 240 THEN 17.00 WHEN 480 THEN 30.00 ELSE 85.00 END END
FROM ctl_flavors f CROSS JOIN ctl_sizes s;
-- Estoque de demonstração no local da loja online
INSERT IGNORE INTO ctl_stock (location_id, flavor_id, size_id, qty, unit_value)
SELECT l.id, f.id, z.id, 6, 0 FROM ctl_locations l JOIN ctl_flavors f ON f.name IN ('Baunilha', 'Doce de Leite') JOIN ctl_sizes z ON z.name IN ('240 mL', '480 mL') WHERE l.is_default = 1;
