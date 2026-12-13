<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Csv;
use App\Core\Database;
use App\Core\Money;
use App\Core\Transaction;
use DomainException;

/** Exportação e importação em CSV/JSON, no formato do sistema atual do cliente (pedido;data;cliente;telefone;tam;qtd;sabor;valor;status). */
final class PlanilhaService
{
    public const MAX_ROWS = 5000;

    public function salesRows(array $filter): array
    {
        $rows = [['pedido', 'data', 'cliente', 'telefone', 'local', 'tam', 'qtd', 'sabor', 'valor', 'status', 'pago']];
        foreach ((new VendaService())->listLines($filter, self::MAX_ROWS) as $line) {
            $rows[] = [$line['order_no'], $line['sale_date'], $line['client_name'], $line['client_phone'], $line['location_name'],
                       $line['size_name'], $line['qty'], $line['flavor_name'], number_format((float) $line['unit_price'], 2, ',', ''), VendaService::label($line['status']), (int) $line['paid'] === 1 ? 'sim' : 'nao'];
        }
        return $rows;
    }

    public function clientRows(): array
    {
        $rows = [['id', 'nome', 'telefone']];
        foreach ((new ClienteService())->list() as $client) $rows[] = [$client['id'], $client['name'], $client['phone']];
        return $rows;
    }

    /**
     * Importa (ou simula) lançamentos. Colunas: pedido;data;cliente;telefone;local;tam;qtd;sabor;valor;status (+ opcionais email;pago).
     * - dryRun: executa tudo numa transação e desfaz no fim; devolve a prévia sem gravar nada.
     * - Linha idêntica a uma já existente (mesmo pedido, cliente, data, sabor, tamanho e quantidade) é ignorada como duplicada,
     *   a menos que $allowDuplicates. Número de pedido já usado por outro cliente é conflito e nunca sobrescreve.
     * - Estoque só é baixado com $adjustStock (histórico antigo normalmente já está refletido no estoque).
     * @return array{imported:int,skipped:int,duplicates:int,conflicts:int,notes:string[],preview:list<array>}
     */
    public function importSales(string $content, string $extension, int $locationId, bool $adjustStock, int $userId, bool $dryRun = false, bool $allowDuplicates = false): array
    {
        $records = $this->records($content, $extension, 'items');
        if (count($records) > self::MAX_ROWS) throw new DomainException('O arquivo tem mais de ' . self::MAX_ROWS . ' linhas. Divida em partes menores.');

        $pdo = Database::pdo();
        $catalog = new CatalogoService();
        $clients = new ClienteService();
        $sales = new VendaService();
        $settings = new SettingsService();

        $location = $pdo->prepare('SELECT 1 FROM ctl_locations WHERE id = ?');
        $location->execute([$locationId]);
        if (!$location->fetchColumn()) throw new DomainException('Escolha o local que receberá os lançamentos importados.');

        $pdo->beginTransaction();
        try {
            $locations = [];
            foreach ($catalog->locations() as $row) $locations[$this->key($row['name'])] = (int) $row['id'];
            $flavors = [];
            foreach ($catalog->flavors() as $row) $flavors[$this->key($row['name'])] = (int) $row['id'];
            $sizes = [];
            foreach ($catalog->sizes() as $row) $sizes[$this->key($row['name'])] = (int) $row['id'];

            $insert = $pdo->prepare(
                'INSERT INTO ctl_sales (order_no, order_id, sale_date, client_id, location_id, flavor_id, size_id, order_mode, qty, unit_price, status, paid, paid_at, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, \'estoque\', ?, ?, ?, ?, ?, ?)'
            );
            $orderOwner = $pdo->prepare('SELECT c.name FROM ctl_orders o JOIN ctl_clients c ON c.id = o.client_id WHERE o.order_no = ?');
            $dup = $pdo->prepare('SELECT 1 FROM ctl_sales WHERE order_no = ? AND client_id = ? AND sale_date = ? AND flavor_id = ? AND size_id = ? AND qty = ? LIMIT 1');
            $result = ['imported' => 0, 'skipped' => 0, 'duplicates' => 0, 'conflicts' => 0, 'notes' => [], 'preview' => []];
            $seen = [];
            $highest = 0;
            $autoNumber = null;
            $number = 0;
            $note = static function (array &$result, string $text): void { if (count($result['notes']) < 12) $result['notes'][] = $text; };
            $show = static function (array &$result, int $line, string $state, string $reason, string $client, string $what, int $order) : void {
                if (count($result['preview']) < 25) $result['preview'][] = ['line' => $line, 'state' => $state, 'reason' => $reason, 'client' => $client, 'what' => $what, 'order' => $order];
            };

            foreach ($records as $record) {
                $number++;
                $clientName = trim((string) ($record['cliente'] ?? ''));
                $flavorName = trim((string) ($record['sabor'] ?? ''));
                $sizeName = trim((string) ($record['tam'] ?? ''));
                $qty = filter_var($record['qtd'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9999]]);
                $status = $this->statusFrom((string) ($record['status'] ?? ''));
                $what = trim("$qty × $flavorName $sizeName");
                if ($clientName === '' || mb_strlen($clientName) > 120 || $flavorName === '' || $sizeName === '' || $qty === false || $status === null) {
                    $result['skipped']++;
                    $reasons = [];
                    if ($clientName === '') $reasons[] = 'cliente vazio';
                    if ($flavorName === '') $reasons[] = 'sabor vazio';
                    if ($sizeName === '') $reasons[] = 'tamanho vazio';
                    if ($qty === false) $reasons[] = 'quantidade inválida (1 a 9999)';
                    if ($status === null) $reasons[] = 'status desconhecido';
                    $text = $reasons ? implode(', ', $reasons) : 'dados inválidos';
                    $note($result, "Linha $number ignorada: $text.");
                    $show($result, $number, 'invalida', $text, $clientName, $what, 0);
                    continue;
                }

                $orderNo = (int) preg_replace('/\D+/', '', (string) ($record['pedido'] ?? ''));
                if ($orderNo < 1) {
                    $autoNumber ??= $settings->nextNumber('next_order_no', 'SELECT GREATEST(COALESCE((SELECT MAX(order_no) FROM ctl_orders), 0), COALESCE((SELECT MAX(order_no) FROM ctl_sales), 0))');
                    $orderNo = $autoNumber;
                }
                $orderOwner->execute([$orderNo]);
                $owner = $orderOwner->fetchColumn();
                if ($owner !== false && $this->key((string) $owner) !== $this->key($clientName)) {
                    $result['conflicts']++;
                    $result['skipped']++;
                    $note($result, "Linha $number: o pedido #$orderNo já existe para outro cliente ($owner). Não foi sobrescrito.");
                    $show($result, $number, 'conflito', "pedido #$orderNo já pertence a $owner", $clientName, $what, $orderNo);
                    continue;
                }

                $flavorKey = $this->key($flavorName);
                if (!isset($flavors[$flavorKey])) {
                    $pdo->prepare('INSERT INTO ctl_flavors (name) VALUES (?)')->execute([mb_substr($flavorName, 0, 120)]);
                    $flavors[$flavorKey] = (int) $pdo->lastInsertId();
                    $note($result, "Sabor novo \"$flavorName\" cadastrado.");
                }
                $sizeKey = $this->key($sizeName);
                if (!isset($sizes[$sizeKey])) {
                    $pdo->prepare('INSERT INTO ctl_sizes (name, volume_ml) VALUES (?, 1)')->execute([mb_substr($sizeName, 0, 60)]);
                    $sizes[$sizeKey] = (int) $pdo->lastInsertId();
                    $note($result, "Tamanho novo \"$sizeName\" criado com volume 1 mL. Ajuste o volume em Produtos para o custo ficar correto.");
                }

                $rowLocation = $locations[$this->key((string) ($record['local'] ?? ''))] ?? $locationId;
                $price = $status === 'resgate' ? 0.0 : (Money::parse($record['valor'] ?? '') ?? 0.0);
                $date = $this->dateFrom((string) ($record['data'] ?? ''));
                $clientId = $clients->findOrCreate($clientName, (string) ($record['telefone'] ?? ''), $this->safeEmail((string) ($record['email'] ?? '')));

                $fingerprint = implode('|', [$orderNo, $clientId, $date, $flavors[$flavorKey], $sizes[$sizeKey], $qty]);
                $dup->execute([$orderNo, $clientId, $date, $flavors[$flavorKey], $sizes[$sizeKey], $qty]);
                if (!$allowDuplicates && ($dup->fetchColumn() || isset($seen[$fingerprint]))) {
                    $result['duplicates']++;
                    $result['skipped']++;
                    $show($result, $number, 'duplicada', 'já existe um lançamento igual', $clientName, $what, $orderNo);
                    continue;
                }
                $seen[$fingerprint] = true;

                $headerId = $sales->ensureHeader($orderNo, $clientId, 'importado', $rowLocation, $date, $userId);
                $paid = $status === 'pago' || in_array($this->key((string) ($record['pago'] ?? '')), ['1', 'sim', 's', 'true'], true) ? 1 : 0;
                if ($status === 'entregue' && $paid === 1) $status = 'pago';
                $insert->execute([$orderNo, $headerId, $date, $clientId, $rowLocation, $flavors[$flavorKey], $sizes[$sizeKey], $qty, $price, $status, $paid, $paid ? $date . ' 12:00:00' : null, $userId]);
                $saleId = (int) $pdo->lastInsertId();
                if ($adjustStock) {
                    $sales->syncStock(null, ['id' => $saleId, 'order_no' => $orderNo, 'location_id' => $rowLocation, 'flavor_id' => $flavors[$flavorKey], 'size_id' => $sizes[$sizeKey], 'qty' => $qty, 'status' => $status, 'order_mode' => 'estoque'], $userId);
                }
                $highest = max($highest, $orderNo);
                $result['imported']++;
                $show($result, $number, 'ok', 'será importada', $clientName, $what, $orderNo);
            }
            if ($highest > 0) $settings->ensureAbove('next_order_no', $highest);
            if ($dryRun) $pdo->rollBack();
            else $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function safeEmail(string $email): string
    {
        $email = trim($email);
        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    /** @return array{imported:int,skipped:int,notes:string[]} */
    public function importClients(string $content, string $extension): array
    {
        $records = $this->records($content, $extension, 'clients');
        if (count($records) > self::MAX_ROWS) throw new DomainException('O arquivo tem mais de ' . self::MAX_ROWS . ' linhas.');
        $clients = new ClienteService();
        $pdo = Database::pdo();
        return Transaction::run(function () use ($records, $clients, $pdo): array {
            $imported = 0;
            $skipped = 0;
            $find = $pdo->prepare('SELECT 1 FROM ctl_clients WHERE name = ?');
            foreach ($records as $record) {
                $name = trim((string) ($record['nome'] ?? $record['name'] ?? ''));
                $phone = trim((string) ($record['telefone'] ?? $record['phone'] ?? ''));
                if ($name === '' || mb_strlen($name) > 120) {
                    $skipped++;
                    continue;
                }
                $find->execute([$name]);
                if ($find->fetchColumn()) {
                    $skipped++;
                    $clients->findOrCreate($name, $phone);
                    continue;
                }
                $clients->findOrCreate($name, $phone);
                $imported++;
            }
            return ['imported' => $imported, 'skipped' => $skipped, 'notes' => []];
        });
    }

    // ------------------------------------------------------------------ internos

    /** Transforma CSV ou JSON em lista de registros associativos com chaves em minúsculas. */
    private function records(string $content, string $extension, string $jsonKey): array
    {
        $content = trim($content);
        if ($content === '') throw new DomainException('O arquivo está vazio.');
        if ($extension === 'json') {
            $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content, true);
            if (!is_array($data)) throw new DomainException('O JSON não pôde ser lido.');
            $list = array_is_list($data) ? $data : ($data[$jsonKey] ?? []);
            if (!is_array($list)) throw new DomainException("O JSON não tem a lista \"$jsonKey\".");
            return array_map(static fn($row) => array_change_key_case(is_array($row) ? $row : [], CASE_LOWER), $list);
        }
        $rows = Csv::parse($content);
        if (count($rows) < 2) throw new DomainException('O CSV precisa ter o cabeçalho e ao menos uma linha.');
        $header = array_shift($rows);
        $records = [];
        foreach ($rows as $row) {
            $record = [];
            foreach ($header as $index => $name) $record[$name] = $row[$index] ?? '';
            $records[] = $record;
        }
        return $records;
    }

    private function key(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', $text) ?? ''));
    }

    private function statusFrom(string $text): ?string
    {
        $plain = strtr($this->key($text), ['à' => 'a', 'á' => 'a', 'ã' => 'a', 'â' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'õ' => 'o', 'ô' => 'o', 'ú' => 'u', 'ç' => 'c']);
        if ($plain === '') return 'a_fazer';
        return match ($plain) {
            'a fazer', 'afazer' => 'a_fazer',
            'a entregar', 'aentregar' => 'a_entregar',
            'entregue' => 'entregue',
            'pago' => 'pago',
            'cancelado' => 'cancelado',
            'resgate', 'resgatado' => 'resgate',
            default => null,
        };
    }

    private function dateFrom(string $text): string
    {
        $text = trim($text);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return "$m[1]-$m[2]-$m[3]";
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $text, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        return date('Y-m-d');
    }
}
