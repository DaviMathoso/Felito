<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Services\PedidoService;
use App\Services\StockService;
use App\Services\VendaService;
use DomainException;

final class AdminController
{
    /** Gestão de pedidos: loja online, lançamentos manuais e importados em uma única lista. */
    public function dashboard(): void
    {
        $admin = \requireAdmin();
        $sales = new VendaService();
        $orders = new PedidoService();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            \verifyCsrf();
            $action = (string) ($_POST['action'] ?? '');
            $userId = (int) $admin['id'];
            try {
                switch ($action) {
                    case 'line_status':
                        $sales->changeStatus((int) ($_POST['sale_id'] ?? 0), (string) ($_POST['status'] ?? ''), $userId);
                        \flash('success', 'Situação do item atualizada.');
                        break;
                    case 'order_status':
                        $n = $sales->changeOrderStatus((int) ($_POST['order_no'] ?? 0), (string) ($_POST['status'] ?? ''), $userId);
                        \flash('success', "Situação de $n item(ns) atualizada.");
                        break;
                    case 'line_paid':
                        $sales->setPaid((int) ($_POST['sale_id'] ?? 0), ($_POST['paid'] ?? '') === '1', $userId);
                        \flash('success', 'Pagamento atualizado.');
                        break;
                    case 'order_paid':
                        $paid = ($_POST['paid'] ?? '') === '1';
                        foreach ($orders->list(['order_no' => (int) ($_POST['order_no'] ?? 0), 'view' => 'todos'], 1) as $order) {
                            if ((int) $order['order_no'] !== (int) ($_POST['order_no'] ?? 0)) continue;
                            foreach ($order['lines'] as $line) if ($line['status'] !== 'cancelado' && ((int) $line['paid'] === 1) !== $paid) $sales->setPaid((int) $line['id'], $paid, $userId);
                        }
                        \flash('success', $paid ? 'Pedido marcado como pago.' : 'Pagamento desfeito.');
                        break;
                    case 'cancel':
                        $n = $sales->cancelOrder((int) ($_POST['order_no'] ?? 0), $userId);
                        \flash('success', "Pedido cancelado ($n item(ns)). Estoque devolvido e histórico preservado.");
                        break;
                    case 'header_save':
                        $sales->updateOrderHeader((int) ($_POST['order_no'] ?? 0), $_POST);
                        \flash('success', 'Dados de contato e entrega salvos.');
                        break;
                    default:
                        throw new DomainException('Ação inválida.');
                }
            } catch (DomainException $error) {
                \flash('error', $error->getMessage());
            }
            $back = (string) ($_POST['back'] ?? '/gestor');
            \redirect(str_starts_with($back, '/gestor') && !str_contains($back, "\n") ? $back : '/gestor');
        }

        $filter = [
            'status' => (string) ($_GET['status'] ?? ''), 'month' => (string) ($_GET['mes'] ?? 'all'), 'q' => (string) ($_GET['q'] ?? ''),
            'channel' => (string) ($_GET['canal'] ?? ''), 'view' => ($_GET['ver'] ?? 'abertos') === 'todos' ? 'todos' : 'abertos',
        ];
        $list = $orders->list($filter);
        $messages = [];
        foreach ($list as $order) $messages[$order['order_no']] = $orders->confirmationMessage($order);
        $pdo = Database::pdo();
        $stats = [
            'open' => (int) $pdo->query("SELECT COUNT(DISTINCT order_no) FROM ctl_sales WHERE status IN ('a_fazer', 'a_entregar')")->fetchColumn(),
            'waiting' => (int) $pdo->query("SELECT COUNT(*) FROM ctl_sales WHERE order_mode = 'encomenda' AND stock_applied = 0 AND status = 'a_fazer'")->fetchColumn(),
            'receivable' => (float) $pdo->query('SELECT COALESCE(SUM(s.qty * s.unit_price), 0) FROM ctl_sales s WHERE ' . VendaService::UNPAID_SQL)->fetchColumn(),
        ];
        \view('admin_orders', ['orders' => $list, 'messages' => $messages, 'filter' => $filter, 'stats' => $stats, 'months' => $orders->months()]);
    }

    /** A tabela legada "products" deixou de alimentar a loja: o cadastro vive em Produtos do controle. */
    public function products(): void
    {
        \requireAdmin();
        \flash('info', 'Sabores, tamanhos e preços agora são cadastrados em Produtos.');
        \redirect('/gestor/controle/catalogo');
    }

    /** O estoque único da loja é o do controle (por local, com lotes e histórico). */
    public function stock(): void
    {
        \requireAdmin();
        \flash('info', 'O estoque da loja e do controle agora é um só.');
        \redirect('/gestor/controle/estoque');
    }
}
