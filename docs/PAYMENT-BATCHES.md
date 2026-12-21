<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Lotes de pagamento

Um **lote de pagamento** reúne pagamentos (Pix por chave, Pix por dados
bancários, TED ou transferência no mesmo banco) que saem da conta de uma
**conexão bancária** do LibreFinance, numa data e hora marcadas, depois de
aprovados por pessoas. Serve para pagar de uma vez a produção dos cooperados,
fornecedores ou qualquer lista de contas a pagar, sem digitar pagamento por
pagamento no aplicativo do banco.

O lote só funciona com uma conexão cujo provedor (app do banco) implementa o
contrato de pagamentos (`OutboundPaymentProviderInterface`, ver
[MODULES.md](MODULES.md#outbound-payments-contract-banking-providers)). Sem
isso o LibreFinance recusa o lote (`payments_unsupported`).

## Na tela

Menu **Finanças > Pagamentos** (aparece quando o módulo bancário está ativo):

- **Novo lote de pagamento**: escolha a conexão, a descrição, a data e a hora
  (horário de Brasília). **Adicionar contas a pagar em aberto** lista as contas
  a pagar e faturas de fornecedor em aberto, com busca e "Selecionar todas";
  as escolhidas entram com o valor em aberto (pode ser reduzido). Para cada
  favorecido, escolha a forma de pagamento (chave Pix ou dados bancários). Se o
  contato tem CPF/CNPJ, ele já vem como CPF/CNPJ do favorecido e como chave Pix
  sugerida; o banco confirma se a chave existe. Contas a pagar exigem a conta
  de despesa usada na baixa.
- Em **Movimentações**, o botão **Pagar em lote** abre essa mesma tela já na
  escolha das contas a pagar.
- No detalhe do lote: **Enviar para aprovação**, **Editar** (volta para
  rascunho e exige nova aprovação), **Aprovar pagamentos** (pede a confirmação
  do total e da data), **Verificar situação com o banco** e **Cancelar lote**.
  A situação de cada pagamento, a falha informada pelo banco e se a baixa foi
  registrada aparecem por item.
- **Regras de aprovação** (só o dono): regra do espaço inteiro ou de uma
  conexão, número de aprovadores, valor a partir do qual exige dois, se quem
  preparou pode aprovar e os membros que aprovam sozinhos.

## Fluxo

```
rascunho -> aguardando aprovação -> aprovado -> em execução -> concluído
   ^               |                   |                    \-> concluído com falhas
   +---------------+-------------------+  (qualquer alteração)  \-> cancelado
```

1. **Preparar** (`payments.prepare`: operador, gestor ou dono): escolha a
   conexão, a descrição, quando pagar e os itens. Cada item tem um destino
   (chave Pix ou dados bancários), um valor e, opcionalmente, a conta a pagar
   que ele quita (compromisso ou fatura de compra), a conta de contrapartida
   da baixa e o CPF/CNPJ esperado do recebedor. Um lote tem no máximo 1000
   itens. Uma conta a pagar não pode estar em dois lotes vivos ao mesmo tempo
   (`payable_in_other_batch`), nem ser paga acima do valor em aberto.
2. **Enviar para aprovação**: o conteúdo fica congelado e recebe um *hash*
   (SHA-256 da conexão, conta, data/hora, opção de agendamento no banco e de
   cada item com chave de requisição, destino completo, valor, descrição,
   recebedor e conta a pagar). Um item que aponta (`destinationRef`) para dados
   de pagamento que o cooperado enviou pelo portal e o financeiro ainda não
   confirmou é recusado (`payee_destination_unconfirmed`); veja
   [Meus dados de pagamento](PORTAL-PAYMENT-DETAILS.md).
3. **Aprovar** (`payments.approve`: gestor ou dono): quem aprova envia o hash
   do que viu; se o lote mudou no meio tempo a aprovação é recusada
   (`payment_batch_changed`). Quando a regra é cumprida o lote fica
   **aprovado** e espera a hora marcada. Aprovar move dinheiro: o Nextcloud
   pede a senha de novo (veja [Confirmação de senha](#confirmação-de-senha)).
4. **Execução** (tarefa de fundo, sem intervenção): na hora marcada cada item é
   enviado ao banco, um por vez.
5. **Acompanhamento**: o LibreFinance pergunta ao banco o estado de cada item
   até todos ficarem finais (pago, falhou ou cancelado). O botão **Atualizar**
   faz a mesma consulta na hora, sem enviar nada.

**Qualquer alteração** de um lote aguardando aprovação ou aprovado o devolve a
rascunho. As aprovações pertencem a um envio e a um hash: nunca valem para um
conteúdo diferente, nem se o conteúdo voltar a ser igual. Cada alteração gera
novas chaves de requisição para os itens.

**Cancelar** só cancela o que não foi enviado: antes da execução cancela o lote
inteiro; durante a execução cancela apenas os itens ainda pendentes (um item
entregue ao banco segue seu curso) e o lote termina quando todos os itens
ficam finais.

## Regras de aprovação

Configuráveis por espaço (`payments.rules.manage`, só o dono), pela tela de
regras, pela API (`PUT /payment-approval-rules`) ou pelo administrador da
instância:

```
occ librefinance:payments:approval-rule <spaceId> --required=1 --exempt=<uid> --exempt=<uid>
occ librefinance:payments:approval-rule <spaceId> --connection=<id> --required=2
occ librefinance:payments:approval-rule <spaceId>            # só mostra
```

- **Regra global** do espaço e, opcionalmente, uma regra **por integração
  bancária** (conexão), que substitui a global por inteiro para os lotes
  daquela conexão (inclusive a lista de isentos).
- **Padrão** (sem regra): 1 aprovador que não seja quem preparou.
- `requiredApprovals`: 1 ou 2 aprovadores distintos.
- `twoApprovalsFromCents`: a partir deste total o lote exige 2 aprovadores.
- `preparerMayApprove`: se a aprovação de quem preparou conta.
- `exemptUserIds`: membros do espaço que ficam **fora da regra**: a aprovação
  de um deles basta sozinha, mesmo num lote que ele mesmo preparou e mesmo
  acima do limite de 2 aprovadores. A isenção não dá permissão: a pessoa ainda
  precisa de `payments.approve` (gestor ou dono).

Antes do primeiro envio a tarefa confere de novo: o hash do conteúdo gravado,
a regra **atual** e se cada aprovador ainda tem `payments.approve`. Se a regra
ficou mais exigente ou um aprovador perdeu o papel, o lote volta a aguardar
aprovação (`payment_approval_insufficient`); se o conteúdo gravado não confere
com o hash, volta a rascunho (`payment_batch_changed`). Nada é enviado.

Toda alteração de regra (criar, alterar ou remover, pela tela, pela API ou pelo
`occ`) grava uma entrada em `lf_audit` (`entity` = `payment_approval_rule`,
`entity_id` = conexão, 0 para a regra global; `action` =
`payment_approval_rule.created`, `.updated` ou `.deleted`; `actor_uid` = quem
alterou, ou `occ`).

## Confirmação de senha

**Aprovar** um lote (`POST .../payment-batches/{id}/approve`) e **alterar ou
remover** uma regra de aprovação (`PUT`/`DELETE .../payment-approval-rules`)
usam a confirmação de senha do Nextcloud (`#[PasswordConfirmationRequired]`):

- Na tela, o Nextcloud pede a senha antes da requisição se ela não foi
  confirmada nos últimos 30 minutos. Usuários de SSO (sem senha local) não são
  perguntados, como no resto do Nextcloud.
- Um cliente de API autenticado com a **senha de login** (HTTP Basic) confirma
  a senha a cada requisição.
- Um cliente autenticado com **senha de aplicativo** (token) não consegue
  confirmar a senha e recebe **403** nesses três endpoints (leitura, preparo,
  envio para aprovação e cancelamento continuam funcionando). É o
  comportamento do Nextcloud 35/36: senhas de aplicativo não dispensam a
  confirmação. O administrador pode liberar faixas de IP confiáveis com
  `allowed_no_password_confirmation_ranges` no `config.php`, ou usar o `occ`
  para as regras.

## Agendamento e precisão

- A data/hora é guardada em UTC e mostrada no fuso do espaço/usuário.
- O padrão é o **agendamento pelo LibreFinance**: a tarefa `PaymentBatchJob`
  roda a cada minuto, mas a precisão real é a do cron do servidor (muitas
  instalações rodam o cron a cada 5 minutos). Uma data no passado paga assim
  que aprovado.
- **Agendamento no banco** (opção do lote, `bankScheduling`): se o provedor
  oferece `bank_scheduling` e o dia marcado (fuso de Brasília) é **posterior**
  a hoje, os itens são entregues ao banco já com a data; o banco guarda e paga
  no dia. O banco agenda por **data**, a hora do dia não é respeitada. No mesmo
  dia, ou sem a capacidade, vale o agendamento pelo LibreFinance.
- Uma execução trabalha por no máximo 4 minutos, tanto nos envios quanto nas
  consultas de situação ao banco; a seguinte continua, começando pelos itens
  consultados há mais tempo. Lotes grandes (centenas de itens) levam algumas
  execuções, e uma execução nunca ultrapassa o arrendamento de 15 minutos. O
  botão **Verificar situação com o banco** consulta por no máximo 1 minuto.

## Segurança do envio

- Cada item tem uma **chave de requisição** própria (`LFP` + 32 caracteres) que
  vai ao banco como chave de idempotência: repetir a chave nunca paga duas
  vezes.
- O item é marcado **enviado antes** da chamada ao banco, por uma atualização
  atômica `pending -> sent`: só uma execução chama o banco por item.
- Cada lote é processado sob um **arrendamento** (`lock_token`,
  `locked_until`, 15 minutos) tomado por atualização atômica: execuções
  concorrentes do cron nunca trabalham no mesmo lote.
- Cada execução do cron começa pelos lotes executados há mais tempo
  (`last_run_at`): lotes que ficam abertos (aguardando assinatura no banco,
  resultado desconhecido, conexão parada) nunca impedem o envio de lotes
  mais novos.
- Respostas do banco:
  - `payment_not_sent` (não chegou ao banco): o item volta a pendente e é
    reenviado depois com a mesma chave (até 10 tentativas, depois falha);
  - `payment_unknown` (pode ter chegado): o item fica **desconhecido** e só é
    resolvido consultando o banco (`paymentStatus`), nunca reenviando às cegas;
  - `payment_rate_limited` ou `payment_access_rejected`: a execução para; o
    item volta a pendente e a próxima execução continua;
  - `payment_rejected`, `pix_key_not_found`, método não oferecido: o item
    falha, nada saiu da conta;
  - `awaiting_bank_signature`: o banco aceitou, mas alguém precisa assinar no
    canal do banco; o LibreFinance segue consultando.
- Um item enviado (`sent`) que o banco não conhece (execução interrompida
  antes de chegar ao banco) volta a pendente e é reenviado com a mesma chave.
- Antes de pagar uma chave Pix com CPF/CNPJ esperado, se o provedor oferece
  `pix_key_lookup`, o titular da chave é conferido (`payment_payee_mismatch`).
- Antes de enviar um item ligado a uma conta a pagar, o valor em aberto é
  conferido de novo: uma conta quitada por outro caminho não é paga de novo.
- Os testes usam somente um banco simulado em memória; nenhum teste chama um
  banco real.

## Baixa da conta a pagar

Quando um item ligado a um compromisso ou a uma fatura de compra fica **pago**,
o LibreFinance faz a baixa pelo fluxo normal de pagamento (lançamento de caixa
da conta bancária do lote contra a conta de contrapartida do item, na data do
pagamento em Brasília, com número de recibo), como o aprovador que completou a
aprovação. A chave da operação deriva da chave de requisição do item, então
repetir a baixa nunca duplica o lançamento. Se a baixa falhar (por exemplo
período fiscal fechado, ou fatura com impostos ou retenções,
`invoice_tax_allocation_required`), o item continua pago e mostra o erro da
baixa; **Atualizar** tenta de novo e a baixa também pode ser feita à mão.

O comprovante do banco (`bank_receipt`) ainda não é guardado: fica para uma
próxima etapa.
