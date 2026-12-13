<?php
$navItems = [
    'pedidos' => ['/gestor', 'Pedidos'], 'vendas' => ['/gestor/controle', 'Lançamentos'], 'clientes' => ['/gestor/controle/clientes', 'Clientes'],
    'financeiro' => ['/gestor/controle/financeiro', 'Financeiro'], 'estoque' => ['/gestor/controle/estoque', 'Estoque e produção'],
    'catalogo' => ['/gestor/controle/catalogo', 'Produtos'], 'relatorios' => ['/gestor/controle/relatorios', 'Relatórios'],
    'fidelidade' => ['/gestor/controle/fidelidade', 'Selos'], 'pontos' => ['/gestor/fidelidade', 'Pontos online'], 'privacidade' => ['/gestor/privacidade', 'Privacidade'],
];
$navActive = $navActive ?? ($name === 'admin_loyalty' ? 'pontos' : ($name === 'admin_privacy' ? 'privacidade' : ''));
?>
<div class="manager-tools"><nav class="manager-nav" aria-label="Menu de gestão"><?php foreach ($navItems as $key => [$href, $label]): ?><a<?= $navActive === $key ? ' class="active" aria-current="page"' : '' ?> href="<?= e($href) ?>"><?= e($label) ?></a><?php endforeach ?></nav></div>
