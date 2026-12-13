# Importação de histórico de pedidos

Gestor → Lançamentos → Planilhas → Importar. O processo tem duas etapas: **prévia** (nada é gravado) e **confirmação**.

## Formato (CSV com `;`, UTF-8, até 2 MB e 5000 linhas) — também aceita JSON `{"items":[...]}` ou lista
| Coluna | Obrigatória | Formato |
|---|---|---|
| pedido | não | número (vazio = numeração automática). Linhas com o mesmo número formam um pedido |
| data | não | `AAAA-MM-DD` ou `DD/MM/AAAA` (vazio = hoje) |
| cliente | sim | texto até 120 caracteres (cria o cliente se não existir) |
| telefone | não | texto |
| email | não | e-mail válido (opcional) |
| local | não | nome de um local; vazio = local escolhido na tela |
| tam | sim | ex.: `480 mL` (tamanho novo é criado com volume 1 mL; ajuste depois) |
| qtd | sim | inteiro 1–9999 |
| sabor | sim | texto (sabor novo é cadastrado) |
| valor | não | `30,00` ou `30.00` (resgate = 0) |
| status | não | A Fazer, À Entregar, Entregue, Pago, Cancelado, Resgate (vazio = A Fazer) |
| pago | não | `sim`/`1` marca como pago sem mudar a entrega |

Exemplo: `docs/exemplo-importacao.csv`.

## Proteções
* Linha idêntica a uma existente (pedido, cliente, data, sabor, tamanho, quantidade) é **ignorada como duplicada** (opção de importar mesmo assim na confirmação).
* Número de pedido que já pertence a **outro cliente** é conflito: a linha é ignorada, nada é sobrescrito.
* **Sem baixa de estoque** por padrão (marque "Dar baixa no estoque" só se o estoque ainda não reflete esses pedidos).
* Tudo em uma transação; a prévia usa a mesma lógica e desfaz no fim. Pedidos importados recebem canal "Importado".
* A exportação gera o mesmo formato (com a coluna `pago`), então exportar e importar fecham o ciclo.
