<?php
declare(strict_types=1);

/**
 * Cenários de regra de negócio (banco real, tudo dentro de uma transação que é desfeita no fim).
 * Executar com o banco migrado:  ver docs/integracao-pedidos-producao.md (seção Testes)
 */
define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Services\{CatalogoService, ClienteService, FinanceiroService, InventoryService, OrderService, PedidoService, PlanilhaService, ProducaoService, VendaService};

$pdo = Database::pdo();
$failures = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures): void {
    if (!$ok) $failures++;
    echo ($ok ? '  ok   ' : '  FALHA ') . $name . ($ok || $detail === '' ? '' : " ($detail)") . "\n";
};
$one = static fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchColumn(); })();

$pdo->beginTransaction();
try {
    $catalog = new CatalogoService();
    $stock = new InventoryService();
    $sales = new VendaService();
    $loc = $catalog->defaultLocationId();
    $suffix = (string) random_int(1000, 9999);

    // --- preparação
    $pdo->prepare("INSERT INTO users (name, email, password_hash, role, phone) VALUES (?, ?, 'x', 'customer', '41999990000')")->execute(["Cliente Cenário $suffix", "cenario$suffix@example.com"]);
    $userId = (int) $pdo->lastInsertId();
    $flavorA = $catalog->saveFlavor(null, "Teste Estoque $suffix", true, ['allow_preorder' => true]);
    $flavorB = $catalog->saveFlavor(null, "Teste Encomenda $suffix", true, ['allow_preorder' => true]);
    $size = $catalog->saveSize(null, "Pote $suffix", 480, '1,00', true);
    $pdo->prepare('INSERT INTO ctl_prices (flavor_id, size_id, location_id, price) VALUES (?, ?, 0, 30), (?, ?, 0, 30)')->execute([$flavorA, $size, $flavorB, $size]);
    $stock->entry($loc, $flavorA, $size, 10, 5.0, 'Cenário', null);
    $qty = static fn(int $f): int => $stock->available($loc, $f, $size);
    $meta = ['phone' => '41999990000', 'delivery_method' => 'retirada', 'delivery_address' => '', 'delivery_notes' => ''];
    $orders = new OrderService();

    echo "Cenário 1 — produto disponível (3 de 10)\n";
    $o1 = $orders->create($userId, [['mode' => 'estoque', 'flavor_id' => $flavorA, 'size_id' => $size, 'qty' => 3]], '2099-01-05', null, $meta);
    $no1 = (int) $one('SELECT order_no FROM ctl_orders WHERE online_order_id = ?', [$o1]);
    $check('pedido criado em ctl_orders/ctl_sales (canal loja)', $one("SELECT channel FROM ctl_orders WHERE order_no = ?", [$no1]) === 'loja');
    $check('saldo = 7', $qty($flavorA) === 7, (string) $qty($flavorA));
    try { $orders->create($userId, [['mode' => 'estoque', 'flavor_id' => $flavorA, 'size_id' => $size, 'qty' => 8]], '2099-01-05', null, $meta); $check('bloqueia acima do estoque', false); }
    catch (DomainException) { $check('bloqueia acima do estoque', true); }

    echo "Cenário 2 — encomenda sem estoque\n";
    $o2 = $orders->create($userId, [['mode' => 'encomenda', 'flavor_id' => $flavorB, 'size_id' => $size, 'qty' => 5]], '2099-01-12', null, $meta);
    $no2 = (int) $one('SELECT order_no FROM ctl_orders WHERE online_order_id = ?', [$o2]);
    $saleB = (int) $one('SELECT id FROM ctl_sales WHERE order_no = ?', [$no2]);
    $check('sem baixa de estoque', (int) $one('SELECT COUNT(*) FROM ctl_stock_movements WHERE order_no = ?', [$no2]) === 0);
    $check('aguardando produção', $one('SELECT order_mode FROM ctl_sales WHERE id = ?', [$saleB]) === 'encomenda' && (int) $one('SELECT stock_applied FROM ctl_sales WHERE id = ?', [$saleB]) === 0);

    echo "Cenário 3 — produção excedente (10 para encomenda de 5)\n";
    $batchId = (new ProducaoService())->create(['batch_date' => date('Y-m-d'), 'location_id' => $loc, 'total_cost' => '100', 'note' => '', 'lines' => [['flavor_id' => $flavorB, 'size_id' => $size, 'qty' => 10, 'unit_price' => '', 'sale_id' => $saleB]]], 1);
    $check('5 un. vinculadas ao pedido', (int) $one('SELECT qty FROM ctl_batch_allocations WHERE sale_id = ?', [$saleB]) === 5);
    $check('5 un. disponíveis no estoque', $qty($flavorB) === 5, (string) $qty($flavorB));
    $trace = (new PedidoService())->trace($no2)[0];
    $check('rastreio: lote, data, produzido, destinado e excedente', $trace['batch_no'] !== null && (int) $trace['produced'] === 10 && (int) $trace['allocated'] === 5 && (int) $trace['surplus'] === 5);
    $check('encomenda pronta para entrega (sem baixa duplicada)', $one('SELECT status FROM ctl_sales WHERE id = ?', [$saleB]) === 'a_entregar'
        && (int) $one("SELECT COUNT(*) FROM ctl_stock_movements WHERE sale_id = ? AND move_type = 'venda'", [$saleB]) === 1);

    echo "Cenário 4 — cancelamento do pedido com estoque reservado\n";
    $sales->cancelOrder($no1, 1);
    $check('reserva liberada (saldo 10)', $qty($flavorA) === 10, (string) $qty($flavorA));
    $check('histórico preservado (estorno registrado)', (int) $one("SELECT COUNT(*) FROM ctl_stock_movements WHERE order_no = ? AND move_type = 'estorno'", [$no1]) === 1);
    $check('pedido online cancelado', $one('SELECT status FROM orders WHERE id = ?', [$o1]) === 'cancelled');

    echo "Cenário 5 — entregue e ainda não pago\n";
    $no5 = $sales->createOrder(['channel' => 'manual', 'client_name' => "Cobrança $suffix", 'client_phone' => '41988887777', 'location_id' => $loc, 'sale_date' => date('Y-m-d'),
        'lines' => [['flavor_id' => $flavorA, 'size_id' => $size, 'qty' => 2, 'status' => 'a_fazer', 'order_mode' => 'estoque']]], 1);
    $lineId = (int) $one('SELECT id FROM ctl_sales WHERE order_no = ?', [$no5]);
    $sales->changeStatus($lineId, 'entregue', 1);
    $check('entrega atualizada e pagamento pendente', $one('SELECT status FROM ctl_sales WHERE id = ?', [$lineId]) === 'entregue' && (int) $one('SELECT paid FROM ctl_sales WHERE id = ?', [$lineId]) === 0);
    $groups = (new FinanceiroService())->groups('receber', "Cobrança $suffix")['clients'];
    $check('financeiro identifica a cobrança (R$ 60,00)', count($groups) === 1 && abs($groups[0]['to_receive'] - 60.0) < 0.01);
    $sales->setPaid($lineId, true, 1);
    $check('pagar vira "Pago" (entregue + pago)', $one('SELECT status FROM ctl_sales WHERE id = ?', [$lineId]) === 'pago');
    $check('pagamento antes da entrega é possível', (function () use ($sales, $pdo, $one, $flavorA, $size, $loc) {
        $no = $sales->createOrder(['channel' => 'manual', 'client_name' => 'Pago adiantado', 'location_id' => $loc, 'sale_date' => date('Y-m-d'), 'lines' => [['flavor_id' => $flavorA, 'size_id' => $size, 'qty' => 1]]], 1);
        $id = (int) $one('SELECT id FROM ctl_sales WHERE order_no = ?', [$no]);
        $sales->setPaid($id, true, 1);
        return $one('SELECT status FROM ctl_sales WHERE id = ?', [$id]) === 'a_fazer' && (int) $one('SELECT paid FROM ctl_sales WHERE id = ?', [$id]) === 1;
    })());

    echo "Cenário 6 — importação de histórico\n";
    $before = $qty($flavorA);
    $csv = "pedido;data;cliente;telefone;local;tam;qtd;sabor;valor;status\n9" . $suffix . "1;2024-03-10;Import $suffix;41977776666;;Pote $suffix;2;Teste Estoque $suffix;30,00;Pago\n9" . $suffix . "2;10/04/2024;Import $suffix;;;Pote $suffix;1;Teste Estoque $suffix;30,00;Entregue\n";
    $plan = new PlanilhaService();
    $dry = $plan->importSales($csv, 'csv', $loc, false, 1, true);
    $check('prévia não grava nada', $dry['imported'] === 2 && (int) $one('SELECT COUNT(*) FROM ctl_clients WHERE name = ?', ["Import $suffix"]) === 0);
    $real = $plan->importSales($csv, 'csv', $loc, false, 1);
    $check('histórico importado com datas e cliente', $real['imported'] === 2 && (int) $one('SELECT COUNT(*) FROM ctl_sales s JOIN ctl_clients c ON c.id = s.client_id WHERE c.name = ?', ["Import $suffix"]) === 2);
    $check('status preservado (Pago → paid=1)', (int) $one("SELECT paid FROM ctl_sales WHERE order_no = ?", [(int) ('9' . $suffix . '1')]) === 1);
    $check('sem baixa de estoque', $qty($flavorA) === $before);
    $again = $plan->importSales($csv, 'csv', $loc, false, 1);
    $check('reimportar não duplica', $again['imported'] === 0 && $again['duplicates'] === 2);
} catch (Throwable $error) {
    $failures++;
    echo 'ERRO: ' . $error->getMessage() . ' em ' . $error->getFile() . ':' . $error->getLine() . "\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
echo $failures === 0 ? "\nTodos os cenários passaram.\n" : "\n$failures falha(s).\n";
exit($failures === 0 ? 0 : 1);
