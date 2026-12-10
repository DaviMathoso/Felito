<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Services\OrderService;
use App\Services\StockService;
use DomainException;
use PDOException;

final class AdminController
{
    public function dashboard(): void
    {
        $admin = \requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $id = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
            $action = (string) ($_POST['action'] ?? '');
            try {
                if (!$id || $id < 1) throw new DomainException('Pedido inválido.');
                $service = new OrderService();
                if ($action === 'cancel') $service->setStatus((int) $id, 'cancelled', (int) $admin['id']);
                elseif ($action === 'status') $service->setStatus((int) $id, (string) ($_POST['status'] ?? ''), (int) $admin['id']);
                else throw new DomainException('Ação inválida.');
                \flash('success', $action === 'cancel' ? "Pedido #$id cancelado e estoque devolvido." : "Situação do pedido #$id atualizada.");
            } catch (DomainException $error) {
                \flash('error', $error->getMessage());
            }
            \redirect('/gestor' . (!empty($_POST['filter']) ? '?status=' . rawurlencode((string) $_POST['filter']) : ''));
        }

        $filter = (string) ($_GET['status'] ?? '');
        if (!in_array($filter, \orderStatuses(), true)) $filter = '';
        $orders = $this->loadOrders($filter);
        $stats = Database::pdo()->query(
            "SELECT COUNT(*) AS total,
                    SUM(status = 'received') AS received,
                    SUM(status IN ('received', 'preparing', 'ready')) AS active,
                    SUM(status = 'ready') AS ready,
                    SUM(payment_status = 'pending' AND status NOT IN ('cancelled', 'expired')) AS receivable,
                    SUM(status = 'expired' AND created_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY) AS expired_30d
             FROM orders"
        )->fetch();
        $attention = [
            'lowStock' => (int) Database::pdo()->query('SELECT COUNT(*) FROM products WHERE is_active = 1 AND stock_qty <= min_stock')->fetchColumn(),
            'expiringReservations' => (int) Database::pdo()->query("SELECT COUNT(*) FROM orders WHERE fulfillment = 'stock' AND status IN ('received','preparing','ready') AND reserved_until > UTC_TIMESTAMP() AND reserved_until <= UTC_TIMESTAMP() + INTERVAL 24 HOUR")->fetchColumn(),
            'privacyRequests' => (int) Database::pdo()->query("SELECT COUNT(*) FROM privacy_requests WHERE status = 'open'")->fetchColumn(),
            'redemptions' => (int) Database::pdo()->query("SELECT COUNT(*) FROM loyalty_redemptions WHERE status = 'pending'")->fetchColumn(),
        ];
        \view('admin_orders', ['orders' => $orders, 'filter' => $filter, 'stats' => $stats, 'attention' => $attention]);
    }

    public function order(): void
    {
        $admin = \requireAdmin();
        $id = filter_var($_GET['id'] ?? $_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            \flash('error', 'Pedido inválido.');
            \redirect('/gestor');
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $action = (string) ($_POST['action'] ?? '');
            try {
                if ($action === 'status') (new OrderService())->setStatus((int) $id, (string) ($_POST['status'] ?? ''), (int) $admin['id']);
                elseif ($action === 'payment') (new OrderService())->setPayment((int) $id, (string) ($_POST['payment_status'] ?? ''));
                elseif ($action === 'link') {
                    $batchId = filter_var($_POST['batch_id'] ?? null, FILTER_VALIDATE_INT);
                    $itemId = filter_var($_POST['order_item_id'] ?? null, FILTER_VALIDATE_INT);
                    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
                    if (!$batchId || !$itemId || $quantity === false) throw new DomainException('Escolha o lote, o item e a quantidade.');
                    (new StockService())->linkBatch((int) $batchId, (int) $itemId, (int) $quantity, (int) $admin['id']);
                } else {
                    throw new DomainException('Ação inválida.');
                }
                \flash('success', 'Pedido atualizado.');
            } catch (DomainException $error) {
                \flash('error', $error->getMessage());
            }
            \redirect('/gestor/pedido?id=' . (int) $id);
        }

        $orders = $this->loadOrders('', (int) $id);
        if (!$orders) {
            \flash('error', 'Pedido não encontrado.');
            \redirect('/gestor');
        }
        $stock = new StockService();
        \view('admin_order', [
            'order' => $orders[0],
            'batches' => $stock->openBatches(),
            'pix' => trim((string) \config('app.pix_key')),
        ]);
    }

    public function createOrder(): void
    {
        $admin = \requireAdmin();
        $pdo = Database::pdo();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $old = $_POST;
            try {
                $userId = $this->resolveCustomer($pdo);
                $lines = [];
                $products = $_POST['product_id'] ?? [];
                $quantities = $_POST['quantity'] ?? [];
                $kinds = $_POST['fulfillment'] ?? [];
                if (is_array($products)) {
                    foreach ($products as $index => $productId) {
                        $lines[] = [
                            'product_id' => $productId,
                            'quantity' => $quantities[$index] ?? 0,
                            'fulfillment' => $kinds[$index] ?? 'stock',
                        ];
                    }
                }
                $meta = [
                    'pickup_date' => trim((string) ($_POST['pickup_date'] ?? '')),
                    'note' => trim((string) ($_POST['note'] ?? '')),
                    'phone' => trim((string) ($_POST['phone'] ?? '')),
                    'delivery_address' => trim((string) ($_POST['delivery_address'] ?? '')),
                    'delivery_district' => trim((string) ($_POST['delivery_district'] ?? '')),
                    'delivery_city' => trim((string) ($_POST['delivery_city'] ?? '')),
                    'delivery_complement' => trim((string) ($_POST['delivery_complement'] ?? '')),
                    'delivery_reference' => trim((string) ($_POST['delivery_reference'] ?? '')),
                    'require_delivery' => false,
                ];
                $orderId = (new OrderService())->create($userId, $lines, $meta);
                \flash('success', "Pedido #$orderId lançado. Itens de estoque já deram baixa; encomendas ficam em espera.");
                \redirect('/gestor/pedido?id=' . $orderId);
            } catch (DomainException $error) {
                \failForm('/gestor/novo', $error->getMessage(), is_array($old) ? $old : []);
            }
        }
        $customers = $pdo->query("SELECT id, name, email, phone FROM users WHERE role = 'customer' ORDER BY name")->fetchAll();
        $products = $pdo->query('SELECT id, name, size_label, price, stock_qty FROM products WHERE is_active = 1 ORDER BY name, size_label')->fetchAll();
        \view('admin_order_new', ['customers' => $customers, 'products' => $products, 'old' => \consumeOldInput()]);
    }

    public function customers(): void
    {
        \requireAdmin();
        $customers = Database::pdo()->query(
            "SELECT u.id, u.name, u.email, u.phone, u.created_at,
                    COUNT(o.id) AS orders_count,
                    COALESCE(SUM(CASE WHEN o.status NOT IN ('cancelled', 'expired') THEN o.total ELSE 0 END), 0) AS spent,
                    COALESCE((SELECT SUM(m.points_delta) FROM loyalty_movements m WHERE m.user_id = u.id), 0) AS points
             FROM users u
             LEFT JOIN orders o ON o.user_id = u.id
             WHERE u.role = 'customer'
             GROUP BY u.id, u.name, u.email, u.phone, u.created_at
             ORDER BY spent DESC, u.name"
        )->fetchAll();
        \view('admin_customers', ['customers' => $customers]);
    }

    public function receivables(): void
    {
        $admin = \requireAdmin();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $id = filter_var($_POST['order_id'] ?? null, FILTER_VALIDATE_INT);
            try {
                if (!$id || $id < 1) throw new DomainException('Pedido inválido.');
                (new OrderService())->setPayment((int) $id, (string) ($_POST['payment_status'] ?? 'paid'));
                \flash('success', "Cobrança do pedido #$id atualizada.");
            } catch (DomainException $error) {
                \flash('error', $error->getMessage());
            }
            \redirect('/gestor/receber');
        }
        $rows = Database::pdo()->query(
            "SELECT o.id, o.total, o.status, o.fulfillment, o.created_at, o.payment_status, o.contact_phone,
                    u.name AS customer_name, u.email AS customer_email, u.phone AS customer_phone
             FROM orders o JOIN users u ON u.id = o.user_id
             WHERE o.payment_status = 'pending' AND o.status NOT IN ('cancelled', 'expired')
             ORDER BY u.name, o.id"
        )->fetchAll();
        $total = 0.0;
        $byCustomer = [];
        foreach ($rows as $row) {
            $total += (float) $row['total'];
            $name = $row['customer_name'];
            $byCustomer[$name] = ($byCustomer[$name] ?? 0) + (float) $row['total'];
        }
        \view('admin_receivables', ['rows' => $rows, 'total' => $total, 'byCustomer' => $byCustomer, 'admin' => $admin]);
    }

    public function products(): void
    {
        \requireAdmin();
        $pdo = Database::pdo();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $action = (string) ($_POST['action'] ?? 'save');
            if ($action === 'deactivate') {
                $id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$id || $id < 1) \failForm('/gestor/produtos', 'Produto inválido.');
                $pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$id]);
                \flash('success', 'Produto ocultado do catálogo; o histórico foi preservado.');
                \redirect('/gestor/produtos');
            }
            $id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
            $productId = ($id && $id > 0) ? (int) $id : null;
            try {
                $saved = (new \App\Services\ProductService())->save($_POST, (int) \currentUser()['id'], $productId);
                \flash('success', $productId ? 'Produto atualizado.' : 'Produto cadastrado.');
                \redirect('/gestor/produtos?editar=' . $saved);
            } catch (DomainException $error) {
                \failForm($productId ? '/gestor/produtos?editar=' . $productId : '/gestor/produtos', $error->getMessage());
            }
        }

        $editing = filter_var($_GET['editar'] ?? null, FILTER_VALIDATE_INT);
        $product = null;
        if ($editing && $editing > 0) {
            $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ?');
            $stmt->execute([$editing]);
            $product = $stmt->fetch() ?: null;
        }
        $products = $pdo->query('SELECT id, name, image_path, size_label, price, stock_qty, min_stock, is_active, is_featured FROM products ORDER BY is_active DESC, name')->fetchAll();
        \view('admin_products', ['products' => $products, 'product' => $product]);
    }

    public function stock(): void
    {
        $admin = \requireAdmin();
        $pdo = Database::pdo();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $action = (string) ($_POST['action'] ?? 'produce');
            try {
                if ($action === 'close_month') {
                    (new StockService())->closeMonth((string) ($_POST['year_month'] ?? ''));
                    \flash('success', 'Fechamento mensal registrado para todos os produtos.');
                } elseif ($action === 'adjust') {
                    $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
                    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
                    if (!$productId || $productId < 1 || $quantity === false) throw new DomainException('Informe um produto e uma quantidade válida.');
                    (new StockService())->change((int) $productId, (string) ($_POST['mode'] ?? ''), (int) $quantity, (string) ($_POST['reason'] ?? ''), (int) $admin['id']);
                    \flash('success', 'Estoque atualizado e movimentação registrada.');
                } else {
                    $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
                    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
                    $orderItemId = filter_var($_POST['order_item_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$productId || $quantity === false) throw new DomainException('Informe o sabor e a quantidade.');
                    (new StockService())->registerProduction(
                        (string) ($_POST['batch_no'] ?? ''),
                        (int) $productId,
                        (int) $quantity,
                        (string) ($_POST['produced_on'] ?? ''),
                        (string) ($_POST['production_cost'] ?? ''),
                        (int) $admin['id'],
                        ($orderItemId && $orderItemId > 0) ? (int) $orderItemId : null
                    );
                    \flash('success', 'Lote registrado. O estoque entrou e, se havia encomenda vinculada, a baixa foi feita agora.');
                }
            } catch (DomainException $error) {
                \flash('error', $error->getMessage());
            }
            \redirect('/gestor/estoque');
        }
        $products = $pdo->query('SELECT id, name, size_label, stock_qty, price, min_stock, is_active FROM products ORDER BY name, size_label')->fetchAll();
        $movements = $pdo->query(
            'SELECT sm.id, sm.movement_type, sm.quantity_delta, sm.reason, sm.created_at,
                    p.name AS product_name, u.name AS admin_name, sm.order_id
             FROM stock_movements sm JOIN products p ON p.id = sm.product_id
             LEFT JOIN users u ON u.id = sm.admin_user_id
             ORDER BY sm.created_at DESC, sm.id DESC LIMIT 60'
        )->fetchAll();
        $stock = new StockService();
        $values = $stock->stockValue();
        \view('admin_stock', [
            'products' => $products,
            'movements' => $movements,
            'lowStock' => $stock->lowStock(),
            'alerts' => $stock->activeAlerts(),
            'closures' => $stock->monthlyClosures(),
            'stockRows' => $values['rows'],
            'stockTotal' => $values['total'],
            'trace' => $stock->traceability(),
            'waiting' => $stock->waitingPreorders(),
        ]);
    }

    private function loadOrders(string $filter, int $onlyId = 0): array
    {
        $sql = 'SELECT o.id, o.status, o.fulfillment, o.stock_state, o.payment_status, o.lead_days, o.pickup_date, o.note, o.total, o.created_at, o.reserved_until,
                       o.contact_phone, o.delivery_address, o.delivery_district, o.delivery_city, o.delivery_complement, o.delivery_reference,
                       u.name AS customer_name, u.email AS customer_email, u.phone AS customer_phone
                FROM orders o JOIN users u ON u.id = o.user_id';
        $params = [];
        if ($onlyId > 0) {
            $sql .= ' WHERE o.id = ?';
            $params[] = $onlyId;
        } elseif ($filter !== '') {
            $sql .= ' WHERE o.status = ?';
            $params[] = $filter;
        }
        $sql .= ' ORDER BY o.created_at DESC, o.id DESC LIMIT 100';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();
        if (!$orders) return [];
        $ids = array_column($orders, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $items = Database::pdo()->prepare("SELECT id, order_id, product_id, product_name, size_label, quantity, unit_price, fulfillment, deducted_qty FROM order_items WHERE order_id IN ($placeholders) ORDER BY id");
        $items->execute($ids);
        $grouped = [];
        foreach ($items as $item) $grouped[$item['order_id']][] = $item;
        foreach ($orders as &$order) $order['items'] = $grouped[$order['id']] ?? [];
        unset($order);
        return $orders;
    }

    private function resolveCustomer(\PDO $pdo): int
    {
        $choice = (string) ($_POST['customer_id'] ?? '');
        $phone = trim((string) ($_POST['phone'] ?? ''));
        if ($choice !== '' && $choice !== 'new') {
            $id = filter_var($choice, FILTER_VALIDATE_INT);
            if (!$id || $id < 1) throw new DomainException('Selecione o cliente.');
            $find = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'customer'");
            $find->execute([$id]);
            if (!$find->fetch()) throw new DomainException('Cliente não encontrado.');
            if ($phone !== '') $pdo->prepare('UPDATE users SET phone = ? WHERE id = ?')->execute([$phone, $id]);
            return (int) $id;
        }
        $name = trim((string) ($_POST['customer_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['customer_email'] ?? '')));
        if ($name === '' || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Informe nome e e-mail do novo cliente.');
        }
        if ($phone === '' || !preg_match('/^[0-9+() .-]{8,30}$/', $phone)) {
            throw new DomainException('Informe um telefone válido para o novo cliente.');
        }
        try {
            $temporary = 'Felito' . random_int(100000, 999999);
            $pdo->prepare("INSERT INTO users (name, email, phone, password_hash, role) VALUES (?, ?, ?, ?, 'customer')")
                ->execute([$name, $email, $phone, password_hash($temporary, PASSWORD_DEFAULT)]);
            \flash('info', "Cliente criado. Senha temporária, informe uma única vez: $temporary");
            return (int) $pdo->lastInsertId();
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000') throw new DomainException('Este e-mail já possui cadastro. Selecione o cliente na lista.');
            throw $error;
        }
    }
}
