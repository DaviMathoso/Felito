<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Money;
use App\Core\Transaction;
use DateTimeImmutable;
use DomainException;

/**
 * Lotes de produção. Ao confirmar um lote, as unidades entram no estoque do local escolhido e o custo
 * total do lote é rateado por volume: custo por mL = custo total ÷ soma(qtd × mL); custo da unidade = mL × custo por mL + embalagem.
 */
final class ProducaoService
{
    private InventoryService $stock;
    private CatalogoService $catalog;
    private SettingsService $settings;

    public function __construct()
    {
        $this->stock = new InventoryService();
        $this->catalog = new CatalogoService();
        $this->settings = new SettingsService();
    }

    /** Custo unitário por tamanho. @param array<int,int> $qtyBySize size_id => quantidade @return array<int,float> */
    public function unitCosts(float $totalCost, array $qtyBySize): array
    {
        if ($totalCost <= 0 || !$qtyBySize) return [];
        $sizes = [];
        foreach ($this->catalog->sizes() as $size) $sizes[(int) $size['id']] = $size;
        $weighted = 0.0;
        foreach ($qtyBySize as $sizeId => $qty) $weighted += $qty * (float) ($sizes[$sizeId]['volume_ml'] ?? 0);
        if ($weighted <= 0) return [];
        $perMl = $totalCost / $weighted;
        $costs = [];
        foreach ($qtyBySize as $sizeId => $qty) {
            $size = $sizes[$sizeId] ?? null;
            if ($size) $costs[$sizeId] = round($perMl * (float) $size['volume_ml'] + (float) $size['packaging_cost'], 4);
        }
        return $costs;
    }

    public function nextNumber(): int
    {
        $pdo = Database::pdo();
        $stored = (int) $this->settings->get('next_batch_no', '1');
        $used = (int) $pdo->query('SELECT COALESCE(MAX(batch_no), 0) FROM ctl_batches')->fetchColumn();
        return max(1, $stored, $used + 1);
    }

    public function list(): array
    {
        $batches = Database::pdo()->query(
            'SELECT b.id, b.batch_no, b.batch_date, b.total_cost, b.note, l.name AS location_name, l.color AS location_color,
                    COALESCE((SELECT SUM(i.qty) FROM ctl_batch_items i WHERE i.batch_id = b.id), 0) AS units
             FROM ctl_batches b JOIN ctl_locations l ON l.id = b.location_id ORDER BY b.batch_date DESC, b.id DESC LIMIT 60'
        )->fetchAll();
        if (!$batches) return [];
        $ids = array_column($batches, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare(
            "SELECT i.id, i.batch_id, i.qty, i.unit_price, i.unit_cost, f.name AS flavor_name, z.name AS size_name
             FROM ctl_batch_items i JOIN ctl_flavors f ON f.id = i.flavor_id JOIN ctl_sizes z ON z.id = i.size_id
             WHERE i.batch_id IN ($in) ORDER BY f.name, z.volume_ml"
        );
        $stmt->execute($ids);
        $items = [];
        $alloc = Database::pdo()->prepare(
            "SELECT a.batch_item_id, a.qty, s.id AS sale_id, s.order_no, s.status, c.name AS client_name, c.phone AS client_phone, c.email AS client_email
             FROM ctl_batch_allocations a JOIN ctl_batch_items i ON i.id = a.batch_item_id JOIN ctl_sales s ON s.id = a.sale_id JOIN ctl_clients c ON c.id = s.client_id
             WHERE i.batch_id IN ($in) ORDER BY s.order_no"
        );
        $alloc->execute($ids);
        $byItem = [];
        foreach ($alloc->fetchAll() as $row) $byItem[$row['batch_item_id']][] = $row;
        foreach ($stmt->fetchAll() as $item) {
            $item['allocations'] = $byItem[$item['id']] ?? [];
            $item['allocated'] = array_sum(array_map(static fn($a) => (int) $a['qty'], $item['allocations']));
            $item['surplus'] = (int) $item['qty'] - $item['allocated'];
            $items[$item['batch_id']][] = $item;
        }
        foreach ($batches as &$batch) $batch['items'] = $items[$batch['id']] ?? [];
        unset($batch);
        return $batches;
    }

    /**
     * @param array $in batch_no (opcional), batch_date, location_id, total_cost, note, lines[] = [flavor_id, size_id, qty, unit_price]
     * @return int id do lote
     */
    public function create(array $in, int $userId): int
    {
        $date = $this->date((string) ($in['batch_date'] ?? ''));
        $locationId = (int) ($in['location_id'] ?? 0);
        $cost = $this->cost($in['total_cost'] ?? '');
        $note = $this->note($in['note'] ?? '');
        $rawLines = array_values((array) ($in['lines'] ?? []));
        if (!$rawLines) throw new DomainException('Adicione ao menos um item ao lote.');
        if (count($rawLines) > 80) throw new DomainException('Um lote pode ter no máximo 80 itens.');

        $location = Database::pdo()->prepare('SELECT 1 FROM ctl_locations WHERE id = ?');
        $location->execute([$locationId]);
        if (!$location->fetchColumn()) throw new DomainException('Escolha o local que recebe a produção.');

        $prices = $this->catalog->priceMap($locationId);
        $lines = [];
        foreach ($rawLines as $raw) {
            $flavorId = (int) ($raw['flavor_id'] ?? 0);
            $sizeId = (int) ($raw['size_id'] ?? 0);
            $qty = filter_var($raw['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99999]]);
            if ($flavorId < 1 || $sizeId < 1 || $qty === false) throw new DomainException('Há um item do lote com sabor, tamanho ou quantidade inválidos.');
            $price = Money::parse($raw['unit_price'] ?? '') ?? ($prices[$flavorId . '|' . $sizeId] ?? 0.0);
            $lines[] = ['flavor_id' => $flavorId, 'size_id' => $sizeId, 'qty' => $qty, 'unit_price' => $price, 'sale_id' => max(0, (int) ($raw['sale_id'] ?? 0))];
        }

        return (int) Transaction::run(function () use ($in, $date, $locationId, $cost, $note, $lines, $userId): int {
            $pdo = Database::pdo();
            $number = filter_var($in['batch_no'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999999]]) ?: $this->nextNumber();
            $exists = $pdo->prepare('SELECT 1 FROM ctl_batches WHERE batch_no = ?');
            $exists->execute([$number]);
            if ($exists->fetchColumn()) throw new DomainException("O lote $number já existe. Use outro número.");

            $pdo->prepare('INSERT INTO ctl_batches (batch_no, batch_date, location_id, total_cost, note, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$number, $date, $locationId, $cost, $note, $userId]);
            $batchId = (int) $pdo->lastInsertId();

            $qtyBySize = [];
            foreach ($lines as $line) $qtyBySize[$line['size_id']] = ($qtyBySize[$line['size_id']] ?? 0) + $line['qty'];
            $costs = $this->unitCosts($cost, $qtyBySize);

            $insert = $pdo->prepare('INSERT INTO ctl_batch_items (batch_id, flavor_id, size_id, qty, unit_price, unit_cost) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($lines as $line) {
                $unitCost = $costs[$line['size_id']] ?? null;
                $insert->execute([$batchId, $line['flavor_id'], $line['size_id'], $line['qty'], $line['unit_price'], $unitCost]);
                $batchItemId = (int) $pdo->lastInsertId();
                // o valor da unidade em estoque é o custo; sem custo informado, usa o preço de venda
                $this->stock->entry($locationId, $line['flavor_id'], $line['size_id'], $line['qty'], $unitCost ?? $line['unit_price'], "Lote $number", $userId, $batchId);
                if ($line['sale_id'] > 0) $this->allocate($batchItemId, $line, $batchId, (int) $number, $locationId, $userId);
            }
            (new SettingsService())->ensureAbove('next_batch_no', $number);
            return $batchId;
        });
    }

    /**
     * Destina unidades de um item do lote a uma linha de encomenda: o saldo entra no estoque (já feito) e a quantidade
     * da encomenda sai na hora (separação), sem baixa duplicada. O que sobrar continua disponível no estoque geral.
     */
    private function allocate(int $batchItemId, array $line, int $batchId, int $batchNo, int $locationId, ?int $userId): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM ctl_sales WHERE id = ? FOR UPDATE');
        $stmt->execute([$line['sale_id']]);
        $sale = $stmt->fetch();
        if (!$sale || $sale['order_mode'] !== 'encomenda') throw new DomainException('A encomenda escolhida não foi encontrada.');
        if ((int) $sale['stock_applied'] === 1 || !in_array($sale['status'], ['a_fazer', 'a_entregar'], true)) {
            throw new DomainException('O pedido #' . $sale['order_no'] . ' já foi atendido ou não está mais aguardando produção.');
        }
        if ((int) $sale['flavor_id'] !== $line['flavor_id'] || (int) $sale['size_id'] !== $line['size_id']) {
            throw new DomainException('O sabor/tamanho do lote não corresponde à encomenda do pedido #' . $sale['order_no'] . '.');
        }
        if ($line['qty'] < (int) $sale['qty']) {
            throw new DomainException('O lote precisa cobrir toda a encomenda do pedido #' . $sale['order_no'] . ' (' . (int) $sale['qty'] . ' un.). Produza ao menos essa quantidade.');
        }
        $used = $pdo->prepare('SELECT COALESCE(SUM(a.qty), 0) FROM ctl_batch_allocations a WHERE a.batch_item_id = ?');
        $used->execute([$batchItemId]);
        if ((int) $used->fetchColumn() + (int) $sale['qty'] > $line['qty']) {
            throw new DomainException('A quantidade produzida não cobre todas as encomendas selecionadas para este sabor/tamanho.');
        }
        $pdo->prepare('DELETE FROM ctl_batch_allocations WHERE sale_id = ?')->execute([$sale['id']]);
        $pdo->prepare('INSERT INTO ctl_batch_allocations (batch_item_id, sale_id, qty) VALUES (?, ?, ?)')->execute([$batchItemId, $sale['id'], $sale['qty']]);
        $pdo->prepare("UPDATE ctl_sales SET location_id = ?, stock_applied = 1, status = 'a_entregar' WHERE id = ?")->execute([$locationId, $sale['id']]);
        $this->stock->consume($locationId, $line['flavor_id'], $line['size_id'], (int) $sale['qty'], 'Encomenda do pedido #' . $sale['order_no'] . ' (lote ' . $batchNo . ')', (int) $sale['id'], (int) $sale['order_no'], $userId, $batchId);
        (new OrderService())->syncFromSales((int) $sale['order_no']);
    }

    /** Linhas de encomenda aguardando produção, para vincular ao registrar um lote. */
    public function pendingPreorders(): array
    {
        return Database::pdo()->query(
            "SELECT s.id, s.order_no, s.qty, s.flavor_id, s.size_id, s.sale_date, c.name AS client_name, c.phone AS client_phone, c.email AS client_email,
                    f.name AS flavor_name, z.name AS size_name, o.pickup_date
             FROM ctl_sales s JOIN ctl_clients c ON c.id = s.client_id JOIN ctl_flavors f ON f.id = s.flavor_id JOIN ctl_sizes z ON z.id = s.size_id
             LEFT JOIN ctl_orders o ON o.id = s.order_id
             WHERE s.order_mode = 'encomenda' AND s.stock_applied = 0 AND s.status = 'a_fazer'
             ORDER BY o.pickup_date IS NULL, o.pickup_date, s.order_no, s.id"
        )->fetchAll();
    }

    /** Corrige dados do lote (número, data, custo e observação) e recalcula o custo unitário dos itens. */
    public function update(int $id, array $in): void
    {
        $date = $this->date((string) ($in['batch_date'] ?? ''));
        $cost = $this->cost($in['total_cost'] ?? '');
        $note = $this->note($in['note'] ?? '');
        $number = filter_var($in['batch_no'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999999]]);
        if ($number === false) throw new DomainException('Informe um número de lote válido.');

        Transaction::run(function () use ($id, $date, $cost, $note, $number): void {
            $pdo = Database::pdo();
            $batch = $pdo->prepare('SELECT id FROM ctl_batches WHERE id = ? FOR UPDATE');
            $batch->execute([$id]);
            if (!$batch->fetchColumn()) throw new DomainException('Lote não encontrado.');
            $dup = $pdo->prepare('SELECT 1 FROM ctl_batches WHERE batch_no = ? AND id <> ?');
            $dup->execute([$number, $id]);
            if ($dup->fetchColumn()) throw new DomainException("O lote $number já existe. Use outro número.");

            $pdo->prepare('UPDATE ctl_batches SET batch_no = ?, batch_date = ?, total_cost = ?, note = ? WHERE id = ?')->execute([$number, $date, $cost, $note, $id]);
            $items = $pdo->prepare('SELECT id, size_id, qty FROM ctl_batch_items WHERE batch_id = ?');
            $items->execute([$id]);
            $rows = $items->fetchAll();
            $qtyBySize = [];
            foreach ($rows as $row) $qtyBySize[(int) $row['size_id']] = ($qtyBySize[(int) $row['size_id']] ?? 0) + (int) $row['qty'];
            $costs = $this->unitCosts($cost, $qtyBySize);
            $update = $pdo->prepare('UPDATE ctl_batch_items SET unit_cost = ? WHERE id = ?');
            foreach ($rows as $row) $update->execute([$costs[(int) $row['size_id']] ?? null, $row['id']]);
            (new SettingsService())->ensureAbove('next_batch_no', $number);
        });
    }

    /** Exclui o lote e desfaz no estoque as unidades que ele havia adicionado. */
    public function delete(int $id, ?int $userId): void
    {
        Transaction::run(function () use ($id, $userId): void {
            $pdo = Database::pdo();
            $batch = $pdo->prepare('SELECT batch_no, location_id FROM ctl_batches WHERE id = ? FOR UPDATE');
            $batch->execute([$id]);
            $head = $batch->fetch();
            if (!$head) throw new DomainException('Lote não encontrado.');
            // encomendas atendidas por este lote voltam a aguardar produção (o estoque que elas consumiram é devolvido)
            $alloc = $pdo->prepare('SELECT s.* FROM ctl_batch_allocations a JOIN ctl_batch_items i ON i.id = a.batch_item_id JOIN ctl_sales s ON s.id = a.sale_id WHERE i.batch_id = ? FOR UPDATE');
            $alloc->execute([$id]);
            foreach ($alloc->fetchAll() as $sale) {
                if ((int) $sale['stock_applied'] === 1 && $sale['status'] !== 'cancelado') {
                    $this->stock->restore((int) $sale['location_id'], (int) $sale['flavor_id'], (int) $sale['size_id'], (int) $sale['qty'], 'Exclusão do lote ' . $head['batch_no'] . ': encomenda volta a aguardar', (int) $sale['id'], (int) $sale['order_no'], $userId);
                }
                $reopen = in_array($sale['status'], ['a_entregar'], true) ? 'a_fazer' : $sale['status'];
                $pdo->prepare('UPDATE ctl_sales SET stock_applied = 0, status = ? WHERE id = ?')->execute([$reopen, $sale['id']]);
                (new OrderService())->syncFromSales((int) $sale['order_no']);
            }
            $items = $pdo->prepare('SELECT flavor_id, size_id, qty FROM ctl_batch_items WHERE batch_id = ? ORDER BY flavor_id, size_id');
            $items->execute([$id]);
            foreach ($items->fetchAll() as $item) {
                $this->stock->revertBatch((int) $head['location_id'], (int) $item['flavor_id'], (int) $item['size_id'], (int) $item['qty'], 'Exclusão do lote ' . $head['batch_no'], $id, $userId);
            }
            $pdo->prepare('DELETE FROM ctl_batches WHERE id = ?')->execute([$id]);
        });
    }

    private function date(string $value): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        if (!$date || $date->format('Y-m-d') !== trim($value)) throw new DomainException('Informe uma data válida.');
        return $date->format('Y-m-d');
    }

    private function cost(mixed $value): float
    {
        if (trim((string) $value) === '') return 0.0;
        $cost = Money::parse($value);
        if ($cost === null || $cost > 9999999) throw new DomainException('Informe um custo total válido, por exemplo 180,00.');
        return $cost;
    }

    private function note(mixed $value): string
    {
        $note = trim((string) $value);
        if (mb_strlen($note) > 200) throw new DomainException('A observação deve ter no máximo 200 caracteres.');
        return $note;
    }
}
