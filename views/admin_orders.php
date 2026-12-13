<?php
use App\Services\ClienteService;
use App\Services\VendaService;

$title = 'Pedidos — gestão Felito';
$controleActive = 'pedidos';
$controleTitle = 'Pedidos';
$controleLead = 'Loja online, lançamentos manuais e importados em uma única lista. Troque a situação direto no item.';
$back = '/gestor' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$monthLabel = static fn(string $ym): string => substr($ym, 5, 2) . '/' . substr($ym, 0, 4);
?>
<section class="content-layout manager-layout">
  <?php require BASE_PATH . '/views/controle_nav.php'; ?>
  <div class="stat-grid">
    <article class="panel stat-card"><span class="eyebrow">Pedidos em aberto</span><strong><?= (int) $stats['open'] ?></strong><small>Com itens a fazer ou a entregar</small></article>
    <article class="panel stat-card"><span class="eyebrow">Aguardando produção</span><strong><?= (int) $stats['waiting'] ?></strong><small>Encomendas sem lote ainda</small></article>
    <article class="panel stat-card"><span class="eyebrow">A receber</span><strong><?= e(money($stats['receivable'])) ?></strong><small>Itens não pagos (entregues ou não)</small></article>
  </div>

  <section class="panel filter-panel"><form method="get" action="/gestor" class="filter-form">
    <label for="f-q">Buscar</label><input id="f-q" name="q" type="search" placeholder="Nº, nome, telefone ou e-mail" value="<?= e($filter['q']) ?>">
    <label for="f-ver">Mostrar</label><select id="f-ver" name="ver"><option value="abertos"<?= $filter['view'] === 'abertos' ? ' selected' : '' ?>>Em aberto</option><option value="todos"<?= $filter['view'] === 'todos' ? ' selected' : '' ?>>Todos</option></select>
    <label for="f-status">Situação</label><select id="f-status" name="status"><option value="">Qualquer</option><?php foreach (VendaService::STATUSES as $code => $label): ?><option value="<?= e($code) ?>"<?= $filter['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach ?></select>
    <label for="f-canal">Canal</label><select id="f-canal" name="canal"><option value="">Todos</option><?php foreach (VendaService::CHANNELS as $code => $label): ?><option value="<?= e($code) ?>"<?= $filter['channel'] === $code ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach ?></select>
    <label for="f-mes">Mês</label><select id="f-mes" name="mes"><option value="all">Todos</option><?php foreach ($months as $ym): ?><option value="<?= e($ym) ?>"<?= $filter['month'] === $ym ? ' selected' : '' ?>><?= e($monthLabel($ym)) ?></option><?php endforeach ?></select>
    <button class="button button-outline button-small" type="submit">Filtrar</button>
    <a class="button button-primary button-small" href="/gestor/controle/novo">+ Novo pedido</a>
  </form></section>

  <?php if (!$orders): ?><div class="panel empty-state"><h2>Nenhum pedido neste filtro.</h2><p>Pedidos da loja e lançamentos manuais aparecem aqui.</p></div>
  <?php else: ?>
  <div class="panel table-panel"><div class="table-scroll"><table class="data-table order-table">
    <thead><tr><th>Pedido</th><th>Cliente</th><th>Itens e situação</th><th>Data</th><th class="num">Total</th><th>Pagamento</th><th>Ações</th></tr></thead>
    <tbody>
    <?php foreach ($orders as $order):
        $no = (int) $order['order_no'];
        $wa = ClienteService::whatsappLink((string) $order['phone']);
        $allPaid = $order['total'] > 0 && $order['pending'] <= 0.004; ?>
      <tr>
        <td><strong>#<?= $no ?></strong><br><span class="tag tag-channel-<?= e($order['channel']) ?>"><?= e(VendaService::CHANNELS[$order['channel']] ?? $order['channel']) ?></span><?php if ($order['waiting_production']): ?><br><span class="tag tag-wait">Aguardando produção</span><?php endif ?></td>
        <td><strong><?= e($order['client_name']) ?></strong><br><small><?= e($order['phone']) ?></small><?= $order['client_email'] !== '' ? '<br><small>' . e($order['client_email']) . '</small>' : '' ?></td>
        <td class="items-cell">
          <?php foreach ($order['lines'] as $line): ?>
            <form method="post" action="/gestor" class="line-row"><?= csrfField() ?><input type="hidden" name="action" value="line_status"><input type="hidden" name="sale_id" value="<?= (int) $line['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
              <span class="line-text"><?= (int) $line['qty'] ?> × <?= e($line['flavor_name']) ?> <small><?= e($line['size_name']) ?></small>
                <?php if ($line['order_mode'] === 'encomenda'): ?><span class="tag tag-wait"><?= $line['batch_no'] ? 'Lote ' . (int) $line['batch_no'] : 'Encomenda' ?></span><?php endif ?></span>
              <select name="status" class="status-select status-ctl-<?= e($line['status']) ?>" aria-label="Situação de <?= e($line['flavor_name']) ?>" onchange="this.form.submit()">
                <?php foreach (VendaService::STATUSES as $code => $label): ?><option value="<?= e($code) ?>"<?= $line['status'] === $code ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach ?>
              </select>
              <noscript><button class="button button-outline button-small" type="submit">OK</button></noscript>
            </form>
          <?php endforeach ?>
          <details class="order-details"><summary>Detalhes, contato e entrega</summary>
            <form method="post" action="/gestor" class="form-stack"><?= csrfField() ?><input type="hidden" name="action" value="header_save"><input type="hidden" name="order_no" value="<?= $no ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
              <label>Telefone de contato<input name="contact_phone" type="tel" maxlength="30" value="<?= e($order['contact_phone']) ?>" placeholder="<?= e($order['client_phone']) ?>"></label>
              <label>Retirada ou entrega<select name="delivery_method"><option value="retirada"<?= $order['delivery_method'] === 'retirada' ? ' selected' : '' ?>>Retirada</option><option value="entrega"<?= $order['delivery_method'] === 'entrega' ? ' selected' : '' ?>>Entrega</option></select></label>
              <label>Endereço<input name="delivery_address" type="text" maxlength="255" value="<?= e($order['delivery_address']) ?>"></label>
              <label>Referência<input name="delivery_notes" type="text" maxlength="255" value="<?= e($order['delivery_notes']) ?>"></label>
              <label>Data combinada<input name="pickup_date" type="date" value="<?= e((string) $order['pickup_date']) ?>"></label>
              <label>Observação<input name="note" type="text" maxlength="500" value="<?= e($order['note']) ?>"></label>
              <button class="button button-outline button-small" type="submit">Salvar</button>
            </form>
            <form method="post" action="/gestor" class="inline-form"><?= csrfField() ?><input type="hidden" name="action" value="order_status"><input type="hidden" name="order_no" value="<?= $no ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
              <label class="small-label">Todos os itens: <select name="status" onchange="if(this.value) this.form.submit()"><option value="">Escolher…</option><?php foreach (VendaService::STATUSES as $code => $label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach ?></select></label>
            </form>
            <?php if (!empty($order['lines'])): ?><a class="text-link" href="/gestor/controle/editar?id=<?= (int) $order['lines'][0]['id'] ?>">Editar item em detalhe</a><?php endif ?>
          </details>
        </td>
        <td><?= e(date('d/m/Y', strtotime($order['order_date']))) ?><?= $order['pickup_date'] ? '<br><small>p/ ' . e(date('d/m', strtotime($order['pickup_date']))) . ' · ' . ($order['delivery_method'] === 'entrega' ? 'entrega' : 'retirada') . '</small>' : '' ?></td>
        <td class="num"><?= e(money($order['total'])) ?></td>
        <td><?php if ($allPaid): ?><span class="status status-ctl-pago">Pago</span><?php elseif ($order['received'] > 0): ?><span class="status status-ctl-entregue">Parcial</span><?php else: ?><span class="status status-ctl-a_fazer">A receber</span><?php endif ?>
          <form method="post" action="/gestor" class="inline-form"><?= csrfField() ?><input type="hidden" name="action" value="order_paid"><input type="hidden" name="order_no" value="<?= $no ?>"><input type="hidden" name="paid" value="<?= $allPaid ? '0' : '1' ?>"><input type="hidden" name="back" value="<?= e($back) ?>"><button class="text-button" type="submit"><?= $allPaid ? 'Desfazer' : 'Marcar pago' ?></button></form></td>
        <td class="actions">
          <?php if ($wa): ?><a class="button button-outline button-small" href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif ?>
          <button class="button button-outline button-small js-copy" type="button" data-message="<?= e($messages[$no]) ?>">Copiar confirmação</button>
          <form method="post" action="/gestor" class="inline-form" onsubmit="return confirm('Cancelar o pedido #<?= $no ?> e devolver o estoque?')"><?= csrfField() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="order_no" value="<?= $no ?>"><input type="hidden" name="back" value="<?= e($back) ?>"><button class="button button-danger button-small" type="submit">Cancelar</button></form>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div></div>
  <?php endif ?>
</section>
<script>
document.querySelectorAll('.js-copy').forEach(function (button) {
  button.addEventListener('click', function () {
    var text = button.dataset.message, original = button.textContent;
    function done() { button.textContent = 'Copiado!'; setTimeout(function () { button.textContent = original; }, 1800); }
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done); return; }
    var area = document.createElement('textarea'); area.value = text; document.body.appendChild(area); area.select();
    try { document.execCommand('copy'); done(); } catch (e) { window.prompt('Copie a mensagem:', text); } area.remove();
  });
});
</script>
