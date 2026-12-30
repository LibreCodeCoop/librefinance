<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Modelo de dados e nomes de tabelas — LibreFinance

## Idempotência da alocação de pagamento (`lfi_allocations`)

`Version004000Date20261211015322` é aditiva: adiciona `operation_key` e
`request_hash` (strings anuláveis, 64) e o índice único `lfi_alloc_opkey` em
`(space_id, operation_key)`. Alocações históricas permanecem intactas com os dois
campos nulos (nulos não colidem no índice único); nada é preenchido
retroativamente. O hash cobre documento, conta bancária, lançamento e valor.

## Estorno de pagamento de fatura (`lfi_allocation_reversals`)

`Version007100Date20261220230000` é aditiva: cria `lfi_allocation_reversals`
(space_id, invoice_id, allocation_id, bank_account_id, journal_id,
reversal_journal_id, amount_minor, allocated_at, reason ≤255, operation_key ≤64,
request_hash, created_by, created_at), com únicos `(space_id, allocation_id)` e
`(space_id, operation_key)` e índice `(space_id, invoice_id)`. O estorno
(`POST /api/spaces/{spaceId}/invoices/{invoiceId}/allocations/{allocationId}/reverse`)
libera o vínculo `invoice:{id}` do lançamento, lança o inverso pelo estorno nativo
(datado de hoje), remove a linha de `lfi_allocations` e a baixa
`invoice:{id}:journal:{journal}` de `lfob_settlements`, devolve `paid_minor` e o
status do documento e da obrigação e grava esta linha de histórico, tudo numa
transação. Leitores de alocações e baixas não mudam: o documento simplesmente volta
a ficar em aberto. Um vínculo de extrato (`librefinance_banking`) continua no
lançamento original, porque o dinheiro de fato entrou; o lançamento inverso é o
par do estorno ou da devolução. Uma cobrança (`lfb_charges`) baixada por esse
lançamento passa a `settlement = reversed`. Um lançamento estornado nunca pode ser
alocado de novo (`journal_reversed`), e a chave da alocação removida (`allocation_key`)
continua gasta (`allocation_reversed`). Como a alocação e a baixa saem das tabelas vivas, relatórios
de documentos "na data" (vencidos, resumo em regime de caixa) passam a mostrar o documento em aberto
também em datas anteriores ao estorno; o razão continua com o pagamento na data dele e o inverso na data
do estorno, e o histórico fica em `lfi_allocation_reversals`.

Desassociar (`.../allocations/{allocationId}/unlink`) desfaz só o vínculo, para uma movimentação ligada ao
documento errado: remove a alocação e a baixa como o estorno, mas não lança o inverso, porque o dinheiro de
fato se moveu. A linha de histórico fica com `reversal_journal_id = 0` e `reason = 'unlinked'`, e o lançamento pode
ser ligado a outro documento. Num documento lançado por competência, a transferência que levou o pagamento
para contas a receber ou a pagar é estornada e a linha de `lf_accrual_payments` sai;
o estorno da transferência tem a data de hoje, como no estorno de um pagamento, então desassociar num mês
seguinte move o resultado entre os meses, e exige `ledger.reverse`. É recusado
(`payment_unlink_unavailable`) quando uma cobrança ou um lote de pagamento liquidou com o lançamento, ou
quando ele foi lançado direto em contas a receber ou a pagar.

## Lançamento por competência (`lf_accrual_settings`, `lf_accruals`, `lf_accrual_payments`)

- `lf_accrual_settings`: uma linha por workspace, com a data de início, as contas de controle e de impostos, a conta de patrimônio do saldo de abertura (`opening_account_id`, opcional) e a versão. Sem linha, receita e despesa são reconhecidas no pagamento.
- `lf_accruals`: uma linha por documento. `journal_id` é o lançamento da emissão (nulo enquanto não há), `control_account_id` a conta a receber ou a pagar, `result_account_id`, `category_id` e `result_minor` o que foi reconhecido, `reason` o motivo de ainda não estar lançado e `revision` protege contra gravação concorrente.
- `lf_accrual_payments`: uma linha por lançamento de pagamento, ou do seu estorno, de documento reconhecido. `realized_minor` (com o sinal de um lançamento) é a parte da receita ou despesa que o pagamento realiza, usada pelos relatórios de caixa; `transfer_journal_id` é a transferência para a conta de controle quando o pagamento já tinha sido classificado em outra conta, caso em que `realized_minor` é zero.

## Orçamentos (`lfi_quotes`, `lfi_quote_versions`, `lfi_quote_links`, `lfi_quote_answers`)

`Version008540Date20261230400000` é aditiva. Nenhuma dessas tabelas afeta lançamentos, títulos ou saldos.

- `lfi_quotes`: um orçamento ou modelo (`is_template`), com número único por espaço, situação, versão atual e `invoice_id` quando virou fatura. Toda mudança compara `revision`, então de duas pessoas ao mesmo tempo só uma consegue. "Vencido" não é gravado: é um enviado cuja validade passou.
- `lfi_quote_versions`: o conteúdo de cada versão (linhas, condições e valores calculados), único por versão. Com `sent_at` preenchido, nunca mais muda.
- `lfi_quote_links`: links privados. Guarda só o SHA-256 do código, a versão, o último dia e quando foi revogado.
- `lfi_quote_answers`: uma resposta por versão, com data, origem (`link` ou `user`), quem registrou, nome informado e observação.

## Pedidos de venda (`lfi_orders`, `lfi_order_lines`, `lfi_order_events`, `lfi_order_parts`)

`Version008545Date20261230450000` é aditiva e acrescenta `order_id` a `lfi_quotes`: um orçamento vira pedido ou fatura, nunca os dois.

- `lfi_orders`: número único por espaço, situação (`open`, `closed`, `cancelled`) e `revision`. Toda entrega ou fatura compara a revisão, então duas pessoas não usam a mesma quantidade.
- `lfi_order_lines`: descrição, quantidade pedida e o conteúdo da linha, no formato das linhas de fatura.
- `lfi_order_events`: uma entrega ou uma fatura feita do pedido, com chave de idempotência única por pedido e, se passou do pedido, o motivo e quem aceitou.
- `lfi_order_parts`: a quantidade de cada linha em cada evento e a parte do desconto usada.

O que falta não é gravado: é a soma dos eventos que ainda valem. Entrega desfeita e fatura removida ou cancelada devolvem as quantidades. Pedidos não criam lançamentos, títulos nem movimentos de estoque.

## Esquema físico consolidado do núcleo

`Version000100Date20261121190000` permanece intacta, criando as 16
tabelas originais do livro financeiro. A nova migration aditiva
`Version000200Date20261122120000` incorpora os quatro domínios:
`lfb_*` (4 tabelas), `lfob_*` (3), `lfi_*` (6) e
`lfr_saved_reports` (1). Além delas, cria
`lf_invoice_obligation_links` e acrescenta a coluna opcional
`lfob_settlements.journal_id` mais o índice único correspondente.

A auditoria de inconsistências (`AuditInconsistenciesService`) é calculada
somente por leitura das tabelas existentes (`lf_categories`, `lf_journals`,
`lf_postings`, `lf_journal_claims`, `lf_fiscal_periods`, `lfi_*`, `lfob_*` e
`lfb_transactions`); não há migração nem tabela nova. Não existe tabela de
capital de associados nem de reserva anual: essas verificações são
`unsupported`.

São **34 tabelas no core**, incluindo `lfm_records`, `lfm_audit` e `lfm_liquid_origins`,
além das tabelas aditivas posteriores (por exemplo `lfob_rec_templates` e `lfob_rec_occurrences`, da recorrência).
Somente a NFS-e mantém migrações e dados próprios. Os nomes físicos anteriores são preservados para
instalações de desenvolvimento sem remoção/descarte de linhas.

A importação neutra de faturas de venda (#400) não exige migration: `invoices` e
`invoice_lines` neutros persistem pelas tabelas existentes de faturas, obrigações
a receber e identidade de origem (`lfi_*`, `lfob_*` e `lfm_records`), sempre pelo
contrato `salesInvoices` já confirmado, sem pagamento, liquidação ou lançamento.

Tabelas no banco do Nextcloud, com prefixo da instalação (por exemplo `oc_`); não exigem banco independente.

| Tabela lógica | Chaves / propriedades importantes | Invariante |
| --- | --- | --- |
| lf_spaces | id, kind, currency, owner_uid, archived, timezone, contact_recent_years | Unidade de isolamento financeiro; `timezone` (IANA, opcional) é o calendário das datas do espaço (docs/DATES.md); `contact_recent_years` (opcional, padrão 2) é o prazo em anos sem uso após o qual um contato sai da abertura das listas de seleção |
| lf_members | space_id, uid, role | Único por espaço/usuário; somente papéis financeiros explícitos no SaaS |
| lf_group_grants | space_id, group_gid, role | Único por espaço/grupo, grupo real do Nextcloud |
| lf_environment_spaces | environment_id, space_id, review_state, grants_revision | Vínculo SaaS com ID único por livro; revisão monótona para CAS de concessões internas, default 0 |
| lf_saas_company_workspaces | space_id, company_id, linked_by, linked_at | Uma identidade jurídica por livro SaaS e um livro por identidade; criação atômica opcional com a gestão, sem separar cadastros históricos |
| lf_accounts | space_id, code, class, currency, is_bank, kind, parent_id, nature | Código único por espaço. O token opcional de idempotência da criação fica na tabela própria `lf_acct_requests` (`space_id`, `client_request_id` único por espaço, `request_hash` = impressão digital SHA-256 imutável da requisição normalizada, `account_id`, `created_at`), independente da linha da conta: uma repetição devolve a conta no estado atual (todos os campos e o saldo do mesmo momento, sem revertê-la) somente quando a requisição é idêntica à original; o mesmo token com outro código, nome, classe, tipo, pai ou detalhes bancários retorna 409 `idempotency_conflict`; se a conta sem uso foi excluída, retorna 409 `account_create_request_consumed` sem criar outra; outro token com um código existente retorna 409 `account_code_conflict`. Com token e pai, a criação toma antes o `UPDATE` de bloqueio da hierarquia na linha do espaço. `kind` é `leaf` (padrão, lançável) ou `group` (sem lançamentos); `parent_id` é nulo na raiz e referencia um grupo do mesmo espaço e classe, que deve estar ativo ao anexar ou reativar um filho (um filho inativo mantém o `parent_id` se o grupo for inativado) (validado na aplicação; sem chave estrangeira). A migração é aditiva: contas existentes viram folhas sem pai e nenhum lançamento é reescrito. |
| lf_account_mappings | space_id, account_id, scheme, code, valid_from, valid_through, created_by, created_at | Código de uma conta em um esquema externo (`custom` do núcleo ou registrado por aplicativo) com vigência Y-m-d inclusiva (`valid_through` nulo = aberto). Único por (space_id, account_id, scheme, valid_from); a sobreposição de vigências é recusada na aplicação sob bloqueio da conta. `lf_accounts.nature` (nulo = derivada da classe) guarda só a sobrescrita (`memorandum`, `other` etc.). Migração aditiva. |
| lf_journals | space_id, external_key, request_hash, effective_on, reversed_journal_id, category_id | Chave de idempotência única por espaço, referência opcional à categoria hierárquica persistida |
| lf_postings | journal_id, account_id, space_id, amount_minor, currency | Lançamentos por partidas dobradas; índice composto (space_id, account_id, journal_id) atende leituras por conta e junções por lançamento |
| lf_ledger_budget | space_id, slot, starts, window_start, token, lease_until | Contadores de início do razão; até dois slots por gestão, sem dados contábeis. Token e lease_until mantidos apenas por compatibilidade |
| lf_audit | space_id, actor_uid, action, entity, occurred_at | Rastro de alteração por espaço |
| lf_fiscal_years | space_id, public_key, label, starts_on, ends_on, status, revision, created_*/updated_* | Definição de exercício contábil por espaço; datas Y-m-d inclusivas (texto de 10 caracteres), status `draft` ou `ready_for_closure`, revisão para controle otimista; chave única por espaço. Somente definição: não bloqueia lançamentos e não referencia diários |
| lf_fiscal_periods | space_id, year_id, public_key, label, starts_on, ends_on, revision, created_*/updated_* | Período dentro de um exercício; sem sobreposição no espaço; chave única por espaço; índice (space_id, starts_on) atende a resolução de data. Não altera lf_journals nem lf_postings. Fechamento (migração `Version002800Date20261208035421`): status (open/closed, padrão open), closed_at, closed_by, close_reason, close_revision, cutoff (anuláveis); lançamentos com data em período fechado são negados (fiscal_period_closed) |
| lf_fiscal_period_events | space_id, period_id, action (close/reopen), actor_uid, reason, revision, cutoff, audit_id, occurred_at | Histórico somente de acréscimo de cada fechamento e reabertura (migração `Version002800Date20261208035421`); índice (space_id, period_id, id) |
| lfob_rec_templates | space_id, source_obligation_id, active_source_id, version, occurrence_count, step_months, end_of_month, effective_start, stop_on, paused, status (active/stopped), snapshot da origem (kind, description, amount_minor, currency, contact_id, base_issued_on, base_due_on), last_run_at, last_run_created, created_by/updated_by, created_at/updated_at ; regra de repetição (migração `Version007300Date20261221040000`): frequency, rec_interval (nulo = step_months), limit_by (count/until/never), until_on, lead_days, next_index (0 = todas as ocorrências gravadas), materialized_through, extend_error (falha ao estender a janela; o modelo fica de fora até ser retomado ou revisado) | Modelo de recorrência durável (migração `Version003000Date20261208123132`, aditiva; nenhuma linha existente é lida ou reescrita). Chave única em `active_source_id` (igual à origem enquanto não interrompido, nulo depois) permite um único modelo vivo por obrigação; índices (space_id, id) e (status, paused, id). Não copia pagamento, chave de operação externa nem autorização fiscal |
| lfob_rec_occurrences | space_id, template_id, template_version, occurrence_index, issued_on, due_on, generate_on (emissão menos lead_days), status (pending/created/blocked/cancelled), obligation_id, blocked_reason, attempts, created_at/updated_at | Identidade única `(template_id, template_version, occurrence_index)` e `(template_id, template_version, issued_on)`: garante que retentativas, execuções repetidas, perdidas ou concorrentes não dupliquem obrigações; índices (space_id, template_id, id) e (status, issued_on) para o job em lotes |
| lfi_rec_templates | space_id, request_key, kind (invoice/bill), contact_id, currency, country, region, lines_json (linhas e entradas de imposto aprovadas), number_prefix, start_on, occurrence_count, step_months, end_of_month, due_days, status (active/paused/stopped), approved_by, approved_at, version, updated_at; regra de repetição, auto_issue e extend_error (migração `Version007300Date20261221040000`) | Modelo aprovado de fatura ou compra recorrente (#418, migração `Version004300Date20261213043705`, aditiva; nenhuma fatura, lançamento ou saldo existente é lido ou reescrito). Chave única `(space_id, request_key)` torna a aprovação idempotente; índice (space_id, status) |
| lfi_rec_occurrences | space_id, template_id, occurrence_index, issue_on, due_on, generate_on, auto_issue_state (pending/issuing/issued/failed/skipped), issue_error, draft_version (versão do rascunho gerado: a emissão automática recusa um rascunho editado), expected_total_minor, status (pending/claimed/created/blocked/cancelled), invoice_id, attempts, blocked_reason, created_at/updated_at | Identidade única `(template_id, occurrence_index)`: retentativas, execuções repetidas e trabalhadores concorrentes não duplicam rascunhos; `expected_total_minor` é o total aprovado, revalidado a cada geração; índice (status, issue_on) para o job em lotes |
| lf_calendar_syncs | uid, space_id, calendar_id, last_sync_at, last_error, created_at/updated_at | Cópia das datas financeiras de um espaço para uma agenda da pessoa (migração `Version007400Date20261221060000`, aditiva). Chave única (uid, space_id); índice (last_sync_at) para o job. A agenda própria somente leitura não usa tabela: a escolha fica na configuração do usuário `librefinance/calendar_spaces` |
| lfb_connections | space_id, bank_account_id, provider_id, app_id, currency, credential_reference, provider_account_ref (nulo, ≤20 dígitos), status (active/paused/revoked), auto_sync, active_key, version, created_by/updated_by, created_at/updated_at | Conexão de provedor bancário (migração `Version003200Date20261208165517`, aditiva; nenhuma linha existente é lida ou reescrita). `provider_account_ref` (migração `Version003900Date20261210203226`, aditiva e idempotente) é o identificador opcional, não secreto, da conta do provedor autorizada pelo operador; linhas legadas ficam `NULL`, é imutável (revogar e recriar) e é apenas uma autorização, não verificação de titularidade; só sua forma mascarada é exposta. Guarda somente a **referência** do segredo, nunca a credencial. Chave única em `active_key` (`espaço:conta:provedor` enquanto ativa ou pausada, nula após revogar) permite uma única ligação viva; `version` é a comparação e troca otimista; índices (space_id, id) e (space_id, bank_account_id). Toda linha, inclusive revogada, é referência durável da conta: a exclusão física da conta é bloqueada (`bank_connections`) porque a trilha de auditoria `lfb_connection_events` deve manter a conta válida; conta sem nenhuma conexão continua excluível. Retomar exige conta bancária ativa com a mesma moeda; pausar e revogar permanecem possíveis com conta inativa ou app desabilitado. `auto_sync` (smallint, padrão 0) é a adesão explícita à sincronização agendada (#372, migração aditiva `Version004100Date20261211052325`, com índice `lfbc_auto_scan` em `auto_sync, status, id`; nenhuma linha existente é lida, reescrita ou ativada; o `BankSynchronizationJob` é registrado por essa migração em `postSchemaChange()` nas atualizações; em instalações limpas, que não executam `postSchemaChange()`, o registro ocorre quando `setAutoSync` habilita a primeira conexão) |
| lfb_connection_events | space_id, connection_id, action (created/paused/resumed/revoked/auto_sync_on/auto_sync_off), from_status, to_status, version, actor_uid, occurred_at | Histórico somente de acréscimo de cada mudança de ciclo de vida com o ator; índice (space_id, connection_id, id) |
| lfb_sync_checkpoints | space_id, connection_id, window_start, window_end, revision, fence, lease_holder, lease_expires_at, created_at/updated_at | Progresso de sincronização por conexão (migração `Version003300Date20261209185318`, aditiva). Uma linha por conexão: índice único (space_id, connection_id). Janela concluída semiaberta `[window_start, window_end)`; `revision` monotônica e `fence` incrementado a cada aquisição do lease (comparação e troca). Sem coluna de credencial ou referência. Migração `Version003600Date20261210010830` (#361, aditiva) acrescenta colunas anuláveis de status seguro: `last_status` (`ok`\|`failed`), `last_failure_code` (somente o código acionável), `last_attempt_at`, `last_success_at`, `staged_count`; sem payload do provedor, credencial ou titular do lease; linhas existentes ficam `NULL`. #373 (sem migração): para falhas originadas no provedor, `last_failure_code` contém somente um código da lista fechada (`sync_rate_limited`, `sync_access_rejected`, `sync_provider_unavailable`, `sync_binding_mismatch`, `sync_review_required`, `sync_reader_unavailable`) ou um dos códigos do núcleo preservados por compatibilidade (`sync_evidence_conflict`, `sync_result_invalid`, `sync_result_too_large`, `sync_result_out_of_window`, `sync_staging_unverified`, `sync_connection_inactive`, `sync_history_invalid`, `sync_provider_failed`, `sync_window_incomplete`, `sync_lease_held`, `sync_lease_stale`), que atravessam a fronteira sem alteração; todo o resto vira `sync_provider_failed`. Falhas do núcleo e da etapa de staging mantêm seus identificadores curtos existentes (por exemplo `module_disabled`), por compatibilidade anterior ao #373 |
| lfb_sync_history | space_id, connection_id, event (acquired/released/completed), fence, revision, window_start, window_end, holder, actor_uid, occurred_at | Histórico somente de acréscimo, sem chave estrangeira nem exclusão: sobrevive à revogação da conexão. `actor_uid` é a identidade reservada de serviço do núcleo, nunca um usuário; índice (space_id, connection_id, id) |
| lfb_statement_closings | space_id, account_id, origin_key, period_from, period_through, closing_minor, currency, reconciled, source_deleted_at, created_by, created_at | Histórico somente leitura dos fechamentos de conciliação da origem por conta bancária (importação em lote, nada é lançado nem conciliado). `origin_key` é o hash determinístico do registro de origem (único por espaço); fechamento excluído na origem guarda `source_deleted_at` (histórico arquivado). Sem chave estrangeira; índice (space_id, account_id, period_through) |
| lf_member_capital_positions | space_id, contact_id, as_of, subscribed_minor, paid_in_minor, currency, journal_id, evidence_id, source_system, source_company_id, source_record_id, created_by, created_at | Posições de cota parte importadas (capital subscrito e integralizado por associado até `as_of`). Cada posição foi lançada como um lançamento histórico (`hmcp:`) e seus postings de capital subscrito e a integralizar foram atribuídos ao associado em `lf_member_equity` com `evidence_id` = `import:<chave>`, aceito pelo relatório de capital enquanto a posição existir. Única por (space_id, evidence_id): a chave do `evidence_id` resume sistema, empresa e registro de origem, então duas empresas de origem do mesmo espaço não colidem; nunca reescrita. Sem chave estrangeira |
| lf_receipt_formats | space_id, format, yearly_reset, updated_by, updated_at | Formato do número do comprovante de pagamento por espaço (padrão `{seq}` com reinício anual quando não há linha). `yearly_reset` não muda depois do primeiro número. Chave primária space_id |
| lf_receipt_series | space_id, period, next_seq | Próximo número de cada série (`period` = ano, ou `*` sem reinício anual), incrementado sob bloqueio de linha na transação do pagamento; criado depois do maior número já registrado. Chave primária (space_id, period) |
| lf_receipt_numbers | space_id, journal_id, period, seq, number, origin (assigned/imported), created_by, created_at | Número do comprovante de cada lançamento, gravado como foi gerado (imutável, nunca reaproveitado). Únicos (space_id, journal_id) e (space_id, period, seq). Sem chave estrangeira |
| lf_file_layouts | space_id, kind (receipt/supplier_document/nfse), template, root_file_id, updated_by, updated_at | Modelo de caminho e pasta raiz do Nextcloud por espaço e tipo de arquivo (migração aditiva `Version005900Date20261218200000`). Sem linha vale o modelo padrão. Mudar o modelo não move arquivos. Sem chave estrangeira |
| lf_portal_grants | id, space_id, uid, contact_id, created_by, created_at | Acesso de portal (migração aditiva `Version006000Date20261219010000`): uma conta do Nextcloud (convidada ou não) vê no portal só os documentos emitidos de um contato do espaço. Contato inativo, espaço arquivado, espaço SaaS ou módulo de vendas desligado são filtrados na leitura (a linha fica). Não é membro do espaço e não abre nenhum outro endpoint. Única (space_id, uid, contact_id); índice (uid). Revogar apaga a linha; excluir a conta apaga as linhas dela. Sem chave estrangeira |
| lf_portal_uploads | id, space_id, invoice_id, evidence_id, uid, status, created_at, reviewed_by, reviewed_at | Arquivo enviado pelo portal (migração aditiva `Version006100Date20261219020000`): a conta do portal (uid) mandou um arquivo para um documento do contato liberado; o arquivo é evidência comum do documento (lf_evidence) e esta linha só guarda quem enviou e a conferência (`pending`, `accepted`, `rejected`; rejeitar revoga a evidência, o arquivo fica na pasta). Decidido uma vez só. Única (space_id, evidence_id); índice (space_id, status). Sem chave estrangeira |
| lfb_match_releases | space_id, transaction_id, claim_id, journal_id, module_id, reference, reason (≤500), actor_uid, outcome (`released`), released_at | Auditoria somente de acréscimo das conciliações desfeitas (migração aditiva `Version004400Date20261213070147`, 0.18.37 → 0.18.38). Sem caminho de atualização ou exclusão. Índice único (space_id, claim_id): uma reivindicação só é liberada e registrada uma vez, o que torna seguras as repetições e liberações concorrentes; índice (space_id, transaction_id). Nenhuma linha histórica é criada nem inferida |
| lfb_pix_refunds | space_id, connection_id, end_to_end_id, refund_id (≤35, id da devolução no banco), request_key (≤64), amount, description (≤140), status (`requested`/`processing`/`refunded`/`failed`), failure_code, return_id, requested_by, created_at/updated_at | Pedidos de devolução de Pix recebido (migração aditiva `Version006400Date20261219120000`). A linha é gravada antes da chamada ao provedor; único (connection_id, request_key) torna a repetição do mesmo pedido idempotente e único (connection_id, refund_id) liga a linha à devolução no banco; índice (space_id, connection_id, end_to_end_id). Nenhuma credencial ou payload do banco é guardado |
| lfb_pix_received | space_id, connection_id, bank_account_id, end_to_end_id, txid, amount, received_at, booking_date (data de Brasília), payer_name (≤200), transaction_id, linked_at, created_at | Pix recebidos vistos ao vivo na API Pix do banco, antes do extrato (migração aditiva `Version006800Date20261219200000`, 0.18.60 → 0.18.61). Informação provisória: não cria linha de extrato, lançamento nem conciliação. Único (connection_id, end_to_end_id): cada Pix é gravado uma vez e não muda, exceto `transaction_id`/`linked_at` quando é ligado à linha de extrato que chega depois (único em transaction_id: no máximo um Pix por linha). Índices (space_id, bank_account_id, received_at) e (space_id, connection_id, received_at) |
| lfb_pix_poll | connection_id (chave), space_id, last_success_at, last_failure_code, last_failure_at, updated_at | Resultado da última leitura da API Pix por conexão (mesma migração). Só códigos, nunca respostas do banco |
| lfb_provider_adoptions | space_id, bank_account_id, external_id (identidade `lfm:` do provedor, ≤128), transaction_id, created_at | Linha de extrato importada por outro caminho (arquivo, histórico migrado) que uma entrada do provedor bancário adotou em vez de duplicar: mesma conta, data e valor, não criada por provedor (migração aditiva `Version007100Date20261220180000`, 0.18.63 → 0.18.64). Únicos (space_id, bank_account_id, external_id) e (transaction_id): uma adoção por identidade e por linha. Reparo das linhas já duplicadas: `occ librefinance:bank:fold-duplicates <espaço> <conta> [--apply]` |
| lfb_charges | space_id, connection_id, invoice_id, method (`pix`/`boleto`), charge_id (≤35, txid no banco), reference (≤18, seu número), request_key (≤64), amount, issued_on, due_on, expires_in, counter_account_id, status (`requested`/`open`/`paid`/`cancelled`/`expired`/`failed`), failure_code, provider_ref, pix_copy_paste, boleto_line, barcode, paid_amount, paid_at, payment_ref, settlement (`none`/`settled`/`manual`), settlement_code, journal_id, requested_by, created_at/updated_at | Cobranças bancárias de faturas de venda (migração aditiva `Version006700Date20261219170000`). A linha é gravada antes da chamada ao provedor; único (connection_id, request_key) torna a repetição idempotente e único (connection_id, charge_id) liga a linha à cobrança no banco; índices (space_id, invoice_id) e (status, connection_id). Um estado final nunca é sobrescrito; a baixa (`journal_id`) acontece uma única vez. Nenhuma credencial ou payload do banco é guardado |
| lf_payment_batches | space_id, connection_id, bank_account_id, description (≤140), source (`manual`, `module:<appid>`), status (`draft`/`pending_approval`/`approved`/`executing`/`completed`/`completed_with_failures`/`cancelled`), scheduled_at (UTC), bank_scheduling, item_count, total_cents, content_hash (SHA-256), submission, prepared_by, submitted_at, approved_at, started_at, completed_at, cancelled_by, lock_token/locked_until (arrendamento da execução), last_run_at (última execução: o cron começa pelos lotes executados há mais tempo), last_error, version, created_at/updated_at | Lote de pagamento (migração aditiva `Version007000Date20261220010000`, 0.18.62 → 0.18.63, docs/PAYMENT-BATCHES.md). Qualquer alteração de lote aguardando aprovação ou aprovado volta a `draft`; o hash cobre conexão, conta, data, agendamento no banco e cada item. Índices (space_id, status, id) e (status, scheduled_at). Linhas nunca são apagadas |
| lf_payment_batch_items | batch_id, space_id, position, contact_id, destination_ref (id opcional de destino do recebedor, sem chave estrangeira), destination (JSON canônico de `PaymentDestination::toArray()`), method, payee_tax_id, amount_cents, description, obligation_id/invoice_id (conta a pagar quitada), counter_account_id, request_key (≤35, única), status (`pending`/`sent`/`processing`/`awaiting_bank_signature`/`paid`/`failed`/`cancelled`/`unknown`), bank_reference, failure_code, bank_message (≤255), paid_at, settled_journal_id, receipt_number, settlement_error, attempts, created_at/updated_at | Um pagamento do lote. Marcado `sent` antes da chamada ao banco; a `request_key` é a chave de idempotência enviada ao banco. Índices (batch_id, position), (space_id, obligation_id), (space_id, invoice_id). Nenhuma credencial ou payload do banco é guardado |
| lf_payment_approvals | batch_id, space_id, submission, user_id, content_hash, approved_at | Aprovações de um envio do lote para um hash exato; única (batch_id, submission, user_id). Uma alteração do lote cria novo envio e as aprovações anteriores deixam de contar (ficam como histórico) |
| lf_payment_approval_rules | space_id, connection_id (0 = regra global do espaço), required_approvals (1/2), two_approvals_from_cents, preparer_may_approve, exempt_user_ids (JSON), updated_by, created_at/updated_at | Regra de aprovação de lotes, global ou por conexão bancária (que substitui a global). Única (space_id, connection_id). Sem regra vale 1 aprovador que não seja quem preparou |
| lfb_provider_batches | space_id, connection_id, bank_account_id, provider_id, batch_key, payload_hash (SHA-256), entry_count, created_count, transaction_ids (JSON), actor_uid, created_at | Proveniência e replay de lotes de extrato de provedor (migração `Version003400Date20261209220614`, aditiva e idempotente; nenhuma linha histórica é atribuída a um lote). Única (space_id, connection_id, batch_key): mesma chave e mesmo hash reproduz o resultado original sem novas linhas; mesma chave com hash diferente é rejeitada; envio concorrente perde na chave única. `actor_uid` é sempre o ator de serviço reservado `librefinance:bank-provider` |
| lf_contacts | space_id, kind, name, email, tax_id, active, contact_person, phone, website, billing_*, shipping_* | Cliente/fornecedor por espaço; perfil e endereços opcionais, sem inferência de identidade ou alteração de documentos emitidos |
| lf_payee_destinations | space_id, contact_id, method (`pix_key`/`pix_account`/`ted`/`internal`), key_type, pix_key (≤80), ispb (8), bank_code (3), branch (≤4), account (≤20), account_digit (≤2), account_type, holder_name (≤140), holder_tax_id (≤14), is_preferred, verified_at, verified_holder_name, verified_by_provider, verified_tax_id_match, source (`manual`/`history`/`portal`), confirmed_at, confirmed_by (≤64), rejected_by (≤64), rejection_reason (≤255), preference_requested_at, created_by, created_at/updated_at, archived_at | Dados de pagamento do favorecido (migração aditiva `Version006900Date20261220000000`, 0.18.61 → 0.18.62; colunas de confirmação, todas anuláveis, na migração aditiva `Version007200Date20261221100000`, 0.18.65 → 0.18.66). Origem `portal`: enviado pelo cooperado no portal, sem uso em pagamentos até `confirmed_at`; recusado = arquivado com `rejected_by` e `rejection_reason`; `preference_requested_at` = vira preferencial ao ser confirmado. Um destino não confirmado nunca é preferencial. chave Pix ou conta bancária de um contato, no formato do `PaymentDestination` do contrato de pagamentos. Arquivado, nunca apagado. No máximo um destino ativo preferencial por contato, garantido pelo serviço dentro de uma transação (índice único parcial não é portável); índice (space_id, contact_id). Alterar a chave ou conta apaga as colunas `verified_*`. Sem chave estrangeira |
| lf_items | space_id, sku, kind, name, unit_price_minor, currency, active | Código de produto/serviço único dentro do espaço; preço em centavos. Colunas anuláveis `unit_code`, `unit_label`, `sale_price_minor`, `purchase_price_minor` (migração `Version002100Date20261201193841`, mapeamento `catalog-item-pricing.v1`): NULL = ausente, 0 = gratuito; linhas antigas ficam NULL e `unit_price_minor` não é alterado nem copiado |
| lfi_bill_origins | space_id, invoice_id, obligation_id, source_status, source_reference, source_number, source_notes, source_order_reference, source_total_minor, source_paid_minor, outstanding_minor, created_by, created_at | Evidência do status histórico original de uma fatura de compra aplicada pela migração neutra (migração aditiva `Version003500Date20261209225525`). Chave única (space_id, invoice_id). Somente evidência: nunca registra pagamento, baixa ou lançamento; nenhuma linha existente é lida ou preenchida. A mesma tabela guarda a evidência de faturas de venda históricas (`kind=invoice`, recurso de origem `invoice`) sem nova migração: a chave é o documento. Evidência do documento original (issue #435, migração aditiva `Version005000Date20261214025248`, 0.18.42 → 0.18.43): `source_number` (string 80), `source_notes` (texto) e `source_order_reference` (string 80, gravada somente quando a origem a marca como verificada), todas anuláveis e protegidas por `hasColumn` (reexecução segura). Texto canônico exato, sem trim nem alteração de caixa, sem caracteres de controle; o `number` nativo do documento nunca é reescrito. Linhas antigas não são reescritas nem preenchidas e leem `null`. Histórico arquivado (migração aditiva `Version005600Date20261217200000`, 0.18.47 → 0.18.48): `source_deleted_at` (string 20, anulável, `YYYY-MM-DDTHH:MM:SSZ` UTC) é o instante em que o documento foi excluído no sistema de origem; só é gravado para documentos importados com `status` `archived` (nunca emitidos aqui, sem obrigação, alocação, lançamento nem efeito bancário; `outstanding_minor` 0). |
| lfi_module_docs | space_id, module_id, op_key, request_hash, seq, invoice_id, reference, notes, created_by, created_at | Faturas de compra criadas por um módulo de extensão via `FinanceApi::createModuleBills` (migração aditiva `Version006300Date20261219040000`, 0.18.56 → 0.18.57). Uma linha por documento; chave única (space_id, module_id, op_key, seq) torna a chave de idempotência do módulo única e uma repetição exata devolve os mesmos documentos (`request_hash` decide `idempotency_conflict`); chave única (space_id, invoice_id). `reference` (até 80) e `notes` (texto) são rastreabilidade do módulo; o documento nativo não tem campo de notas. Somente inserção: nunca reescrita, preenchida nem removida; o cancelamento (`voidModuleBills`) usa o cancelamento comercial nativo e mantém a linha. Sem chave estrangeira nem cascata |
| lf_module_journals | space_id, module_id, op_key, request_hash, seq, journal_id, reference, reversal_journal_id, void_reason, voided_by, voided_at, created_by, created_at | Lançamentos contábeis criados por um módulo de extensão via `FinanceApi::postModuleJournals` (migração aditiva `Version006400Date20261219050000`, 0.18.57 → 0.18.58). Uma linha por lançamento; chave única (space_id, module_id, op_key, seq) torna a chave de idempotência do módulo única e uma repetição exata devolve os mesmos lançamentos (`request_hash` decide `idempotency_conflict`); chave única (space_id, journal_id). A chave do lançamento (`lf_journals.external_key`) é derivada (`mj:` + 48 hexadecimais). Linhas com associado numa conta de patrimônio líquido (só a perna de capital) são atribuídas em `lf_member_equity` com `classification` `retained_pending`, que o relatório de capital não conta; a migração de reparo `Version006500Date20261219060000` (0.18.58 → 0.18.59, sem mudança de esquema) remove as atribuições `retained_pending` gravadas por versão anterior em pernas fora do patrimônio líquido de lançamentos `mj:` (e de seus estornos). `voidModuleJournals` estorna pelo estorno nativo e grava `reversal_journal_id`, `void_reason`, `voided_by` e `voided_at`; nada é removido. Sem chave estrangeira nem cascata |
| lfi_party_snapshots | space_id, invoice_id, contact_id, snapshot_version, identity, content_hash, created_by, created_at | Identidade versionada e imutável do cliente ou fornecedor capturada na transação de emissão (migração aditiva `Version004900Date20261214021433`, issue #445). Somente inserção; chave única (space_id, invoice_id) faz uma emissão concorrente conflitante falhar. `contact_id` é a referência estável (sem chave estrangeira; permanece após arquivar o contato). Sem backfill a partir de `lf_contacts`: documentos legados ficam `unknown`. Exclui mapeamento de importação histórica, emissão fiscal e efeitos financeiros. |
| lfi_origin_identities | space_id, source_namespace, source_company, resource, source_record_id, invoice_id, recorded_by, created_at | Identidade de origem verificada de um documento comercial nativo (migração aditiva `Version002200Date20261202021722`). Chave única (space_id, source_namespace, source_company, resource, source_record_id) e chave única (space_id, invoice_id, source_namespace, source_company): um documento tem no máximo uma identidade por namespace/empresa de origem. Sem linha = origem `unknown`; documentos históricos não são preenchidos, inferidos nem alterados, e `lfi_invoices` e a unicidade do número da fatura permanecem intactos |
| lfi_audit | space_id, invoice_id, action, actor_uid, occurred_at, reason | Auditoria de documentos comerciais. A migração aditiva e idempotente `Version003800Date20261210170632` (#374) acrescenta a coluna anulável `reason` (até 500 caracteres), preenchida somente pelo cancelamento comercial de um documento emitido e não pago (`invoice.cancelled`); linhas históricas permanecem `NULL` e nenhuma é lida, reescrita ou removida. O cancelamento não altera `lf_journals`, `lf_postings` nem `lf_journal_claims` |
| lf_module_flags | space_id, module_id, enabled | Estado de cada extensão por espaço; espaço/módulo único no banco |
| lf_categories | space_id, code, kind, parent_id, account_id | Categoria com vínculo de herança de conta contábil, validado no PHP. Todos os campos são editáveis; o tipo só muda sem uso, e uma categoria usada não recebe filhos. Só folhas classificam lançamentos (`lf_journals.category_id`) e documentos (`lfi_invoices.category_id`, coluna anulável aditiva da migração `Version005500Date20261217100000`, índice `lfi_invoice_cat`). Exclusão física apenas sem nenhum uso |
| attributed_contact_id (removida) | `lfi_invoices`, `lfi_invoice_lines`, `lf_journals` e `lf_contacts.default_attributed_contact_id` | Colunas transitórias do cliente atribuído, criadas por `Version008100Date20261226100000` e removidas, com os índices `lfi_invoice_attr`, `lfi_line_attr` e `lf_j_sp_attr`, por `Version008400Date20261229180000`. O cliente de um custo ou receita é um campo de módulo (`RegisterModuleFieldsEvent`) do app que o usa, guardado em `lf_custom_values`. |
| owner_app, section_label, applies_to, default_from, module_id | `lf_custom_fields`: anuláveis (migração aditiva `Version008300Date20261229120000`) | Campo de módulo: o app que o registrou (`RegisterModuleFieldsEvent`), o módulo que lê e grava os valores pela `FinanceApi` (`module_id`; NULL é o próprio app), o título da seção dos campos do módulo, onde vale em movimentos (`any`, `outflow`, `inflow`) e o campo do contato de onde um documento novo tira o valor padrão (JSON `{"entity":"contact","key":...}`). NULL em `owner_app` é um campo do espaço. Índice `lf_cv_field` (space_id, entity_kind, field_id, entity_id) em `lf_custom_values`, para os filtros e as leituras de um campo. Os valores ficam em `lf_custom_values`; nos itens de documento (`entity_kind` `invoice_line`/`bill_line`) `entity_id` é o id da linha. |
| lf_dim_defs | space_id, code_key (único por espaço), label, status, revision | Definição de dimensão organizacional (projeto, centro de custo, etc.), distinta de categorias e contas; sem permissões próprias. Índice (space_id, id) para a paginação por cursor |
| lf_dim_values | space_id, definition_id, parent_id, code_key (único por definição), label, status, revision, effective_from/to | Valor hierárquico com ID e código estáveis; nunca excluído, apenas arquivado; ciclos, pais externos e códigos duplicados validados no PHP; as alocações ficam em `lf_posting_allocations` |
| lf_posting_allocations | space_id, journal_id, posting_id, definition_id, value_id, amount_minor (bigint com sinal), definition_code, value_code, value_label, value_revision (instantâneo imutável), reversal_of_id, created_at | Alocação de um lançamento (`lf_postings`) a um valor de dimensão (migração aditiva `Version002900Date20261208052944`, 0.18.23 → 0.18.24). Gravada na mesma transação do lançamento; para cada lançamento e dimensão a soma exata é igual ao `amount_minor` do lançamento (validação no PHP). Chave única (posting_id, value_id) impede alocar duas vezes; `reversal_of_id` (único) liga a alocação oposta do estorno à original. Índices por espaço, lançamento, diário e valor. Nenhuma linha histórica é preenchida; renomear ou arquivar o valor nunca altera o instantâneo. Não concede acesso nem saldo |
| lf_journal_claims | space_id, journal_id, module_id, reference | Reclamações duráveis de lançamento por módulo; bloqueiam estorno silencioso |
| lf_member_equity | space_id, posting_id, contact_id, competence_year, competence_month, classification (`capital`, `reserve` ou `retained_pending`, este só gravado por `postModuleJournals` e nunca contado como capital ou reserva), origin (`production` ou `annual`), evidence_id, created_by, created_at | Atribuição explícita de capital/reserva de associado (#403, migração aditiva `Version004200Date20261212174500`). Índice único (space_id, posting_id): uma atribuição por postagem; índice (space_id, competence_year, contact_id). Nenhuma linha histórica é criada ou reescrita: postagens antigas continuam não atribuídas. |
| lfb_statement_sources | space_id, bank_account_id, source_id, evidence_id, sha256, format, row_count, kind (`original` ou `correction`), supersedes_source_id, created_by, created_at | Fonte preservada de um extrato importado (migração aditiva `Version002600Date20261206234005`, 0.18.20 → 0.18.21). Guarda somente identificadores, o SHA-256 dos bytes exatos enviados e a referência `lf_evidence`; nenhum byte, caminho ou nome. Chave única (space_id, source_id); correção é uma nova linha que aponta a anterior, o original nunca é reescrito. A contagem total de tabelas do core é mantida pela coordenação do release |
| lfb_transactions.source_id | nullable, string(64) | Coluna aditiva preenchida somente por importações com `sourceFileId` feitas depois da migração. Linhas históricas permanecem NULL, nunca são preenchidas retroativamente e são reportadas como `source_unpreserved`, jamais como verificadas |
| lf_evidence.source_origin | nullable, string(96); índice único (space_id, source_origin) `lf_ev_origin` | Identidade de origem durável de um anexo neutro (#443, migração aditiva e idempotente `Version005200Date20261214025255`): `o` + SHA-256 de sistema, instância, empresa de origem e `origin_id`; nunca caminho, nome ou byte. Preenchida somente pelo vínculo confirmado e nunca reescrita; linhas históricas permanecem NULL (o índice único admite vários NULL em todos os bancos suportados; `tests/integration/evidence-links.php` remove o índice e a coluna, grava duas linhas legadas sem origem, aplica o esquema real da migração (que deve reportar mudança), confirma que as linhas permanecem idênticas com origem NULL, aceita mais uma linha NULL no mesmo espaço e confirma que uma nova execução não muda nada, enquanto `tests/ci/upgrade-saas-snapshot.php` confirma que nenhuma linha existente ganha origem). A deduplicação do vínculo continua pela confirmação em lote (assunto, arquivo, versão e hash) |

O isolamento **não** depende de um filtro frontend. Serviço PHP valida ator/empresa antes de acessar entidades. A versão inicial só admite duas pernas de lançamento e uma moeda por espaço; saldo é derivado da soma das postagens em cada conta e nunca editado diretamente. O fechamento de período fiscal é imposto pelo servidor (ver lf_fiscal_periods acima); outras restrições de calendário ainda não estão implementadas.

Alterações da hierarquia de contas (criar filho, mover, mudar tipo, inativar/excluir, aplicar modelo e a edição atômica combinada) começam por um `UPDATE` sem mudança de valor na linha do espaço (`lf_spaces`), na mesma ordem de bloqueio em todos os caminhos, e depois reservam as linhas de conta envolvidas (`AccountReferenceGuard`, também um `UPDATE` de mesmo valor). Lançamentos e estornos reservam suas contas na mesma transação antes de gravar. Como esses são escritos que criam nova versão da linha, o comportamento é correto em todos os níveis de isolamento do PostgreSQL: em `READ COMMITTED` (padrão do Nextcloud) o escritor que esperou continua com dados atuais; em `REPEATABLE READ` ou `SERIALIZABLE` um escritor concorrente que confirmou depois do instantâneo causa falha de serialização (SQLSTATE `40001`), mapeada para o conflito repetível `account_reference_busy` (HTTP 409; `concurrent_change` ao aplicar modelo) após reverter a transação. Quando a instrução de bloqueio tem sucesso, nenhum escritor de hierarquia confirmou depois do instantâneo, portanto as leituras seguintes (árvore, filhos, saldo) são atuais; uma inativação sem concorrência tem sucesso em qualquer nível. Nenhuma configuração global ou de sessão do banco é alterada. Repetir a requisição após `account_reference_busy` é adequado: a nova tentativa abre um novo instantâneo. Um grupo com filho ativo retorna `account_has_children` (independente do isolamento): inative ou mova os filhos. MySQL/MariaDB não são afetados. No SQLite (desenvolvimento e testes) os caminhos que chamam `lockHierarchy()` (mover, aplicar modelo, edição atômica combinada e mudança de ativação/tipo) emitem o mesmo `UPDATE` em `lf_spaces` como primeira instrução da transação: viram o único escritor do banco antes de ler a árvore ou o plano do modelo, e uma disputa nesses caminhos pode ocorrer já nesse `UPDATE`, antes de qualquer reserva de conta. A criação de filho sem `clientRequestId` e a exclusão não emitem o `UPDATE` em `lf_spaces` no SQLite (a criação de filho com `clientRequestId` e `parentId` chama `lockHierarchy()` logo após iniciar a transação e, portanto, emite esse `UPDATE` primeiro, antes de reler o token ou gravar); nos demais casos a disputa ocorre no primeiro `UPDATE` da reserva de conta, e essas operações podem ler antes de sua primeira gravação. Se outra conexão confirmar nesse intervalo, o SQLite pode recusar a promoção do instantâneo de leitura a escritor (`SQLITE_BUSY`/`SQLITE_BUSY_SNAPSHOT`, "database is locked"). Esse erro é mapeado para o mesmo conflito repetível (`account_reference_busy`; `concurrent_change` ao aplicar modelo; nova tentativa em nova transação em estornos), e nada é gravado.

### Limite de atualização e reversão (versão mista)

Gravadores anteriores à hierarquia não conhecem grupos, elegibilidade de lançamento, profundidade nem a regra de ciclos; essas invariantes são aplicadas pela aplicação (PHP) e **não** por gatilhos nem chaves estrangeiras portáveis. Portanto o limite operacional suportado é:

1. Silencie todos os gravadores da versão antiga (web, CLI/`occ` e tarefas em segundo plano) antes de atualizar.
2. Execute a atualização e as migrações com o app em manutenção (`occ maintenance:mode --on`).
3. Retome apenas com o código correspondente à versão atualizada; **não há gravadores de versões mistas**.
4. Depois que existirem dados de hierarquia (grupos, pais ou modelos aplicados), **qualquer linha em `lf_acct_requests`** (registros de criação idempotente, mesmo com o plano de contas ainda plano) **ou qualquer linha de `lf_fiscal_periods` com `status` fechado ou de `lf_fiscal_period_events`** (estado de fechamento de período) **não há reversão apenas do código**: um código anterior ignoraria o registro e uma repetição tardia de uma criação cuja conta foi excluída recriaria essa conta, pois o código ficou livre; além disso, um gravador antigo aceitaria lançamentos datados em períodos fechados, pois o fechamento só é imposto pelo código novo. Um espaço plano com estado de fechamento também exige restaurar como uma unidade o app, o banco, o `data/` e o `config/config.php`, e um gravador antigo não deve ser liberado enquanto existirem períodos fechados. **A restauração pré-atualização fica indisponível** quando, depois da cópia, existir qualquer período fechado ou qualquer linha em `lf_fiscal_period_events`: o esquema da cópia não tem essa tabela nem as colunas de fechamento, o código correspondente não consegue gravá-las e nenhuma ferramenta suportada reaplica fechamentos ou reaberturas no esquema antigo. Nesse caso use o caminho do estado preservado: mantenha o app, o banco e o diretório de dados atuais em manutenção com o bloqueio de gravadores, ou restaure para frente a partir do estado preservado. Um espaço plano sem dados de hierarquia, sem linhas em `lf_acct_requests` e sem estado de fechamento mantém a orientação anterior. Para voltar, restaure como uma unidade a cópia de segurança do app, do banco, do diretório de dados (`data/`) e do `config/config.php` feita antes da atualização, seguindo o procedimento de restauração de `docs/TESTING.md` (que também confere o hash do logotipo após a restauração). Nos dois instantâneos manuais do ensaio de restauração de uma instância já migrada (referência e cópia restaurada), use `LF_UPGRADE_PHASE=after`: a fase `before` representa somente o lado legado de uma comparação de atualização e recusa as colunas de hierarquia. Restaurar apenas app e banco deixa o diretório de dados divergente: arquivos removidos depois da atualização, como logotipos, continuariam ausentes enquanto o banco restaurado ainda os referencia.
5. **Virada em produção.** O ensaio de `docs/TESTING.md` restaura em uma instância descartável e **não** ativa a produção; ele serve apenas de referência para validar a cópia. Se, depois da cópia, existir período fechado ou linha em `lf_fiscal_period_events`, não execute (b): permaneça no estado atual preservado, em manutenção, conforme o item 4. Para reverter de fato o serviço em produção sem estado de fechamento: (a) mantenha o serviço em manutenção (`occ maintenance:mode --on`), bloqueie os gravadores (web, CLI/`occ` e tarefas em segundo plano) por um meio independente do `config.php`, aguarde o término das requisições em andamento, das tarefas e das transações abertas no banco e confirme que não há sessões de gravação ativas; só então preserve o estado atual (app, banco, `data/`, `config/config.php`) como uma unidade, como evidência, antes de substituí-lo (uma gravação iniciada antes dessa captura e confirmada depois dela fica fora da evidência e é perdida na restauração); esse banco preservado é o registro das associações (`lf_members`) e das concessões de grupo (`lf_group_grants`) vigentes no momento da reversão, e também o registro dos convites externos (`lf_saas_external_grants`: `space_id`, `recipient_uid`, `role`, `status`, `expires_at`); como **pré-condição para (b)**, identifique, a partir desse estado preservado, os dados do Nextcloud que não pertencem ao LibreFinance e foram gravados depois da cópia (arquivos enviados por usuários em `data/` e linhas de banco de outros apps), pois a restauração os descarta silenciosamente, e confirme que podem ser recuperados ou reaplicados; se não for possível recuperá-los, **não execute (b)** e mantenha a produção atual, com o bloqueio e a manutenção; (b) restaure a cópia de segurança pré-atualização como uma unidade, com o mecanismo de implantação que a sua operação já usa (este documento não prescreve um). **Atenção:** a cópia inclui `config/config.php`, onde o Nextcloud guarda o indicador de manutenção; se a cópia foi feita com a manutenção desligada, o que é o normal, a restauração desliga a manutenção e a produção passaria a aceitar requisições e tarefas em segundo plano antes das comparações de (d). Por isso, defina `maintenance` como ligado no `config/config.php` preparado antes de instalá-lo, ou bloqueie o tráfego web e as tarefas em segundo plano por um meio independente do `config.php`, e execute `occ maintenance:mode` imediatamente após a restauração, antes de (c) e (d). Se informar a manutenção desativada (a configuração restaurada a desligava), execute `occ maintenance:mode --on` enquanto o bloqueio independente de tráfego e tarefas continua em vigor e confirme com `occ maintenance:mode` que agora informa a manutenção ativada; se o `config.php` preparado já tinha a manutenção ligada, siga direto para essa confirmação; (c) confirme que `config/config.php`, o banco e o diretório de dados em uso apontam para os itens restaurados e que a versão do código corresponde à da cópia; (d) antes de sair da manutenção (e como pré-condição para `occ maintenance:mode --off`), compare com a cópia pré-atualização: contagem e saldos de contas e lançamentos, hash do logotipo e ausência de grupos/pais/modelos e de linhas em `lf_acct_requests` criados depois da cópia (e presença das que já existiam nela); o esquema restaurado não possui `lf_fiscal_period_events` nem as colunas de fechamento de `lf_fiscal_periods`, e nenhuma ferramenta suportada reaplica fechamentos ou reaberturas nele: não grave estado de fechamento no esquema restaurado (veja a indisponibilidade da restauração no item 4); compare também `lf_members` (`space_id`, `uid`, `role`) entre a cópia restaurada e o estado atual preservado em (a), compare igualmente `lf_group_grants` (`space_id`, `group_gid`, `role`) e `lf_saas_external_grants` (`space_id`, `recipient_uid`, `role`, `status`, `expires_at`); reaplique toda revogação, expiração ou redução de papel, de associação, de concessão de grupo ou de convite externo, feita depois da cópia e repita a comparação, pois a restauração reativaria associações, concessões de grupo e convites externos revogados (uma linha restaurada com `status` aceito e `expires_at` futuro concede acesso de leitura enquanto `externalSharing.enabled` estiver ativo) e reabriria o acesso ao espaço; compare também as políticas efetivas de acesso da instância e dos espaços com o estado preservado em (a), incluindo `environments.enabled`, o modo gerenciado, `externalSharing.enabled` e as suspensões de ambientes e grupos; reaplique as restrições ativadas após a cópia, inclusive o desligamento global dos ambientes SaaS, antes de permitir qualquer acesso; se não for possível preservar as restrições na versão restaurada, não libere o tráfego; recupere ou reaplique também os dados do Nextcloud que não pertencem ao LibreFinance, identificados na pré-condição de (b), e repita a comparação antes de sair da manutenção; (e) só então execute `occ maintenance:mode --off`, **mantendo o bloqueio independente** de tráfego web comum, CLI e tarefas em segundo plano (mesmo que o `config.php` restaurado já tivesse a manutenção ligada), e repita a verificação pela API permitindo somente as requisições de validação, com usuários de teste representativos das associações e concessões restauradas; confirme que os acessos revogados ou suspensos continuam negados em todos os espaços afetados, inclusive quando a política global de ambientes SaaS estiver desligada; antes de reabrir as edições de conta depois da restauração, bloqueie os clientes e integrações da versão nova ou comprove que todo cliente liberado usa o contrato legado, com `active` sempre explícito (a API atual preserva o status quando `active` é omitido ou nulo, e uma edição parcial, como só o nome, enviada a um gravador legado que assuma ativo reativaria uma conta inativa para lançamentos), e verifique que nenhuma conta inativa da cópia restaurada foi reativada; libere os gravadores e remova o bloqueio apenas depois que todas as verificações passarem. Se qualquer comparação ou verificação divergir, mantenha o bloqueio, volte a `occ maintenance:mode --on` e não retome os gravadores: uma gravação feita antes da falha não pode ser desfeita ao religar a manutenção. **Caminho de volta após falha da reconciliação:** como (b) já substituiu a produção, restaure como uma unidade, com o mesmo mecanismo de implantação, o estado preservado em (a) (app, banco, `data/`, `config/config.php`), mantendo o bloqueio independente e a manutenção ligada (defina `maintenance` como ligado no `config.php` antes de instalá-lo, como em (b)); confirme com `occ maintenance:mode` e repita (c) e as comparações de (d) contra o estado preservado em (a), e só então reavalie a saída da manutenção. Não libere os gravadores enquanto essa verificação não passar.

Isto é uma limitação documentada, não uma prova de que uma implantação mista seja segura: binários antigos não são protegidos pela validação da aplicação.

Uma restauração pré-atualização também não torna seguros os replays
de clientes que usaram a versão nova: o código antigo ignora
clientRequestId, kind nem parentId: uma criação sem token com `kind` group
ou com `parentId` seria aceita como conta plana (201) sem criar o grupo ou
o filho. Antes de reabrir a API de criação da versão antiga,
bloqueie todas as criações que contenham clientRequestId, kind ou
parentId, inclusive null explícito,
e descarte ou reconcilie filas de reenvio pendentes e requisições ao vivo
após a reabertura. Valide o bloqueio
em ambiente descartável com um token anteriormente consumido e um
código agora livre: a requisição com token deve ser recusada antes
de chegar ao gravador legado, sem criar a conta; o mesmo vale para
requisições sem token com `kind` group ou com `parentId`, que não podem
criar nada; o controle plano sem token e sem esses campos
deve respeitar a autorização e as regras legadas. Se não houver como
garantir esse bloqueio independentemente da aplicação restaurada,
mantenha o endpoint de escrita fechado e use correção para a frente.
Esse controle pertence ao procedimento de implantação, não é uma
garantia implementada pelo binário antigo.

## Domínios integrados e integridade

As tabelas bancárias, de contas a pagar/receber, faturamento e relatórios
são agora **internas ao núcleo**, não dependências de aplicativos externos.
O vínculo 1:1 de fatura/obrigação é imposto por índices únicos com
`space_id`. Um pagamento de fatura exige lançamento bancário já
registrado, reserva transacional da conta e reivindicação exclusiva do
lançamento. A liquidação e a posição de pagamento são atualizadas na mesma
transação. Não é permitida a baixa operacional direta de uma obrigação
originada de fatura.

`lfm_records`, `lfm_audit` e `lfm_liquid_origins`
agora pertencem ao core, preservando nomes e índices físicos.
`lfm_records.record_kind` também guarda as origens `item` e `taxRule` da
importação de catálogo. A migração `Version003100Date20261208154714` apenas
amplia a coluna para 16 caracteres quando um esquema histórico for mais curto;
nunca reduz a coluna e não lê, reescreve nem apaga linhas.
A importação de campos personalizados (#442) guarda a identidade de origem das
definições (`customField`, alvo `lf_custom_fields.id`) e dos valores
(`customValue`, alvo `lf_custom_values.id`) nessa mesma tabela e chave única; a
impressão digital da definição é o `payload_hash`. Nenhuma coluna ou migração
nova é necessária e nenhum mapeamento é criado para linhas históricas.
`lfm_source_bindings` (migração `Version003700Date20261210132823`) é uma tabela
aditiva e separada: uma linha por (`space_id`, `source_system`,
`source_company_id`), com chave única `lfm_source_binding`, `instance_id`
verificado, `evidence_digest` (SHA-256 do manifesto inspecionado), `revision`,
`confirmed_by`, `confirmed_at` e `updated_at`. `lfm_records`, suas chaves e seus
identificadores não mudam, e a migração não lê, infere, preenche nem apaga
linhas: registros legados continuam com instância desconhecida até uma
confirmação explícita.
`lfn_drafts` continua na NFS-e opcional. As entidades abaixo permanecem propostas futuras,
**não** tabelas assumidamente existentes nesta versão.

- Identidade legal: `lf_legal_entities`, `lf_fiscal_profiles`, `lf_membership_history`.
- Parceiros e catálogo: `lf_contacts`, `lf_contact_roles`, `lf_items`, `lf_item_prices`.
- Documentos comerciais: `lf_documents`, `lf_document_lines`, `lf_document_events`, `lf_document_discounts`, `lf_document_taxes`.
- Recebimentos e contas a pagar: `lf_settlements`, `lf_allocations`, `lf_payment_methods`.
- Bancos: `lf_bank_connections`, `lf_bank_feed_items`, `lf_import_batches`, `lf_reconciliations`, `lf_bank_rules`.
- Fiscal: `lf_tax_codes`, `lf_tax_rules`, `lf_tax_versions`, `lf_tax_evidence`. NFS-e em aplicativo próprio.
- Planejamento: `lf_budget_plans`, `lf_budget_lines`, `lf_period_closings`, `lf_recurring_rules`. Exchange-rate evidence (`lf_fx_rates`) already exists; see below.
- Arquivos e fluxo de trabalho: `lf_file_links`, `lf_approvals`, `lf_notifications`, `lf_outbox`.
- Extensões: `lf_extension_settings`, `lf_metadata_definitions`, `lf_metadata_values`.

Não misturar entidades jurídicas, organizações, espaços, grupos e identidades bancárias. Não permitir colunas de id soltas sem escopo. Uma conta bancária pode aparecer em várias visões, mas o registro contábil nunca pertence a dois espaços independentes.

## Resumos financeiros: registros lidos (#402)

Sem migração e sem novas tabelas: `FinancialSummaryService` apenas lê
`lf_postings`, `lf_journals` (`status = posted`, `effective_on`,
`reversed_journal_id`, `category_id`), `lf_accounts` (`class`, `is_bank`),
`lfi_invoices`, `lfi_invoice_lines` (`tax_snapshot` imutável, conferido por
`TaxCalculator::reconcileLine`), `lfi_allocations` (baixas datadas e
estornadas) e `lfi_bill_origins` (`source_paid_minor`: baixa histórica sem data).
Limites da evidência: o razão não guarda desconto, imposto ou retenção; não há
data efetiva de cancelamento nem de estorno de baixa de fatura, então
documentos cancelados são excluídos e uma baixa estornada torna o valor
indisponível; baixas históricas importadas não têm data e ficam fora do regime
de caixa. Valor indisponível é omitido, nunca zero.

## Estratégia de evolução

### Consolidação pré-publicação

A revisão atual substitui as migrations incrementais experimentais por **um
ponto inicial de instalação em cada aplicativo**, com as colunas, índices,
nullability e valores-padrão finais no momento da criação. As classes de
migration anteriores permanecem recuperáveis pelo histórico Git, mas não são
executadas em novas instalações. O número da nova baseline é superior às
versões anteriores, para permitir que instalações de **desenvolvimento**
detectem a mudança; as operações guardadas de alteração permanecem no
arquivo consolidado como compatibilidade de atualização, sem apagar dados.

A decisão é restrita ao período anterior à publicação de releases: depois de
distribuída uma versão que usuários possam instalar com dados persistentes,
migrations existentes tornam-se **imutáveis**, e novas alterações devem
receber migrations adicionais. Não é seguro redefinir o histórico de bancos
externos à cooperativa com base apenas na ausência de publicação na App Store.

Compare o esquema físico final e as constraints com SQLite, PostgreSQL e
MariaDB e valide instalação nova **e** atualização de uma instalação
anterior com dados sintéticos. Não restaurar um banco de desenvolvimento
antigo apagando registros para que ele passe na CI. Nunca importar dumps
proprietários nem copiar o desenho de bancos de software concorrente.

### Exchange-rate evidence

The additive lf_fx_rates table stores one immutable quote per workspace
and canonical fingerprint. Both currency codes, explicit minor-unit
precisions, metadata version, exact decimal rate string, effective date,
non-secret provenance, recording actor and time are retained. A unique
(space_id, fingerprint) index serializes equivalent concurrent recordings;
(space_id, id) supports scoped cursor reads. The rate and corresponding
audit event commit together. No existing currency or posting column is
rewritten by this migration.

### Proposed functional and original currency ledger contract (v2)

This is the implementation boundary for international accounting, **not an
activated ledger capability**. The existing v1 book remains BRL-only. The
current implementation uses `lf_spaces.currency`, `lf_accounts.currency`
and signed bigint `lf_postings.amount_minor` with one currency per posting;
`LedgerService::createJournal()` writes equal debit/credit legs and
`reverse()` copies their exact negatives. The installed `lf_fx_rates`
metadata is independent of postings. The current schema has no functional
and original pair of posting amounts, no rate reference on a posting and
no currency precision on an account or commercial document.

#### Representation and invariants

- A financial workspace has one immutable functional currency and its
  explicit precision/version, fixed at creation. Never change a book's
  unit in place to accommodate a foreign account or a jurisdiction change.
  Existing books are BRL, scale 2; changing that unit needs a separately
  designed migration to a new book, not an edit to historical amounts.
- Each account has an explicit original currency and precision fixed before
  its first financial use. Each document, price, settlement, imported
  transaction, statement checkpoint and allocation carries its original
  currency/precision; document lines use their document's declared unit
  unless a later version explicitly supports otherwise. Historical facts
  retain the stored unit even if currency metadata changes. A bank account's
  original currency is not necessarily the book's functional currency.
- Monetary facts are signed integers in minor units, not decimal floats.
  Bound each amount to `[-9000000000000, 9000000000000]` as in
  `ExactConversion` and the existing journal writer; apply stricter positive
  or nonzero constraints where the domain requires them. Scale is 0..3
  from the supported versioned `CurrencyMetadata` registry (BRL 2, JPY 0,
  KWD 3). Unknown currency/precision, out-of-range values and noncanonical
  integer strings (including exponent, leading zero and negative zero)
  are denied. No rounding of invalid original-unit input. Signed values
  use debit-positive and credit-negative in the ledger; source documents
  and bank evidence retain their own explicit sign conventions.
- A posting has its functional signed minor amount, functional code/scale,
  and, where it represents an original-unit movement, original signed
  minor amount, original code/scale. The account unit and posting original
  unit must agree. All legs of one journal use the same functional unit;
  their signed functional amounts sum to exactly zero. No requirement to
  add unlike original units. A realized/unrealized difference or a pure
  valuation adjustment is explicitly functional-only, with a reason and
  related evidence, not an invented foreign amount or a fake bank movement.
  If conversion rounds a nonzero original amount to zero functional units,
  retain the evidence; do not post an invented minor unit. Support for such
  original-only posted legs requires an explicit v2 decision and tests.
- A derived account balance has separate original and functional amounts.
  Group original totals by currency and stored precision, never sum unlike
  units; functional trial balance and ledger totals use booked functional
  values. Convert only for an explicitly identified measurement, never
  implicitly for report display. Use checked integer sums or exact decimal
  integer arithmetic for large aggregates; reject an unrepresentable API
  total rather than silently truncate, overflow, or use binary floats.

#### Rate evidence, rounding and carrying amounts

A quote is an immutable, workspace-scoped `lf_fx_rates` ID with source and
functional target currency, both stored precisions, metadata version,
positive decimal rate, effective date, source type/reference, recorded actor
and time. A rate is target major units per source major unit. The existing
`RateQuote` accepts up to 12 integral and 12 fractional digits (25 characters
including the decimal point), no sign, exponent, locale separator or leading
zero; trailing fractional zeros are canonicalized. Snapshot the selected
quote reference, interpretation and policy version with each relevant
financial fact. An explicit same-unit movement is identity conversion,
with equal stored scales and no artificial FX quote.

The proposed v2 conversion uses `ExactConversion` as its arithmetic
primitive. For an original signed minor amount A with scale p, target
scale q and exact rate r, compute the exact rational `A * r * 10^(q-p)`
and round once to the nearest functional minor unit, ties away from zero.
This is already the tested arithmetic behavior; it is symmetric for a
negative amount, deterministic across runtimes and preserves the integer
contract. Intermediate products may exceed machine integers, so retain
bounded string/integer arithmetic. Never round the rate or convert via a
floating-point intermediate. Store the actual rounded functional amount
and original amount; a later metadata/rate change cannot rewrite either.

For initial recognition, convert the authoritative amount, then allocate
its stored functional total among required lines; do not independently
round every line and hope the journal balances. For a partial settlement
of one already-recognized open item, allocate the historical carrying
value by original units: the cumulative functional allocation is the
exact rational `round_half_away(totalFunctional * cumulativeOriginal /
 totalOriginal)` minus the functional amount previously allocated.
Compute using exact integer arithmetic (not a rounded derived FX rate),
reject over-allocation, and make the final allocation consume the exact
remaining original and functional amounts. Persist allocations and their
basis atomically; retries must recover the same decision. Compare the
allocated carrying amount with the actual settlement's explicitly
converted amount; separately post the realized difference to configured
accounts. Rounding residuals that are not economic FX differences must
be explicit, bounded and attributed to the allocation or approved rounding
account; never hide a discrepancy in a bank account or tax line.

An authorized actor must explicitly select one applicable quote ID for the
requested pair and accounting date. Return all eligible candidates when
several exist; do not automatically choose a source, newest record, inverse
rate or triangulation. Validate the exact pair, workspace, stored scales
and `effective_on <= accountingDate` before the transaction, and again
within the authoritative write boundary. Missing quote, wrong pair, future
quote, ambiguous selection without an explicit ID, missing permissions or
inconsistent precision denies the posting without writes. An authorized
exception may select an alternative *eligible* immutable quote with a
recorded reason, actor and policy version; it cannot bypass these bounds.
An actual new historical rate must be recorded with provenance and real
as-of date separately from its recording time, never silently backdated or
used to alter prior facts. Automatic FX feeds and rate defaults are not part
of this contract.

Historical replay reads stored evidence, original and booked amounts,
allocations and policy version; it does not reconvert using today's
registry or rate. The idempotency fingerprint includes the monetary unit,
original and booked values, selected quote identity, accounting date,
allocation basis, accounts and policy version. A retry with a different
fingerprint is a conflict. Reversal negates the exact stored functional
and original movements, retaining their rate references and links. It must
not look up a new quote or reverse an already reversed fact a second time.
Revaluations are separate dated, audited adjustments to carrying value,
with unchanged original balance and an explicit unrealized gain/loss
account; no revaluation silently changes the original journal.

#### Synthetic accounting examples (contract fixtures)

All amounts below are **minor units**. Quotes are deliberately synthetic,
not market prices. For the following book, functional currency = BRL (2);
JPY has scale 0 and KWD has scale 3. Named accounts are conceptual and must
be explicitly configured, authorized and appropriate for the posting;
none is automatically created or inferred from a label. The examples
assume an open period, no tax/discount, explicitly authorized rate and
no other adjustments. Debit is positive, credit negative.

| Case and original evidence | Booked functional legs (BRL minor) | Check |
| --- | --- | --- |
| Same-unit receipt BRL 12345 | Bank +12345; income -12345 | 0; no quote |
| Foreign receipt JPY 5000 at BRL/JPY 0.0345 | JPY bank +17250; income -17250 | 0; 5000 JPY retained, BRL 172.50 |
| Foreign receivable JPY 10000 at 0.0345 | Receivable +34500; income -34500 | 0; historical carrying BRL 345.00 |
| Partial collection of JPY 4000, actual BRL 14000 at 0.035 | BRL bank +14000; receivable -13800; realized gain -200 | 0; receivable retains JPY 6000 and BRL 20700 minor carrying amount |
| Internal transfer of KWD 12345 from an account carrying those units at 15.80 BRL/KWD, actual gross BRL 19752 at 16.00, explicit bank fee BRL 252 | BRL bank +19500; fee expense +252; KWD bank -19505; realized gain -247 | 0; KWD 12.345 removed, no inferred fee from net alone |
| Period-end valuation of the remaining JPY 6000 receivable at 0.036 | Receivable valuation +900; unrealized gain -900 | 0; 21600 less 20700, original JPY unchanged |
| Reversal of the valuation | Receivable valuation -900; unrealized gain +900 | 0; exact inverse, no new quote |
| Reversal of the partial collection, where permitted by the linked settlement lifecycle | BRL bank -14000; receivable +13800; realized gain +200 | 0; restore JPY 4000 and booked carrying 13800, no new conversion |

The computations are exact: `5000 * 0.0345 * 100 = 17250`,
`10000 * 0.0345 * 100 = 34500`, `34500 * 4000 / 10000 = 13800`,
`4000 * 0.035 * 100 = 14000`, `6000 * 0.036 * 100 = 21600`.
For the KWD example, `12345 * 15.80 * 100 / 1000 = 19505.1`,
rounded to 19505; at 16.00 the gross is 19752. Net = 19752 - 252 = 19500,
and realized difference = 19752 - 19505 = 247. The transfer is not two
unrelated payments and does not invent an opening balance. A foreign-unit
funding lot's carrying amount must come from actual stored evidence.

The same conversion primitive supports other **functional** scales: BRL
12345 minor at JPY/BRL 10 yields 1234.5 JPY, rounded to 1235 JPY minor;
BRL 123 minor at KWD/BRL 0.0605 yields 74.415 KWD minor, rounded to 74.
KWD 1 minor at BRL/KWD 5 gives 0.5 BRL minor, rounded to +1; -1 KWD
minor gives -1. These arithmetic values are mirrored in
`ExactConversionTest`, not new posting or reporting behavior. The
multi-leg sums and remaining balances are independent integer fixtures
for the dependent implementation and integration tests.

The examples do **not** select a general foreign-account cost-flow method.
Before activation, agree on lot identification versus weighted-average
carrying allocation, recognition date for each document type, treatment
and reversal/reclassification timing of revaluation at settlement/next
period, configurable realized/unrealized/rounding accounts and permissions,
zero-functional original legs, statutory/reporting treatment by jurisdiction,
and closed-period correction rules. The example reverses an independent
valuation layer explicitly; a later settlement must not recognize the
same unrealized amount again. No unsupported policy may be inferred from
this illustration or applied by a default fallback.

#### Migration, API compatibility and downstream handoff

The existing two-leg BRL path must remain compatible. Future additive
migrations must leave every historical `amount_minor`, `currency`, primary
ID, external/idempotency key, reference, reversal link, audit and stored
request hash unchanged. Add versioned functional/original facts and
explicit scales/metadata, with nullable new fields for records not yet
qualified; legacy BRL postings have an exact identity interpretation with
scale 2 and no quote. Backfill in bounded, restartable batches only after
validating the actual legacy currency and relationship; fail/report
unexpected values rather than assume a conversion. Never delete or rewrite
posted history, alter an executed migration, fabricate foreign source
facts or use current FX data to fill a gap. Fresh install and upgrade of
synthetic historical data must match on SQLite, PostgreSQL and MariaDB;
compare IDs, row counts, amounts, per-account/trial-balance totals,
references and repeated upgrades, including interrupted batches. Use
portable OCP schema/query operations and transactional consistency.

API v1 fields such as `amountMinor`, `amount_minor`, `balance_minor` and
`currency` retain their established BRL semantics and validation. Do not
return a mixed-currency amount in a legacy field. A versioned opt-in v2
contract must expose explicit original/functional amount, currency and
precision, quote ID/effective date/provenance and adjustment/rounding
semantics; see [API compatibility](API.md#proposed-versioned-monetary-contract).
Legacy readers/writers must either receive unchanged compatible BRL facts
or an explicit unsupported-contract response for a v2-only operation;
no silent truncation of extra legs, reinterpretation or float conversion.
Keep all existing workspace and module capabilities, server-side account
and quote authorization, idempotency, audit and journal claims. No cross-book
netting. Introduce v2 routes or negotiated contracts and update generated
OpenAPI only when implemented, not in this design-only change.

The following is the reviewed dependency surface, not a claim that these
paths already support v2. The downstream implementation must recheck the
current tree, including third-party optional module contracts:

| Surface | Existing writer/reader path | Required qualification |
| --- | --- | --- |
| Workspace and account | `SpaceService::create`, `SaasWorkspaceService::create`, `LedgerService::createAccount`, `updateAccount`, `AccountReferenceGuard`, `FinanceApi::currency`/`requireBankAccount` | Immutable functional/original units, capabilities, explicit account scale, workspace creation and identity migration; no currency edit |
| Ledger | `JournalController`, `LedgerService::createJournal`, `post`, `reverse`, `journals`, `accounts`, `JournalClaimService` | Versioned multi-line storage; exact balanced sums, replay, immutable reversal and references; no alternate unvalidated posting path |
| Bank source/transfer | `BankingService::import`/`match`/CSV minor parser, `OfxStatementParser`, `BankStatementEntry`, `BankImportApi::inspect`/`appendPending`, `BankTransferApi::inspect`/`appendPending` | Bank source original precision, scope, checkpoints, explicit actual settlement/transfer legs and fees; pending evidence remains non-posted |
| Documents, items, tax | `CatalogService::createItem`/`updateItem`, `InvoiceService::create`/`update`/`remove`/`issue`/`allocate` (a removed draft keeps its `lfi_invoices` row with `status` `removed`; no schema change), `TaxCalculator`, `TaxService` | Snapshot units and totals, tax/discount allocation, immutable original and carrying amounts; country-specific precision and optional NFS-e module must not be assumed supported |
| Obligations and payments | `ObligationService::create`/`settle`/`settleWithJournal`/`linkIssuedInvoice`/`recordInvoiceAllocation`, `PaymentWorkflowService::forInvoice`/`forObligation`/`linkExistingObligation`/`pay` | Original versus carrying and settlement amount; preserve linked atomic journal claim, allocation limits, revision and concurrency; realized differences and explicit fee evidence |
| Migration and reconciliation | `ImportService`, `MovementImportService`, `TransferImportService`, `MovementReconciliationService`, `InventoryParityService`, `Import/Interchange/*`, `FinanceApi` import methods | Keep original source scope and IDs; compare like currency/scale and functional controls, staged preview/confirmation, no inferred foreign amounts; follow [neutral mapping](MIGRATION-MAPPING-V1.md) |
| Reports and navigation | `FinanceApi::profitLoss`/`cashFlow`/`trialBalance`, `SavedReportService`, `ActivityFeedService`, `LedgerService::accounts`/`journals`, `src/reportCsv.js` | Aggregate booked functional legs independently of pagination, group original totals by unit, preserve reversal links and saved report basis/export completeness |
| Native UI | `useFinanceWorkspace`, `financeWorklist`, `CashPaymentDialog`, `AccountsView`, `BankingView`, `ContactsView`, `DashboardView`, `CashflowView`, `InvoicesView`, `MovementsView`, `ObligationsView`, `TransactionsView`, `SpacesView`, SaaS workspace creation/admin | Replace fixed BRL/two-decimal assumptions with server-provided explicit scale and exact input formatting; no implicit conversion or client-side authorization; verify stale results, HTTP, translations and real browser journeys |

Handoff order: this contract first; then versioned journal persistence and
BRL compatibility, independently qualified banking and commercial writers,
then source migration and report/CSV control totals, followed by UI and
optional-module qualification. Before enabling any foreign-currency book
or account, all reachable writer/parser/report paths for that capability
must be verified (or explicitly denied until qualified). Keep both existing
workspace creation BRL gates and legacy two-leg writer gate until approved
policy decisions, portable migration/upgrade, concurrency and auth tests,
PHP/native Nextcloud integration and browser/report controls pass on the
actual integrated revision. Arithmetic unit tests alone do not qualify a
financial ledger. This contract creates no new route or currency activation.

#### Typed posting contract (implemented persistence)

Migration `Version002400Date20261204193205` adds only nullable columns and
the `lf_p_sp_fx (space_id, fx_rate_id)` index to `lf_postings`; no row is
read or rewritten. `amount_minor`/`currency` remain the booked functional
amount and unit (BRL). In account reads, `balance_minor` is the balance in the
account's own currency, and `functional_balance_minor` is the functional (BRL)
balance summed from `amount_minor`.

| Column | Meaning |
| --- | --- |
| `functional_currency`, `functional_scale` | Book unit of `amount_minor` |
| `original_currency`, `original_scale`, `original_minor` | Signed original movement; the unit equals the account's unit |
| `leg_kind` | `conversion`, `allocation` (carrying allocation, `leg_evidence` required) or `functional_only` (`leg_reason` and `leg_evidence`, no original amount) |
| `fx_rate_id` | Immutable `lf_fx_rates` ID selected explicitly by the caller |
| `fx_rate`, `fx_source_scale`, `fx_target_scale`, `fx_metadata_version`, `fx_effective_on` | Copy of the quote facts used; never recomputed from today's registry |
| `policy_version` | `LedgerService::POLICY_VERSION` in force when posted |

A row whose new columns are all NULL is legacy: its functional and original
unit and amount are `currency` and `amount_minor`, with no quote. Plain
same-unit postings store the explicit identity unit and no quote.

`LedgerService::postJournal()` is the single authoritative boundary. It
requires `ledger.post` (and `currency.rates.read` when a leg names a quote),
then in one transaction replays by key, reserves the accounts in sorted
order, re-reads each account and quote by workspace and ID, runs
`JournalPostingValidation::validate()` (zero functional sum, bounds, pair,
scales and `effective_on <= date`) and writes journal, postings with
snapshots, custom fields and audit atomically. Its idempotency hash is
`sha256(["journal.v2", policy, functional unit, date, memo, category,
custom fields, notes, sorted legs])` where each leg carries account, booked
and original values, kind, quote ID, reason and evidence; a retry with a
different hash is `idempotency_conflict`. `createJournal()` is an adapter
that builds two identity legs and keeps its original `request_hash`,
legacy-hash replay and error codes; it still rejects accounts whose unit
differs from the workspace unit. Foreign currency is not enabled for
workspace or account creation.

`reverse()` copies the stored rows with negated `amount_minor` and
`original_minor`, retaining unit, leg kind and the rate snapshot, without a
quote lookup; legacy NULL rows reverse exactly as before. `journals()` adds
`legKind`, `originalCurrency`, `originalScale`, `originalMinor`, `fxRateId`,
`fxRate` and `fxEffectiveOn` to a posting only for non-identity legs.

Reusable synthetic fixtures live in `tests/integration/advanced.php`
(`$fixtures`): BRL (2), JPY (0), KWD (3), JPY/BRL 0.0345 and KWD/BRL 15.80
quotes, a balanced JPY receipt (5000 JPY, +17250/-17250) and a balanced KWD
transfer with fee (19500 + 252 - 19505 - 247 = 0).
