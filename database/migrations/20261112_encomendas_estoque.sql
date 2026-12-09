-- Entrega, encomenda sem baixa automática, lotes de produção e cobrança.
-- Rode uma vez em bancos que já existem. Pode ser executado de novo: as colunas usam IF NOT EXISTS
-- e o acerto de deducted_qty só preenche itens de estoque que ainda estão zerados.

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS fulfillment ENUM('stock', 'preorder', 'mixed') NOT NULL DEFAULT 'stock' AFTER status,
    ADD COLUMN IF NOT EXISTS stock_state ENUM('none', 'deducted', 'returned') NOT NULL DEFAULT 'deducted' AFTER fulfillment,
    ADD COLUMN IF NOT EXISTS payment_status ENUM('pending', 'paid') NOT NULL DEFAULT 'pending' AFTER stock_state,
    ADD COLUMN IF NOT EXISTS lead_days TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER payment_status,
    ADD COLUMN IF NOT EXISTS contact_phone VARCHAR(30) NULL AFTER note,
    ADD COLUMN IF NOT EXISTS delivery_address VARCHAR(180) NULL AFTER contact_phone,
    ADD COLUMN IF NOT EXISTS delivery_district VARCHAR(80) NULL AFTER delivery_address,
    ADD COLUMN IF NOT EXISTS delivery_city VARCHAR(80) NULL AFTER delivery_district,
    ADD COLUMN IF NOT EXISTS delivery_complement VARCHAR(120) NULL AFTER delivery_city,
    ADD COLUMN IF NOT EXISTS delivery_reference VARCHAR(180) NULL AFTER delivery_complement;

ALTER TABLE orders ADD INDEX IF NOT EXISTS idx_orders_payment (payment_status, status);

ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS fulfillment ENUM('stock', 'preorder') NOT NULL DEFAULT 'stock' AFTER quantity,
    ADD COLUMN IF NOT EXISTS deducted_qty INT UNSIGNED NOT NULL DEFAULT 0 AFTER fulfillment;

UPDATE orders SET stock_state = 'returned' WHERE status IN ('cancelled', 'expired') AND stock_state = 'deducted';

UPDATE order_items oi
    JOIN orders o ON o.id = oi.order_id
    SET oi.deducted_qty = oi.quantity
    WHERE o.stock_state = 'deducted' AND oi.fulfillment = 'stock' AND oi.deducted_qty = 0;

CREATE TABLE IF NOT EXISTS production_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    batch_no VARCHAR(40) NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    produced_on DATE NOT NULL,
    production_cost DECIMAL(10,2) NOT NULL,
    admin_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_batches_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    CONSTRAINT fk_batches_admin FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL,
    KEY idx_batches_product_date (product_id, produced_on),
    KEY idx_batches_no (batch_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_batch_links (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    batch_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    reversed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_link_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_link_item FOREIGN KEY (order_item_id) REFERENCES order_items(id) ON DELETE RESTRICT,
    CONSTRAINT fk_link_batch FOREIGN KEY (batch_id) REFERENCES production_batches(id) ON DELETE RESTRICT,
    KEY idx_link_order (order_id),
    KEY idx_link_batch (batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
