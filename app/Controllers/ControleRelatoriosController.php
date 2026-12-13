<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\RelatorioService;
use App\Services\VendaService;

/** Relatórios de vendas (visão geral, mensal, produtos e clientes) e resumo mensal. */
final class ControleRelatoriosController
{
    private const TABS = ['painel' => 'Painel gerencial', 'visao' => 'Visão geral', 'mensal' => 'Por mês', 'produtos' => 'Produtos', 'clientes' => 'Clientes'];

    public function index(): void
    {
        \requireAdmin();
        $reports = new RelatorioService();
        $sales = new VendaService();
        $tab = (string) ($_GET['aba'] ?? 'painel');
        $tab = isset(self::TABS[$tab]) ? $tab : 'painel';
        $month = (string) ($_GET['mes'] ?? 'all');
        if ($month !== 'all' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = 'all';

        $data = ['title' => 'Relatórios de vendas — Felito', 'tab' => $tab, 'tabs' => self::TABS, 'month' => $month, 'months' => $sales->months()];
        if ($tab === 'painel') {
            $valid = static fn(string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
            $from = (string) ($_GET['de'] ?? '');
            $to = (string) ($_GET['ate'] ?? '');
            if (!$valid($from)) $from = date('Y-m-01', strtotime('-5 months'));
            if (!$valid($to)) $to = date('Y-m-d');
            if ($from > $to) [$from, $to] = [$to, $from];
            $data += ['from' => $from, 'to' => $to, 'dash' => $reports->dashboard($from, $to)];
        } elseif ($tab === 'visao') {
            $data['overview'] = $reports->overview();
        } elseif ($tab === 'mensal') {
            $data['monthly'] = $reports->monthly();
        } elseif ($tab === 'produtos') {
            $data['products'] = $reports->products($month);
        } else {
            $data['clients'] = $reports->topClients($month);
        }
        \view('controle_relatorios', $data);
    }
}
