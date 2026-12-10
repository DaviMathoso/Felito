<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use DomainException;
use PDO;
use Throwable;

final class OrderService
{
    public function create(int $userId, array $lines, array $meta): int
    {
        $pickupDate = (string) ($meta['pickup_date'] ?? '');
        $note = trim((string) ($meta['note'] ?? ''));
        $phone = trim((string) ($meta['phone'] ?? ''));
        $delivery = [
            'delivery_address' => trim((string) ($meta['delivery_address'] ?? '')),
            'delivery_district' => trim((string) ($meta['delivery_district'] ?? '')),
            'delivery_city' => trim((string) ($meta['delivery_city'] ?? '')),
            'delivery_complement' => trim((string) ($meta['delivery_complement'] ?? '')),
            'delivery_reference' => trim((string) ($meta['delivery_reference'] ?? '')),
        ];
        $validDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $pickupDate);
        if (!$validDate || $validDate->format('Y-m-d') !== $pickupDate || $pickupDate < date('Y-m-d')) {
            throw new DomainException('Escolha uma data de entrega válida, a partir de hoje.');
        }
        if ($note !== '' && mb_strlen($note) > 500) {
            throw new DomainException('A observação pode ter até 500 caracteres.');
        }
        if ($phone === '' || mb_strlen($phone) > 30 || !preg_match('/^[0-9+() .-]{8,30}$/', $phone)) {
            throw new DomainException('Confirme um telefone válido para a entrega.');
        }
        foreach (['delivery_address' => 180, 'delivery_district' => 80, 'delivery_city' => 80, 'delivery_complement' => 120, 'delivery_reference' => 180] as $field => $max) {
            if (mb_strlen($delivery[$field]) > $max) throw new DomainException('Revise os dados de entrega: um dos campos passou do limite.');
        }
        if (!empty($meta['require_delivery']) && ($delivery['delivery_address'] === '' || $delivery['delivery_district'] === '' || $delivery['delivery_city'] === '')) {
            throw new DomainException('Informe endereço, bairro e cidade da entrega.');
        }

        $need = [];
        foreach ($lines as $line) {
            $id = (int) ($line['product_id'] ?? 0);
            $quantity = (int) ($line['quantity'] ?? 0);
            if ($id < 1 || $quantity < 1 || $quantity > 99) continue;
            $kind = ($line['fulfillment'] ?? '') === 'preorder' ? 'preorder' : 'stock';
            $need[$id][$kind] = ($need[$id][$kind] ?? 0) + $quantity;
        }
        if (!$need) throw new DomainException('Adicione ao menos um sabor antes de finalizar.');
        ksort($need, SORT_NUMERIC);

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $items = [];
            $totalCents = 0;
            $hasStock = false;
            $hasPreorder = false;
            $lock = $pdo->prepare('SELECT id, name, size_label, price, stock_qty, is_active FROM products WHERE id = ? FOR UPDATE');
            foreach ($need as $productId => $kinds) {
                $lock->execute([$productId]);
                $product = $lock->fetch();
                if (!$product || !(int) $product['is_active']) {
                    throw new DomainException('Um produto do pedido não está mais disponível.');
                }
                $stockQty = (int) ($kinds['stock'] ?? 0);
                $preorderQty = (int) ($kinds['preorder'] ?? 0);
                if ($stockQty > 99 || $preorderQty > 99) throw new DomainException('Revise as quantidades e tente novamente.');
                if ($stockQty > 0 && (int) $product['stock_qty'] < $stockQty) {
                    throw new DomainException("Estoque insuficiente para {$product['name']}. Ajuste a quantidade ou peça sob encomenda.");
                }
                $priceCents = self::toCents((string) $product['price']);
                if ($stockQty > 0) {
                    $hasStock = true;
                    $totalCents += $priceCents * $stockQty;
                    $items[] = ['product' => $product, 'quantity' => $stockQty, 'fulfillment' => 'stock', 'price_cents' => $priceCents];
                }
                if ($preorderQty > 0) {
                    $hasPreorder = true;
                    $totalCents += $priceCents * $preorderQty;
                    $items[] = ['product' => $product, 'quantity' => $preorderQty, 'fulfillment' => 'preorder', 'price_cents' => $priceCents];
                }
            }
            if (!$items) throw new DomainException('Adicione ao menos um sabor antes de finalizar.');

            $fulfillment = $hasStock && $hasPreorder ? 'mixed' : ($hasPreorder ? 'preorder' : 'stock');
            $stockState = $hasStock ? 'deducted' : 'none';
            $leadDays = $hasPreorder ? 5 : 1;
            $insertOrder = $pdo->prepare(
                'INSERT INTO orders (user_id, status, fulfillment, stock_state, payment_status, lead_days, pickup_date, note, contact_phone, delivery_address, delivery_district, delivery_city, delivery_complement, delivery_reference, total, reserved_until)
                 VALUES (?, \'received\', ?, ?, \'pending\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY))'
            );
            $insertOrder->execute([
                $userId, $fulfillment, $stockState, $leadDays, $pickupDate, $note !== '' ? $note : null, $phone,
                $delivery['delivery_address'] !== '' ? $delivery['delivery_address'] : null,
                $delivery['delivery_district'] !== '' ? $delivery['delivery_district'] : null,
                $delivery['delivery_city'] !== '' ? $delivery['delivery_city'] : null,
                $delivery['delivery_complement'] !== '' ? $delivery['delivery_complement'] : null,
                $delivery['delivery_reference'] !== '' ? $delivery['delivery_reference'] : null,
                self::fromCents($totalCents),
            ]);
            $orderId = (int) $pdo->lastInsertId();
            $insertItem = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, size_label, quantity, fulfillment, deducted_qty, unit_price) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $updateStock = $pdo->prepare('UPDATE products SET stock_qty = stock_qty - ? WHERE id = ? AND stock_qty >= ?');
            $movement = $pdo->prepare("INSERT INTO stock_movements (product_id, order_id, movement_type, quantity_delta, reason) VALUES (?, ?, 'sale', ?, ?)");
            foreach ($items as $item) {
                $product = $item['product'];
                $quantity = $item['quantity'];
                $deducted = $item['fulfillment'] === 'stock' ? $quantity : 0;
                $insertItem->execute([$orderId, $product['id'], $product['name'], $product['size_label'], $quantity, $item['fulfillment'], $deducted, self::fromCents($item['price_cents'])]);
                if ($deducted > 0) {
                    $updateStock->execute([$deducted, $product['id'], $deducted]);
                    if ($updateStock->rowCount() !== 1) {
                        throw new DomainException("O estoque de {$product['name']} foi atualizado. Revise o pedido.");
                    }
                    $movement->execute([$product['id'], $orderId, -$deducted, "Venda do pedido #$orderId"]);
                }
            }
            $pdo->prepare('UPDATE users SET phone = ? WHERE id = ?')->execute([$phone, $userId]);
            $pdo->commit();
            return $orderId;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function setStatus(int $orderId, string $newStatus, int $adminId): void
    {
        if (!in_array($newStatus, \orderStatuses(), true)) {
            throw new DomainException('Essa situação não existe.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT status FROM orders WHERE id = ? FOR UPDATE');
            $find->execute([$orderId]);
            $order = $find->fetch();
            if (!$order) throw new DomainException('Pedido não encontrado.');
            if ($order['status'] === $newStatus) {
                $pdo->commit();
                return;
            }
            $closing = in_array($newStatus, ['cancelled', 'expired'], true);
            $reopen = in_array($order['status'], ['cancelled', 'expired'], true) && !$closing;
            if ($closing) $this->restockDeducted($pdo, $orderId, $adminId, $newStatus === 'expired' ? "Reserva expirada do pedido #$orderId" : "Cancelamento do pedido #$orderId");
            if ($reopen) $this->reholdStock($pdo, $orderId);
            $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$newStatus, $orderId]);
            if ($newStatus === 'delivered') $this->awardLoyaltyPoints($pdo, $orderId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    public function setPayment(int $orderId, string $paymentStatus): void
    {
        if (!in_array($paymentStatus, ['pending', 'paid'], true)) {
            throw new DomainException('Situação de pagamento inválida.');
        }
        $update = Database::pdo()->prepare('UPDATE orders SET payment_status = ? WHERE id = ?');
        $update->execute([$paymentStatus, $orderId]);
        if ($update->rowCount() < 1 && !$this->exists($orderId)) throw new DomainException('Pedido não encontrado.');
    }

    public function cancel(int $orderId, int $adminId): void
    {
        $this->setStatus($orderId, 'cancelled', $adminId);
    }

    public function expireDueReservations(): int
    {
        $pdo = Database::pdo();
        $due = $pdo->query("SELECT id FROM orders WHERE fulfillment = 'stock' AND status IN ('received','preparing','ready') AND reserved_until <= UTC_TIMESTAMP() ORDER BY id LIMIT 100")->fetchAll(PDO::FETCH_COLUMN);
        $expired = 0;
        foreach ($due as $id) {
            $pdo->beginTransaction();
            try {
                $find = $pdo->prepare('SELECT status, fulfillment FROM orders WHERE id = ? FOR UPDATE');
                $find->execute([(int) $id]);
                $order = $find->fetch();
                if (!$order || $order['fulfillment'] !== 'stock' || !in_array($order['status'], ['received', 'preparing', 'ready'], true)) {
                    $pdo->commit();
                    continue;
                }
                $this->restockDeducted($pdo, (int) $id, 0, "Reserva expirada do pedido #$id");
                $pdo->prepare("UPDATE orders SET status = 'expired' WHERE id = ?")->execute([(int) $id]);
                $pdo->commit();
                $expired++;
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
        return $expired;
    }

    private function exists(int $orderId): bool
    {
        $find = Database::pdo()->prepare('SELECT id FROM orders WHERE id = ?');
        $find->execute([$orderId]);
        return (bool) $find->fetch();
    }

    private function restockDeducted(PDO $pdo, int $orderId, int $adminId, string $reason): void
    {
        $items = $pdo->prepare('SELECT id, product_id, deducted_qty FROM order_items WHERE order_id = ? ORDER BY product_id, id FOR UPDATE');
        $items->execute([$orderId]);
        $restock = $pdo->prepare('UPDATE products SET stock_qty = stock_qty + ? WHERE id = ?');
        $movement = $pdo->prepare('INSERT INTO stock_movements (product_id, order_id, admin_user_id, movement_type, quantity_delta, reason) VALUES (?, ?, ?, \'return\', ?, ?)');
        $clear = $pdo->prepare('UPDATE order_items SET deducted_qty = 0 WHERE id = ?');
        foreach ($items->fetchAll() as $item) {
            $qty = (int) $item['deducted_qty'];
            if ($qty < 1) continue;
            $restock->execute([$qty, $item['product_id']]);
            $movement->execute([$item['product_id'], $orderId, $adminId > 0 ? $adminId : null, $qty, $reason]);
            $clear->execute([$item['id']]);
        }
        $pdo->prepare('UPDATE order_batch_links SET reversed_at = UTC_TIMESTAMP() WHERE order_id = ? AND reversed_at IS NULL')->execute([$orderId]);
        $pdo->prepare("UPDATE orders SET stock_state = 'returned' WHERE id = ?")->execute([$orderId]);
    }

    private function reholdStock(PDO $pdo, int $orderId): void
    {
        $items = $pdo->prepare("SELECT id, product_id, product_name, quantity FROM order_items WHERE order_id = ? AND fulfillment = 'stock' ORDER BY product_id, id FOR UPDATE");
        $items->execute([$orderId]);
        $rows = $items->fetchAll();
        if (!$rows) {
            $pdo->prepare("UPDATE orders SET stock_state = 'none' WHERE id = ?")->execute([$orderId]);
            return;
        }
        $lock = $pdo->prepare('SELECT stock_qty FROM products WHERE id = ? FOR UPDATE');
        $updateStock = $pdo->prepare('UPDATE products SET stock_qty = stock_qty - ? WHERE id = ? AND stock_qty >= ?');
        $movement = $pdo->prepare("INSERT INTO stock_movements (product_id, order_id, movement_type, quantity_delta, reason) VALUES (?, ?, 'sale', ?, ?)");
        $mark = $pdo->prepare('UPDATE order_items SET deducted_qty = ? WHERE id = ?');
        foreach ($rows as $item) {
            $lock->execute([$item['product_id']]);
            $product = $lock->fetch();
            $quantity = (int) $item['quantity'];
            if (!$product || (int) $product['stock_qty'] < $quantity) {
                throw new DomainException("Estoque insuficiente para reabrir {$item['product_name']}.");
            }
            $updateStock->execute([$quantity, $item['product_id'], $quantity]);
            if ($updateStock->rowCount() !== 1) throw new DomainException("Não foi possível reservar {$item['product_name']} de novo.");
            $movement->execute([$item['product_id'], $orderId, -$quantity, "Reabertura do pedido #$orderId"]);
            $mark->execute([$quantity, $item['id']]);
        }
        $pdo->prepare("UPDATE orders SET stock_state = 'deducted' WHERE id = ?")->execute([$orderId]);
    }

    private function awardLoyaltyPoints(PDO $pdo, int $orderId): void
    {
        $order = $pdo->prepare('SELECT user_id, total FROM orders WHERE id = ?');
        $order->execute([$orderId]);
        $row = $order->fetch();
        if (!$row) return;
        $rate = (float) ($pdo->query('SELECT points_per_real FROM loyalty_settings WHERE id = 1')->fetchColumn() ?: 1);
        $points = (int) floor((float) $row['total'] * $rate);
        if ($points < 1) return;
        $insert = $pdo->prepare('INSERT IGNORE INTO loyalty_movements (user_id, order_id, points_delta, reason) VALUES (?, ?, ?, ?)');
        $insert->execute([(int) $row['user_id'], $orderId, $points, "Pontos pelo pedido #$orderId finalizado"]);
    }

    public static function toCents(string $amount): int
    {
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $parts)) {
            throw new DomainException('Preço inválido no catálogo.');
        }
        return ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private static function fromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
