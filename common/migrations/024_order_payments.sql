SET NAMES utf8mb4;

-- ================================================================
-- Migration 024: Forma de pagamento no pedido (spec 092)
-- order_payments guarda cada forma usada (uma ou mais) e o valor;
-- orders.change_amount guarda o troco (NULL = pagamento não
-- informado, como em todo pedido existente) e
-- orders.fiscal_requested a escolha do switch "Nota fiscal" do caixa.
-- payment_required (Admin) começa desligado.
-- Idempotente: pode ser reexecutada sem duplicar dados.
-- ================================================================

CREATE TABLE IF NOT EXISTS order_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    method ENUM('cash','credit_card','debit_card','food_voucher','meal_voucher','pix') NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_order_payments_order (order_id),
    CONSTRAINT fk_order_payments_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT COUNT(*) INTO @col_exists FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'change_amount';
SET @alter_sql = IF(@col_exists = 0,
    'ALTER TABLE orders ADD COLUMN change_amount DECIMAL(10,2) NULL DEFAULT NULL',
    'SELECT 1 AS dummy'
);
PREPARE stmt FROM @alter_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT COUNT(*) INTO @col_exists FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders' AND COLUMN_NAME = 'fiscal_requested';
SET @alter_sql = IF(@col_exists = 0,
    'ALTER TABLE orders ADD COLUMN fiscal_requested TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1 AS dummy'
);
PREPARE stmt FROM @alter_sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO settings (`key`, `value`) VALUES ('payment_required', '0');
