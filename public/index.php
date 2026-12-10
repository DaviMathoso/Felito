<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Controllers\{AdminController, AuthController, CatalogController, LoyaltyController, OrderController, PrivacyController};
use App\Controllers\{ControleCatalogoController, ControleClientesController, ControleEstoqueController, ControleRelatoriosController, ControleVendasController};

$routes = [
    'GET /' => [CatalogController::class, 'index'],
    'GET /carrinho' => [OrderController::class, 'cart'],
    'POST /carrinho' => [OrderController::class, 'cart'],
    'GET /checkout' => [OrderController::class, 'checkout'],
    'POST /checkout' => [OrderController::class, 'checkout'],
    'GET /pedidos' => [OrderController::class, 'index'],
    'GET /fidelidade' => [LoyaltyController::class, 'index'],
    'POST /fidelidade' => [LoyaltyController::class, 'index'],
    'GET /privacidade' => [PrivacyController::class, 'page'],
    'POST /privacidade' => [PrivacyController::class, 'page'],
    'GET /privacidade/exportar' => [PrivacyController::class, 'export'],
    'GET /termos' => [PrivacyController::class, 'terms'],
    'GET /politica-de-privacidade' => [PrivacyController::class, 'policy'],
    'GET /entrar' => [AuthController::class, 'login'],
    'POST /entrar' => [AuthController::class, 'login'],
    'GET /cadastro' => [AuthController::class, 'register'],
    'POST /cadastro' => [AuthController::class, 'register'],
    'POST /sair' => [AuthController::class, 'logout'],
    'GET /gestor' => [AdminController::class, 'dashboard'],
    'POST /gestor' => [AdminController::class, 'dashboard'],
    'GET /gestor/novo' => [AdminController::class, 'createOrder'],
    'POST /gestor/novo' => [AdminController::class, 'createOrder'],
    'GET /gestor/pedido' => [AdminController::class, 'order'],
    'POST /gestor/pedido' => [AdminController::class, 'order'],
    'GET /gestor/clientes' => [AdminController::class, 'customers'],
    'GET /gestor/receber' => [AdminController::class, 'receivables'],
    'POST /gestor/receber' => [AdminController::class, 'receivables'],
    'GET /gestor/produtos' => [AdminController::class, 'products'],
    'POST /gestor/produtos' => [AdminController::class, 'products'],
    'GET /gestor/estoque' => [AdminController::class, 'stock'],
    'POST /gestor/estoque' => [AdminController::class, 'stock'],
    'GET /gestor/fidelidade' => [LoyaltyController::class, 'manage'],
    'POST /gestor/fidelidade' => [LoyaltyController::class, 'manage'],
    'GET /gestor/privacidade' => [PrivacyController::class, 'manageRequests'],
    'POST /gestor/privacidade' => [PrivacyController::class, 'manageRequests'],
    // Controle de vendas do cliente (gestor)
    'GET /gestor/controle' => [ControleVendasController::class, 'index'],
    'POST /gestor/controle' => [ControleVendasController::class, 'index'],
    'GET /gestor/controle/novo' => [ControleVendasController::class, 'create'],
    'POST /gestor/controle/novo' => [ControleVendasController::class, 'create'],
    'GET /gestor/controle/editar' => [ControleVendasController::class, 'edit'],
    'POST /gestor/controle/editar' => [ControleVendasController::class, 'edit'],
    'GET /gestor/controle/exportar' => [ControleVendasController::class, 'export'],
    'POST /gestor/controle/importar' => [ControleVendasController::class, 'import'],
    'GET /gestor/controle/clientes' => [ControleClientesController::class, 'index'],
    'POST /gestor/controle/clientes' => [ControleClientesController::class, 'index'],
    'GET /gestor/controle/financeiro' => [ControleClientesController::class, 'finance'],
    'POST /gestor/controle/financeiro' => [ControleClientesController::class, 'finance'],
    'GET /gestor/controle/fidelidade' => [ControleClientesController::class, 'fidelity'],
    'POST /gestor/controle/fidelidade' => [ControleClientesController::class, 'fidelity'],
    'GET /gestor/controle/estoque' => [ControleEstoqueController::class, 'index'],
    'POST /gestor/controle/estoque' => [ControleEstoqueController::class, 'index'],
    'GET /gestor/controle/catalogo' => [ControleCatalogoController::class, 'index'],
    'POST /gestor/controle/catalogo' => [ControleCatalogoController::class, 'index'],
    'GET /gestor/controle/relatorios' => [ControleRelatoriosController::class, 'index'],
];

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path !== '/') $path = rtrim($path, '/');
$key = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . $path;

if (!isset($routes[$key])) {
    http_response_code(404);
    view('error', ['title' => 'Página não encontrada', 'message' => 'Este endereço não faz parte do catálogo Felito.']);
    exit;
}

[$controller, $method] = $routes[$key];
(new $controller())->$method();
