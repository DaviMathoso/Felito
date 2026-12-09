<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Money;
use DomainException;
use PDO;
use Throwable;

final class StockService
{
    public function lowStock(): array
    {
        return Database::pdo()->query(
            'SELECT id, name, stock_qty, min_stock FROM products WHERE stock_qty <= min_stock ORDER BY stock_qty, name'
        )->fetchAll();
    }

    public function syncAlerts(): void
    {
        $pdo = Database::pdo();
        $pdo->exec("INSERT INTO low_stock_alerts (product_id, active, created_at, resolved_at)
            SELECT id, 1, UTC_TIMESTAMP(), NULL FROM products WHERE is_active = 1 AND stock_qty <= min_stock
            ON DUPLICATE KEY UPDATE created_at = IF(low_stock_alerts.active = 0, UTC_TIMESTAMP(), low_stock_alerts.created_at), resolved_at = NULL, active = 1");
        $pdo->exec("UPDATE low_stock_alerts a JOIN products p ON p.id = a.product_id
            SET a.active = 0, a.resolved_at = UTC_TIMESTAMP() WHERE a.active = 1 AND (p.is_active = 0 OR p.stock_qty > p.min_stock)");
    }

    public function activeAlerts(): array
    {
        return Database::pdo()->query('SELECT p.id, p.name, p.stock_qty, p.min_stock, a.created_at FROM low_stock_alerts a JOIN products p ON p.id = a.product_id WHERE a.active = 1 ORDER BY a.created_at, p.name')->fetchAll();
    }

    public function closeMonth(string $yearMonth): void
    {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $yearMonth)) {
            throw new DomainException('Selecione um mês válido.');
        }
        $periodStart = $yearMonth . '-01 00:00:00';
        $nextStart = (new \DateTimeImmutable($periodStart, new \DateTimeZone('UTC')))->modify('first day of next month')->format('Y-m-d H:i:s');
        if ($nextStart > gmdate('Y-m-d H:i:s')) {
            throw new DomainException('O fechamento fica disponível após o término do mês.');
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $products = $pdo->query('SELECT id, stock_qty FROM products ORDER BY id FOR UPDATE')->fetchAll();
            $period = $pdo->prepare("SELECT
                COALESCE(SUM(CASE WHEN quantity_delta > 0 THEN quantity_delta ELSE 0 END), 0) entries_qty,
                COALESCE(SUM(CASE WHEN quantity_delta < 0 THEN -quantity_delta ELSE 0 END), 0) exits_qty
                FROM stock_movements WHERE product_id = ? AND created_at >= ? AND created_at < ?");
            $after = $pdo->prepare('SELECT COALESCE(SUM(quantity_delta), 0) FROM stock_movements WHERE product_id = ? AND created_at >= ?');
            $save = $pdo->prepare('INSERT INTO monthly_stock_closures (product_id, period_month, opening_qty, entries_qty, exits_qty, closing_qty) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($products as $product) {
                $id = (int) $product['id'];
                $period->execute([$id, $periodStart, $nextStart]);
                $totals = $period->fetch();
                $after->execute([$id, $nextStart]);
                $opening = (int) $product['stock_qty'] - (int) $after->fetchColumn() - ((int) $totals['entries_qty'] - (int) $totals['exits_qty']);
                $closing = $opening + (int) $totals['entries_qty'] - (int) $totals['exits_qty'];
                $save->execute([$id, $yearMonth, $opening, (int) $totals['entries_qty'], (int) $totals['exits_qty'], $closing]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($error instanceof \PDOException && (string) $error->getCode() === '23000') {
                throw new DomainException('Esse mês já foi fechado.');
            }
            throw $error;
        }
    }

    public function monthlyClosures(): array
    {
        return Database::pdo()->query('SELECT c.period_month, c.opening_qty, c.entries_qty, c.exits_qty, c.closing_qty, c.closed_at, p.name AS product_name FROM monthly_stock_closures c JOIN products p ON p.id = c.product_id ORDER BY c.period_month DESC, p.name LIMIT 240')->fetchAll();
    }

    public function change(int $productId, string $mode, int $quantity, string $reason, int $adminId): void
    {
        $reason = trim($reason);
        if (!in_array($mode, ['entry', 'adjustment'], true) || $quantity < 0 || $quantity > 999999 || $reason === '' || mb_strlen($reason) > 200) {
            throw new DomainException('Informe uma quantidade válida e o motivo da movimentação.');
        }
        if ($mode === 'entry' && $quantity < 1) {
            throw new DomainException('A entrada precisa ser de pelo menos uma unidade.');
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT stock_qty FROM products WHERE id = ? FOR UPDATE');
            $find->execute([$productId]);
            $product = $find->fetch();
            if (!$product) throw new DomainException('Produto não encontrado.');

            $current = (int) $product['stock_qty'];
            $delta = $mode === 'entry' ? $quantity : $quantity - $current;
            $type = $mode === 'entry' ? 'entry' : 'adjustment';
            $pdo->prepare('UPDATE products SET stock_qty = ? WHERE id = ?')->execute([$current + $delta, $productId]);
            if ($delta !== 0) {
                $movement = $pdo->prepare('INSERT INTO stock_movements (product_id, admin_user_id, movement_type, quantity_delta, reason) VALUES (?, ?, ?, ?, ?)');
                $movement->execute([$productId, $adminId, $type, $delta, $reason]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function registerProduction(string $batchNo, int $productId, int $quantity, string $producedOn, string $costInput, int $adminId, ?int $orderItemId): void
    {
        $batchNo = trim($batchNo);
        $validDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $producedOn);
        $cost = Money::parse($costInput);
        if ($batchNo === '' || mb_strlen($batchNo) > 40) throw new DomainException('Informe o número do lote.');
        if ($productId < 1) throw new DomainException('Selecione o sabor e o tamanho do pote.');
        if ($quantity < 1 || $quantity > 999999) throw new DomainException('Informe a quantidade de potes produzidos.');
        if (!$validDate || $validDate->format('Y-m-d') !== $producedOn) throw new DomainException('Informe a data da produção.');
        if ($cost === null || $cost < 0) throw new DomainException('Informe o custo da produção.');

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT id, name, size_label FROM products WHERE id = ? FOR UPDATE');
            $find->execute([$productId]);
            $product = $find->fetch();
            if (!$product) throw new DomainException('Sabor não encontrado.');

            $insert = $pdo->prepare('INSERT INTO production_batches (batch_no, product_id, quantity, produced_on, production_cost, admin_user_id) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$batchNo, $productId, $quantity, $producedOn, number_format($cost, 2, '.', ''), $adminId]);
            $batchId = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE products SET stock_qty = stock_qty + ? WHERE id = ?')->execute([$quantity, $productId]);
            $pdo->prepare("INSERT INTO stock_movements (product_id, admin_user_id, movement_type, quantity_delta, reason) VALUES (?, ?, 'entry', ?, ?)")
                ->execute([$productId, $adminId, $quantity, "Produção do lote $batchNo"]);

            if ($orderItemId) $this->allocateLocked($pdo, $batchId, $orderItemId, $quantity, $adminId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function linkBatch(int $batchId, int $orderItemId, int $quantity, int $adminId): void
    {
        if ($batchId < 1 || $orderItemId < 1 || $quantity < 1) throw new DomainException('Escolha o lote, o item da encomenda e a quantidade.');
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $this->allocateLocked($pdo, $batchId, $orderItemId, $quantity, $adminId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function stockValue(): array
    {
        $rows = Database::pdo()->query(
            'SELECT name, size_label, stock_qty, price, ROUND(stock_qty * price, 2) AS stored_value
             FROM products ORDER BY name, size_label'
        )->fetchAll();
        $total = 0.0;
        foreach ($rows as $row) $total += (float) $row['stored_value'];
        return ['rows' => $rows, 'total' => $total];
    }

    public function traceability(): array
    {
        return Database::pdo()->query(
            'SELECT b.batch_no, b.produced_on, b.quantity AS batch_qty, p.name AS product_name, p.size_label,
                    l.quantity AS linked_qty, l.reversed_at, o.id AS order_id, u.name AS customer_name, u.email AS customer_email, u.phone AS customer_phone
             FROM production_batches b
             JOIN products p ON p.id = b.product_id
             LEFT JOIN order_batch_links l ON l.batch_id = b.id
             LEFT JOIN orders o ON o.id = l.order_id
             LEFT JOIN users u ON u.id = o.user_id
             ORDER BY b.produced_on DESC, b.id DESC, l.id DESC
             LIMIT 80'
        )->fetchAll();
    }

    public function openBatches(): array
    {
        return Database::pdo()->query(
            'SELECT b.id, b.batch_no, b.produced_on, b.product_id, b.quantity, p.name AS product_name, p.size_label,
                    b.quantity - COALESCE((SELECT SUM(l.quantity) FROM order_batch_links l WHERE l.batch_id = b.id AND l.reversed_at IS NULL), 0) AS remaining
             FROM production_batches b
             JOIN products p ON p.id = b.product_id
             HAVING remaining > 0
             ORDER BY b.produced_on DESC, b.id DESC'
        )->fetchAll();
    }

    public function waitingPreorders(): array
    {
        return Database::pdo()->query(
            "SELECT oi.id AS item_id, oi.order_id, oi.product_id, oi.product_name, oi.size_label, oi.quantity, oi.deducted_qty,
                    u.name AS customer_name
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN users u ON u.id = o.user_id
             WHERE oi.fulfillment = 'preorder' AND oi.deducted_qty < oi.quantity
               AND o.status NOT IN ('cancelled', 'expired')
             ORDER BY o.id, oi.id"
        )->fetchAll();
    }

    private function allocateLocked(PDO $pdo, int $batchId, int $orderItemId, int $quantity, int $adminId): void
    {
        $batch = $pdo->prepare('SELECT id, batch_no, product_id, quantity FROM production_batches WHERE id = ? FOR UPDATE');
        $batch->execute([$batchId]);
        $batchRow = $batch->fetch();
        if (!$batchRow) throw new DomainException('Lote não encontrado.');

        $used = $pdo->prepare('SELECT COALESCE(SUM(quantity), 0) FROM order_batch_links WHERE batch_id = ? AND reversed_at IS NULL');
        $used->execute([$batchId]);
        $remaining = (int) $batchRow['quantity'] - (int) $used->fetchColumn();

        $item = $pdo->prepare(
            "SELECT oi.id, oi.order_id, oi.product_id, oi.product_name, oi.quantity, oi.deducted_qty, oi.fulfillment, o.status
             FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.id = ? FOR UPDATE"
        );
        $item->execute([$orderItemId]);
        $itemRow = $item->fetch();
        if (!$itemRow || $itemRow['fulfillment'] !== 'preorder') throw new DomainException('Esse item não é uma encomenda em espera.');
        if (in_array($itemRow['status'], ['cancelled', 'expired'], true)) throw new DomainException('O pedido não está mais em aberto.');
        if ((int) $itemRow['product_id'] !== (int) $batchRow['product_id']) throw new DomainException('O lote precisa ser do mesmo sabor e tamanho da encomenda.');

        $needed = (int) $itemRow['quantity'] - (int) $itemRow['deducted_qty'];
        $take = min($quantity, $remaining, $needed);
        if ($take < 1) throw new DomainException('Esse lote não tem saldo livre para vincular, ou a encomenda já foi atendida.');

        $product = $pdo->prepare('SELECT stock_qty FROM products WHERE id = ? FOR UPDATE');
        $product->execute([$batchRow['product_id']]);
        $stock = $product->fetch();
        if (!$stock || (int) $stock['stock_qty'] < $take) throw new DomainException('O estoque desse sabor não cobre a baixa da encomenda.');

        $pdo->prepare('UPDATE products SET stock_qty = stock_qty - ? WHERE id = ? AND stock_qty >= ?')->execute([$take, $batchRow['product_id'], $take]);
        $pdo->prepare("INSERT INTO stock_movements (product_id, order_id, admin_user_id, movement_type, quantity_delta, reason) VALUES (?, ?, ?, 'sale', ?, ?)")
            ->execute([$batchRow['product_id'], $itemRow['order_id'], $adminId, -$take, 'Baixa da encomenda no lote ' . $batchRow['batch_no']]);
        $pdo->prepare('UPDATE order_items SET deducted_qty = deducted_qty + ? WHERE id = ?')->execute([$take, $orderItemId]);
        $pdo->prepare('INSERT INTO order_batch_links (order_id, order_item_id, batch_id, quantity) VALUES (?, ?, ?, ?)')
            ->execute([$itemRow['order_id'], $orderItemId, $batchId, $take]);
        $pdo->prepare("UPDATE orders SET stock_state = 'deducted' WHERE id = ?")->execute([$itemRow['order_id']]);
    }
}
