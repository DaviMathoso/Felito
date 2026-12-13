<?php
$title = 'Finalizar pedido — Felito';
$old = $old ?? [];
$fmtDate = static fn(string $d): string => date('d/m/Y', strtotime($d));
$method = $old['delivery_method'] ?? 'retirada';
$phoneValue = $old['phone'] ?? $phone;
$addressValue = $old['delivery_address'] ?? $savedAddress;
?>
<section class="content-layout">
  <div class="page-heading"><div><div class="eyebrow"><span class="dot"></span>Último passo</div><h1>Combine seu pedido</h1><p>Confirme seu contato, escolha retirada ou entrega e a data.</p></div><a class="text-link" href="/carrinho">← Voltar ao carrinho</a></div>
  <div class="checkout-grid">
    <section class="panel">
      <form method="post" action="/checkout" class="form-stack">
        <?= csrfField() ?>
        <div class="eyebrow"><span class="dot"></span>Confirme seu contato</div>
        <p class="muted-copy">Entraremos em contato por este número. Se estiver errado, corrija aqui mesmo.</p>
        <label for="phone">Telefone / WhatsApp</label><input id="phone" name="phone" type="tel" inputmode="tel" maxlength="30" required pattern="[0-9+() .\-]{8,30}" value="<?= e($phoneValue) ?>">
        <label class="check-row"><input type="checkbox" name="confirm_contact" value="1" required><span>Confirmo que este número está correto.</span></label>

        <div class="eyebrow"><span class="dot"></span>Retirada ou entrega</div>
        <div class="choice-row">
          <label class="check-row"><input type="radio" name="delivery_method" value="retirada"<?= $method === 'retirada' ? ' checked' : '' ?>><span>Vou retirar</span></label>
          <label class="check-row"><input type="radio" name="delivery_method" value="entrega"<?= $method === 'entrega' ? ' checked' : '' ?>><span>Quero entrega (frete combinado)</span></label>
        </div>
        <div id="delivery-fields">
          <label for="delivery_address">Endereço de entrega</label><input id="delivery_address" name="delivery_address" type="text" maxlength="255" placeholder="Rua, número, bairro, complemento" value="<?= e($addressValue) ?>">
          <label for="delivery_notes">Referência ou instruções <span class="optional">(opcional)</span></label><input id="delivery_notes" name="delivery_notes" type="text" maxlength="255" value="<?= e($old['delivery_notes'] ?? '') ?>">
        </div>

        <div class="eyebrow"><span class="dot"></span>Quando</div>
        <label for="pickup_date">Data desejada</label><input id="pickup_date" name="pickup_date" type="date" min="<?= e($deadline['min_date']) ?>" required value="<?= e($old['pickup_date'] ?? $deadline['min_date']) ?>">
        <p class="field-help">
          <?php if ($priced['has_stock'] && $priced['has_preorder']): ?>Pronta entrega: a partir de <?= e($fmtDate($deadline['stock_date'])) ?> · Encomenda: a partir de <?= e($fmtDate($deadline['preorder_date'])) ?>. Como há encomenda no pedido, a data mínima é a da encomenda.
          <?php elseif ($priced['has_preorder']): ?>Encomendas levam <?= (int) $deadline['preorder_days'] ?> dias úteis (a partir de <?= e($fmtDate($deadline['preorder_date'])) ?>).
          <?php else: ?>Pronta entrega: <?= (int) $deadline['stock_days'] ?> dia(s) útil(eis) (a partir de <?= e($fmtDate($deadline['stock_date'])) ?>).<?php endif ?>
        </p>
        <label for="note" class="small-label">Observação <span class="optional">(opcional)</span></label><textarea id="note" name="note" rows="2" maxlength="500" class="compact-textarea" placeholder="Algo que precisamos saber?"><?= e($old['note'] ?? '') ?></textarea>
        <button class="button button-primary button-full" type="submit">Enviar pedido</button>
        <p class="field-help centered">O pagamento (Pix) e o frete são combinados com a equipe na confirmação.</p>
      </form>
    </section>
    <aside class="panel summary-panel summary-aside"><div class="eyebrow">Seu pedido</div><div class="summary-lines">
      <?php foreach ($priced['lines'] as $line): ?>
        <div class="summary-line"><span><?= (int) $line['qty'] ?> × <?= e($line['flavor_name']) ?> <small><?= e($line['size_name']) ?><?= $line['mode'] === 'encomenda' ? ' · encomenda' : '' ?></small></span><strong><?= e(money($line['price_cents'] * $line['qty'] / 100)) ?></strong></div>
      <?php endforeach ?>
    </div><div class="summary-total-row"><span>Produtos</span><strong><?= e(money($priced['total_cents'] / 100)) ?> + Frete</strong></div></aside>
  </div>
</section>
<script>
(function () {
  var radios = document.querySelectorAll('input[name=delivery_method]');
  var box = document.getElementById('delivery-fields');
  var address = document.getElementById('delivery_address');
  function sync() {
    var delivery = document.querySelector('input[name=delivery_method]:checked').value === 'entrega';
    box.hidden = !delivery;
    address.required = delivery;
  }
  radios.forEach(function (r) { r.addEventListener('change', sync); });
  sync();
})();
</script>
