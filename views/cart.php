<?php
$title = 'Seu carrinho — Felito';
$fmtDate = static fn(string $d): string => date('d/m/Y', strtotime($d));
?>
<section class="content-layout">
  <div class="page-heading"><div><div class="eyebrow"><span class="dot"></span>Quase na hora de saborear</div><h1>Seu carrinho</h1><p>Revise os sabores e as quantidades do seu pedido.</p></div><a class="text-link" href="/">← Continuar escolhendo</a></div>
  <?php if (!$priced['lines']): ?>
    <div class="panel empty-state"><div class="empty-mark" aria-hidden="true">F</div><h2>Seu carrinho ainda está vazio.</h2><p>Escolha um sabor e ele aparece aqui.</p><a class="button button-primary" href="/">Ver sabores</a></div>
  <?php else: ?>
    <?php foreach ($priced['problems'] as $problem): ?><div class="notice notice-error" role="alert"><?= e($problem) ?></div><?php endforeach ?>
    <form method="post" action="/carrinho" class="cart-list">
      <?= csrfField() ?><input type="hidden" name="action" value="update">
      <?php foreach ($priced['lines'] as $line):
          $key = $keys[$line['mode'] . $line['flavor_id'] . '|' . $line['size_id']] ?? '';
          $subtotal = $line['price_cents'] * $line['qty'] / 100; ?>
        <article class="cart-row panel">
          <div class="cart-product"><div><h2><?= e($line['flavor_name']) ?></h2>
            <p><?= e($line['size_name']) ?> · <?= e(priceFreight($line['price_cents'] / 100)) ?></p>
            <span class="tag"><?= $line['mode'] === 'encomenda' ? 'Sob encomenda · ' . (int) $deadline['preorder_days'] . ' dias úteis' : 'Pronta entrega · ' . (int) $deadline['stock_days'] . ' dia(s) útil(eis)' ?></span></div></div>
          <div class="quantity-form"><label for="qty-<?= e($key) ?>">Quantidade</label>
            <input id="qty-<?= e($key) ?>" name="items[<?= e($key) ?>]" type="number" inputmode="numeric" min="0" max="<?= $line['mode'] === 'estoque' ? (int) ($line['max'] ?? 99) : 99 ?>" value="<?= (int) $line['qty'] ?>">
            <span class="field-help">0 remove</span></div>
          <div class="cart-subtotal"><span>Subtotal</span><strong><?= e(money($subtotal)) ?></strong>
            <button class="text-button danger-text" type="submit" form="remove-<?= e(md5($key)) ?>">Remover</button></div>
        </article>
      <?php endforeach ?>
      <div class="form-row-end"><button class="button button-outline button-small" type="submit">Atualizar quantidades</button></div>
    </form>
    <?php foreach ($priced['lines'] as $line): $key = $keys[$line['mode'] . $line['flavor_id'] . '|' . $line['size_id']] ?? ''; ?>
      <form id="remove-<?= e(md5($key)) ?>" method="post" action="/carrinho" hidden><?= csrfField() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="key" value="<?= e($key) ?>"></form>
    <?php endforeach ?>
    <section class="panel summary-panel">
      <div><span class="eyebrow">Total dos produtos</span><p class="summary-total"><?= e(money($priced['total_cents'] / 100)) ?> <small>+ Frete</small></p>
        <?php if ($priced['has_stock'] && $priced['has_preorder']): ?>
          <p class="muted-copy">Seu pedido tem dois prazos: itens de pronta entrega a partir de <strong><?= e($fmtDate($deadline['stock_date'])) ?></strong> e encomendas a partir de <strong><?= e($fmtDate($deadline['preorder_date'])) ?></strong> (<?= (int) $deadline['preorder_days'] ?> dias úteis). A retirada de tudo junto fica para a data da encomenda.</p>
        <?php elseif ($priced['has_preorder']): ?>
          <p class="muted-copy">Encomendas levam <?= (int) $deadline['preorder_days'] ?> dias úteis: a partir de <strong><?= e($fmtDate($deadline['preorder_date'])) ?></strong>.</p>
        <?php else: ?>
          <p class="muted-copy">Pronta entrega: a partir de <strong><?= e($fmtDate($deadline['stock_date'])) ?></strong> (<?= (int) $deadline['stock_days'] ?> dia(s) útil(eis)).</p>
        <?php endif ?>
        <p class="muted-copy">O estoque é confirmado novamente ao concluir o pedido. O frete é combinado à parte.</p></div>
      <a class="button button-primary<?= $priced['problems'] ? ' button-disabled' : '' ?>" href="/checkout">Continuar</a>
    </section>
  <?php endif ?>
</section>
