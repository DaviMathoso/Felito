# Integração loja × controle, encomendas e produção (migration 003)

## Decisão de arquitetura
A separação antiga (loja em `products/orders`, controle em `ctl_*`) criava dois estoques, duas numerações de pedido, dois relatórios e duas fidelidades,
o que impedia o fluxo **Cliente → Pedido → Encomenda → Produção → Lote → Estoque → Entrega → Financeiro → Relatórios**.
Por isso, a partir da migration 003:

| Assunto | Fonte única |
|---|---|
| Sabores, tamanhos, preços, locais | `ctl_flavors`, `ctl_sizes`, `ctl_prices`, `ctl_locations` |
| Estoque e histórico | `ctl_stock`, `ctl_stock_movements` |
| Pedido (cabeçalho) | `ctl_orders` (canal `loja`, `manual` ou `importado`) |
| Itens, entrega e pagamento | `ctl_sales` |
| Produção | `ctl_batches`, `ctl_batch_items`, `ctl_batch_allocations` |

`orders`/`order_items` continuam existindo **apenas** como espelho da loja (Meus pedidos, pontos online, privacidade). O status de `orders` é derivado das linhas
de `ctl_sales` (`OrderService::syncFromSales`). A tabela `products`, o `StockService` (alertas/fechamento mensal) e as telas `/gestor/produtos` e `/gestor/estoque` antigas
ficaram **legadas**: as rotas redirecionam para Produtos e Estoque do controle. Nada foi apagado do banco.

## Regras de negócio
* **Vitrine**: *Sabores disponíveis* = saldo > 0 nos locais marcados "Na loja" (Estoque → Locais; sem marcação, usa o local padrão), só tamanhos com saldo e preço.
  *Sabores sob encomenda* = sabores com "aceita encomenda"; a linha Zero Lactose só lista sabores marcados "pode ser Zero Lactose".
* **Zero Lactose** = tamanhos da linha `zero_lactose` (ex.: "240 mL Zero Lactose") com preço próprio em Preços. Estoque, custo e relatórios funcionam sem alteração.
* **Prazos (dias úteis, seg–sex, sem feriados cadastrados)**: pronta entrega 1, encomenda 5 (ajustável em Produtos → Encomendas e prazos). Carrinho misto: a data mínima é a da encomenda, e os dois prazos são mostrados.
* **Pedido mínimo** por linha (Tradicional / Zero Lactose): soma das unidades de encomenda da linha no carrinho.
* **Preço**: sempre "R$ 30,00 + Frete"; o frete nunca entra no valor.
* **Pronta entrega** baixa o estoque ao criar o pedido (e é conferida com trava de linha). Pedido da loja só de pronta entrega expira em 5 dias corridos (`scripts/maintenance.php`);
  encomenda nunca expira sozinha.
* **Encomenda** (`order_mode = 'encomenda'`): não baixa estoque. Ao registrar um lote, escolha "Atender encomenda" na linha: o saldo do lote entra no estoque e **apenas a quantidade da
  encomenda sai na hora** (separação; `stock_applied = 1`, movimento `venda` com `batch_id`), a linha vai para *À Entregar*, e o excedente fica disponível. A quantidade produzida precisa cobrir a encomenda inteira.
  Excluir o lote devolve a encomenda para *A Fazer*. Cancelar a linha devolve o estoque e a encomenda volta a aguardar produção.
* **Pagamento independente da entrega**: `ctl_sales.paid`. *Pago* = entregue + pago. Dá para pagar antes de entregar ("Marcar pago") e entregar sem pagar (Entregue + A receber).
  "A receber" = `paid = 0`, status A Fazer/À Entregar/Entregue, valor > 0 (cancelado nunca cobra).
* **Relatórios**: faturamento = vendas efetivas (sem Cancelado e sem Resgate); recebido = `paid = 1`. Resgate de fidelidade tem valor 0 e não conta como venda.
* **Clientes**: `ctl_clients.user_id` (único, opcional) liga o cliente comercial à conta da loja sem duplicar; clientes sem conta continuam existindo.

## Rastreabilidade (sem depender de texto livre)
cliente (`ctl_clients`: e-mail, telefone) → pedido (`ctl_orders.order_no`) → linha (`ctl_sales`) → `ctl_batch_allocations` → item do lote → lote (`ctl_batches.batch_no`, data) →
`ctl_stock_movements` (`sale_id`, `order_no`, `batch_id`). `PedidoService::trace($orderNo)` devolve pedido, lote, data, produzido, destinado e excedente.

## Aplicar
Backup e depois:
```bash
docker compose exec -T db mariadb -uroot -pfelito_root_local felito < database/migrations/003_integracao_pedidos_producao.sql
```
A migration é idempotente. Bancos novos já recebem tudo pelo `schema.sql`. Em bancos existentes, cadastre/ative os sabores (descrição, "aceita encomenda"), marque o local "Na loja" e confira os preços:
o catálogo antigo de `products` **não** é migrado automaticamente (eram potes de 500 ml, sem equivalência segura com a matriz sabor × tamanho).

## Testes (local, em Docker — nunca direto no banco de produção)
A imagem Docker não inclui `tests/`; copie o script para dentro do container `web` antes de rodar:
```bash
docker compose up -d --build --wait
docker compose exec web mkdir -p tests/services
docker compose cp tests/services/scenarios.php web:/var/www/html/tests/services/scenarios.php
docker compose exec web php tests/services/scenarios.php
```
Os 6 cenários rodam numa transação que é desfeita no fim.

Para testar o **upgrade com os dados reais**, importe um backup da produção em um banco separado do MariaDB local, aplique a migration e rode o script apontando para ele:
```bash
docker compose exec db mariadb -uroot -pfelito_root_local -e "CREATE DATABASE felito_upgrade CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
docker compose exec -T db mariadb -uroot -pfelito_root_local felito_upgrade < ../backup-producao.sql
docker compose exec -T db mariadb -uroot -pfelito_root_local felito_upgrade < database/migrations/003_integracao_pedidos_producao.sql
docker compose exec -e DB_NAME=felito_upgrade -e DB_USER=root -e DB_PASS=felito_root_local web php tests/services/scenarios.php
```
`tests/hosting/smoke.mjs` é o teste HTTP do pacote de hospedagem (exige `tests/hosting/compose.yaml` e um pacote gerado); é opcional.
