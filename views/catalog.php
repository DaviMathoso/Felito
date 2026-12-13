<?php
$title = 'Sorvete artesanal feito em casa — Felito';
$sizeRow = static function (string $mode, array $flavor, array $row, array $inCart, ?int $max): string {
    $key = cartKey($mode, (int) $flavor['id'], (int) $row['size']['id']);
    ob_start(); ?>
    <form method="post" action="/carrinho/adicionar" class="size-row js-add-form" data-key="<?= e($key) ?>">
      <?= csrfField() ?><input type="hidden" name="mode" value="<?= e($mode) ?>"><input type="hidden" name="flavor_id" value="<?= (int) $flavor['id'] ?>"><input type="hidden" name="size_id" value="<?= (int) $row['size']['id'] ?>"><input type="hidden" name="back" value="/">
      <div class="size-info"><strong><?= e($row['size']['name']) ?></strong><span class="price"><?= e(priceFreight($row['price'])) ?></span><?php if ($max !== null): ?><small class="muted"><?= $max ?> <?= $max === 1 ? 'unidade' : 'unidades' ?></small><?php endif ?></div>
      <div class="size-actions">
        <div class="stepper" role="group" aria-label="Quantidade de <?= e($flavor['name']) ?> <?= e($row['size']['name']) ?>">
          <button type="button" class="step-minus" aria-label="Diminuir">−</button><input name="qty" type="number" inputmode="numeric" min="1" max="<?= $max ?? 99 ?>" value="1" aria-label="Quantidade"><button type="button" class="step-plus" aria-label="Aumentar">+</button>
        </div>
        <button class="button button-primary button-small" type="submit">Adicionar</button>
      </div>
      <span class="in-cart" data-in-cart="<?= e($key) ?>"<?= isset($inCart[$key]) ? '' : ' hidden' ?>>No carrinho: <b><?= (int) ($inCart[$key] ?? 0) ?></b></span>
    </form>
    <?php return (string) ob_get_clean();
};
$card = static function (string $mode, array $entry, array $inCart) use ($sizeRow): string {
    $f = $entry['flavor'];
    ob_start(); ?>
    <article class="product-card">
      <div class="product-art art-<?= (int) $f['id'] % 3 ?>"><?php if (!empty($f['image_path'])): ?><img class="product-image" src="<?= e($f['image_path']) ?>" alt="Sorvete de <?= e($f['name']) ?>" loading="lazy"><?php else: ?><span class="art-orbit" aria-hidden="true"></span><span class="art-label" aria-hidden="true">FELITO · FEITO EM CASA</span><?php endif ?>
        <?php if ((int) $f['is_featured'] === 1 && $mode === 'estoque'): ?><span class="badge">Queridinho da casa</span><?php endif ?>
        <?php if ($mode === 'encomenda'): ?><span class="badge badge-order">Sob encomenda</span><?php endif ?>
      </div>
      <div class="product-copy">
        <h3><?= e($f['name']) ?></h3>
        <?php if (!empty($f['description'])): ?><p><?= e($f['description']) ?></p><?php endif ?>
        <div class="size-list"><?php foreach ($entry['sizes'] as $row) echo $sizeRow($mode, $f, $row, $inCart, $mode === 'estoque' ? (int) $row['qty'] : null) ?></div>
      </div>
    </article>
    <?php return (string) ob_get_clean();
};
$lineNames = ['tradicional' => 'Tradicionais', 'zero_lactose' => 'Zero Lactose'];
?>
  <section class="panel">
    <div class="hero">
      <div class="hero-main">
        <div class="eyebrow"><span class="dot"></span>Feito em casa, com carinho</div>
        <h1>Sorvete de panela, do jeito que a vó faz.</h1>
        <p>Receitas caseiras, feitas em pequenos lotes e com ingrediente de verdade. Escolha o que já está pronto ou encomende o seu sabor preferido.</p>
      </div>
      <div class="hero-meta"><span>Pronta entrega: <?= (int) $deadline['stock_days'] ?> dia(s) útil(eis)</span><span>Sob encomenda: <?= (int) $deadline['preorder_days'] ?> dias úteis</span><span>Valores + frete, combinado com você</span></div>
    </div>

    <div class="section-heading" id="disponiveis"><div><div class="eyebrow"><span class="dot"></span>Pronta entrega</div><h2>Sabores disponíveis</h2><p class="muted-copy">Já estão no nosso freezer. Retirada ou entrega em até <?= (int) $deadline['stock_days'] ?> dia(s) útil(eis).</p></div><span class="result-count"><?= count($store['available']) ?> <?= count($store['available']) === 1 ? 'sabor' : 'sabores' ?></span></div>
    <?php if (!$store['available']): ?>
      <div class="empty-state"><h2>Os potes acabaram por enquanto.</h2><p>Mas você pode encomendar o seu sabor logo abaixo. Fazemos com carinho em até <?= (int) $deadline['preorder_days'] ?> dias úteis.</p></div>
    <?php else: ?>
      <div class="product-grid"><?php foreach ($store['available'] as $entry) echo $card('estoque', $entry, $inCart) ?></div>
    <?php endif ?>

    <div class="section-heading" id="encomenda"><div><div class="eyebrow"><span class="dot"></span>Feito para você</div><h2>Sabores sob encomenda</h2><p class="muted-copy"><strong>Atenção:</strong> encomendas levam <?= (int) $deadline['preorder_days'] ?> dias úteis para ficar prontas. Se o seu pedido tiver itens de pronta entrega e encomendas, a data de retirada segue o prazo da encomenda.</p></div></div>
    <?php foreach ($lineNames as $line => $label): $list = $store['preorder'][$line] ?? []; if (!$list) continue; ?>
      <div class="line-heading"><h3><?= e($label) ?></h3><span class="tag">Pedido mínimo: <?= (int) $store['min'][$line] ?> <?= (int) $store['min'][$line] === 1 ? 'unidade' : 'unidades' ?></span></div>
      <div class="product-grid"><?php foreach ($list as $entry) echo $card('encomenda', $entry, $inCart) ?></div>
    <?php endforeach ?>
    <?php if (!array_filter($store['preorder'])): ?><div class="empty-state"><p>Nenhum sabor está aceitando encomendas no momento.</p></div><?php endif ?>

    <div class="principles">
      <div class="principle"><div class="eyebrow">01 / Pequenos lotes</div><p>Fazemos pouquinho de cada vez para o sabor chegar sempre fresco.</p></div>
      <div class="principle"><div class="eyebrow">02 / Ingrediente de verdade</div><p>Receita simples, daquelas de casa de vó, sem frufru.</p></div>
      <div class="principle"><div class="eyebrow">03 / Frete à parte</div><p>O valor do frete é combinado com você pelo WhatsApp, conforme o endereço.</p></div>
    </div>
  </section>
  <div class="toast-region" id="toast-region" role="status" aria-live="polite"></div>
  <script src="/assets/shop.js" defer></script>
