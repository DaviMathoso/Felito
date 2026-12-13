<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Services\OrderService;
use DomainException;

final class OrderController
{
    /** Adiciona sem sair do catálogo. Responde JSON para o JavaScript e volta à página de origem sem ele. */
    public function add(): void
    {
        \verifyCsrf();
        $json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $mode = ($_POST['mode'] ?? '') === 'encomenda' ? 'encomenda' : 'estoque';
        $flavorId = (int) ($_POST['flavor_id'] ?? 0);
        $sizeId = (int) ($_POST['size_id'] ?? 0);
        $qty = filter_var($_POST['qty'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]) ?: 1;

        $cart = $_SESSION['cart'] ?? [];
        $key = \cartKey($mode, $flavorId, $sizeId);
        $wanted = min(OrderService::MAX_QTY, (int) ($cart[$key] ?? 0) + $qty);
        $result = ['ok' => true, 'message' => ''];
        try {
            $probe = (new OrderService())->priceCart([['mode' => $mode, 'flavor_id' => $flavorId, 'size_id' => $sizeId, 'qty' => $wanted]], false);
            $line = $probe['lines'][0] ?? null;
            if (!$line) throw new DomainException('Este item não está mais disponível.');
            if ($mode === 'estoque' && $probe['problems']) {
                $cap = (int) ($line['max'] ?? 0);
                if ($cap < 1) throw new DomainException($line['flavor_name'] . ' ' . $line['size_name'] . ' esgotou.');
                $wanted = $cap;
                $result['message'] = 'Só temos ' . $cap . ' unidade(s) de ' . $line['flavor_name'] . ' ' . $line['size_name'] . '.';
            } else {
                $result['message'] = $line['flavor_name'] . ' ' . $line['size_name'] . ' adicionado ao carrinho.';
            }
            $cart[$key] = $wanted;
            $_SESSION['cart'] = $cart;
            $result += ['line_qty' => $wanted, 'key' => $key];
        } catch (DomainException $error) {
            $result = ['ok' => false, 'message' => $error->getMessage()];
        }
        $result['count'] = array_sum(array_map('intval', $_SESSION['cart'] ?? []));
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            exit;
        }
        \flash($result['ok'] ? 'success' : 'error', $result['message']);
        $back = (string) ($_POST['back'] ?? '/');
        \redirect(str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : '/');
    }

    public function cart(): void
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $cart = $_SESSION['cart'] ?? [];
            $action = (string) ($_POST['action'] ?? 'update');
            if ($action === 'remove') {
                unset($cart[(string) ($_POST['key'] ?? '')]);
                \flash('success', 'Item removido do carrinho.');
            } elseif ($action === 'update') {
                foreach ((array) ($_POST['items'] ?? []) as $key => $quantity) {
                    if (!isset($cart[(string) $key]) || filter_var($quantity, FILTER_VALIDATE_INT) === false) continue;
                    if ((int) $quantity < 1) unset($cart[(string) $key]);
                    else $cart[(string) $key] = min(OrderService::MAX_QTY, (int) $quantity);
                }
                \flash('success', 'Quantidades atualizadas.');
            }
            $_SESSION['cart'] = $cart;
            \redirect('/carrinho');
        }
        $service = new OrderService();
        $items = \cartItems();
        $priced = $service->priceCart($items, false);
        $deadline = $service->deadlines($priced['has_stock'], $priced['has_preorder']);
        $keys = [];
        foreach ($items as $item) $keys[$item['mode'] . $item['flavor_id'] . '|' . $item['size_id']] = $item['key'];
        \view('cart', ['priced' => $priced, 'deadline' => $deadline, 'keys' => $keys]);
    }

    public function checkout(): void
    {
        $user = \requireLogin();
        $items = \cartItems();
        if (!$items) {
            \flash('info', 'Seu carrinho está vazio. Escolha um sabor para começar.');
            \redirect('/');
        }
        $service = new OrderService();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $date = trim((string) ($_POST['pickup_date'] ?? ''));
            $note = trim((string) ($_POST['note'] ?? ''));
            $meta = [
                'phone' => trim((string) ($_POST['phone'] ?? '')),
                'delivery_method' => ($_POST['delivery_method'] ?? '') === 'entrega' ? 'entrega' : 'retirada',
                'delivery_address' => trim((string) ($_POST['delivery_address'] ?? '')),
                'delivery_notes' => mb_substr(trim((string) ($_POST['delivery_notes'] ?? '')), 0, 255),
            ];
            $old = ['pickup_date' => $date, 'note' => $note] + $meta;
            $validDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$validDate || $validDate->format('Y-m-d') !== $date) \failForm('/checkout', 'Escolha uma data válida.', $old);
            if (mb_strlen($note) > 500) \failForm('/checkout', 'A observação pode ter até 500 caracteres.', $old);
            if (($_POST['confirm_contact'] ?? '') !== '1') \failForm('/checkout', 'Confirme que o telefone está correto para entrarmos em contato.', $old);
            if (mb_strlen($meta['delivery_address']) > 255) \failForm('/checkout', 'O endereço pode ter até 255 caracteres.', $old);
            try {
                $orderId = $service->create((int) $user['id'], $items, $date, $note, $meta);
                $_SESSION['user']['phone'] = $meta['phone'];
                unset($_SESSION['cart']);
                \redirect('/pedidos?novo=' . $orderId);
            } catch (DomainException $error) {
                \flash('error', $error->getMessage());
                \redirect('/carrinho');
            }
        }
        $priced = $service->priceCart($items, false);
        $deadline = $service->deadlines($priced['has_stock'], $priced['has_preorder']);
        $saved = Database::pdo()->prepare('SELECT phone, address FROM ctl_clients WHERE user_id = ?');
        $saved->execute([$user['id']]);
        $client = $saved->fetch() ?: ['phone' => '', 'address' => ''];
        \view('checkout', ['priced' => $priced, 'deadline' => $deadline, 'old' => \consumeOldInput(),
                           'phone' => (string) ($user['phone'] ?? $client['phone']), 'savedAddress' => (string) $client['address']]);
    }

    public function index(): void
    {
        $user = \requireLogin();
        $stmt = Database::pdo()->prepare(
            'SELECT w.id, w.status, w.pickup_date, w.note, w.total, w.created_at, w.reserved_until, o.order_no, o.delivery_method, o.delivery_address
             FROM orders w LEFT JOIN ctl_orders o ON o.online_order_id = w.id WHERE w.user_id = ? ORDER BY w.created_at DESC, w.id DESC'
        );
        $stmt->execute([$user['id']]);
        $orders = $stmt->fetchAll();
        if ($orders) {
            $ids = array_column($orders, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $items = Database::pdo()->prepare("SELECT order_id, product_name, size_label, order_mode, quantity, unit_price FROM order_items WHERE order_id IN ($placeholders) ORDER BY id");
            $items->execute($ids);
            $grouped = [];
            foreach ($items as $item) $grouped[$item['order_id']][] = $item;
            foreach ($orders as &$order) $order['items'] = $grouped[$order['id']] ?? [];
            unset($order);
        }
        \view('orders', ['orders' => $orders, 'newOrderId' => (int) ($_GET['novo'] ?? 0)]);
    }
}
