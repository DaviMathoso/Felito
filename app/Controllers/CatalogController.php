<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\CatalogoService;
use App\Services\OrderService;

/** Vitrine: pronta entrega (estoque real) e encomendas (sob produção), sempre a partir do cadastro do controle. */
final class CatalogController
{
    public function index(): void
    {
        $store = (new CatalogoService())->storefront();
        $inCart = [];
        foreach (\cartItems() as $item) $inCart[$item['key']] = $item['qty'];
        $deadline = (new OrderService())->deadlines(true, true);
        \view('catalog', ['store' => $store, 'inCart' => $inCart, 'deadline' => $deadline]);
    }
}
