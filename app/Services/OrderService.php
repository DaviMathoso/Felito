<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\BusinessDays;
use App\Core\Database;
use App\Core\Transaction;
use DateTimeImmutable;
use DomainException;
use PDO;

/**
 * Pedido da loja online. O cabeçalho "orders/order_items" alimenta "Meus pedidos", pontos e privacidade;
 * a venda de verdade (estoque, status, pagamento, lote) vive em ctl_orders/ctl_sales, criada na mesma transação.
 */
final class OrderService
{
    public const MAX_QTY = 99;

    /** Prazos em dias úteis e menor data possível para cada modalidade presente no carrinho. */
    public function deadlines(bool $hasStock, bool $hasPreorder, ?DateTimeImmutable $today = null): array
    {
        $settings = new SettingsService();
        $holidays = BusinessDays::parseHolidays($settings->get('holidays', ''));
        $today ??= new DateTimeImmutable('today');
        $stockDays = max(0, (int) $settings->get('lead_days_stock', '1'));
        $preDays = max(0, (int) $settings->get('lead_days_preorder', '5'));
        $stockDate = BusinessDays::add($today, $stockDays, $holidays);
        $preDate = BusinessDays::add($today, $preDays, $holidays);
        $min = $stockDate;
        if ($hasPreorder && (!$hasStock || $preDate > $stockDate)) $min = $preDate;
        if (!$hasStock && !$hasPreorder) $min = $stockDate;
        return [
            'stock_days' => $stockDays, 'preorder_days' => $preDays,
            'stock_date' => $stockDate->format('Y-m-d'), 'preorder_date' => $preDate->format('Y-m-d'),
            'min_date' => $min->format('Y-m-d'),
        ];
    }

    /**
     * Valida o carrinho contra o catálogo e o estoque reais. Com $strict=false não lança erro: devolve os avisos em "problems"
     * (usado para mostrar o carrinho); com $strict=true (checkout) o primeiro problema interrompe o pedido.
     * @param list<array{mode:string,flavor_id:int,size_id:int,qty:int}> $cart
     * @return array{lines:list<array>,total_cents:int,has_stock:bool,has_preorder:bool,problems:list<string>}
     */
    public function priceCart(array $cart, bool $strict = true): array
    {
        $catalog = new CatalogoService();
        $stock = new InventoryService();
        $locations = $catalog->onlineLocationIds();
        $prices = $catalog->priceMap($locations[0]);
        $settings = new SettingsService();
        $flavors = [];
        foreach ($catalog->flavors(true) as $flavor) $flavors[(int) $flavor['id']] = $flavor;
        $sizes = [];
        foreach ($catalog->sizes(true) as $size) $sizes[(int) $size['id']] = $size;

        $problems = [];
        $problem = static function (string $message) use ($strict, &$problems): void {
            if ($strict) throw new DomainException($message);
            $problems[] = $message;
        };
        $lines = [];
        $total = 0;
        $preorderUnits = ['tradicional' => 0, 'zero_lactose' => 0];
        foreach ($cart as $item) {
            $f = (int) $item['flavor_id'];
            $z = (int) $item['size_id'];
            $qty = (int) $item['qty'];
            $mode = $item['mode'] === 'encomenda' ? 'encomenda' : 'estoque';
            if ($qty < 1 || $qty > self::MAX_QTY) {
                $problem('Revise as quantidades do carrinho e tente novamente.');
                continue;
            }
            if (!isset($flavors[$f], $sizes[$z]) || !isset($prices[$f . '|' . $z])) {
                $problem('Um item do carrinho não está mais disponível. Revise seu carrinho.');
                continue;
            }
            $label = $flavors[$f]['name'] . ' ' . $sizes[$z]['name'];
            $locationId = $locations[0];
            $max = null;
            if ($mode === 'estoque') {
                $locationId = 0;
                $best = 0;
                foreach ($locations as $candidate) {
                    $have = $stock->available($candidate, $f, $z, $strict);
                    $best = max($best, $have);
                    if ($locationId === 0 && $have >= $qty) $locationId = $candidate;
                }
                $max = $best;
                if ($locationId === 0) {
                    $problem("Estoque insuficiente para $label (disponível: $best). Ajuste a quantidade e tente novamente.");
                    $locationId = $locations[0];
                }
            } else {
                if ((int) $flavors[$f]['allow_preorder'] !== 1 || ($sizes[$z]['line'] === 'zero_lactose' && (int) $flavors[$f]['lactose_free_ok'] !== 1)) {
                    $problem("$label não está disponível sob encomenda.");
                    continue;
                }
                $preorderUnits[$sizes[$z]['line']] += $qty;
            }
            $cents = self::toCents(number_format($prices[$f . '|' . $z], 2, '.', ''));
            $total += $cents * $qty;
            $lines[] = ['mode' => $mode, 'flavor_id' => $f, 'size_id' => $z, 'qty' => $qty, 'location_id' => $locationId, 'max' => $max,
                        'price_cents' => $cents, 'flavor_name' => $flavors[$f]['name'], 'size_name' => $sizes[$z]['name'], 'line' => $sizes[$z]['line']];
        }
        if (!$lines && $strict) throw new DomainException('Adicione ao menos um sabor antes de finalizar.');
        foreach (['tradicional' => 'Tradicional', 'zero_lactose' => 'Zero Lactose'] as $line => $name) {
            $min = max(1, (int) $settings->get('min_order_' . $line, '1'));
            if ($preorderUnits[$line] > 0 && $preorderUnits[$line] < $min) {
                $problem("O pedido mínimo para encomendas $name é de $min unidade(s). Você tem {$preorderUnits[$line]}.");
            }
        }
        return ['lines' => $lines, 'total_cents' => $total, 'problems' => $problems,
                'has_stock' => (bool) array_filter($lines, static fn($l) => $l['mode'] === 'estoque'),
                'has_preorder' => (bool) array_filter($lines, static fn($l) => $l['mode'] === 'encomenda')];
    }

    /**
     * @param array{phone:string,delivery_method:string,delivery_address:string,delivery_notes:string} $meta
     * @return int id em orders
     */
    public function create(int $userId, array $cart, string $pickupDate, ?string $note, array $meta): int
    {
        return (int) Transaction::run(function () use ($userId, $cart, $pickupDate, $note, $meta): int {
            $pdo = Database::pdo();
            $user = $pdo->prepare('SELECT name, email, phone FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$userId]);
            $account = $user->fetch() ?: throw new DomainException('Sessão inválida. Entre novamente.');

            $priced = $this->priceCart($cart);
            $deadline = $this->deadlines($priced['has_stock'], $priced['has_preorder']);
            if ($pickupDate < $deadline['min_date']) {
                throw new DomainException('A data escolhida é anterior ao prazo. Escolha a partir de ' . date('d/m/Y', strtotime($deadline['min_date'])) . '.');
            }
            $phone = trim($meta['phone']);
            if (!preg_match('/^[0-9+() .-]{8,30}$/', $phone)) throw new DomainException('Confirme um telefone válido para contato.');
            $method = $meta['delivery_method'] === 'entrega' ? 'entrega' : 'retirada';
            $address = trim($meta['delivery_address']);
            if ($method === 'entrega' && mb_strlen($address) < 8) throw new DomainException('Informe o endereço completo para a entrega.');

            $reserve = $priced['has_preorder'] ? 'INTERVAL 365 DAY' : 'INTERVAL 5 DAY';
            $pdo->prepare("INSERT INTO orders (user_id, status, pickup_date, note, total, reserved_until) VALUES (?, 'received', ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), $reserve))")
                ->execute([$userId, $pickupDate, $note ?: null, self::fromCents($priced['total_cents'])]);
            $orderId = (int) $pdo->lastInsertId();
            $item = $pdo->prepare('INSERT INTO order_items (order_id, product_id, flavor_id, size_id, order_mode, product_name, size_label, quantity, unit_price) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($priced['lines'] as $line) {
                $item->execute([$orderId, $line['flavor_id'], $line['size_id'], $line['mode'], $line['flavor_name'], $line['size_name'], $line['qty'], self::fromCents($line['price_cents'])]);
            }

            if ($phone !== (string) $account['phone']) $pdo->prepare('UPDATE users SET phone = ? WHERE id = ?')->execute([$phone, $userId]);
            $clientId = (new ClienteService())->findOrCreateForUser($userId, (string) $account['name'], $phone, (string) $account['email']);
            if ($method === 'entrega') $pdo->prepare("UPDATE ctl_clients SET address = ? WHERE id = ?")->execute([mb_substr($address, 0, 255), $clientId]);

            (new VendaService())->createOrder([
                'channel' => 'loja', 'client_id' => $clientId, 'location_id' => $priced['lines'][0]['location_id'], 'sale_date' => date('Y-m-d'),
                'pickup_date' => $pickupDate, 'contact_phone' => $phone, 'delivery_method' => $method, 'delivery_address' => $address,
                'delivery_notes' => $meta['delivery_notes'], 'note' => (string) $note, 'online_order_id' => $orderId,
                'lines' => array_map(static fn($l) => ['flavor_id' => $l['flavor_id'], 'size_id' => $l['size_id'], 'qty' => $l['qty'],
                                                        'order_mode' => $l['mode'], 'location_id' => $l['location_id'], 'status' => 'a_fazer'], $priced['lines']),
            ], $userId);
            return $orderId;
        });
    }

    /** Espelha o andamento das linhas de venda no pedido online (usado por Meus pedidos e pelos pontos). */
    public function syncFromSales(int $orderNo): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT o.online_order_id, w.status AS current FROM ctl_orders o JOIN orders w ON w.id = o.online_order_id WHERE o.order_no = ?');
        $stmt->execute([$orderNo]);
        $order = $stmt->fetch();
        if (!$order) return;
        $lines = $pdo->prepare('SELECT status FROM ctl_sales WHERE order_no = ?');
        $lines->execute([$orderNo]);
        $statuses = array_values(array_filter($lines->fetchAll(PDO::FETCH_COLUMN), static fn($s) => $s !== 'cancelado'));
        $done = ['entregue', 'pago', 'resgate'];
        if (!$statuses) $new = $order['current'] === 'expired' ? 'expired' : 'cancelled';
        elseif (!array_diff($statuses, $done)) $new = 'delivered';
        elseif (!in_array('a_fazer', $statuses, true) && in_array('a_entregar', $statuses, true)) $new = 'ready';
        elseif (array_intersect($statuses, $done)) $new = 'preparing';
        else $new = 'received';
        if ($new === $order['current']) return;
        $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$new, $order['online_order_id']]);
        if ($new === 'delivered') $this->awardLoyaltyPoints($pdo, (int) $order['online_order_id']);
    }

    /** Cancelamento do pedido online pelo gestor: devolve o estoque pelo controle e preserva o histórico. */
    public function cancel(int $orderId, int $adminId): void
    {
        $pdo = Database::pdo();
        $no = $pdo->prepare('SELECT order_no FROM ctl_orders WHERE online_order_id = ?');
        $no->execute([$orderId]);
        $orderNo = $no->fetchColumn();
        if ($orderNo === false) throw new DomainException('Pedido não encontrado.');
        (new VendaService())->cancelOrder((int) $orderNo, $adminId);
    }

    /** Libera reservas de pedidos de pronta entrega não retirados no prazo. Encomendas nunca expiram sozinhas. */
    public function expireDueReservations(): int
    {
        $pdo = Database::pdo();
        $due = $pdo->query(
            "SELECT w.id, o.order_no FROM orders w JOIN ctl_orders o ON o.online_order_id = w.id
             WHERE w.status IN ('received','preparing','ready') AND w.reserved_until <= UTC_TIMESTAMP()
               AND NOT EXISTS (SELECT 1 FROM order_items i WHERE i.order_id = w.id AND i.order_mode = 'encomenda')
               AND NOT EXISTS (SELECT 1 FROM ctl_sales s WHERE s.order_no = o.order_no AND (s.paid = 1 OR s.status IN ('entregue', 'pago')))
             ORDER BY w.id LIMIT 100"
        )->fetchAll();
        $sales = new VendaService();
        $expired = 0;
        foreach ($due as $row) {
            Transaction::run(function () use ($pdo, $sales, $row): void {
                $sales->cancelOrder((int) $row['order_no'], 0);
                $pdo->prepare("UPDATE orders SET status = 'expired' WHERE id = ?")->execute([(int) $row['id']]);
            });
            $expired++;
        }
        return $expired;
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
        $insert->execute([(int) $row['user_id'], $orderId, $points, "Pontos pelo pedido #$orderId entregue"]);
    }

    public static function toCents(string $amount): int
    {
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $parts)) {
            throw new DomainException('Preço inválido no catálogo.');
        }
        return ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function fromCents(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
