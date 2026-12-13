<?php
$controleActive = 'vendas';
$controleTitle = 'Prévia da importação';
$controleLead = 'Nada foi gravado ainda. Confira o resultado e confirme para importar.';
$labels = ['ok' => 'Importar', 'duplicada' => 'Duplicada', 'conflito' => 'Conflito', 'invalida' => 'Inválida'];
?>
<section class="content-layout manager-layout">
  <?php require BASE_PATH . '/views/controle_nav.php'; ?>
  <div class="stat-grid stat-grid-4">
    <article class="panel stat-card"><span class="eyebrow">Serão importadas</span><strong><?= (int) $preview['imported'] ?></strong><small><?= e($fileName) ?></small></article>
    <article class="panel stat-card"><span class="eyebrow">Duplicadas</span><strong><?= (int) $preview['duplicates'] ?></strong><small>Já existem no sistema</small></article>
    <article class="panel stat-card"><span class="eyebrow">Conflitos</span><strong><?= (int) $preview['conflicts'] ?></strong><small>Pedido de outro cliente (não sobrescreve)</small></article>
    <article class="panel stat-card"><span class="eyebrow">Ignoradas no total</span><strong><?= (int) $preview['skipped'] ?></strong><small>Inválidas, duplicadas ou em conflito</small></article>
  </div>
  <section class="panel manager-form-panel"><div class="eyebrow"><span class="dot"></span>Primeiras linhas</div>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>Linha</th><th>Resultado</th><th>Pedido</th><th>Cliente</th><th>Item</th><th>Observação</th></tr></thead><tbody>
      <?php foreach ($preview['preview'] as $row): ?><tr><td><?= (int) $row['line'] ?></td><td><span class="tag<?= $row['state'] === 'ok' ? '' : ' tag-wait' ?>"><?= e($labels[$row['state']] ?? $row['state']) ?></span></td><td><?= $row['order'] ? '#' . (int) $row['order'] : '—' ?></td><td><?= e($row['client']) ?></td><td><?= e($row['what']) ?></td><td><?= e($row['reason']) ?></td></tr><?php endforeach ?>
    </tbody></table></div>
    <?php foreach ($preview['notes'] as $n): ?><p class="field-help"><?= e($n) ?></p><?php endforeach ?>
    <p class="field-help"><?= $adjust ? 'O estoque SERÁ baixado conforme os itens importados.' : 'O estoque não será alterado (apenas histórico).' ?> Pedidos importados recebem canal "Importado".</p>
    <form method="post" action="/gestor/controle/importar" class="form-row-end"><?= csrfField() ?><input type="hidden" name="action" value="confirm">
      <label class="check-row"><input type="checkbox" name="allow_duplicates" value="1"><span>Importar também as duplicadas</span></label>
      <button class="button button-primary button-auto" type="submit"<?= $preview['imported'] + $preview['duplicates'] === 0 ? ' disabled' : '' ?>>Confirmar importação</button>
      <a class="button button-outline button-small" href="/gestor/controle">Cancelar</a>
    </form>
  </section>
</section>
