<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Services\OrderService;
use DomainException;

final class OrderController
{
    public function cart(): void
    {
        $cart = \normalizeCart();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $action = (string) ($_POST['action'] ?? 'update');
            $ajax = (string) ($_POST['ajax'] ?? '') === '1';
            if ($action === 'add') {
                $id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
                $kind = (($_POST['fulfillment'] ?? '') === 'preorder') ? 'preorder' : 'stock';
                $product = null;
                if ($id === false || $id < 1) $this->cartResult(false, 'Este sabor não está mais disponível.', $ajax, $cart);
                $find = Database::pdo()->prepare('SELECT id, name, stock_qty FROM products WHERE id = ? AND is_active = 1');
                $find->execute([$id]);
                $product = $find->fetch();
                $line = $cart[(int) $id] ?? ['stock' => 0, 'preorder' => 0];
                if (!$product) {
                    $this->cartResult(false, 'Este sabor não está mais disponível.', $ajax, $cart);
                } elseif ($kind === 'stock' && (int) $product['stock_qty'] < (int) $line['stock'] + 1) {
                    $this->cartResult(false, 'Não há mais unidades deste sabor em estoque. Você pode pedi-lo sob encomenda.', $ajax, $cart);
                } else {
                    $line[$kind] = min(99, (int) $line[$kind] + 1);
                    $cart[$id] = $line;
                    \saveCart($cart);
                    $this->cartResult(true, $product['name'] . ' foi adicionado ao carrinho.', $ajax, $cart, [
                        'product_id' => (int) $id,
                        'fulfillment' => $kind,
                        'quantity' => (int) $line[$kind],
                    ]);
                }
            } elseif ($action === 'remove') {
                $id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
                $kind = (($_POST['fulfillment'] ?? '') === 'preorder') ? 'preorder' : 'stock';
                if ($id !== false && isset($cart[$id])) {
                    $cart[$id][$kind] = 0;
                    if ($cart[$id]['stock'] < 1 && $cart[$id]['preorder'] < 1) unset($cart[$id]);
                }
                \saveCart($cart);
                \flash('success', 'Item removido do carrinho.');
            } elseif ($action === 'update') {
                $quantities = $_POST['items'] ?? [];
                if (is_array($quantities)) {
                    foreach ($quantities as $id => $kinds) {
                        if (!ctype_digit((string) $id) || !is_array($kinds)) continue;
                        $id = (int) $id;
                        $next = ['stock' => 0, 'preorder' => 0];
                        foreach (['stock', 'preorder'] as $kind) {
                            $quantity = $kinds[$kind] ?? null;
                            if ($quantity === null || filter_var($quantity, FILTER_VALIDATE_INT) === false) continue;
                            $quantity = (int) $quantity;
                            if ($quantity > 0) $next[$kind] = min(99, $quantity);
                        }
                        if ($next['stock'] > 0 || $next['preorder'] > 0) $cart[$id] = $next;
                        else unset($cart[$id]);
                    }
                }
                \saveCart($cart);
                \flash('success', 'Quantidades atualizadas.');
            }
            if ($action !== 'add') \redirect('/carrinho');
            \redirect('/');
        }

        $products = $this->productsFor($cart);
        \view('cart', ['products' => $products, 'cart' => $cart]);
    }

    public function checkout(): void
    {
        $user = \requireLogin();
        $cart = \normalizeCart();
        if (!$cart) {
            \flash('info', 'Seu carrinho está vazio. Escolha um sabor para começar.');
            \redirect('/');
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $meta = $this->deliveryInput();
            $meta['require_delivery'] = true;
            try {
                $orderId = (new OrderService())->create((int) $user['id'], \cartLines($cart), $meta);
                $_SESSION['user']['phone'] = $meta['phone'];
                unset($_SESSION['cart']);
                \redirect('/pedidos?novo=' . $orderId);
            } catch (DomainException $error) {
                \failForm('/checkout', $error->getMessage(), $meta);
            }
        }

        \view('checkout', [
            'products' => $this->productsFor($cart),
            'cart' => $cart,
            'user' => $user,
            'old' => \consumeOldInput(),
        ]);
    }

    public function index(): void
    {
        $user = \requireLogin();
        $stmt = Database::pdo()->prepare(
            'SELECT id, status, fulfillment, lead_days, pickup_date, note, total, created_at, reserved_until, payment_status,
                    delivery_address, delivery_district, delivery_city
             FROM orders WHERE user_id = ? ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([$user['id']]);
        $orders = $stmt->fetchAll();
        if ($orders) {
            $ids = array_column($orders, 'id');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $items = Database::pdo()->prepare("SELECT order_id, product_name, size_label, quantity, unit_price, fulfillment FROM order_items WHERE order_id IN ($placeholders) ORDER BY id");
            $items->execute($ids);
            $grouped = [];
            foreach ($items as $item) $grouped[$item['order_id']][] = $item;
            foreach ($orders as &$order) $order['items'] = $grouped[$order['id']] ?? [];
            unset($order);
        }
        \view('orders', ['orders' => $orders, 'newOrderId' => (int) ($_GET['novo'] ?? 0)]);
    }

    private function productsFor(array $cart): array
    {
        if (!$cart) return [];
        $ids = array_values(array_filter(array_map('intval', array_keys($cart)), static fn(int $id): bool => $id > 0));
        if (!$ids) return [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare("SELECT id, name, size_label, price, stock_qty, is_active FROM products WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        return $stmt->fetchAll();
    }

    private function deliveryInput(): array
    {
        return [
            'pickup_date' => trim((string) ($_POST['pickup_date'] ?? '')),
            'note' => trim((string) ($_POST['note'] ?? '')),
            'phone' => trim((string) ($_POST['phone'] ?? '')),
            'delivery_address' => trim((string) ($_POST['delivery_address'] ?? '')),
            'delivery_district' => trim((string) ($_POST['delivery_district'] ?? '')),
            'delivery_city' => trim((string) ($_POST['delivery_city'] ?? '')),
            'delivery_complement' => trim((string) ($_POST['delivery_complement'] ?? '')),
            'delivery_reference' => trim((string) ($_POST['delivery_reference'] ?? '')),
        ];
    }

    private function cartResult(bool $ok, string $message, bool $ajax, array $cart, array $extra = []): never
    {
        if ($ajax) {
            http_response_code($ok ? 200 : 422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $ok, 'message' => $message, 'cart_count' => \cartItemCount($cart)] + $extra, JSON_UNESCAPED_UNICODE);
            exit;
        }
        \flash($ok ? 'success' : 'error', $message);
        \redirect('/');
    }
}
