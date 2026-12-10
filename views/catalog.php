<?php
$title = 'Sabores artesanais — Felito';
$sections = [
    ['id' => 'disponiveis', 'eyebrow' => 'Com saldo agora', 'title' => 'Sabores disponíveis', 'mode' => 'stock', 'items' => $available, 'empty' => 'Nenhum sabor com saldo neste momento. Os sabores sob encomenda continuam na lista abaixo.'],
    ['id' => 'encomenda', 'eyebrow' => 'Produção sob pedido', 'title' => 'Sabores sob encomenda', 'mode' => 'preorder', 'items' => $catalog, 'empty' => 'O catálogo ainda não tem sabores cadastrados.'],
];
?>
  <section class="panel">
    <div class="hero">
      <div class="hero-main">
        <div class="eyebrow"><span class="dot"></span>Formulação artesanal</div>
        <h1>Um bom sorvete pede tempo.</h1>
        <p>Ingredientes selecionados, receitas feitas em pequenos lotes e sabores para deixar o dia mais gostoso. O que está no freezer sai em 1 dia útil; o que for sob encomenda, em 5 dias úteis.</p>
      </div>
      <div class="hero-meta"><span>Produção artesanal</span><span>Entrega com frete à parte</span><span>Feito com carinho, lote a lote</span></div>
    </div>
    <?php foreach ($sections as $section): ?>
    <div class="section-heading" id="<?= e($section['id']) ?>"><div><div class="eyebrow"><span class="dot"></span><?= e($section['eyebrow']) ?></div><h2><?= e($section['title']) ?></h2></div><span class="result-count"><?= count($section['items']) ?> opções</span></div>
    <?php if (!$section['items']): ?>
      <div class="empty-state"><h2><?= e($section['empty']) ?></h2></div>
    <?php else: ?>
      <div class="product-grid">
        <?php foreach ($section['items'] as $index => $product):
            $productId = (int) $product['id'];
            $inCart = (int) ($cart[$productId][$section['mode']] ?? 0);
        ?>
          <article class="product-card" id="produto-<?= $productId ?>-<?= e($section['mode']) ?>">
            <div class="product-art art-<?= $index % 3 ?>"><?php if (!empty($product['image_path'])): ?><img class="product-image" src="<?= e($product['image_path']) ?>" alt="Sorvete de <?= e($product['name']) ?>"><?php else: ?><span class="art-orbit" aria-hidden="true"></span><span class="art-label" aria-hidden="true">FELITO · LOTE ARTESANAL</span><?php endif ?>
              <?php if ($product['is_featured'] && $section['mode'] === 'stock'): ?><span class="badge">Em estoque</span><?php endif ?>
              <?php if ($section['mode'] === 'preorder'): ?><span class="badge badge-order">Sob encomenda</span><?php endif ?>
            </div>
            <div class="product-copy">
              <div class="product-heading"><h3><?= e($product['name']) ?></h3><span class="price"><?= moneyFreight($product['price']) ?></span></div>
              <p><?= e($product['description']) ?></p>
              <div class="product-meta"><span><?= e($product['size_label']) ?></span><?php if ($section['mode'] === 'stock'): ?><span>·</span><span><?= (int) $product['stock_qty'] ?> <?= (int) $product['stock_qty'] === 1 ? 'unidade disponível' : 'unidades disponíveis' ?></span><?php else: ?><span>·</span><span>Produzido para o seu pedido</span><?php endif ?></div>
              <form method="post" action="/carrinho" class="product-action">
                <?= csrfField() ?><input type="hidden" name="action" value="add"><input type="hidden" name="product_id" value="<?= $productId ?>"><input type="hidden" name="fulfillment" value="<?= e($section['mode']) ?>">
                <button class="button button-primary" type="submit">Adicionar ao carrinho <span aria-hidden="true">+</span></button>
                <p class="qty-feedback" data-qty-for="<?= $productId ?>-<?= e($section['mode']) ?>"<?= $inCart > 0 ? '' : ' hidden' ?>>No carrinho: <strong><?= $inCart ?></strong></p>
              </form>
            </div>
          </article>
        <?php endforeach ?>
      </div>
    <?php endif ?>
    <?php endforeach ?>
    <div class="principles">
      <div class="principle"><div class="eyebrow">01 / Pequenos lotes</div><p>Produzimos em quantidades cuidadosas para manter a qualidade de cada receita.</p></div>
      <div class="principle"><div class="eyebrow">02 / Entrega padrão</div><p>Sabores com saldo saem em 1 dia útil. O frete é combinado à parte.</p></div>
      <div class="principle"><div class="eyebrow">03 / Sob encomenda</div><p>Qualquer sabor do catálogo pode ser pedido. A produção leva até 5 dias úteis.</p></div>
    </div>
  </section>
  <script>
    document.querySelectorAll('form.product-action').forEach((form) => {
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button');
        const data = new FormData(form);
        data.set('ajax', '1');
        button.disabled = true;
        try {
          const response = await fetch('/carrinho', { method: 'POST', body: data, headers: { Accept: 'application/json' } });
          const payload = await response.json();
          const mode = data.get('fulfillment');
          const feedback = form.querySelector('[data-qty-for]');
          if (payload.ok && feedback) {
            feedback.hidden = false;
            feedback.querySelector('strong').textContent = payload.quantity;
            const counter = document.getElementById('cart-count');
            if (counter) counter.textContent = payload.cart_count;
            button.dataset.label = button.dataset.label || button.innerHTML;
            button.innerHTML = 'Adicionado <span aria-hidden="true">✓</span>';
            window.setTimeout(() => { button.innerHTML = button.dataset.label; }, 900);
          } else {
            window.alert(payload.message || 'Não foi possível adicionar este sabor.');
          }
        } catch (error) {
          form.submit();
        } finally {
          button.disabled = false;
        }
      });
    });
  </script>
