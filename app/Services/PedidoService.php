<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/** Consulta unificada de pedidos (loja online, lançamentos manuais e importados) com suas linhas e rastreio de lote. */
final class PedidoService
{
    public const PAGE = 100;

    /**
     * @param array{status?:string,month?:string,q?:string,channel?:string,view?:string,order_no?:int} $filter view: abertos|todos
     * @return list<array>
     */
    public function list(array $filter, int $limit = self::PAGE): array
    {
        $pdo = Database::pdo();
        $where = [];
        $params = [];
        $month = (string) ($filter['month'] ?? 'all');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $where[] = 'o.order_date >= ? AND o.order_date < ?';
            array_push($params, $month . '-01', date('Y-m-d', strtotime($month . '-01 +1 month')));
        }
        $channel = (string) ($filter['channel'] ?? '');
        if (isset(VendaService::CHANNELS[$channel])) {
            $where[] = 'o.channel = ?';
            $params[] = $channel;
        }
        $status = (string) ($filter['status'] ?? '');
        if (isset(VendaService::STATUSES[$status])) {
            $where[] = 'EXISTS (SELECT 1 FROM ctl_sales s WHERE s.order_id = o.id AND s.status = ?)';
            $params[] = $status;
        } elseif (($filter['view'] ?? 'abertos') === 'abertos') {
            $where[] = "EXISTS (SELECT 1 FROM ctl_sales s WHERE s.order_id = o.id AND (s.status IN ('a_fazer', 'a_entregar') OR (s.paid = 0 AND s.status = 'entregue' AND s.unit_price > 0)))";
        }
        if (!empty($filter['order_no'])) {
            $where[] = 'o.order_no = ?';
            $params[] = (int) $filter['order_no'];
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(o.order_no = ? OR c.name LIKE ? OR c.phone LIKE ? OR c.email LIKE ?)';
            array_push($params, ctype_digit(ltrim($q, '#')) ? (int) ltrim($q, '#') : 0, $like, $like, $like);
        }
        $stmt = $pdo->prepare(
            'SELECT o.id, o.order_no, o.channel, o.order_date, o.pickup_date, o.contact_phone, o.delivery_method, o.delivery_address, o.delivery_notes, o.note,
                    o.online_order_id, c.id AS client_id, c.name AS client_name, c.phone AS client_phone, c.email AS client_email, c.address AS client_address
             FROM ctl_orders o JOIN ctl_clients c ON c.id = o.client_id'
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY o.order_no DESC LIMIT ' . max(1, min($limit, 500))
        );
        $stmt->execute($params);
        $orders = $stmt->fetchAll();
        if (!$orders) return [];

        $nos = array_column($orders, 'order_no');
        $in = implode(',', array_fill(0, count($nos), '?'));
        $lines = $pdo->prepare(
            "SELECT s.id, s.order_no, s.qty, s.unit_price, s.status, s.paid, s.order_mode, s.stock_applied, f.name AS flavor_name, z.name AS size_name,
                    l.name AS location_name, b.batch_no, b.batch_date
             FROM ctl_sales s JOIN ctl_flavors f ON f.id = s.flavor_id JOIN ctl_sizes z ON z.id = s.size_id JOIN ctl_locations l ON l.id = s.location_id
             LEFT JOIN ctl_batch_allocations a ON a.sale_id = s.id
             LEFT JOIN ctl_batch_items bi ON bi.id = a.batch_item_id
             LEFT JOIN ctl_batches b ON b.id = bi.batch_id
             WHERE s.order_no IN ($in) ORDER BY s.order_no, s.id"
        );
        $lines->execute($nos);
        $byOrder = [];
        foreach ($lines->fetchAll() as $line) $byOrder[$line['order_no']][] = $line;

        foreach ($orders as &$order) {
            $order['lines'] = $byOrder[$order['order_no']] ?? [];
            $total = 0.0;
            $received = 0.0;
            $units = 0;
            foreach ($order['lines'] as $line) {
                if ($line['status'] === 'cancelado') continue;
                $value = (float) $line['qty'] * (float) $line['unit_price'];
                $total += $value;
                $units += (int) $line['qty'];
                if ((int) $line['paid'] === 1) $received += $value;
            }
            $order['total'] = $total;
            $order['received'] = $received;
            $order['pending'] = max(0.0, $total - $received);
            $order['units'] = $units;
            $order['waiting_production'] = (bool) array_filter($order['lines'], static fn($l) => $l['order_mode'] === 'encomenda' && (int) $l['stock_applied'] === 0 && $l['status'] === 'a_fazer');
            $order['phone'] = $order['contact_phone'] !== '' ? $order['contact_phone'] : $order['client_phone'];
        }
        unset($order);
        return $orders;
    }

    /** Mensagem de confirmação pronta para copiar (reaproveita a chave Pix e o link de WhatsApp do financeiro). */
    public function confirmationMessage(array $order): string
    {
        $items = '';
        foreach ($order['lines'] as $line) {
            if ($line['status'] === 'cancelado') continue;
            $items .= '• ' . (int) $line['qty'] . ' × ' . $line['flavor_name'] . ' ' . $line['size_name'] . ' — ' . \money((float) $line['qty'] * (float) $line['unit_price']) . ($line['order_mode'] === 'encomenda' ? ' (encomenda)' : '') . "\n";
        }
        $first = explode(' ', trim((string) $order['client_name']))[0];
        $message = "Olá, $first! Seu pedido nº " . (int) $order['order_no'] . " foi registrado.\n\nSeu pedido:\n" . $items . "\nTotal: " . \money($order['total']) . ' (frete à parte, se houver entrega)';
        $pix = trim((string) \config('app.pix_key'));
        if ($pix !== '') $message .= "\n\nPix: " . $pix;
        if ($order['delivery_method'] === 'entrega') {
            $address = trim((string) $order['delivery_address']) !== '' ? $order['delivery_address'] : (string) $order['client_address'];
            $message .= "\n\nPor favor, confirme se o endereço de entrega está correto:\n" . ($address !== '' ? $address : '(endereço não informado — pode me enviar?)');
            if (trim((string) $order['delivery_notes']) !== '') $message .= "\nReferência: " . $order['delivery_notes'];
        } elseif (!empty($order['pickup_date'])) {
            $message .= "\n\nRetirada combinada para " . date('d/m/Y', strtotime((string) $order['pickup_date'])) . '. Pode confirmar?';
        }
        return $message . "\n\nObrigado pela preferência!";
    }

    /** Rastreio completo de um pedido: cliente, lote e data de produção, quantidade destinada e excedente. */
    public function trace(int $orderNo): array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT s.id AS sale_id, s.order_no, c.name AS client_name, c.email AS client_email, c.phone AS client_phone,
                    f.name AS flavor_name, z.name AS size_name, s.qty AS requested, a.qty AS allocated,
                    b.batch_no, b.batch_date, bi.qty AS produced, (bi.qty - COALESCE((SELECT SUM(a2.qty) FROM ctl_batch_allocations a2 WHERE a2.batch_item_id = bi.id), 0)) AS surplus
             FROM ctl_sales s JOIN ctl_clients c ON c.id = s.client_id JOIN ctl_flavors f ON f.id = s.flavor_id JOIN ctl_sizes z ON z.id = s.size_id
             LEFT JOIN ctl_batch_allocations a ON a.sale_id = s.id
             LEFT JOIN ctl_batch_items bi ON bi.id = a.batch_item_id
             LEFT JOIN ctl_batches b ON b.id = bi.batch_id
             WHERE s.order_no = ? ORDER BY s.id"
        );
        $stmt->execute([$orderNo]);
        return $stmt->fetchAll();
    }

    public function months(): array
    {
        return Database::pdo()->query("SELECT DISTINCT DATE_FORMAT(order_date, '%Y-%m') AS ym FROM ctl_orders ORDER BY ym DESC")->fetchAll(\PDO::FETCH_COLUMN);
    }
}
