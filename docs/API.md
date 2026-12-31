<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contratos JSON preliminares v0.8

Todos os caminhos abaixo usam `/index.php/apps/librefinance/api`. Identidade é fornecida pela autenticação Nextcloud. IDs de espaço pertencem aos dados da aplicação; não são grupos Nextcloud nem IDs da empresa fiscal.

## Criar espaço
`POST /spaces`: `{"name":"Tesouraria","kind":"collective","currency":"BRL"}`
Resposta 201: `{"id":1,"name":"Tesouraria","kind":"collective","currency":"BRL","role":"owner"}`

Tipos: personal, collective, organization. A criação aceita apenas as moedas qualificadas pelo servidor (BRL com 2 casas, JPY com 0 e KWD com 3), anunciadas em `creatableCurrencies` (`[{"code":"BRL","precision":2},…]`) na resposta de `GET /spaces`; qualquer outro código, mesmo por requisição direta, retorna 422 `invalid_currency`. A mesma moeda e precisão são usadas pelas contas padrão e pelo caminho gerenciado `POST /saas/v1/environments/{environmentId}/workspaces`. A moeda de um livro existente nunca é alterada e transações com moedas mistas não são anunciadas.

As listas `GET /spaces`, `GET /spaces/archived`,
`GET /saas/v1/environments/{environmentId}/workspaces` e
`GET /spaces/{spaceId}/accounts` incluem, em cada registro autorizado,
`currency` (código armazenado), `currencyPrecision` (escala inteira ou
`null`) e `currencyMetadataVersion` (versão do registro de moedas).
Por exemplo, BRL retorna precisão 2, JPY retorna 0 e KWD retorna 3 no
registro versão 1. A precisão é metadado de leitura do registro atual,
não uma autorização de escrituração em moeda estrangeira nem um snapshot
histórico. Códigos históricos não reconhecidos permanecem inalterados e
retornam precisão `null`; consumidores não devem presumir duas casas.
Os valores monetários, as regras de acesso e os contratos de escrita
permanecem inalterados.

## Compartilhar
`POST /spaces/1/members`: `{"uid":"user2","role":"operator"}`
`POST /spaces/1/groups`: `{"gid":"cooperados","role":"viewer"}`
Resposta: `{"ok":true}`.

`DELETE /spaces/1/members/{uid}` e `DELETE /spaces/1/groups/{gid}` revogam imediatamente a concessão correspondente. Não é permitido revogar a propriedade do espaço.

Papéis: viewer (consulta), auditor (consulta), operator (lançamentos), manager (lançamentos, contas, acessos), owner (total). Acesso a outro espaço resulta em 404; violação de papel em espaço acessível resulta em 403. Owner não é transferível nesta versão.

## Contas
`POST /spaces/1/accounts`: `{"code":"1010","name":"Checking account","class":"asset","isBank":true}`
Resposta 201: conta criada com saldo inicial zero; moeda herdada do espaço.

Classes: asset, liability, equity, revenue, expense. Código é único por espaço.

### Hierarquia de contas e modelos
Toda conta tem `kind` (`leaf` = lançável, padrão; `group` = agrupador sem lançamentos) e `parent_id` (`null` na raiz). Contas planas existentes continuam folhas lançáveis sem pai; nenhuma é convertida implicitamente. `GET /spaces/{id}/accounts` inclui `kind`, `parent_id` e `rollup_minor`: para folhas é o próprio saldo; para grupos é a soma exata (inteiros em unidades menores) das folhas descendentes, sem contar pai e filhos duas vezes. Somente folhas na mesma moeda do grupo entram no total; não há conversão de moeda, então uma folha em outra unidade (por exemplo, um saldo histórico em JPY sob um grupo em BRL) não é somada e um grupo pode retornar `"0"` mesmo com um descendente de saldo diferente de zero. `balance_minor` de cada conta continua na unidade própria da conta e `functional_balance_minor` traz a soma funcional contabilizada. Quando o total está dentro da faixa de inteiros de 64 bits do servidor, `rollup_minor` é esse inteiro (em JavaScript, o número JSON perde precisão acima de 2^53). Quando o total está fora dessa faixa, `rollup_minor` é `null`: isso não significa zero nem ausência de saldo e não deve ser convertido em 0. `rollup_minor_exact` traz sempre o valor exato com sinal como string decimal de unidades menores e é o campo autoritativo; clientes que precisam de saldos exatos devem usar `rollup_minor_exact`. O mesmo vale para uma folha cujo saldo exato excede a faixa de 64 bits (PostgreSQL): o saldo permanece exato nos totais dos grupos (um saldo oposto em outra folha ainda compensa), `balance_minor` traz explicitamente o limite saturado (`PHP_INT_MAX` ou `PHP_INT_MIN`, não o saldo real), `rollup_minor` é `null` e `rollup_minor_exact` traz o valor exato.

- `POST /spaces/1/accounts` aceita também `kind` (`leaf`|`group`) e `parentId`. O pai deve ser um grupo ativo do mesmo espaço e da mesma classe; grupos não podem ser contas bancárias.
- `POST /spaces/1/accounts` aceita o token opcional `clientRequestId` (8 a 64 caracteres `A-Z a-z 0-9 _ -`, único por espaço) para repetir com segurança uma criação cuja resposta se perdeu: a mesma requisição com o mesmo token e os mesmos campos devolve (201) a conta já gravada sem gravar de novo; o mesmo token com campos diferentes retorna 409 `idempotency_conflict` sem alterar a conta; token malformado retorna 422 `invalid_client_request_id`. Um outro token (ou nenhum) com um código já existente no espaço retorna 409 `account_code_conflict` e nunca adota a conta existente. A repetição exata devolve a conta no estado atual, com todos os campos e o `balance_minor` atual do mesmo momento (uma renomeação posterior não a transforma em conflito nem é revertida): a comparação usa a impressão digital imutável da requisição original. O registro da requisição é guardado à parte da conta: se a conta sem uso foi excluída antes da repetição, a resposta é terminal, 409 `account_create_request_consumed`, e nenhuma conta nova é criada. Sem o token, o comportamento é o anterior. Um `parentId` válido é o identificador positivo (1 ou mais) de um grupo ativo e compatível do mesmo espaço; `null` (ou a omissão na criação) significa a raiz. Zero, valores negativos, identificadores inexistentes ou incompatíveis e valores fora da faixa segura de inteiros (acima de 9007199254740991) retornam 422 `invalid_parent`; o servidor interpreta qualquer codificação inteira dentro dessa faixa de forma idêntica antes de validar o pai, mas o esquema publicado só aceita identificadores positivos.
- `PUT /spaces/1/accounts/{accountId}/kind` `{"kind":"group"}`: só uma folha ativa sem nenhuma referência (lançamento, banco, categoria, importação) vira grupo (409 `account_in_use`); uma conta bancária ativa nunca vira grupo, mesmo com extratos (422 `invalid_group_account`, verificado antes das referências); ao converter para `group`, uma conta inativa que ainda é folha, bancária ou não, retorna 404 `account_not_found` porque a conversão exige conta ativa (um grupo inativo que já é `group` mantém o tipo sem erro, também ao repetir `kind: "group"` em uma edição atômica); um grupo só volta a folha sem filhos (409 `account_has_children`), e um grupo inativo sem filhos aceita `{"kind":"leaf"}` com sucesso e continua inativo, sem exigir reativação.
- `PUT /spaces/1/accounts/{accountId}` aceita, além de `name`, `active` e `bankDetails`, os campos opcionais `kind` e `parentId` em **uma única edição atômica**: o servidor valida o estado final (elegibilidade, pai, ciclo, profundidade, referências e saldo) em uma transação e grava todos os campos pedidos ou nenhum, sem efeitos de auditoria em caso de falha. `parentId` omitido mantém o pai; `null` explícito move para a raiz; o token numérico bruto é validado como no endpoint de mover (422 `invalid_parent`). Campos inalterados não são regravados, então não sobrescrevem alterações concorrentes. Isso vale apenas para campos omitidos: um valor enviado é comparado com a linha bloqueada no servidor, não com o estado que o cliente leu, então um valor desatualizado (por exemplo, um `name` antigo reenviado junto com uma mudança de pai) sobrescreve uma alteração concorrente. Envie somente os campos realmente editados. `active` omitido preserva o estado atual: uma edição apenas de `name` em uma conta inativa **não** a reativa (compatibilidade: versões anteriores reativavam a conta); para reativar, envie `"active": true` explicitamente. Os endpoints `/kind` e `/parent` continuam disponíveis. O envio do logotipo é separado e não é uma mutação contábil. Um conflito de serialização do PostgreSQL (40001) retorna 409 `account_reference_busy`, que pode ser repetido.
- `PUT /spaces/1/accounts/{accountId}/parent` `{"parentId":7}` ou `{"parentId":null}` (raiz); o campo `parentId` é obrigatório e sua ausência é rejeitada (422 `invalid_parent`), sem mover a conta para a raiz. Rejeita ciclo (`hierarchy_cycle`), pai folha (`parent_not_group`), classe diferente (`parent_class_mismatch`), pai de outro espaço ou inativo (`invalid_parent`) e profundidade acima de 8 (`hierarchy_too_deep`). A conta movida precisa estar ativa: uma conta de origem inativa retorna 404 `account_not_found` sem alterar o pai. Para mover um filho inativo (por exemplo, antes de excluir um grupo), reative-o primeiro e, se necessário, reative antes o grupo atual dele.
- `POST /spaces/{spaceId}/categories` com `accountId`: a conta diz a natureza contábil da categoria: receita (`income`) ou despesa (`expense`), ou uma conta de ativo, passivo ou patrimônio líquido quando o dinheiro não é nem uma nem outra (capital de cooperado, adiantamento, tributo retido). A classe de resultado oposta e contas bancárias são recusadas. O pagamento de uma fatura aceita a conta de resultado do seu sentido ou exatamente a conta da categoria da fatura (senão 422 `invalid_payment_counterpart`). A reserva da conta pode expirar por bloqueio concorrente e retorna 409 `account_reference_busy` (nada foi gravado; repita a mesma requisição depois que o bloqueio terminar). Um código de categoria duplicado também retorna 409 e exige um código diferente. Uma conta inexistente, inativa, de classe incompatível ou grupo retorna 422 `category_account_incompatible`.
- Somente categorias **folha** (sem subcategorias) classificam lançamentos e documentos: um lançamento ou documento com categoria pai retorna 422 `category_not_leaf`. A exceção é o histórico importado: um documento importado mantém a categoria que tinha na origem, mesmo que seja pai. Uma categoria folha já usada por lançamento ou documento não recebe subcategorias (409 `category_in_use`), na criação ou ao mover outra categoria para baixo dela; uma categoria que já tem subcategorias pode receber outras.
- `PUT /spaces/{spaceId}/categories/{categoryId}` edita `name`, `color` e `active` (obrigatórios como antes) e, opcionalmente, `code`, `kind`, `parentId` e `accountId`. Campo opcional omitido mantém o valor; `parentId: 0` torna a categoria raiz e `accountId: 0` remove a conta própria (passa a herdar a do pai). O tipo (`kind`) só muda enquanto nenhum lançamento ou documento usa a categoria (409 `category_in_use`) e precisa continuar compatível com o pai, os filhos e a conta (422 `category_parent_incompatible`/`category_account_incompatible`). Uma mudança de pai bloqueia as categorias do espaço na transação, então duas mudanças concorrentes nunca formam ciclo; ciclo e profundidade acima de 48 retornam 422 `category_cycle`/`category_depth_exceeded`. Lançamentos já gravados mantêm a conta com que foram lançados; a nova conta efetiva vale para os próximos. A resposta traz a categoria completa.
- `DELETE /spaces/{spaceId}/categories/{categoryId}` exclui fisicamente uma categoria sem nenhum uso: sem subcategoria, lançamento, documento ou mapeamento de importação (409 `category_in_use`; nesse caso, desative-a). Quem grava uma referência (lançamento, classificação de documento, criação de subcategoria) bloqueia a linha da categoria antes, então uma exclusão concorrente nunca deixa referência órfã.
- `PUT /spaces/{spaceId}/invoices/{invoiceId}/category` `{"categoryId": 7, "expectedVersion": 3}` classifica uma fatura (categoria de receita) ou conta a pagar (categoria de despesa) com uma categoria folha ativa, ou remove a classificação com `categoryId: null`. É só classificação: não altera valores, status, obrigação, alocação nem lançamento, e vale em qualquer status exceto rascunho removido. A versão esperada é obrigatória (409 `invoice_concurrent_change` quando desatualizada) e uma mudança incrementa a versão; repetir o mesmo valor não altera nada. Erros: 404 `category_not_found` (inexistente, de outro espaço ou inativa), 422 `category_kind_mismatch` e `category_not_leaf`. A listagem e o detalhe trazem `category_id`. Na importação histórica, uma categoria inativa ou pai é aceita como estava na origem (sem reativação), mas precisa ser do tipo do documento.
- **Categoria da movimentação**: `PUT /spaces/{spaceId}/journals/{journalId}/category` `{"categoryId": 45}` classifica um movimento já lançado (capacidades `ledger.post` e `categories.use`, auditoria `journal.category_changed`); `null` explícito remove, e a chave ausente é recusada (422 `invalid_category`). É só classificação: valores e contas do lançamento nunca mudam. A categoria precisa estar ativa (404 `category_not_found`), não ter subcategorias (422 `category_not_leaf`), ser do sentido do dinheiro (receita para entrada, despesa para saída; 422 `category_kind_mismatch`) e usar a conta contábil em que o movimento foi lançado (422 `category_account_mismatch`). O estorno acompanha a categoria do movimento estornado e não é classificado sozinho (409 `journal_is_reversal`). Transferências entre contas próprias e lançamentos sem dinheiro não têm categoria (422 `journal_without_category`).
- Lançamentos em grupos são rejeitados (`account_not_postable`). Um grupo só pode ser inativado quando todos os seus filhos já estão inativos (inative os filhos elegíveis ou mova os filhos ativos para fora do grupo; um filho com saldo diferente de zero não pode ser inativado e retorna `account_has_balance`); com filho ativo a resposta é 409 `account_has_children`. A exclusão continua bloqueada enquanto existir qualquer filho, ativo ou inativo, até que os vínculos sejam removidos. As proteções de referência existentes continuam valendo.
- Um `apply` que cria contas torna o mesmo `previewHash` obsoleto (422 `preview_stale`) enquanto essas contas existirem, pois o livro mudou. Se a resposta de um `apply` confirmado **que criou contas** se perdeu, repetir o mesmo `previewHash` retorna 422 `preview_stale` enquanto as contas criadas existirem (o servidor não guarda um registro de conclusão). Se elas e seus grupos forem excluídos e o estado coberto voltar a coincidir com a prévia, o hash antigo volta a ser válido e recria as contas (201); após qualquer resultado incerto, solicite uma nova prévia. Solicite uma nova prévia, que mostra as contas como `unchanged` e `create` vazio, e confirme-a; esse `apply` sem efeito retorna 200. Se a resposta perdida foi a de um `apply` confirmado sem efeito (200, nada criado) e o livro não mudou desde então, repetir o mesmo `previewHash` retorna 200 novamente; inspecione `create` da nova prévia quando precisar de uma prévia atual. Um `apply` sem efeito não cria nada e o `digest` continua válido enquanto o livro não mudar. O planejador pode retornar 422 `template_code_conflict` antes da checagem do digest. O digest cobre apenas as contas do modelo que já existem e seus ancestrais, não o livro inteiro: mudanças em contas não relacionadas (por exemplo, uma nova conta raiz) não o invalidam, enquanto inativar ou mover um pai dentro desse escopo gera 422 `preview_stale`. O digest é vinculado ao espaço, e `confirmed` só aceita o literal JSON `true`; grupos inativos não recebem novos filhos (`invalid_parent`). Precedência no `apply`: o digest é comparado antes da checagem de pai inativo. Se um grupo existente que receberia um novo filho foi inativado depois da prévia, o digest muda e a resposta é 422 `preview_stale` (solicite nova prévia; a nova prévia e o `apply` com grupo ainda inativo retornam 422 `invalid_parent`, então reative ou substitua o grupo de destino). `invalid_parent` só aparece no `apply` quando o digest recebido coincide com o estado atual.
- `POST /spaces/1/opening-balances/preview` (capacidades `ledger.post` e `accounts.read`) recebe `{"date":"2026-01-01","counterpartAccountId":9,"balances":[{"accountId":3,"amountMinor":100000},{"accountId":4}]}` e não grava. Os valores são saldos naturais exatos em unidades menores (ativo devedor; passivo e patrimônio credor; negativo = saldo anormal; `0` não gera linha). Valor ausente ou conta repetida fica `unresolved` e bloqueia a confirmação; um snapshot de origem sozinho nunca autoriza escrita. A resposta traz moeda, data de corte, contrapartida de patrimônio, totais de débito e crédito iguais, as linhas e `previewHash`. Conta sem classe de balanço, contrapartida que não seja patrimônio, conta de outro espaço (404), período fiscal fechado (409) ou conta com lançamentos (`opening_history_exists`) são rejeitados. `POST /spaces/1/opening-balances/confirm` repete o corpo com `previewHash` e `confirmed:true` e registra um único lançamento balanceado pela fronteira `postJournal` (chave idempotente derivada do preview; 201 na primeira vez, 200 com `replayed:true` em repetição idêntica). Valor, data ou contrapartida alterados resultam em `preview_stale` (422); o histórico é revalidado dentro da transação. A resposta traz `journalId`, `auditAction` e `auditEntityId`; correções posteriores usam estorno ou ajuste regulares. Preview e confirmação aceitam o campo opcional `customFields` (valores dos campos personalizados de lançamento por identificador), validado como em qualquer lançamento e vinculado ao `previewHash`; quando existe campo de lançamento obrigatório ativo e o valor não é informado, o preview devolve `canConfirm:false` e a confirmação responde 422 `required_custom_field`. A tela nativa não coleta esses valores: nesse caso use a API. Uma confirmação idêntica que perde a corrida contra a primeira devolve 200 com `replayed:true` e o mesmo `journalId`.
- `GET /spaces/1/account-templates` (leitura de contas) lista os modelos: primeiro os sintéticos embutidos (`appId` `librefinance`, `label` nulo), depois os registrados por aplicativos habilitados (ver abaixo), com `id`, `version`, `appId`, `label`, `accountCount` e `groupCount`. `POST /spaces/1/account-templates/{templateId}/preview` (gestão de contas) não grava e devolve `create`, `unchanged` e `digest`. `POST /spaces/1/account-templates/{templateId}/apply` `{"previewHash":"<digest>","confirmed":true}` recalcula a prévia na transação (422 `preview_stale` se mudou algo coberto pelo digest, isto é, as contas do modelo já existentes e seus ancestrais; 422 `confirmation_required` sem confirmação) e cria somente contas ausentes. Responde 201 quando cria contas e 200 em um replay confirmado sem efeito (`created` vazio). Um apply que cria contas torna o mesmo `previewHash` obsoleto: após um resultado incerto (por exemplo, resposta perdida), solicite uma nova prévia antes de tentar de novo, pois reenviar o digest anterior pode devolver `preview_stale`. Inspecione a lista `create` da nova prévia e confirme apenas as adições que ainda restarem: repetir é um no-op somente quando essa lista estiver vazia (se o apply anterior não foi confirmado, a lista ainda traz as contas a criar). Um código existente com classe/tipo/banco diferentes rejeita o modelo (422 `template_code_conflict`). Nenhum lançamento ou saldo é alterado.
- Modelos de aplicativos: um app registra `OCA\LibreFinance\PublicAPI\AccountTemplateInterface` ouvindo `RegisterAccountTemplatesEvent` (no máximo 20; acima disso nenhum modelo registrado é usado). Ids embutidos e o app `librefinance` são reservados, um id repetido recusa todos os que o reivindicam, e modelos inválidos, cujo descritor lança exceção ou de app desabilitado são ignorados. Cada conta pode trazer `nature` (gravada como natureza da conta) e `mappings` (até 5, esquema → código externo), criados só para as contas novas a partir de `mappingsValidFrom()`. Na prévia, cada item de `create` traz `nature` e `mappings` (`[{"scheme","code"}]`), ambos cobertos pelo `digest`; um esquema não instalado retorna 422 `template_scheme_unavailable` e um código recusado pelo esquema 422 `invalid_account_scheme_code`. O `apply` devolve também `mapped` (quantos mapeamentos criou).
- Erros de validação novos usam HTTP 422 com `{"error":"<código>"}`; leitura exige `accounts.read` e escrita `accounts.manage`, verificadas no servidor.

### Balanço patrimonial e demonstração do resultado
`GET /spaces/{spaceId}/balance-sheet?date=2026-12-31` (módulo de relatórios, `reports.read`) devolve o balanço na moeda funcional, em unidades menores exatas, agrupado pela natureza efetiva da conta: `sections.asset`, `liability`, `equity`, e à parte `memorandum` (compensação) e `other`, que nunca entram nos totais. Cada seção traz `totalMinor` e as contas com saldo (`amountMinor` com sinal natural: ativo devedor, passivo e patrimônio credor; negativo = saldo anormal), com `parentId` e `depth` para montar a árvore; o valor de um grupo soma os descendentes da mesma natureza. O resultado de exercício ainda não encerrado (contas de natureza `result`) aparece em `unclosedResultMinor` (positivo = lucro/sobra) e entra no patrimônio, então o balanço fecha antes e depois do encerramento: `liabilitiesAndEquityMinor`, `differenceMinor` e `balanced`. Data inválida retorna 422 `invalid_date`.

`GET /spaces/{spaceId}/income-statement?from=2026-01-01&to=2026-12-31` (mesmas permissões) devolve a demonstração do resultado do período: `sections.revenue` (movimento credor) e `sections.expense` (movimento devedor) pela hierarquia de contas, e `netResultMinor` = receitas − despesas. Os lançamentos de encerramento do exercício e seus estornos ficam de fora, então um exercício já encerrado continua mostrando o seu resultado. Contas de receita/despesa com natureza sobrescrita (`memorandum`, `other`) não entram. Período inválido ou acima de dez anos retorna 422 `invalid_period`.

### Encerramento do exercício (apuração do resultado)
Com o exercício preparado (`ready_for_closure`), um único lançamento balanceado no último dia do exercício zera todas as contas de resultado (natureza `result`, isto é, receitas e despesas sem sobrescrita) contra uma conta de patrimônio líquido de destino (por exemplo "Lucros ou prejuízos acumulados" ou, em cooperativas, "Sobras ou perdas à disposição da AGO"). Regras opcionais destinam parte de uma sobra/lucro a outras contas de patrimônio (por exemplo Reserva Legal 10% e FATES 5% em cooperativas): `basisPoints` (10000 = 100%), no máximo 10 regras e soma até 10000, arredondamento para baixo com a diferença na conta de destino. Um prejuízo vai inteiro para a conta de destino. Exige `ledger.post` e `accounts.read`.

- `POST /spaces/{spaceId}/fiscal-years/{yearId}/closing/preview` `{"remainderAccountId":30,"rules":[{"accountId":31,"basisPoints":1000},{"accountId":32,"basisPoints":500}]}` não grava e devolve `netResultMinor` (positivo = sobra/lucro), `lines` (lançamento de cada conta de resultado), `shares` (destinação: alvo, já lançado e valor deste passo), `remainder`, `unresolved` (conta de resultado em outra moeda bloqueia), `blockers`, `blockerCount`, `canConfirm` e `previewHash`.
- O encerramento é recusado (422 `closing_blocked`) enquanto houver item a resolver até o último dia do exercício. `blockers` lista até 100 e `blockerCount` traz o total; cada item tem `kind`, `id`, `reference`, `date` e `reason`. `accrual` é um documento emitido que ainda espera o lançamento de competência (o mesmo motivo de `GET /accruals/pending`), inclusive de exercícios anteriores; `journal` é um lançamento do exercício cujas partidas não somam zero (`unbalanced`). `year` indica que as contas de resultado já tinham saldo na véspera do início do exercício (`earlier_result_open`, com `id` 0 e `date` na véspera): o encerramento leva o saldo inteiro dessas contas, então os exercícios anteriores são encerrados primeiro. Rascunhos de documentos e extratos não conciliados não bloqueiam.
- `POST /spaces/{spaceId}/fiscal-years/{yearId}/closing/confirm` repete o corpo com `previewHash` e `confirmed: true` (literal JSON) e registra o lançamento (201; repetição idêntica devolve o mesmo `journalId` com `replayed: true`). A prévia é revalidada dentro da transação sob o bloqueio das contas (422 `preview_stale` se algo mudou). Outros erros: 404 `fiscal_year_not_found`, 409 `fiscal_year_not_prepared`, 409 `fiscal_period_closed` (feche os períodos só depois do encerramento), 422 `invalid_closing_rule`, `invalid_closing_account` (destino precisa ser folha ativa de patrimônio na moeda do espaço), `closing_empty` e `closing_unresolved`.
- O resultado do exercício é calculado sem os lançamentos de encerramento do próprio exercício e seus estornos, então um encerramento complementar (depois de lançamentos tardios) lança só a diferença, inclusive da destinação. Um plano com mais contas de resultado do que cabe em um lançamento (100 pernas) é encerrado em passos: cada confirmação lança as próximas contas e a destinação vai no último passo (`remainingAccounts`, `finalStep`). Para desfazer, volte o exercício para rascunho (`POST /fiscal-years/{yearId}/reopen`), que estorna na mesma transação todos os encerramentos em vigor, ou estorne um lançamento de encerramento. Esse estorno tem a data do próprio encerramento, e não a de hoje, para o resultado voltar ao exercício; por isso o período dessa data precisa estar aberto.
- A chave `year-close:` é reservada: lançamentos comuns não podem usá-la (422 `reserved_journal_key`).

### Documentos fiscais de aplicativos
Aplicativos que guardam documentos fiscais autorizados (por exemplo NFS-e) os oferecem ao núcleo pelo contrato `OCA\LibreFinance\PublicAPI\FiscalDocumentSourceInterface`, registrado com `RegisterFiscalDocumentSourcesEvent` (ids duplicados recusados, no máximo 20 fontes, fontes de aplicativos desativados não aparecem). O núcleo não tem fonte própria e nunca edita nem lança esses documentos; relatórios e o módulo de contabilidade os leem. Leitura exige `reports.read`.

- `GET /spaces/{spaceId}/fiscal-document-sources` lista as fontes (`id`, `label`, `appId`).
- `GET /spaces/{spaceId}/fiscal-documents?source=nfse&from=2026-12-01&to=2026-12-31&afterKey=` lista até 200 documentos da fonte com competência no intervalo (inclusivo, no máximo 366 dias), ordenados por `key`; `nextAfterKey` continua a página. Cada documento traz `key`, `model`, `direction` (`outbound`|`inbound`), `status` (`authorized`|`cancelled`|`replaced`), `number`, `issuedAt` (epoch UTC), `competence` (Y-m-d), `issuerTaxId`, `counterpartyTaxId`, `totalMinor`, `currency`, `invoiceId` e `taxes` (`tax` como `CBS`, `IBS_UF`, `IBS_MUN`, `ISS`; `baseMinor`, `amountMinor`, `rate` decimal em texto, `withheld`, `situation` = CST, `classification` = por exemplo cClassTrib). Erros: 422 `invalid_date`, `invalid_fiscal_document_range`, `invalid_cursor`; 404 `fiscal_source_not_found`; 502 `fiscal_source_invalid` (a fonte devolveu página fora de ordem, do intervalo ou do tamanho); 503 `fiscal_source_unavailable` (a fonte falhou; detalhe só no log).

### Natureza da conta e mapeamentos para esquemas externos
Toda conta traz `nature` (efetiva) e `nature_override` (`null` quando derivada) em `GET /spaces/{id}/accounts`. A natureza é derivada da classe (`asset` → `asset`, `liability` → `liability`, `equity` → `equity`, `revenue`/`expense` → `result`) e pode ser sobrescrita com `memorandum` (contas de compensação) ou `other`. Nada muda em saldos ou lançamentos.

- `PUT /spaces/{spaceId}/accounts/{accountId}/nature` `{"nature":"memorandum"}` grava a sobrescrita; `{"nature":null}` volta à natureza derivada. Valor inválido retorna 422 `invalid_account_nature`; conta de outro espaço ou inexistente retorna 404 `account_not_found`. Registra `account.nature.updated` na auditoria.
- `GET /spaces/{spaceId}/account-schemes` lista os esquemas de códigos externos disponíveis. O núcleo sempre oferece `custom` (códigos livres, até 64 caracteres, sem espaços nas pontas nem caracteres de controle). Aplicativos registram outros esquemas (por exemplo, o plano referencial de um órgão) ouvindo `OCA\LibreFinance\PublicAPI\RegisterAccountSchemesEvent` e implementando `AccountSchemeInterface` (descritores puros: `id`, `appId`, `label`, `isValidCode`, `describeCode`). Ids duplicados são recusados, o id `custom` é reservado, no máximo 50 esquemas são aceitos e os de aplicativos desativados não aparecem.
- `GET /spaces/{spaceId}/account-mappings?scheme=&accountId=&afterId=` lista os mapeamentos (página de 200, por `afterId`). Cada item traz `accountId`, `scheme`, `schemeInstalled` (falso quando o aplicativo do esquema foi removido; o mapeamento é mantido), `code`, `codeLabel`, `validFrom` e `validThrough` (`null` = aberto).
- `POST /spaces/{spaceId}/account-mappings` `{"accountId":3,"scheme":"custom","code":"1.01.01","validFrom":"2026-01-01","validThrough":null}` (gestão de contas) cria um mapeamento com vigência. Uma conta tem no máximo um código por esquema em cada data: períodos sobrepostos retornam 409 `account_mapping_overlap`. Outros erros: 404 `account_scheme_not_found`, 404 `account_not_found`, 422 `invalid_account_scheme_code`, `invalid_date` e `invalid_mapping_period` (fim antes do início). Responde 201.
- `DELETE /spaces/{spaceId}/account-mappings/{mappingId}` remove um mapeamento (404 `account_mapping_not_found`). Criação e remoção ficam na auditoria (`account.mapping.created`/`account.mapping.deleted`).
- `GET /spaces/{spaceId}/account-mappings/completeness?scheme=custom&date=2026-12-31` lista as folhas ativas sem código vigente nessa data no esquema, para conferir o plano antes de gerar uma obrigação.

## Lançamento
`POST /spaces/1/journals`:
```json
{
  "debitId": 1, "creditId": 3, "amountMinor": 2599,
  "date": "2026-11-20", "memo": "Receita de teste",
  "externalKey": "api:synthetic-example-001"
}
```
Resposta 201: `{"id":1,"replayed":false}`. A segunda submissão com a mesma chave e o mesmo conteúdo retorna o mesmo ID com `replayed:true`. Mesma chave com dados diferentes retorna 409. O valor sempre usa unidades menores inteiras, sem ponto flutuante.

O débito registra `+amountMinor`, o crédito registra `-amountMinor`; a soma é zero. A API é deliberadamente restrita a um par de contas neste marco. Lançamentos multi-linha exigirão contrato versionado.

`GET /spaces/1/journals?beforeId=100` devolve até 50 registros, com `nextBeforeId` para paginação autorizada.
`POST /spaces/1/journals/10/reverse` cria um lançamento oposto vinculado ao original
no mesmo espaço e preserva o histórico. A primeira chamada retorna HTTP 200 com
o ID do estorno e `replayed: false`. Uma nova chamada autorizada retorna o mesmo
ID com `replayed: true` quando já existe um estorno vinculado. Uma chave de
idempotência igual à chave histórica de estorno pode pertencer a um lançamento
comum. Nesse caso, o estorno e a repetição do lançamento comum retornam seus
respectivos IDs. As restrições de acesso e de vínculos com módulos também se
aplicam às repetições do estorno. Se a disputa pela gravação persistir, a API
pode retornar HTTP 409 com `{"error":"concurrent_change"}`. O cliente pode
repetir a mesma chamada de estorno.

## Estorno de pagamento de fatura

`POST /spaces/{spaceId}/invoices/{invoiceId}/allocations/{allocationId}/reverse` (`invoice.manage`, `ledger.post`
e `ledger.reverse`) com `reason` (1 a 255 caracteres) e `operationKey` (12 a 64 caracteres) desfaz um pagamento
registrado (o `id` vem de `allocations` no detalhe do documento). Numa transação: libera o vínculo do documento com
o lançamento, lança o inverso hoje pelo estorno nativo, remove a alocação e a baixa da obrigação e grava o
histórico, devolvido no detalhe do documento em `paymentReversals`. Responde 200 com `replayed`, `invoiceId`,
`allocationId`, `journalId`, `reversalJournalId`, `amountMinor`, `status` e `paidMinor`; a mesma chave, ou outro
pedido para a mesma alocação, repete a resposta. Um vínculo de extrato continua no lançamento original; um vínculo
de outro módulo recusa com 409 `journal_claimed`; pagamento em período fechado recusa com 409
`fiscal_period_closed`. Uma cobrança baixada por esse lançamento fica com `settlement` `reversed`. Um lançamento
estornado não pode ser alocado de novo (409 `journal_reversed`). O estorno não devolve dinheiro no banco.

## Associar e desassociar movimentações

Um documento pode ter várias alocações: cada `POST /spaces/{spaceId}/invoices/{invoiceId}/allocations` liga um
lançamento inteiro. `GET /spaces/{spaceId}/activity?unlinked=1` lista só o dinheiro que ainda pode ser ligado a um
documento (sem previstos, transferências, estornos nem o que já baixou algo), e cada lançamento da lista traz em
`invoiceId` o documento que paga.

`POST /spaces/{spaceId}/invoices/{invoiceId}/allocations/{allocationId}/unlink` (`invoice.manage` e `ledger.post`; também
`ledger.reverse` em documento lançado por competência) com `operationKey` desfaz só o vínculo: a movimentação continua no
razão e no extrato e pode ser ligada a outro documento. Repetir o pedido repete a resposta. Recusa com 409
`payment_unlink_unavailable` um pagamento feito por cobrança, por lote ou direto em contas a receber ou a pagar, que deve ser
estornado, e com 409 `fiscal_period_closed` um pagamento em período fechado.

## Número do comprovante de pagamento

Cada pagamento lançado recebe um número de comprovante atribuído pelo servidor, na mesma transação do
pagamento (`POST .../invoices/{id}/cash-payments`, `.../obligations/{id}/cash-payments` e
`.../obligations/{id}/existing-journal-payments` devolvem `receiptNumber`). O número pertence ao lançamento
(journal), nunca é digitado nem editado e nunca é reaproveitado: um estorno mantém o número do lançamento
original e a lacuna fica visível. A série é por espaço e, por padrão, recomeça a cada ano (o ano da data do
lançamento). Com o formato padrão `{seq}` o mesmo número aparece em anos diferentes, como na numeração em uso
hoje: o comprovante é identificado pelo número junto com o ano da série (`period`), ou o formato inclui `{year}`.

- `GET /spaces/1/receipt-numbers/settings` (`ledger.read`): `{"format":"{seq}","yearlyReset":true,"inUse":false}`.
- `PUT /spaces/1/receipt-numbers/settings` (`workspace.configure`) com `format` e `yearlyReset`. O formato é
  texto literal (letras, dígitos, espaço e `. _ # -`, até 64 caracteres) com exatamente um `{seq}` ou `{seq:N}`
  (zeros à esquerda até N dígitos, 1 a 12) e, opcionalmente, `{year}` ou `{yy}` da data do pagamento. Um novo
  formato vale só para os próximos números. `yearlyReset` só muda antes do primeiro número (senão 409
  `receipt_series_in_use`). Formato inválido: 422 `invalid_receipt_format`.
- `POST /spaces/1/journals/10/receipt-number` (`ledger.post`): atribui o próximo número a um lançamento
  postado (idempotente: devolve o número que ele já tem). Resposta
  `{"journalId":10,"number":"CP-2026-0367","seq":367,"period":"2026","origin":"assigned"}`; `period` é o
  ano da série, ou `*` sem reinício anual.
- `PUT /spaces/1/journals/10/receipt-number` com `{"seq":340}` (`workspace.configure`, migração): registra
  o número que um sistema anterior deu ao pagamento, na série da data do lançamento, e a série passa a
  continuar depois dele (`origin: imported`). A mesma chamada repetida é replay; outro número para o mesmo
  lançamento, ou um `seq` já usado, devolve 409 `receipt_number_conflict`.

Lançamento inexistente: 404 `journal_not_found`; lançamento não postado: 409 `journal_not_available`.

## Onde os arquivos são gravados no Nextcloud (modelos de caminho)

Cada espaço tem, por tipo de arquivo (`receipt` comprovante, `supplier_document` boleto ou nota do
fornecedor, `nfse` PDF e XML da NFS-e), um modelo de caminho e uma pasta raiz do Nextcloud. Cada `/` do
modelo cria uma pasta e o último trecho é o nome do arquivo; a extensão é sempre a do arquivo. Sem modelo
salvo vale o padrão de hoje, de menor impacto:

- `receipt`: `{year}_Comprovantes de Pagamento/{month} - {month_name}/{number} - {description}_{yyyymm}_CP`
- `supplier_document`: o mesmo sem `_CP`
- `nfse`: `{year}_Comprovantes de Pagamento/{month} - {month_name}/NFSe/{nfse_number}`

Placeholders: data (`{year}` `{yy}` `{month}` `{month_name}` `{month_short}` `{day}` `{yyyymm}` `{yyyymmdd}`,
com mês e dia em dois dígitos e nomes de mês em português), registro (`{number}` número do comprovante,
`{document_number}` `{description}` `{category}` `{contact}` `{contact_tax_id}` `{bank_account}` `{kind}`),
espaço (`{space}` `{cnpj}`) e NFS-e (`{nfse_number}` `{chave_acesso}` `{rps_number}` `{customer_name}`
`{customer_tax_id}`). Complementos: `{x:N}` completa dígitos com zeros até N ou corta texto em N caracteres;
`{x?padrão}` usa o texto depois de `?` quando o valor está vazio. Sem padrão, o valor vazio some com os
separadores que sobram (` - `, `_`), e uma pasta que fica vazia deixa de existir; nome de arquivo vazio é
recusado (`file_name_empty`).

Os valores são limpos antes de entrar no caminho: `/` vira espaço, saem `\ : * ? " < > |` e caracteres de
controle, espaços repetidos viram um só e pontos nas pontas saem. Um valor nunca cria pasta nem sai da raiz.
Saem também caracteres invisíveis de formatação. Cada trecho tem no máximo 200 bytes. O nome do arquivo precisa existir mesmo num registro só com a data e o número (comprovante e NFS-e); senão o modelo é recusado. Mudar o modelo não move arquivos já gravados.

- `GET /spaces/1/file-layouts` (`ledger.read`): `{"layouts":[{"kind":"receipt","template":"...","isDefault":true,
  "rootFileId":null,"rootPath":null}, ...]}`. `rootPath` só aparece quando quem lê enxerga a pasta.
- `PUT /spaces/1/file-layouts/receipt` (`workspace.configure`) com `template` e, opcional, `rootFileId`
  (id do Nextcloud de uma pasta em que quem configura pode criar arquivos; sem ele, mantém a atual).
  Modelo inválido: 422 `invalid_file_template`, `unknown_file_placeholder` ou `file_name_empty`; pasta
  inválida: 422 `invalid_file_root`; tipo desconhecido: 422 `invalid_file_kind`.
- `POST /spaces/1/file-layouts/receipt/preview` (`ledger.read`) com `template` (opcional, senão o salvo) e
  `values` (placeholders e `date` `AAAA-MM-DD`; vazio usa valores de exemplo, `example: true`). Nada é
  gravado. Resposta `{"kind":"receipt","template":"...","segments":["2026_Comprovantes de Pagamento",
  "11 - Novembro","343 - Exemplo_202611_CP"],"path":"...","example":true}`. Modelo com placeholder de data
  sem `date`: 422 `file_date_required`; data inválida: 422 `invalid_file_date`.

### Enviar um arquivo para o caminho do modelo

`POST /api/spaces/{spaceId}/files/{kind}` (`multipart/form-data`, campo `file`; campos `subjectType`,
`subjectId` e, opcional, `description` com até 120 caracteres, que substitui a descrição do registro no
nome) grava o arquivo **como o próprio usuário** na pasta raiz do tipo, no caminho que o modelo dá para o
registro, e o liga ao registro como evidência (mesma referência imutável de versão e SHA-256 de
`/api/evidence/v1`). Exige `evidence.link`. Ninguém ganha acesso a nada ao enviar: quem não pode criar
arquivos na pasta raiz recebe 409 `file_root_unavailable`.

- `receipt`: `subjectType` `movement`, `subjectId` `journal:<id>` de um lançamento lançado que já tem
  número de comprovante (senão 409 `receipt_number_missing`). Valores: data do lançamento, `{number}`,
  `{description}` (histórico), `{category}`, `{bank_account}`; se o lançamento é pagamento de um documento,
  também `{document_number}`, `{contact}` e `{contact_tax_id}`.
- `supplier_document`: `subjectType` `document`, `subjectId` `invoice:<id>` de um documento de compra.
  Valores: data de emissão, `{document_number}`, `{number}` (comprovante do primeiro pagamento, quando
  houver), `{description}` (primeira linha), `{contact}`, `{contact_tax_id}`, `{category}`.
- `nfse` não é enviado por aqui (422 `invalid_file_kind`): quem grava é a integração de NFS-e.

Pastas que faltam são criadas. Um arquivo existente nunca é sobrescrito: o novo recebe " (2)", " (3)"...
(até 100; depois 409 `file_path_conflict`). A extensão vem do nome enviado (letras e dígitos, minúscula).
Se a ligação for recusada, o arquivo recém-gravado é removido. Resposta 201
`{"path":"/<caminho relativo aos arquivos do usuário>","evidence":{...}}`. Outros erros: 409
`file_root_not_configured`; 404 `file_subject_not_found`; 422 `invalid_file_subject`, `file_required`,
`file_empty`, `evidence_too_large`, `invalid_file_values`.

Na interface: "Enviar comprovante" na janela de evidências de um lançamento (Movimentações) e "Enviar
documento" na seção Arquivos dos detalhes de um documento de compra; as duas também permitem ligar
arquivos que o usuário já enxerga no Arquivos.

### Faturas de compra criadas por módulos

Também pelo PHP, sem rota HTTP nova: `FinanceApi::createModuleBills(spaceId, moduleId, idempotencyKey,
bills)` cria, numa única transação (tudo ou nada), faturas de compra nativas emitidas e não pagas com sua
obrigação a pagar; `FinanceApi::voidModuleBills(spaceId, moduleId, idempotencyKey, reason)` cancela
comercialmente as faturas não pagas daquela chave do próprio módulo. Exigem `invoice.issue` (gestor) no
módulo chamador. Contrato, validação, idempotência (`idempotency_conflict`), períodos fechados e limites em
[MODULES.md](MODULES.md#payable-documents-bills-created-by-modules).

### Lançamentos contábeis criados por módulos

Também pelo PHP, sem rota HTTP nova: `FinanceApi::postModuleJournals(spaceId, moduleId, idempotencyKey,
journals)` grava, numa única transação (tudo ou nada), lançamentos balanceados sem efeito de caixa (nenhuma
conta bancária é aceita) e atribui ao associado, como `retained_pending`, a linha com associado numa conta de patrimônio líquido
(a perna de capital do associado; o associado informado em outra perna é validado mas não atribuído), que não
conta como capital integralizado; `FinanceApi::voidModuleJournals(spaceId, moduleId, idempotencyKey, reason)` estorna os
lançamentos daquela chave do próprio módulo. Exigem `ledger.post` e `ledger.reverse` (gestor) no módulo
chamador. Contrato em [MODULES.md](MODULES.md#journals-posted-by-modules).

### Arquivos gerados por módulos (NFS-e)

Módulos de extensão gravam pelo PHP, não por HTTP: `FinanceApi::storeModuleFile(spaceId, moduleId, kind,
subjectId, values, extension, content)`. Hoje só o tipo `nfse` (XML e PDF da nota). Grava **como a pessoa
logada**, na pasta raiz do tipo `nfse` e no caminho do seu modelo, e liga o arquivo como evidência de um
registro **do próprio módulo**: `subjectType` é sempre o id do módulo (por exemplo `librefinance_nfse`,
`subjectId` `draft:<id>`), então um módulo nunca anexa arquivos a registros do núcleo. Exige o módulo
habilitado e `evidence.link`.

`values` aceita só os marcadores do tipo: `date` (AAAA-MM-DD, obrigatório; senão `file_date_required`),
`nfse_number`, `chave_acesso`, `rps_number`, `cnpj`, `customer_name`, `customer_tax_id`, `description`
(texto UTF-8 de uma linha, até 255 caracteres, sem caracteres de formatação invisíveis; outra chave ou
texto inválido dá `invalid_file_values`; data inexistente dá `invalid_file_date`). `extension` só `xml` ou
`pdf` para `nfse`. Mesmas regras de pastas, colisão (" (2)"...) e remoção quando a ligação
falha que o envio acima. Sem pasta raiz configurada: `file_root_not_configured` (o módulo decide se isso
impede a sua operação).

A identidade técnica do portal vem numa próxima etapa.

### Portal de cooperados e clientes

Uma conta do Nextcloud (convidada ou não) recebe acesso de portal a **um contato** de um espaço e passa a
ver só os documentos dele (faturas de venda e de compra). O acesso de portal não é papel no espaço: todos os
outros endpoints continuam recusando a conta (404 `space_not_found`). Sem link assinado: só com conta.
Espaços ligados a um ambiente SaaS não têm portal (409 `portal_unavailable`): lá, quem é de fora entra pelo
convite externo. O portal também some quando o módulo de vendas e compras está desligado no espaço. Excluir a
conta no Nextcloud apaga os acessos de portal dela.

- `GET /spaces/1/portal-grants` (`contacts.manage`): `{"grants":[{"id":1,"uid":"conta","displayName":"...",
  "accountEnabled":true,"contactId":7,"contactName":"...","contactKind":"vendor","contactActive":true,
  "createdBy":"gestor","createdAt":1766100000}]}`. Uma conta tem um item por contato. Contato arquivado
  (`contactActive` falso) não mostra nada no portal.
- `POST /spaces/1/portal-grants` (`contacts.manage`) com `uid` e `contactId` (contato ativo do espaço). Repetir
  não duplica. Resposta 201 com todos os acessos do espaço. Conta inexistente: 404 `portal_user_not_found`;
  contato inexistente, de outro espaço ou inativo: 404 `contact_not_found` (verificado antes da conta).
- `DELETE /spaces/1/portal-grants/{grantId}` (`contacts.manage`): revoga; 404 `portal_grant_not_found`.
- `GET /portal`: os espaços e contatos que a conta logada pode ver
  (`{"grants":[{"spaceId":1,"spaceName":"...","contactId":7,"contactName":"..."}]}`). Espaço arquivado ou
  contato inativo somem da lista.
- `GET /portal/spaces/1/contacts/7/documents`: documentos emitidos do contato (`issued`, `partially_paid`,
  `paid`, `cancelled`), mais recentes primeiro; rascunhos, rascunhos removidos e histórico arquivado nunca aparecem: `{"documents":[{"id":10,"kind":"invoice","number":"...","status":"issued",
  "currency":"BRL","issueOn":"2026-11-21","dueOn":"2026-12-21","totalMinor":10000,"paidMinor":0,
  "remainingMinor":10000,"currencyPrecision":2}]}` (`currencyPrecision` são as casas decimais da moeda,
  `null` se desconhecida). Sem acesso da conta a esse contato: 404 `portal_grant_not_found`, a mesma
  resposta de um contato que não existe.

- `GET /portal/spaces/1/layout`: os widgets do portal desse espaço (`{"widgets":[{"id":"portalSummary",
  "width":2,"visible":true}, ...]}`), para quem tem acesso de portal nele; sem acesso: 404 `portal_grant_not_found`.

### Arquivos dos documentos no portal

- `GET /api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/files` lista os arquivos
  vinculados (evidência original ativa, assunto `document` / `invoice:<id>`) a um documento visível do contato
  liberado: `{downloadable, files: [{evidenceId, name, createdAt}]}`.
- `GET …/files/{evidenceId}` devolve os bytes originais (`Cache-Control: private, no-store`,
  `X-Content-Type-Options: nosniff`), com as mesmas verificações de hash, versão e revogação do download de
  membros. A liberação e o documento são conferidos de novo a cada ponto em que o download de membros confere
  o papel no espaço.
- A conta do portal não tem acesso à pasta: o arquivo é lido pela identidade técnica que o administrador
  configura com `occ config:app:set librefinance portal_file_reader --value=<uid>` (uma conta com leitura na
  pasta de arquivos, por exemplo uma conta de serviço na Team folder do financeiro). Sem ela, a lista vem com
  `downloadable: false` e nomes `null`, e o download responde 409 `portal_files_unavailable`.
  Para definir e conferir a identidade técnica use `occ librefinance:portal:reader [<uid>] [--clear]`: sem
  argumentos mostra o valor atual; com `<uid>` recusa (sem alterar nada) conta inexistente ou desativada e
  grava o valor; `--clear` remove. Em seguida lista, para cada espaço aberto que pode ter portal (fora de
  ambiente SaaS), a pasta raiz de cada tipo de arquivo (`portal_upload` sem raiz própria usa a dos
  comprovantes) e se a conta tem leitura (`read yes|no`) e pode criar arquivos (`create yes|no`) nela, ou que
  a pasta não está visível para ela.
  Um arquivo que a identidade técnica não enxerga vem com nome `null` e não é oferecido para download.
  Um `evidenceId` que não seja evidência original ativa deste documento responde 404 `evidence_not_found`
  antes de qualquer leitura ou registro de auditoria.
- Erros: 404 `portal_grant_not_found`, `portal_document_not_found` (documento de outro contato, rascunho,
  removido ou arquivado), `evidence_not_found`; 409 `portal_files_unavailable`, `evidence_unavailable`.

### PDF das faturas de venda (#606)

O PDF é um documento comercial para o cliente. Não é documento fiscal, e cada página diz isso. Fazer um PDF não lança,
não transmite e não envia nada.

- `GET /api/spaces/{spaceId}/invoices/{invoiceId}/pdf-preview?language=` (`invoice.read`): prévia de um rascunho, com a
  marca "RASCUNHO". Nada é guardado.
- `POST …/invoices/{invoiceId}/pdfs` (`invoice.manage`; `language`, `notes` e `footer` opcionais): faz uma versão da
  fatura emitida. Uma versão nunca é trocada. Se nada do que é impresso mudou, a última volta com `created: false`.
  `warnings` traz `unsupported_characters` quando há texto em escrita que a fonte não imprime certo (árabe, hebraico,
  chinês, japonês, coreano e outras).
- `GET …/invoices/{invoiceId}/pdfs` lista as versões. `outdated` avisa que a fatura foi paga, reaberta ou cancelada
  depois da versão. `GET …/pdfs/{version}` devolve os bytes guardados (`private, no-store`), conferidos pelo hash.
- `POST …/pdfs/{version}/file` (`invoice.read` e `evidence.link`) salva a versão na pasta do tipo `sales_invoice` do
  leiaute de arquivos e a vincula à fatura.
- `GET` e `PUT /api/spaces/{spaceId}/document-settings` (`invoice.read` / `workspace.configure`): idioma padrão, empresa
  emitente, dados bancários (dígitos do IBAN e formato do SWIFT/BIC conferidos), observações e rodapé.
- `PUT /api/spaces/{spaceId}/contacts/{contactId}/document-language` (`contacts.manage`): idioma do cliente. A ordem é:
  o pedido, o cliente, o espaço.
- `GET /api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/pdf`: a última versão, para a conta com
  acesso ao contato. `pdfVersion` na lista do portal diz se existe. De uma fatura cancelada só sai uma versão com a marca
  "CANCELADA".

Emitente e cliente são os da data da emissão. Em faturas emitidas antes desta função o emitente é gravado no primeiro PDF.
Valores são inteiros na menor unidade; o PDF imprime os totais guardados e não recalcula nada. Pix copia e cola e linha
digitável vêm só de cobranças abertas da própria fatura; não há QR code. Erros: 404 `invoice_not_found`,
`invoice_pdf_not_found`; 409 `invoice_not_draft`, `invoice_not_issued`, `invoice_pdf_sales_only`,
`invoice_pdf_issuer_required`, `invoice_pdf_limit`, `invoice_pdf_unavailable`, `pdf_unavailable`; 422
`invalid_document_language`, `invalid_document_iban`, `invalid_document_swift`, `invalid_document_text`, `pdf_too_large`.

### E-mail das faturas e lembretes (#610)

As mensagens saem pelo servidor de e-mail configurado no Nextcloud, só para o endereço cadastrado do contato, com
`Reply-To` do e-mail da empresa emitente. O texto do usuário é sempre escapado.

- `GET /api/spaces/{spaceId}/invoices/{invoiceId}/mail-preview?kind=&language=` (`invoice.read`): a mensagem como seria
  agora (`invoice`, `before` ou `after`) e, em `problem`, o que a impediria. Nada é enviado.
- `POST …/invoices/{invoiceId}/mails` (`invoice.manage`; `requestKey`, `language` opcional): envia a fatura emitida com o
  PDF anexado. A mesma chave nunca envia duas vezes. No máximo 20 por cliente em 24 horas (409 `mail_limit`).
- `GET …/invoices/{invoiceId}/mails` (`invoice.read`): histórico, endereço cadastrado e pausas. `sent` quer dizer que o
  servidor de e-mail aceitou a mensagem, nunca que foi lida. `failed` e `skipped` trazem o motivo em `error`. Uma linha
  que fica em `sending` quer dizer que não se sabe: ela é mostrada assim e não é reenviada sozinha.
- `PUT …/invoices/{invoiceId}/reminder-hold` (`invoice.manage`; `paused`, `disputed` ou nulo) e
  `PUT …/contacts/{contactId}/reminders` (`invoice.manage`; `paused`).
- `GET` e `PUT /api/spaces/{spaceId}/mail-settings` (`invoice.read` / `workspace.configure`): dias, limite por cliente em
  sete dias e modelos em português e inglês. Campos: `{customer}`, `{issuer}`, `{number}`, `{due_date}`, `{amount}`
  (em aberto) e `{total}`. A forma de pagar entra no fim da mensagem.
- `PUT …/mail-settings/reminders` (`workspace.configure`; `enabled`, `expectedVersion`): aprova ou desliga os lembretes.

Os lembretes vêm desligados. A aprovação vale só para a versão vista: qualquer mudança desliga de novo. O job
`SendRemindersJob` entra na lista com a primeira aprovação, roda de hora em hora, envia entre 8h e 20h no fuso do espaço
e age com o acesso de quem aprovou; sem esse acesso, nada sai. Cada lembrete ganha antes uma linha única (fatura, tipo,
dias e vencimento) e só depois a fatura é lida de novo: paga, cancelada, pausada ou contestada, não sai. Um dia perdido é
recuperado por até dois dias, só com o lembrete mais recente. Erros: 409 `invoice_not_issued`, `invoice_cancelled`,
`mail_no_address`, `mail_limit`, `mail_settings_changed`, `invoice_pdf_issuer_required`; 422 `mail_invalid_address`,
`invalid_mail_template`, `invalid_reminder_days`, `reminder_days_required`, `invalid_reminder_hold`,
`invalid_idempotency_key`.

### Extrato de conta de um contato (#635)

- `GET /api/spaces/{spaceId}/contacts/{contactId}/statement?from=&through=&direction=` (`obligations.read` e
  `contacts.read`): saldo anterior, lançamentos com saldo corrente e documentos em aberto no último dia, como cliente
  (`receivable`) ou fornecedor (`payable`). Há uma conta por moeda; moedas nunca são somadas.
- `GET …/statement/pdf` (também `reports.export`; `language` opcional): o mesmo em PDF, feito na hora e não guardado. O CSV
  é montado na tela com os mesmos dados.
- `POST …/statement/mails` (`invoice.manage` e `reports.export`; `requestKey`): envia o PDF só para o endereço cadastrado,
  com as regras do e-mail de faturas. `GET …/statement/mails` (`invoice.read`) traz o histórico.

O extrato lê só os títulos a pagar e a receber do contato, com ou sem fatura; rascunhos e cancelados ficam fora. O saldo
final é conferido com a soma dos documentos em aberto naquele dia; se um pagamento não fecha, a resposta é 409
`statement_inconsistent`, nunca um saldo aproximado. Um pagamento feito antes da emissão conta na data da emissão. O que um
documento importado já tinha pago sem data aparece como `undated_payment`. Não há notas de crédito no aplicativo, então não
há lançamento desse tipo. Limites: 5.000 títulos e 1.000 linhas (422 `statement_too_large`).

### Arquivos enviados pelo portal

- `POST /api/portal/spaces/{spaceId}/contacts/{contactId}/documents/{documentId}/files` (multipart, campo
  `file`: pdf, png, jpg, jpeg, webp ou xml) — a conta do portal envia um arquivo para um documento visível do
  contato liberado (não cancelado). A identidade técnica (`portal_file_reader`, que precisa poder criar
  arquivos na pasta) grava o arquivo no caminho do tipo `portal_upload` (padrão
  `{year}_Comprovantes de Pagamento/{month} - {month_name}/Portal/{document_number} - {contact?cliente}_{yyyymmdd}`,
  com a pasta raiz própria ou, sem ela, a dos comprovantes), vincula como evidência do documento e deixa
  `pending`. 201 `{upload: {id, evidenceId, status, createdAt}}`; 404 `portal_grant_not_found`,
  `portal_document_not_found`; 409 `portal_document_closed`, `portal_files_unavailable` (sem identidade técnica
  ou pasta), `file_path_conflict`, `file_write_failed`; 422 `file_required`, `file_empty`, `invalid_file_type`,
  `evidence_too_large`.
- A lista de arquivos do documento no portal traz `review` (`pending`, `accepted` ou `null` para arquivos do
  financeiro). Arquivo rejeitado sai da lista.
- `GET /api/spaces/{spaceId}/portal-uploads?status=pending|accepted|rejected` (`evidence.read`) — os envios,
  do mais novo para o mais antigo (até 200), com documento, contato, conta que enviou e conferência.
- `POST /api/spaces/{spaceId}/portal-uploads/{uploadId}/review` `{decision: accept|reject}`
  (`evidence.revoke`) — decide uma vez só (409 `portal_upload_decided`); rejeitar revoga o vínculo da
  evidência e o arquivo fica na pasta. 404 `portal_upload_not_found`; 422 `invalid_portal_upload_decision`.
  Aceitar um arquivo cujo vínculo um membro já revogou responde 409 `portal_upload_withdrawn`.
- Limites: até 20 arquivos aguardando conferência por documento (409 `portal_upload_limit`) e 30 envios por hora
  por conta. A data do caminho é o dia de quem envia (fuso da conta). Enquanto aguarda conferência, o arquivo já
  é evidência original ativa do documento (criada em nome da conta do portal); a fila de conferência é a lista
  acima. Falhas internas do envio respondem 409 `file_write_failed`, sem detalhes.

### Widgets da página inicial por perfil

Quem configura o espaço (`workspace.configure`) escolhe um conjunto de widgets para cada papel (`viewer`,
`auditor`, `operator`, `manager`, `owner`) e um para o portal (`portal`). A página inicial de um membro usa, nesta
ordem: o layout que ele mesmo salvou, o conjunto do papel dele, o padrão. Um conjunto só organiza o que o perfil
já pode ler; nunca dá acesso a nada. Widgets de membros: `summary`, `cashflow`, `bankAccounts`, `recentActivity`,
`quickActions`; do portal: `portalSummary` (saldo em aberto), `portalOpen` (documentos em aberto),
`portalHistory` (todos os documentos). Cada conjunto traz todos os widgets do seu perfil uma vez, largura 1 ou 2,
pelo menos um visível.

- `GET /spaces/1/dashboard-profiles`: `{"profiles":[{"profile":"viewer","widgets":[...],"isDefault":true}, ...]}`.
- `PUT /spaces/1/dashboard-profiles/{profile}` com `widgets`; perfil desconhecido: 422 `invalid_dashboard_profile`;
  conjunto inválido: 422 `invalid_dashboard_layout`.
- `DELETE /spaces/1/dashboard-profiles/{profile}`: volta ao padrão.
- `DELETE /spaces/1/dashboard-layout` (layout próprio) agora volta ao conjunto do papel, ou ao padrão.

Na interface: Configurações > "Portal e widgets da página inicial". Quem só tem acesso de portal vê o portal ao
abrir o app. Arquivos dos documentos no portal vêm na próxima etapa.

## Contatos de clientes e fornecedores

`GET /spaces/1/contacts?afterId=0` lista até 50 por página e retorna `nextAfterId` para continuação. Leitura exige vínculo ao espaço; criação/edição exige manager ou owner.

`POST /spaces/1/contacts`: `{"name":"Cliente sintético","kind":"customer","email":"user@example.invalid","taxId":"00.000.000/0000-00"}`
Resposta 201: objeto de contato com id, nome, tipo, email, tax_id e ativo.
`PUT /spaces/1/contacts/{contactId}`: exige nome, kind e admite email, taxId e active.
Omitir active mantém o estado atual; false arquiva e true restaura explicitamente.
`userId` (criação e edição) liga o contato à própria conta do Nextcloud, cuja foto o representa quando ele não tem imagem enviada; omitir mantém a ligação, texto vazio remove, e uma conta inexistente retorna 404 `user_not_found`. As respostas trazem `user_id`. Excluir a conta desfaz a ligação. Ligar uma conta também dá a ela o acesso de portal a esse contato; trocar ou remover a conta retira esse acesso. Um acesso revogado nas configurações do portal continua revogado enquanto a conta não mudar.
Kind é customer, vendor ou both. Tax ID é um identificador cadastral, não uma verificação fiscal de CPF/CNPJ. IDs de outro espaço retornam 404.

### Dados de pagamento do favorecido

Cada contato pode ter destinos de pagamento: chaves Pix e contas bancárias para onde o espaço paga esse
contato (por exemplo a produção de cada cooperado ou um fornecedor). Cadastrar um destino não move dinheiro;
é a base dos pagamentos e lotes feitos pelo LibreFinance. Na interface: Clientes e fornecedores > editar ou
ver um contato > "Dados de pagamento".

| Rota | Capacidade | Efeito |
|---|---|---|
| `GET /spaces/{spaceId}/contacts/{contactId}/payment-destinations` | `contacts.read` | Destinos ativos, o preferencial primeiro (`includeArchived=1` lista também os arquivados). Responde `full` (vê os dados completos) e `canManage` |
| `POST .../payment-destinations` | `payees.manage` | Cria. `method`: `pix_key` (com `keyType` `cpf`, `cnpj`, `email`, `phone` ou `evp` e `pixKey`), `pix_account` (Pix por dados bancários), `ted` ou `internal` (transferência no mesmo banco), estes com `ispb`, `bankCode` (obrigatório em `ted`), `branch`, `account`, `accountDigit`, `accountType` (`checking`, `savings`, `payment`, `salary`), `holderName` e `holderTaxId`. `preferred=true` o torna preferencial; o primeiro destino ativo do contato sempre é |
| `PUT .../payment-destinations/{destinationId}` | `payees.manage` | Troca a chave ou a conta de um destino ativo; uma mudança real apaga a verificação |
| `DELETE .../payment-destinations/{destinationId}` | `payees.manage` | Arquiva (nunca apaga: pagamentos passados continuam apontando para ele); deixa de ser preferencial |
| `POST .../payment-destinations/{destinationId}/preferred` | `payees.manage` | Torna preferencial; qualquer outro do contato deixa de ser |
| `POST .../payment-destinations/{destinationId}/verify` | `payees.manage` e `bank.read` | Consulta a chave Pix no DICT pelo banco de uma conexão (`connectionId` opcional; sem ele, a primeira conexão ativa capaz) e grava o nome do titular e se o CPF/CNPJ mascarado do titular confere com o do contato |

Validação: CPF e CNPJ (inclusive o alfanumérico) pelo dígito verificador, e-mail em minúsculas até 77
caracteres, celular `+55` com DDD, chave aleatória (EVP) em minúsculas, agência até 4 dígitos e conta até 20
dígitos sem dígito, ISPB de 8 e código COMPE de 3 dígitos. Pontuação digitada (CPF com pontos, celular sem
`+55`) é aceita e removida. Erros: 422 `invalid_pix_key` ou `invalid_payment_destination`; 409
`payee_destination_duplicate` (o contato já tem esse destino ativo) ou `payee_destination_archived`; 404
`contact_not_found` ou `payee_destination_not_found`.

Verificação opcional: só funciona com um provedor bancário que implemente `OutboundPaymentProviderInterface`
com a capacidade `pix_key_lookup`. Sem ele, e para destinos que não são chave Pix, a resposta é 422
`payment_capability_unsupported` sem chamar banco algum (o Sicoob, primeiro banco integrado, não oferece a
consulta). Outros erros: 422 `pix_key_not_found`, 429 `payment_rate_limited`, 503 `payment_provider_unavailable`.

Permissões e LGPD: `contacts.read` (todos os papéis) vê os destinos **mascarados**: `pixKey`, `account`,
`accountDigit` e `holderTaxId` vêm nulos e só aparecem `masked` (por exemplo `***.982.247-**` ou
`756 ag 0001 cc ****5678-9`) e `holderTaxIdMasked`. `payees.read` (auditor, operador, gerente e dono) vê os
dados completos; `payees.manage` (gerente e dono) cria, altera, arquiva, define o preferencial e verifica.
Cada criação, alteração, preferência, verificação e arquivamento grava `lf_audit` (entidade
`payee_destination`, ações `payee_destination.created`, `.updated`, `.preferred`, `.verified` e `.archived`,
com o usuário e o horário).

Dados enviados pelo cooperado no portal (origem `portal`, guia em
[PORTAL-PAYMENT-DETAILS.md](PORTAL-PAYMENT-DETAILS.md)): ficam `status: pending` e **não pagam nada** até alguém
com `payees.manage` confirmar. Cada destino traz `status` (`confirmed`, `pending` ou `rejected`), `confirmedAt`,
`confirmedBy`, `rejectedBy`, `rejectionReason` e `preferenceRequested` (o cooperado pediu para receber por ele).

| Rota | Capacidade | Efeito |
|---|---|---|
| `GET /spaces/{spaceId}/payment-destinations/pending` | `payees.read` | Dados enviados pelo portal aguardando confirmação, do mais antigo para o mais novo (até 200): `{destinations: [{contactName, destination}], canManage}` |
| `POST .../payment-destinations/{destinationId}/confirm` | `payees.manage` | Confirma: o destino passa a poder ser usado em pagamentos e, se o cooperado pediu (ou se o contato não tem preferencial), vira o preferencial. Confirmar de novo não muda nada |
| `POST .../payment-destinations/{destinationId}/reject` | `payees.manage` | Recusa um destino aguardando confirmação, com `reason` (1 a 255 caracteres, guardado para o financeiro; o cooperado não vê): é arquivado. 409 `payee_destination_not_pending` para destinos do financeiro ou já confirmados; 422 `payee_rejection_reason_invalid` |

Um destino aguardando confirmação nunca é preferencial: `POST .../preferred` responde 409
`payee_destination_unconfirmed`. Corrigir (`PUT`) um destino enviado pelo portal confirma-o em nome de quem
corrigiu (o dado passa a ser do financeiro). O cooperado não altera nem arquiva os dados cadastrados pelo
financeiro.

Rotas do portal (conta com acesso de portal ao contato; qualquer outro contato, espaço ou conta sem acesso
responde 404 `portal_grant_not_found`, a mesma resposta de um contato que não existe):

| Rota | Efeito |
|---|---|
| `GET /portal/spaces/{spaceId}/contacts/{contactId}/payment-destinations` | Destinos ativos do contato, **só mascarados** (`masked`, `holderTaxIdMasked`, banco, agência e tipo; nunca a chave, a conta, o dígito ou o CPF/CNPJ completos), com `preferred`, `preferenceRequested`, `status` e `sentByMember`; e `maxPending` |
| `POST …/payment-destinations` | Envia uma chave Pix ou conta (mesmos campos do cadastro do financeiro, `preferred=true` = usar quando confirmado). A conta deve ser do próprio contato: `holderTaxId` igual ao CPF/CNPJ do contato; uma chave CPF/CNPJ também (422 `payee_holder_tax_id_mismatch`). Até 5 aguardando confirmação por contato (409 `portal_destination_limit`) e 20 envios por hora por conta (429). 201 com o destino mascarado |
| `POST …/payment-destinations/{destinationId}/preferred` | Pede para receber por ele: confirmado vira preferencial na hora; aguardando confirmação fica marcado e vira preferencial ao ser confirmado |
| `DELETE …/payment-destinations/{destinationId}` | Arquiva um destino enviado pelo portal; os do financeiro respondem 409 `portal_destination_read_only` |

Auditoria (`lf_audit`, entidade `payee_destination`): `payee_destination.portal_created`,
`.preference_requested`, `.preferred` e `.portal_archived` no nome da conta do portal; `.confirmed` e
`.rejected` no nome de quem decidiu.

Lotes de pagamento: ao submeter (`POST /payment-batches/{batchId}/submit`), um item cujo `destinationRef`
aponta para um destino do espaço (do contato do item, se houver) enviado pelo portal e não confirmado (ou
recusado) é recusado com 422 `payee_destination_unconfirmed` e o lote continua rascunho. Em lotes de módulos,
um item sem contato tem `destinationRef` do próprio módulo e não é consultado. Os dados de destino que o item
carrega são o que se paga: dados digitados no item são responsabilidade de quem prepara o lote, mesmo que
coincidam com um destino aguardando confirmação.

Sugestões a partir do histórico: o núcleo não guarda a chave Pix nem os dados bancários da contraparte de
lançamentos de extrato (`lfb_transactions` tem só data, valor e uma descrição livre de até 255 caracteres) nem
de pagamentos importados, então ainda não há sugestão automática. Os destinos são cadastrados à mão.

## Catálogo de produtos e serviços

`GET /spaces/1/items?afterId=0` lista de forma paginada.
`POST /spaces/1/items`:
`{"sku":"SERV-001","name":"Serviço sintético","kind":"service","unitPriceMinor":25000,"description":"Descrição"}`
Resposta 201: objeto de item com id, sku, name, kind, unit_price_minor, currency, active, unit_code, unit_label, sale_price_minor, purchase_price_minor e pricing_mapping (somente leitura, `catalog-item-pricing.v1`).
`PUT /spaces/1/items/{itemId}`: atualização com sku, name, kind, unitPriceMinor, description e active.

Unidade e preços separados (mapeamento `catalog-item-pricing.v1`), todos opcionais em `POST` e `PUT`:
`unitCode` (até 16 caracteres `A-Z 0-9 . _ -`, normalizado para maiúsculas), `unitLabel` (texto aparado de até 40 pontos de código Unicode, sem caracteres de controle),
`salePriceMinor` e `purchasePriceMinor` (inteiros em centavos, 0 a 9000000000000, na moeda do espaço).
`unitPriceMinor` continua sendo o preço legado e obrigatório; não é copiado para os preços de venda/compra.
Semântica: `null` na resposta significa ausente (itens anteriores à migração permanecem com `null`); `0` é gratuito explícito.
No `PUT`, para os quatro campos, chave omitida preserva o valor armazenado e `null` explícito limpa o valor.
`unitCode` e `unitLabel` são definidos por strings (texto em branco limpa a unidade para `null`); um valor que não seja string
(número, booleano, lista) ou fora das regras acima retorna 422 `invalid_unit_code` ou `invalid_unit_label`.
`salePriceMinor` e `purchasePriceMinor` são definidos por inteiros; strings, decimais, negativos e valores acima do limite
retornam 422 `invalid_sale_price` ou `invalid_purchase_price`.
Editar o catálogo não altera linhas de documentos já emitidos, que guardam seus próprios valores. Leitura exige `items.read`;
escrita exige `items.manage` (403 sem permissão). SKU duplicado retorna 409 `sku_conflict`.

Preços são inteiros em centavos (BRL) no domínio atual, inclusive zero. Estoque, tabelas de preços e descontos ainda não estão presentes. Os módulos opcionais de fatura comercial e regras genéricas de imposto estão disponíveis, mas não equivalem a controle fiscal certificado ou emissão de nota.

## Extratos bancários
`GET /spaces/{spaceId}/transactions?bankAccountId=1&status=pending&from=2026-11-01&through=2026-11-30` consulta movimentações importadas no espaço autorizado. As datas de lançamento do extrato (`booking_date`) são inclusivas e independentes: omita `from` ou `through` para deixar o respectivo limite aberto. Use datas ISO gregorianas (`YYYY-MM-DD`); datas inválidas ou intervalo invertido retornam 422.
Os filtros de conta, situação e data são aplicados antes da paginação por ID. A resposta mantém `transactions` (até 50 registros) e `nextAfterId`; use os mesmos filtros nas páginas seguintes. Movimentações pendentes são evidências, não lançamentos no razão. Esta consulta não calcula totais de extrato.

`GET /spaces/{spaceId}/transactions/export?bankAccountId=1&from=2026-11-01&through=2026-11-30[&requireVerified=1][&correctionSourceId=src…]` baixa um arquivo OFX 2.x **derivado** (`application/x-ofx`, `Content-Disposition: attachment; filename=derived-<conta>-<from>-<through>.ofx`) das evidências normalizadas da conta bancária e do período informados; exige a capacidade `bank.read` no espaço exato e a conta precisa pertencer a ele (outro espaço ou conta que não é bancária: 404). Conta e período fechado (`from` e `through`) são obrigatórios (422 `export_scope_required`); o arquivo é sempre completo ou rejeitado. Retornam **404** apenas `bank_account_not_found` (espaço/conta inexistente ou de outro espaço) e `source_not_found` (`correctionSourceId` inexistente nesta conta). Retornam **422**, apenas com o código estável e sem dados sensíveis: `export_scope_required`, `empty_export`, `export_scope_incomplete` (mais de 500 linhas), `source_unverified` (fonte preservada sem vínculo de evidência ativo e de mesmo hash), `source_unpreserved` (com `requireVerified=1`), `export_unrepresentable` (valores não representáveis, caracteres de controle, UTF‑8 inválido, ID duplicado) e `export_too_large` (arquivo acima de 262144 bytes) e `source_not_in_scope` (`correctionSourceId` existente que não possui nenhuma linha exportada). Não há limite separado de fontes: o bloco de proveniência (uma entrada por fonte presente no escopo) é limitado apenas pelos 500 linhas e 262144 bytes do arquivo final. Na listagem `GET /transactions`, uma fonte cuja evidência foi revogada ou divergiu retorna `sha256: null` e `evidenceStatus: unavailable`; a importação de uma correção sobre uma cadeia com vínculo inativo retorna 422 `source_unverified` sem gravar nada. Com `requireVerified=1`, qualquer movimentação sem original preservado rejeita a exportação com 422 `source_unpreserved`; sem esse parâmetro, o arquivo é gerado e marcado `source-status=source_unpreserved`. Cada linha mantém o identificador estável (`FITID`), o valor assinado exato (texto decimal na precisão armazenada da moeda, sem ponto flutuante), `TRNTYPE` (CREDIT/DEBIT pelo sinal), `DTPOSTED` canônico, `NAME`/`MEMO` e `CURDEF`.

Perfil documentado (subconjunto OFX 2.x): prólogo XML, instrução `<?OFX … VERSION="220"?>`, comentário inicial de proveniência, `SIGNONMSGSRSV1/SONRS` (`STATUS/MESSAGE`, `DTSERVER`) e `BANKMSGSRSV1/STMTTRNRS/STMTRS` com `CURDEF` e uma `BANKTRANLIST` (`DTSTART`, `DTEND`, `STMTTRN`). O arquivo declara “Derived by LibreFinance from imported evidence; not issued by a bank” no comentário e em `STATUS/MESSAGE`, nunca emite `FI/ORG/FID`, `BANKID`, `ACCTID`, `LEDGERBAL` nem `AVAILBAL` (um ponto de verificação desconhecido permanece ausente e o parser não relata saldo) e nunca altera lançamentos, conciliação ou auditoria. Os cabeçalhos são `X-LibreFinance-Derived: true`, `X-LibreFinance-Export: derived`, `X-LibreFinance-Export-SHA256` e `X-LibreFinance-Source-Status` (`preserved` ou `source_unpreserved`). Quando há originais preservados, o comentário e o `STATUS/MESSAGE` trazem `source=<id>; original-sha256=<hash>; correction-version=<n>` (0 = original); nada é afirmado sobre importações anteriores a esta versão.

Preservação do original: `POST /spaces/{spaceId}/imports` aceita opcionalmente `sourceFileId` (ID de arquivo do Nextcloud Files com os mesmos bytes enviados; exige `previewHash`) e `supersedesSourceId` (correção de uma fonte anterior). Na mesma reserva de conta e transação de banco, o `EvidenceService::link` (capacidade `evidence.link`, leitura nativa do arquivo) deve observar uma versão cujo SHA-256 seja igual ao do conteúdo enviado e a prévia deve continuar válida; a fonte (`lfb_statement_sources`), o vínculo de evidência e a associação `lfb_transactions.source_id` são gravados juntos ou nada é gravado (422 `source_hash_mismatch`, 404 `file_not_found`/`source_not_found`, 403 `permission_denied`). Uma correção é uma nova fonte `kind=correction` que referencia a anterior e é vinculada como derivativo (`EvidenceReference`) do original; o original nunca é sobrescrito e a correção não altera lançamento nem conciliação. A resposta acrescenta `sourceId`, `sourceSha256` e `sourceKind`; `GET /transactions` acrescenta por linha `source_id` e `source_status` (`preserved` ou `source_unpreserved`) e a lista `sources` com hash e tipo. O caminho imediato legado continua sem qualquer alegação de proveniência.

Decisão sobre o SHA-256 do original: o hash registrado na importação é **metadado do espaço de trabalho**, visível a quem tem `bank.read` (na listagem `sources` e no bloco de proveniência da exportação) enquanto o vínculo de evidência estiver ativo e com o mesmo hash. Ele é uma impressão digital, nunca os bytes, e a leitura bancária não verifica acesso nativo do usuário ao arquivo do Nextcloud; por isso um arquivo deixar de ser compartilhado não oculta o hash. Diferentemente, a leitura de metadados de `EvidenceService` (capacidade `evidence.read`) oculta o hash de quem não tem acesso nativo. Revogar o vínculo oculta o hash também no banking (`sha256: null`, `evidenceStatus: unavailable`) e bloqueia novas exportações (`source_unverified`). Os bytes só são obtidos pela API de evidências, com acesso nativo ao arquivo.

### Conexões bancárias de provedor (#332)

Ciclo de vida genérico de uma conexão com escopo espaço/conta/provedor. Nenhuma
rota contata um banco, agenda sincronização, executa Pix, cobrança ou pagamento;
a importação manual CSV/OFX é inalterada.

| Rota | Capacidade | Efeito |
|---|---|---|
| `GET /spaces/{spaceId}/connections?afterId=` | `bank.read` | Página de 50 conexões (referências, nunca credenciais). Envie o `nextAfterId` de cada resposta como `afterId` da próxima e pare quando for `null` |
| `GET /spaces/{spaceId}/connections/{connectionId}?afterEventId=` | `bank.read` | Conexão e uma página de 100 eventos de auditoria (`actorUid`, ação, estados, versão). Envie `nextEventAfterId` como `afterEventId` até ser `null` |
| `POST /spaces/{spaceId}/connections` | `bank.manage` | Cria conexão ativa: `bankAccountId`, `providerId`, `currency`, `credentialReference` e `providerAccountRef` opcional (1–20 dígitos ASCII, não secreto; `422 invalid_provider_account_ref` se malformado ou longo, sem ecoar o valor). Imutável: para alterar, revogue e crie nova conexão. A resposta traz somente `providerAccountBound` e `providerAccountMask` (ex.: `********9012`), nunca o valor completo. `providerName` é o nome que o conector registrou, ou o próprio `providerId` quando o app dele não está ativo |
| `POST .../connections/{connectionId}/pause` | `bank.manage` | `active → paused`; corpo `expectedVersion` (obrigatório) |
| `POST .../connections/{connectionId}/resume` | `bank.manage` | `paused → active`; corpo `expectedVersion` (obrigatório); revalida o app dono |
| `GET .../connections/{connectionId}/sync` | `bank.read` | Estado seguro: janela, `leased`, `lastStatus` (`ok`\|`failed`), `lastFailureCode`, `lastAttemptAt`, `lastSuccessAt`, `stagedCount`; nunca titular do lease, payload ou credencial |
| `POST .../connections/{connectionId}/sync` | `bank.manage` | Executa UMA janela limitada e somente leitura (≤31 dias UTC, ≤1000 lançamentos, gravados em lotes determinísticos de ≤100; o checkpoint só avança após todos os lotes, uma falha parcial mantém a evidência pendente já gravada e a nova tentativa é idempotente) e grava evidência pendente; sem corpo. A identidade `lfm:` de cada lançamento deriva de provedor, conta bancária e id externo, nunca do id da conexão: ao revogar e recriar a conexão da mesma conta, a nova conexão começa sem checkpoint (o checkpoint é por conexão e o da conexão revogada permanece só para leitura), relê a janela sobreposta e deduplica contra a sincronização anterior e contra linhas pendentes já existentes no mesmo espaço de identidades, sem duplicar `lfb_transactions` nem alterar diário ou saldos. Valor, data ou descrição divergentes para a mesma identidade rejeitam o lote inteiro (`bank_import_conflict` na ingestão, `sync_evidence_conflict` aqui) sem avançar o checkpoint; conexão revogada, pausada ou de outro espaço é recusada antes de qualquer escrita. Resposta `status` (`completed`\|`up_to_date`), janela, `entries`/`created`/`skipped`, `hasMore`. Falhas: 409 `sync_lease_held`, `sync_lease_stale`, `sync_connection_inactive`, `sync_evidence_conflict`; 422 `sync_window_incomplete`, `sync_result_too_large`, `sync_result_invalid`, `sync_result_out_of_window`, `sync_staging_unverified`, `sync_provider_failed`, `sync_access_rejected`, `sync_binding_mismatch`, `sync_review_required`; 429 `sync_rate_limited`; 503 `sync_provider_unavailable`, `sync_reader_unavailable` (#373). Contrato fechado na fronteira do provedor (`fetch()` e coleta do resultado): só esses códigos (mais os do núcleo) passam; qualquer código desconhecido, malformado, longo demais, texto livre ou erro não `DomainException` do provedor vira `sync_provider_failed`. Falhas do núcleo e do staging (por exemplo `space_not_found`, `import_currency_mismatch`) mantêm código e status anteriores. Nenhuma mensagem, sem mensagem, URL, credencial ou payload persistidos, registrados ou devolvidos. O checkpoint não avança em nenhuma falha, uma janela com falha ou limitada nunca é janela vazia, a lease é liberada e a repetição da mesma janela pode concluir |
| `POST .../connections/{connectionId}/auto-sync` | `bank.manage` | Opt-in (padrão desligado) da sincronização agendada `BankSynchronizationJob` (#372, 900 s, até 10 conexões, com até 3 janelas por conexão (30 janelas por execução), cursor durável); corpo `enabled` e `expectedVersion` (obrigatórios); o status não muda; a conexão traz `autoSync` |
| `GET .../connections/{connectionId}/pix?from&to` | `bank.read` | Pix recebidos lidos ao vivo do banco (provedor com `PixProviderInterface`), datas de Brasília `from`..`to` inclusivas, até 7 dias, nunca no futuro; cada item traz `endToEndId`, `amountCents`, `receivedAt`, `txid`, `payerName`, `refundableCents` (já descontadas devoluções pendentes registradas aqui) e `refunds`. Nada é gravado. Falhas: 422 `pix_unsupported`, `pix_window_invalid`, `pix_access_rejected`, `pix_binding_mismatch`; 404 `pix_not_found`; 429 `pix_rate_limited`; 503 `pix_provider_unavailable` |
| `POST .../connections/{connectionId}/pix/{endToEndId}/refunds` | `bank.manage` | Devolução (total ou parcial) de um Pix recebido. MOVE DINHEIRO. Corpo `amountCents`, `description` (1-140, enviada ao banco) e `requestKey` (8-64, idempotência: a mesma chave devolve o mesmo registro, dados diferentes dão 409 `idempotency_conflict`). O núcleo relê o Pix no banco, recusa valor acima do saldo devolvível (422 `pix_refund_amount_exceeded`), grava o pedido em `lfb_pix_refunds` antes de chamar o provedor com um id de devolução próprio (idempotente no banco) e responde 201 com o registro: `refunded`, `processing` (inclusive resultado desconhecido, `failureCode` `pix_refund_unconfirmed`) ou `failed` (`pix_refund_rejected`, `pix_refund_not_sent` e afins: nada saiu da conta) |
| `GET .../connections/{connectionId}/bank-balance` | `bank.read` | Saldo atual da conta lido ao vivo do banco (provedor com `BalanceProviderInterface`), somente leitura, nunca lançado: `balanceMinor`, `blockedMinor` e `limitMinor` (quando o banco informa), `asOf`, `date` (Brasília) e `pixNotInStatementMinor` (Pix recebidos ainda fora do extrato, já incluídos no saldo do banco). Para comparar com o razão, use a revisão de saldo do extrato com esse saldo e data. Falhas: 409 `sync_connection_inactive`; 422 `balance_unsupported`, `balance_access_rejected`, `balance_binding_mismatch`; 429 `balance_rate_limited`; 503 `balance_provider_unavailable` |
| `GET .../connections/{connectionId}/pix-live` | `bank.read` | Pix recebidos gravados ao vivo (provisórios, ainda fora do extrato) com `pendingTotalCents`, os ligados a uma linha de extrato nos últimos 2 dias e o resultado da última leitura (`lastSuccessAt`, `lastFailureCode`, `lastFailureAt`). Só lê o banco de dados. Cada item: `endToEndId`, `txid`, `amountCents`, `receivedAt`, `bookingDate`, `payerName`, `transactionId` (linha ligada ou `null`) e `overdue` (provisório há mais de 3 dias) |
| `POST .../connections/{connectionId}/pix-live/poll` | `bank.read` | Lê agora a API Pix do banco (somente leitura), grava Pix novos e tenta ligá-los ao extrato; responde como o GET. Falhas: 409 `sync_connection_inactive`; 422 `pix_unsupported`, `pix_access_rejected`, `pix_binding_mismatch`; 429 `pix_rate_limited`; 503 `pix_provider_unavailable` |
| `GET .../connections/{connectionId}/pix-refunds` | `bank.read` | Até 200 devoluções pedidas por esta conexão, mais recentes primeiro |
| `POST .../connections/{connectionId}/pix-refunds/{refundId}/refresh` | `bank.manage` | Consulta de novo no banco uma devolução `processing` e grava o novo estado; outras são devolvidas como estão |
| `POST .../invoices/{invoiceId}/charges` | `invoice.manage` + `bank.read` | Cobrança bancária (Pix ou boleto) do valor em aberto de uma fatura de venda emitida, por uma conexão cujo provedor implementa `ChargeProviderInterface`. Corpo `connectionId`, `method` (`pix`\|`boleto`), `counterAccountId` (conta de receita da baixa), `requestKey` (8-64, idempotência), `dueOn` opcional (obrigatório para boleto; Pix com vencimento é `cobv`, sem vencimento é `cob` imediata válida por `expiresInSeconds`, padrão 7 dias). Nenhum dinheiro sai da conta. A linha é gravada em `lfb_charges` antes do provedor, com `chargeId` (txid) e `reference` (seu número) estáveis em toda nova tentativa; resposta 201 `open` (com `pixCopyPaste` ou `boletoLine`/`barcode`), `failed` (o banco recusou: `charge_rejected`, `charge_payer_invalid` e afins) ou `requested` (`failureCode` `charge_unconfirmed`: resposta perdida, conferida no banco antes de reenviar). Uma única cobrança viva por fatura (409 `charge_already_open`) |
| `GET .../invoices/{invoiceId}/charges` | `invoice.read` | Até 100 cobranças da fatura, mais recentes primeiro |
| `POST .../charges/{chargeId}/refresh` | `invoice.manage` + `bank.read` | Consulta a cobrança no banco. Paga: a fatura é baixada uma única vez pelo fluxo de recebimento (`cash-payments`) na conta bancária da conexão contra a conta de receita da cobrança, com chave `lfcharge:{chargeId}`; quando o fluxo recusa (por exemplo fatura com impostos, período fechado, valor pago diferente) fica `settlement` `manual` com `settlementCode` |
| `POST .../charges/{chargeId}/cancel` | `invoice.manage` + `bank.read` | Cancela no banco uma cobrança `open` (409 `charge_not_confirmed` enquanto `requested`) |
| PHP `ChargeService::refreshConnection(spaceId, connectionId)` / job `ChargeRefreshJob` (300 s) | contexto de execução (sem sessão) | Dica de webhook do provedor e rede de segurança agendada: relê no banco as cobranças vivas (e pagas ainda sem baixa) da conexão, nunca confia no corpo do webhook; a baixa automática é registrada em nome de quem emitiu a cobrança, com as permissões dele no momento |
| `POST .../connections/{connectionId}/revoke` | `bank.manage` | `active\|paused → revoked` (terminal); corpo `expectedVersion` (obrigatório) |
| PHP `ProviderStatementIngestionService::accept(spaceId, connectionId, batchKey, entries)` | contexto de execução (sem sessão de usuário) | Fronteira interna (sem rota HTTP): lote de 1–100 `BankStatementEntry` vira evidência `pending` com o ator de serviço reservado `librefinance:bank-provider`. Exige conexão ativa, workspace não arquivado (`space_not_found`, como na importação manual), política `imports.enabled` e moeda igual à da conta. Submissões concorrentes do mesmo lote resultam em uma criação e um `replayed=true`. Replay (mesma chave e payload) devolve o resultado original; conflito rejeita o lote inteiro; não cria lançamentos, conciliação nem pagamentos |

Vínculo de conta do provedor (`providerAccountRef`): é uma **autorização do
operador** com `bank.manage`, não a verificação de titularidade da conta. O núcleo
apenas o valida (`^[0-9]{1,20}$`, padrão conservador até o contrato do adaptador
Sicoob), o guarda uma única vez e o entrega em
`BankConnectionContext::$providerAccountRef` (campo opcional; `null` em conexões
legadas). Pausada, revogada, app desabilitado ou conta divergente continuam sem
contexto. Um provedor que exige conta confirmada deve comparar o valor com a conta
que ele está provisionado para ler e **falhar fechado** quando for `null` ou
diferente; provedores sem essa exigência seguem compatíveis. O valor completo não
aparece em respostas, eventos de auditoria, erros nem logs.

Regras: o provedor precisa estar registrado por `RegisterBankProvidersEvent` e o
app dono habilitado (`422 bank_provider_unavailable`); a conta é uma conta
bancária **ativa** do mesmo espaço, reservada na transação de criação
(`404 bank_account_not_found`) e a moeda é igual à da conta
(`422 connection_currency_mismatch`); `credentialReference` deve ser exatamente
`{provedor}/space-{espaço}/account-{conta}`, validada por `BankConnectionContext`
(`422 invalid_credential_reference`; uma credencial bruta ou referência de outro
espaço é rejeitada). Não pode haver duas conexões `active`/`paused` para o mesmo
espaço, conta e provedor (`409 connection_duplicate_active`, garantido por chave
única no banco). Cada transição usa comparação e troca em `version`:
`409 connection_version_conflict` para versão antiga e
`409 connection_state_conflict` para estado incompatível. Toda mudança grava
um evento com o ator. `GET /spaces/{spaceId}/providers` informa, por provedor,
`connections` (`active`, `paused`, `revoked`); `csv_manual` continua com
`available: true`, enquanto os provedores automáticos habilitados continuam com
`available: false`.

### Lotes de pagamento

Pagamentos que saem da conta de uma conexão bancária cujo provedor implementa
`OutboundPaymentProviderInterface`, aprovados por pessoas e enviados pela tarefa
`PaymentBatchJob`. Fluxo, regras, agendamento e segurança em
[PAYMENT-BATCHES.md](PAYMENT-BATCHES.md). Valores em centavos, datas em
segundos Unix UTC.

| Rota | Capacidade | Efeito |
| --- | --- | --- |
| `GET /spaces/{spaceId}/payment-batches?status&afterId` | `payments.prepare` | Lotes, mais recentes primeiro (50 por página, `nextAfterId`) |
| `POST /spaces/{spaceId}/payment-batches` | `payments.prepare` | Cria rascunho: `connectionId`, `description` (1-140), `scheduledAt`, `bankScheduling` (opcional) e `items` (1-1000: `destination` com os campos de `PaymentDestination`, `amountCents`, `description`, `contactId`, `destinationRef`, `payeeTaxId`, `obligationId` ou `invoiceId` com `counterAccountId`; o valor de uma conta a pagar é por padrão o valor em aberto). Nada é enviado. 409 `payable_in_other_batch`, `sync_connection_inactive`; 422 `payments_unsupported`, `payment_capability_unsupported`, `invalid_pix_key`, `invalid_payment_destination`, `payment_amount_exceeds_payable`, `payment_counter_account_required`, `payable_duplicated`, `payment_batch_too_large` |
| `GET .../payment-batches/{batchId}` | `payments.prepare` | Lote com itens (destino completo e mascarado, estado, referência do banco, baixa), aprovações do envio atual, regra efetiva, `requiredApprovals` e `canApprove` |
| `PUT .../payment-batches/{batchId}` | `payments.prepare` | Substitui descrição, data e itens (`expectedVersion`); lote aguardando aprovação ou aprovado volta a `draft` e perde as aprovações; itens recebem novas chaves |
| `POST .../payment-batches/{batchId}/submit` | `payments.prepare` | `draft → pending_approval` (`expectedVersion`); confere as contas a pagar e congela `contentHash` |
| `POST .../payment-batches/{batchId}/approve` | `payments.approve` | Corpo `contentHash` (o que o aprovador viu; diferente = 409 `payment_batch_changed`). 403 `payment_preparer_cannot_approve`, 409 `payment_already_approved`. Cumprida a regra: `approved` |
| `POST .../payment-batches/{batchId}/return-to-draft` | `payments.prepare` | `pending_approval\|approved → draft` (`expectedVersion`) |
| `POST .../payment-batches/{batchId}/cancel` | `payments.prepare` | Antes da execução cancela tudo; em execução cancela só itens pendentes (`expectedVersion`) |
| `POST .../payment-batches/{batchId}/refresh` | `payments.prepare` | Consulta o banco para itens não finais e refaz baixas pendentes; nunca envia. 409 `payment_batch_busy` enquanto a tarefa processa o lote |
| `GET /spaces/{spaceId}/payment-approval-rules` | `payments.prepare` | Regra global, regras por conexão e o padrão |
| `PUT /spaces/{spaceId}/payment-approval-rules` | `payments.rules.manage` | `connectionId` (0 = global), `requiredApprovals` (1/2), `twoApprovalsFromCents`, `preparerMayApprove`, `exemptUserIds` (membros do espaço; 422 `payment_rule_exempt_not_member`) |
| `DELETE /spaces/{spaceId}/payment-approval-rules/{connectionId}` | `payments.rules.manage` | Remove a regra da conexão (volta a valer a global) ou, com 0, a global |

Capacidades: `payments.prepare` (operador, gestor, dono), `payments.approve`
(gestor, dono), `payments.rules.manage` (dono). Administrador da instância:
`occ librefinance:payments:approval-rule`.

### Diagnóstico do saldo do extrato (somente leitura)

`POST /spaces/{spaceId}/statement-balance` compara a evidência explícita de
saldo de extrato com o razão autorizado de **uma** conta bancária em um corte
comum. Exige `bank.read`; nada é gravado, lançado, ajustado ou certificado.

```json
{"bankAccountId":1,"cutoff":"2026-11-30","statementBalanceMinor":123500,"statementDate":"2026-11-30","periodFrom":"2026-11-01","periodThrough":"2026-11-30"}
```

Informe `ofx` (texto OFX, exclusivo) ou o saldo explícito com `statementDate`;
sem evidência o resultado é `status: "unknown"`. Valores são inteiros em
unidades menores da moeda da conta. O saldo contábil soma somente os lançamentos
**postados** (`status = posted`, como o razão geral) da própria conta com data efetiva até o corte (uma transferência interna conta
uma única perna). Evidências pendentes vêm de `lfb_transactions` pendentes
(`statement_only`) e de lançamentos do período não conciliados (`ledger_only`).
Saldo ausente, data do extrato diferente do corte ou cobertura incompleta
resultam em `unknown` (valores `null`, nunca zero) com `unknownReasons`.
Uma linha bancária conciliada só conta como conciliada quando o lançamento está
postado e efetivo até o corte; caso contrário aparece como pendência
`bank_transaction_date_mismatch` (com `journalId`). Um lançamento cuja linha
bancária é posterior ao corte permanece `ledger_only`. Totais pendentes vêm de
agregados SQL; a lista de detalhe é limitada a 500 itens e, se houver mais,
o resultado é `unknown` com `pending_evidence_truncated`. As leituras de saldo,
pendências e conciliações passam por verificação de consistência (nova tentativa
e, por fim, erro `statement_state_changed`). Já `sources[].evidenceStatus` e
`sha256` são uma verificação de disponibilidade ao vivo, feita depois dessa
leitura: se o vínculo da evidência foi revogado, o resumo é omitido
(`sha256: null`, `evidenceStatus: "unavailable"`). A janela de cobertura é única:
com `periodFrom`, linhas bancárias com `booking_date` anterior ao início não
reduzem nenhum dos lados (nem cobrem lançamentos do período no `ledger_only`).
A resposta traz `statementEvidence.sha256` (proveniência por hash, sem
persistir), `sources`, `matched`, `pending` para detalhamento,
`certified: false` e `adjustment: null`. Erros: 403, 404 (conta de outro
espaço ou não bancária) e 422 (`invalid_date`, `invalid_statement_evidence`,
`invalid_statement_amount`). O progresso de sincronização bancária é durável por conexão em `lfb_sync_checkpoints` (#352), mas escrito somente por serviço (`BankSyncCheckpointService`; o ciclo limitado de #361 está em `BankSynchronizationService` e nas rotas `.../sync` acima): janela concluída semiaberta `[início, fim)` em segundos unix, `revision` monotônica e lease expirável com token de fence; o checkpoint nunca avança para janela incompleta, com fim ≤ início ou fim anterior ao armazenado (`sync_window_incomplete`, `sync_window_invalid`, `sync_checkpoint_backwards`); titular obsoleto recebe `sync_lease_stale` e disputa perdida `sync_lease_held`. Leitura com `bank.read`; sem credencial.

`statementBalanceMinor` tem esquema publicado `integer|null`; clientes devem
enviar inteiros. Texto inteiro canônico (`"1250"`, `"-40"`, `"0"`) é apenas uma
tolerância de compatibilidade em qualquer tipo de corpo, não declarada no
esquema gerado. Valores fracionários (`12.5`), em notação
exponencial (`1e2`), não numéricos ou acima de 9 000 000 000 000 retornam 422
`invalid_statement_amount`, nunca são truncados; texto vazio (`""`) também é
rejeitado: somente `null` ou a omissão significam "não informado". `0` e `"0"`
são evidência válida; omitir o campo mantém o saldo desconhecido.

Com `ofx`, o lado do extrato vem dos movimentos do próprio arquivo enviado
(entre o início do período e o corte): cada movimento é deduplicado contra as
linhas armazenadas por `external_id` e valor (`kind: bank_transaction`, ou
`statement_movement` quando ainda não foi importado) e nada é gravado; linhas
armazenadas ausentes do arquivo não contam como evidência do extrato; somente
conciliações cobertas pelo arquivo (mesmo `external_id` pela igualdade do banco,
mesmo valor, `booking_date` e data efetiva até o corte) reduzem o `ledger_only` e
entram em `matched`. Um
lançamento com mais de uma perna na conta contribui com o líquido menos o valor
da linha bancária conciliada (a perna não coberta permanece `ledger_only`).

Resultados limitados (`unknown`, sem erro 422): `book_balance_out_of_range`
(saldo contábil acumulado fora de ±9 000 000 000 000; `ledgerBalanceMinor: null`),
`pending_totals_out_of_range` (totais pendentes fora do limite; o total afetado e
`unresolvedDifferenceMinor` são `null`, a lista de detalhe permanece),
`pending_evidence_truncated` e `difference_out_of_range`. Sem `periodFrom`
(ou início do período no OFX), `pendingLedgerOnlyMinor` é `null` (não avaliado),
não `0`.

Janela de cobertura única: com `periodFrom` (ou início do período no OFX),
tanto as linhas bancárias pendentes quanto os lançamentos exclusivos do razão
são limitados a `[periodFrom, cutoff]`; itens anteriores ao período não entram
em `pendingStatementOnlyMinor`, `pendingLedgerOnlyMinor` nem na diferença não
resolvida, e portanto não podem compensar uma diferença do período.

### Prévia e confirmação da importação de extrato

`POST /spaces/{spaceId}/imports/preview` recebe o mesmo arquivo e conta de
destino do contrato de importação existente:

```json
{"bankAccountId":1,"format":"csv","csv":"id,date,amount,description\nmov-001,2026-11-20,-25.90,Pagamento sintético\n"}
```

Para OFX, informe `format: "ofx"` e `ofx` com o conteúdo, sem `csv`.
O limite continua sendo 256 KiB e 500 movimentações; a prévia aplica o
mesmo parser estrito e a mesma autorização de importação, incluindo a
conta bancária ativa e as políticas vigentes. A moeda do OFX, quando
informada, deve corresponder à da conta. O contrato de importação
continua usando duas casas decimais.

O retorno 200 (`contractVersion: 1`) informa a conta, formato, moeda,
`currencyPrecision`, `counts` de `new`, `replayed` e `conflicting`,
e `rows` com a posição lógica, identificador externo normalizado, data,
valor inteiro em unidades mínimas, descrição e classificação. Uma linha
repetida tem o mesmo identificador na mesma conta, data, valor e descrição.
Conflitos não são sobrescritos. Se o parser rejeitar o arquivo inteiro,
`counts` será nulo, sem linhas parciais, e `fileError` terá
`classification` (malformed/unsupported), `code` e `row` quando
identificável (posição lógica dos registros, não linha física do arquivo).
Não há gravação de extrato, auditoria, arquivo ou lançamento nesta etapa;
`postingCreated` é sempre falso.

Quando `ready` for verdadeiro, a resposta inclui `previewHash`.
Confirme com `POST /spaces/{spaceId}/imports` reenviando o mesmo
payload e esse hash. Ele é vinculado à identidade autenticada, gestão,
conta, formato, conteúdo recebido, dados normalizados, moeda, políticas
efetivas e evidência existente pertinente. Não é uma credencial ou
reserva permanente. A confirmação reserva a conta na transação, revalida
a autorização e o parser, consulta o estado corrente e rejeita uma
prévia alterada com 409 (`bank_import_preview_changed`); revogação de
acesso ou conta indisponível mantém 403/404. Em caso de erro ou resposta
incerta, faça nova prévia. Nunca confirme automaticamente. A criação
registra somente evidência pendente e sua auditoria, não dinheiro
contabilizado. A resposta 201 mantém `imported`, `skipped` e `currency`.

O endpoint de importação continua compatível com clientes antigos que
não enviam `previewHash`; nesses casos aplica as validações e
idempotência existentes sem exigir etapa anterior. A interface nativa
exige confirmação após a prévia. Alterar arquivo, conta, formato ou
gestão invalida a prévia visível.

## Plano de mapeamento de destino (somente leitura)

`POST /spaces/{spaceId}/mapping-plan` (capacidade `imports.read`) recebe o
mesmo `exportJson` normalizado da prévia e, opcionalmente, `cutoff`
(`YYYY-MM-DD`), `destinationCompanyId` (empresa do próprio espaço),
`sourceHash` e `mappingRevision` esperados. Para empresa, contatos, categorias
e contas líquidas — e, opcionalmente, `items` (SKU, unidade, ativo, preços de
venda/compra em unidades menores exatas, moeda e escala) e `taxRules`
(identidade, tipo, taxa em bps, inclusão/retenção e vigência evidenciada) — devolve, por registro, `state` (`mapped`, `create_candidate`,
`conflict`, `missing_relation`, `unavailable`), `reasons`, `contentHash`,
`destinationId` e `preserveOnly` (saldos de origem são só snapshot). A lista
opcional `bills` (faturas de compra históricas: fornecedor e regras fiscais já
mapeados, datas, referência, linhas com desconto e impostos, valores exatos em
unidades menores e `status`/`paidMinor`) aplica-se somente em lote confirmado,
limitado e vinculado ao plano; cada registro `bill` traz `unmappedFields`.
`open` e `partial` com evidência consistente criam documento comercial emitido
(nunca fiscal) e conta a pagar apenas pelo valor em aberto comprovado; `paid`,
status desconhecido, evidência ausente ou contraditória e totais divergentes
ficam em revisão (`unavailable`/`conflict`), sem pagamento, baixa ou lançamento
inferido. A lista opcional `salesInvoices` (faturas de venda históricas) segue o
mesmo contrato com `customerSourceId` no lugar do fornecedor, identidade de
origem de recurso `invoice`, motivos com prefixo `invoice_` e conta a receber
apenas pelo valor em aberto comprovado; `paid` com `paidMinor` igual ao total é registrado só como evidência (recebível `settled`, sem baixa) e `coverage`
e `import-report` passam a expor o tipo `salesInvoice`. Nenhuma cobrança,
pagamento, baixa, lançamento ou documento fiscal é criado. A
identidade vem apenas do mapeamento durável (sistema, empresa de origem, tipo e
ID de origem), nunca de rótulo, código ou ID numérico coincidente. Recursos
fora do planejador aparecem em `unavailableResources`; nada é omitido em
silêncio. `sourceHash` (igual ao `previewHash`), `mappingRevision` e `cutoff`
compõem `planHash`. Conteúdo de origem alterado responde 409
`import_preview_changed`; mapeamento de destino desatualizado, 409
`import_mapping_stale`; empresa de destino alheia, 404
`destination_company_not_found`. Nada é gravado (`writes: false`).

### Aplicação vinculada ao plano, em lotes retomáveis

`POST /spaces/{spaceId}/import` (capacidade `imports.apply`) continua aceitando
só `previewHash` + `confirmed` (compatível). Com `planHash` (mais
`destinationCompanyId` e `cutoff` iguais aos do plano, `limit` de 1 a 100,
padrão 25, e `offset`), o plano é recalculado dentro da transação de cada lote.
Sem `confirmed: true` nada é gravado (422). `planHash`, origem ou revisão de
mapeamento divergentes respondem 409 `import_preview_changed` ou
`import_mapping_stale`; qualquer `conflict`, `missing_relation` ou
`unavailable` responde 409 `import_conflict`. Opções de plano sem `planHash`
respondem 422 `invalid_import_plan_binding`. Só empresa, conta líquida
(estado `enabled` original e snapshot de saldo em `lfm_liquid_origins`),
contato e categoria (pais antes dos filhos) são aplicados, pelas operações de
domínio existentes; nenhuma conta implícita, lançamento ou posting é criado.
A resposta traz `created`, `skipped`, `replayed`, `total`, `complete`,
`offset`, `nextOffset` (omitido ao concluir) e `items[]` com `kind`, `sourceId`,
`destinationId`, `result` (`created`, `replayed` ou `skipped`) e `reason`.
No plano, uma empresa de origem sem mapeamento com `destinationCompanyId`
selecionado mostra `disposition: skip_destination_company_selected` e
`destinationId` igual à empresa escolhida; sem seleção, `disposition` é `null`
e a empresa é criada. Um campo personalizado obrigatório e ativo de contato
torna o plano não pronto (`required_contact_custom_field`) antes de qualquer
gravação, pois a exportação não o fornece. A cadeia de categorias aceita tem
no máximo 48 níveis (categoria mais 47 ancestrais), o mesmo limite de leitura
nativa. Registros anteriores ao `offset` passam pelas mesmas verificações do
plano (409 `import_conflict` em divergência).
O `offset` não pode pular registros: tudo antes dele precisa estar coberto
(mapeado ou a empresa de destino selecionada); caso contrário, 422
`invalid_import_plan_binding`. Ao retomar, só a deriva explicada pelas gravações
do próprio plano (evidência por registro em `lfm_audit`) é aceita; outras
mudanças de mapeamento respondem 409 `import_mapping_stale`. O ID da conta
contábil resolvida de cada categoria compõe a revisão do plano e a profundidade
máxima de categorias é validada antes do primeiro lote. Cada lote é uma transação; repetir ou retomar um lote interrompido devolve
`replayed` pelo mapeamento único de origem, corridas de unicidade viram 409
`import_conflict` e nenhum registro é removido. Com `destinationCompanyId`, a
empresa de origem é `skipped` (`destination_company_selected`). A evidência de
reexecução é uma linha de `lfm_audit` por lote, ligada ao plano, ao hash da
origem e às opções de destino.

### Relatório de identidade e relações (somente leitura)

`GET /spaces/{spaceId}/import-report?sourceCompanyId=ID_DA_EMPRESA_DE_ORIGEM`
(capacidade `imports.read`); `sourceSystem` (padrão `generic`; um valor vazio
responde 422 `invalid_import_source`) e `afterId` (cursor numérico, padrão 0)
são opcionais. Lista, por tipo, ID de origem → ID de destino,
presença e estado `active` na linha viva, o pai e a conta contábil de cada
categoria verificados nas linhas vivas (`verified`, `not_source_mapped`,
`missing_target`, `none`) e a presença do snapshot de cada conta. Totais por
tipo em `kinds`; `journal_entries`, `documents`, `settlements`, `workforce` e
`fiscal_artifacts` aparecem em `unresolvedResources`. A prévia de inventário
reutiliza esses totais.

### Importação de pacote neutro verificado (#369)

Três rotas ligam um pacote `librefinance.interchange.v1` ao fluxo normalizado já
existente de plano, confirmação e aplicação. Todas recebem `bundleJson` (como na
prévia histórica) e `sourceWorkspaceId`, o espaço de origem escolhido
explicitamente entre os declarados no manifesto; o rótulo `<instância>:<empresa>`
nunca é interpretado. O espaço de destino é o `{spaceId}` da rota.

- `POST /spaces/{spaceId}/neutral-import/review` (`imports.read`): valida
  manifesto, partes, hashes e cobertura com o `BundleValidator`, exige o vínculo
  verificado da instância (`source_binding_required` 422 quando ausente,
  `source_binding_conflict` 409 quando outra instância é dona do namespace) e
  devolve cobertura por recurso (`mapped`, `verified_empty`, `unavailable`,
  `unsupported`), `diagnostics` individuais (`unavailable_collection`,
  `unsupported_resource`, `unqualified_field`, `unmapped_field`,
  `unresolved_reference`, `ambiguous_reference`, `layout_unqualified`,
  `tax_rule_not_carried`, `currency_scale_unsupported`, `incompatible_bill_layout`,
  `currency_mismatch`, `duplicate_destination_key`, `record_state_unsupported` e
  outros). Contatos, contas bancárias/caixa, itens e categorias arquivados na origem são
  mapeados inativos (nunca reativados); uma categoria ativa sob um pai arquivado
  é importada sob ele como estava na origem; conta ou item arquivado que chega com
  `enabled: true` fica retido (`unqualified_field` em `enabled`) e registros
  excluídos continuam retidos (`record_state_unsupported`). Seguem controles exatos em unidades menores (por moeda e escala, nunca somados
  entre escalas), `manifestSha256`, `mappingHash` e os lotes
  (`index`, `sha256`, `records`, `bytes`). Faturas de venda neutras (`invoices` e
  `invoice_lines`) entram na seção `salesInvoices` em lote próprio após contatos e
  regras de imposto; os controles `invoices_total` e `invoices_outstanding`
  (total menos o pago evidenciado) são exatos, e registros inconsistentes geram
  `incompatible_invoice_layout`, `bill_payment_review_required` ou
  `unresolved_reference`. Nenhum pagamento, liquidação ou documento fiscal é criado.
  Não grava nada.
- `POST /spaces/{spaceId}/neutral-import/currency-inventory` (`imports.read`):
  inventário somente leitura (`writes=false`) das moedas e escalas monetárias
  declaradas no pacote verificado e nos lotes preparados a partir dele; reutiliza a
  validação e o vínculo de origem do mapeamento. Entrada: `bundleJson`,
  `sourceWorkspaceId` e `offset`. A resposta traz `counts` (contagens completas por
  fonte, recurso, moeda, escala e classe), `classes`, `totals`, `registryVersion`,
  `inventoryHash` (estável em revisões repetidas) e as linhas de evidência `rows`
  (uma por registro, ordenadas por fonte, recurso e identificador), paginadas por
  `offset` com no máximo 500 linhas: `total`, `returned`, `nextOffset` e `truncated`
  nunca omitem resultados em silêncio. Classes (contra o registro
  `CurrencyMetadata`): `supported_creatable`, `supported_rate_only` (escala do
  registro, mas não criável), `unsupported_currency` (sem escala no registro),
  `scale_mismatch` (escala declarada difere da do registro), `inconsistent`
  (várias moedas ou escalas em um registro, ou a mesma moeda com escalas diferentes
  no mesmo recurso) e `unresolved` (moeda ou escala ausente ou malformada).
  A resposta repete a `coverage` do mapeamento (a mesma da revisão), com
  `evidenceComplete` e `unavailableResources`: um recurso indisponível (por exemplo
  com um chunk ausente) pode contribuir com evidência parcial verificada dos chunks
  entregues (as linhas e contagens do pacote incluem esses registros, sem filtro por
  cobertura) e a cobertura sinaliza a lacuna; a indisponibilidade nunca prova
  ausência de exposição cambial e não deve ser lida como tal. Entregar todos os
  chunks remove apenas o motivo `chunk_unverified`; um recurso com status declarado
  `excluded`, `not_declared` ou qualquer outro diferente de `complete`/`empty`
  continua com `state` `unavailable` e aparece em `unavailableResources`, com o
  status no campo `reason` (lacuna de cobertura). `unavailableResources` só fica
  vazio quando todo recurso exigido está declarado com status `complete` ou `empty`
  e não tem chunk ausente: um recurso declarado `complete` com chunk ausente aparece
  com o motivo `chunk_unverified`, e um recurso exigido omitido pelo pacote aparece
  com o motivo `not_declared`. Um recurso verificado e vazio permanece distinguível
  (`state` diferente de `unavailable`). A cobertura entra no
  `inventoryHash`.
  Limitações deste endpoint neutro: ele não lê diretamente capturas em estágio;
  para isso, use o endpoint de inventário de captura descrito abaixo;
  não converte, reavalia nem lança moeda estrangeira; `counts` não é paginado.
- `GET /spaces/{spaceId}/staged-captures/{captureId}/currency-inventory`
  (`imports.read` do ator que capturou, ou `audit.read` com `retained=true`):
  inventário somente leitura (`writes=false`) de UMA página limitada de UM recurso
  de uma captura em estágio selada ou retida; o endpoint neutro acima não muda.
  Parâmetros: `resource`, `after` (cursor: ordinal da captura, 0 na primeira página),
  `chain` (opcional: fixa a cadeia imutável da captura; outra cadeia resulta em 409
  `capture_retention_evidence_mismatch`) e `retained`. O caminho do dono exige
  `imports.read` e o ator que capturou (outro ator ou espaço resulta em 404
  `capture_not_found`); o caminho retido exige `audit.read` e uma captura retida e
  não amplia o caminho do dono (`audit.read` sozinho não lê pelo caminho do dono).
  Uma captura não selada resulta em 409 `capture_state_conflict`. Cada página lê no
  máximo 100 registros e 1 MiB de corpos (o orçamento de bytes pode devolver menos) e
  nunca varre a captura inteira. A resposta traz `returned`, `after`, `nextAfter`
  (cursor estável), `firstOrdinal`, `lastOrdinal`, `resourceExhausted`,
  `resourceCount` (contagem verificada do recurso) e `resourceCounts`: o cliente
  concilia a soma de `returned` de todas as páginas com `resourceCount`.
  `aggregateComplete` é sempre falso e `scope` é `page`: nenhuma página prova
  completude da captura, e `unavailableResources` lista as coleções declaradas
  indisponíveis. `counts` (por recurso, moeda, escala declarada e classe),
  `classes` (as classes do inventário neutro mais `no_money`) e `rows` (uma linha por
  registro: `ordinal`, `recordId`, `sha256` do corpo, `state` original, moeda,
  escala, classe, `detail`) cobrem todos os estados originais, inclusive
  `archived`, `deleted` e registros sem valor monetário. `inventoryHash` é estável em
  repetições. Limitações: conflitos de escala da mesma moeda entre páginas do mesmo
  recurso não são detectados por página (o cliente os deriva de `counts`); não há
  persistência, conversão, reavaliação nem lançamento.
- `POST /spaces/{spaceId}/neutral-import/plan` (`imports.read`): recalcula os lotes e
  devolve o plano do lote `batchIndex` pelo `ImportService`, com `binding`. O
  `planHash` inclui o vínculo (manifesto, espaço de origem, hash do mapeamento,
  destino e lote).
- `POST /spaces/{spaceId}/neutral-import/apply` (`imports.apply`): exige
  `confirmed`, `mappingHash` e `planHash`; reaplica o lote pelo fluxo
  existente, retomável por `limit` e `offset`; a resposta (`planHash`, `offset`,
  `replayed`, `items`) traz `nextOffset` enquanto `complete` for falso. Pacote,
  mapeamento, espaço de origem ou destino alterado resulta em 409
  `import_mapping_stale` sem escrita. Não há empresa de destino: o destino é o
  espaço da rota. Campos personalizados (#442): as coleções opcionais
  `custom_field_definitions` e `custom_field_values` viram os lotes
  `customFieldDefinitions` e `customFieldValues` (definições antes dos valores,
  depois das entidades), sem novas rotas. Revisão e plano exigem
  `imports.read` e `custom_fields.manage`; a aplicação exige `imports.apply`,
  `imports.read` e `custom_fields.manage` (sem a capacidade: 403). Uma definição com a mesma
  chave e tipo, opções ou obrigatoriedade diferentes
  (`custom_field_definition_conflict`) ou um valor diferente já existente
  (`custom_field_value_conflict`) bloqueia o plano (409 na aplicação) e nunca
  é sobrescrito; tipo não suportado, entidade não suportada ou não mapeada,
  definição não mapeada, campo obrigatório e limite de 30 definições por
  entidade são diagnósticos distintos na revisão.
- `POST /spaces/{spaceId}/neutral-import/effects-plan` (`imports.read`): plano
  somente leitura dos efeitos financeiros (movimentos, transferências pareadas,
  baixas e conciliações) com `effectsHash`; registros não qualificados voltam em
  `effects.unresolved`. Não grava nada.
- `POST /spaces/{spaceId}/neutral-import/effects-apply` (`imports.apply`): exige
  `confirmed`, `mappingHash` e `effectsHash`. Toda a execução ocorre em **uma
  única transação**: qualquer falha desfaz todos os efeitos, e repetir a chamada,
  ou retomar após interrupção, devolve `replayed` e nunca duplica o efeito
  (a reivindicação por efeito é a guarda de idempotência). Uma perna de entrada de
  transferência já vinculada a outra perna de saída fica não resolvida
  (`transfer_leg_conflict`); uma conciliação cujo movimento foi retido nesta
  execução fica não resolvida (`movement_unresolved`). Um diário já reivindicado
  retorna 409 `journal_already_claimed`. Pacote ou mapeamento alterado resulta em
  409 `import_mapping_stale`; pacote sem efeitos resulta em 422
  `no_financial_effects`.
- `POST /spaces/{spaceId}/neutral-import/attachments-plan` (`imports.read` e
  `evidence.link`): prévia **somente leitura** das relações neutras de anexo
  (layout `librefinance.neutral.attachment.v1`: `origin_id`, assunto, papel,
  `size` e `sha256`) contra a observação ao vivo do Nextcloud Files. O pedido traz
  `bundleJson`, `sourceWorkspaceId` e `mappings` (até 50 itens
  `{recordId, fileId, subjectId}`: arquivo e assunto de destino explícitos,
  nunca inferidos por nome). Cada registro volta como `verified` (tamanho e
  SHA-256 iguais aos observados), `missing` (nó ausente, ilegível ou sem
  mapeamento), `mismatch` (tamanho ou SHA-256 diferentes) ou `unsupported`
  (registro não qualificado, papel `derivative` ou arquivo acima de 16 MiB). Um
  `verified` nunca existe sem hash ao vivo. A resposta traz `digest` e
  `workspaceRevision`; nenhum nome, caminho ou byte é devolvido.
- `POST /spaces/{spaceId}/neutral-import/attachments-link` (`imports.apply`, `imports.read` e
  `evidence.link`): exige `confirmed`, `digest` e `workspaceRevision` da prévia e
  os mesmos `mappings`. A prévia é recalculada; digest, revisão do workspace ou
  versão do arquivo desatualizados resultam em 409 (`import_preview_changed`,
  `evidence_stale_workspace`, `evidence_stale_revision`) sem escrita; o mesmo
  vale para qualquer obsolescência detectada na pré-validação, antes da primeira
  escrita. Depois que o primeiro item é gravado, cada item seguinte é gravado
  por conta própria: uma falha posterior volta por item como `refused` com o
  código do erro (resposta 200 com resultado misto), os vínculos anteriores
  permanecem e nada é compensado. Inspecione cada resultado antes de repetir a operação.
  Um conflito durável de origem
  (`evidence_origin_conflict`: origem já mantida por outro par no workspace,
  inclusive um vínculo revogado, ou par já ligado a outra origem) é 409 quando
  nada foi gravado e `refused` por item depois da primeira gravação; atualizar a prévia
  não resolve esse conflito durável. Uma
  repetição ativa exata (mesmo par, versão, hash e origem) volta `linked` sem
  segunda linha. Apenas as
  entradas `verified` são vinculadas, por `EvidenceService::confirm` (reuso do
  vínculo existente com `expectedRevision` e `approvedWorkspace`); o acesso ao
  arquivo exige o acesso nativo do usuário (IRootFolder) além da capacidade no
  workspace. Repetir a confirmação devolve `linked` sem uma segunda linha. Sem
  nenhuma entrada verificada: 422 `no_verified_attachments`.
- Efeitos financeiros de capturas em estágio (somente `movements` e
  `transfer_legs`; baixas, pagamentos e conciliações não existem nestas rotas):
  - `GET /spaces/{spaceId}/staged-captures/{captureId}/effects-review?resource=&after=`
    (`imports.read`): revisão somente leitura de UMA página limitada. O servidor
    recalcula o mapeamento e `mappingHash` da captura selada; o cliente nunca envia
    linhas. A resposta traz `nextAfter` (cursor), `verified`, `mapped`, `withheld`,
    `counts`, `effects` (com `unresolved` preservado) e `diagnostics`;
    `writes`, `sourceAttested` e `applyAuthorized` são sempre falsos.
  - `POST .../staged-captures/{captureId}/effects-plan` (`imports.read`;
    `resource`, `after`, `mappingHash`): devolve a revisão mais `plan.effectsHash`.
    `mappingHash` diferente do recalculado resulta em 409 `import_mapping_stale`.
  - `POST .../staged-captures/{captureId}/effects-apply` (`imports.apply`;
    `resource`, `after`, `mappingHash`, `effectsHash`, `confirmed`): exige captura
    retida (409 `capture_retention_required`), `confirmed` verdadeiro (422
    `import_confirmation_required`) e hashes iguais aos recalculados (409
    `import_mapping_stale`). Grava somente evidência bancária pendente
    (`result.movements|transfers.created/skipped/unresolved`); não contabiliza
    lançamentos no razão. Repetir a chamada é um no-op (`skipped`). `complete` é falso
    enquanto houver registros retidos ou não resolvidos.
  - Erros usam o envelope `{error}`: 401/403 (permissão ou módulo), 404
    (`capture_not_found` para outro ator ou espaço), 409, 422. A listagem de capturas
    retidas exige `audit.read` e não é exposta aqui: o operador informa o
    identificador conhecido da captura.

Os lotes têm no máximo 100 registros e 128 KiB, em ordem de dependência
(contas, contatos, categorias com pais primeiro, itens, regras de imposto
`tax_rules` — sempre antes das faturas — e, por último, faturas de compra; uma
referência de regra não resolvida, de outro espaço de origem ou um total
inconsistente com `TaxCalculator` retém a fatura, nunca é corrigido nem inferido,
e o controle `bills_tax_total` aparece só em pacotes com imposto explícito) e ordenados pelo ID de origem, independentemente da partição das partes.
Valores ausentes não viram zero, e status, pagamento e imposto nunca são
inferidos. Nenhum lançamento, pagamento, liquidação ou transmissão fiscal é criado.

### Vínculo verificado da instância de origem

`POST /spaces/{spaceId}/source-bindings` (capacidade `imports.apply`, gerente ou
proprietário) confirma que a instância do pacote inspecionado é dona do
namespace (espaço, sistema, empresa de origem). Recebe `bundleJson` (como na
prévia histórica), `sourceCompanyId` (declarada no manifesto), `evidenceDigest`
(SHA-256 do texto do manifesto) e `expectedRevision` (0 quando não há vínculo).
A instância vem sempre do manifesto validado. Respostas: 200 com
`status: verified`, `revision`, `created` (falso na repetição idempotente) e os
indicadores `journalCreated`, `paymentCreated`, `reconciliationCreated`,
`settlementCreated` e `recordsRewritten`, todos falsos; 403/404 sem autorização
ou espaço; 409 `source_binding_conflict` (outra instância já vinculada) ou
`source_binding_stale` (revisão desatualizada ou confirmação concorrente
perdida); 422 para pacote, resumo ou empresa que não correspondem à evidência.
Nenhum registro, lançamento, pagamento, conciliação ou liquidação é criado, e
registros legados nunca são vinculados automaticamente. Passo do operador:
antes de confirmar, verifique que todos os mapeamentos já existentes no
namespace vieram da instância do pacote. O resumo prova apenas qual manifesto
foi inspecionado, não a origem dos mapeamentos existentes, e a confirmação não
verifica procedência: ela atribui todos os mapeamentos existentes do namespace
a essa instância e não pode ser reescrita. Obrigação do operador após o
vínculo: o lote normalizado v1 não carrega a instância e o gravador não a
compara com o vínculo; toda importação posterior para um namespace vinculado
deve vir da instância vinculada, pois um lote de outra instância seria
atribuído a ela pela prévia. A prévia abaixo só
resolve um destino quando a instância do pacote é exatamente a verificada.

### Prévia de relações históricas (somente leitura)

`POST /spaces/{spaceId}/historical-relationships` (capacidade `imports.read`)
recebe `bundleJson`, uma string com o pacote serializado em JSON (o objeto
serializado contém `manifest`, `chunks` por identificador e `artifacts`
opcional; até 8 MiB). No pacote serializado, `manifest` e cada valor de
`chunks[id]` são, eles próprios, textos JSON (codificação dupla), nunca objetos.
Exemplo: `{"bundleJson":"{\"manifest\":\"{...}\",\"chunks\":{\"c1\":\"{...}\"}}"}`;
`bundleJson` deve ser uma string. Uma string cujo conteúdo é inválido, por exemplo
com um `manifest` objeto em vez de texto JSON, é rejeitada
com 422 `invalid_import_bundle`. Cada artefato é uma string JSON (texto, bytes
verbatim) ou, para conteúdo binário, o objeto
`{"encoding":"base64","data":"<base64>"}`, decodificado antes da validação
(limite de 4 MiB decodificados; excedê-lo ou base64 inválido retorna 422).
O pacote neutro é validado por
`BundleValidator`, e `limit` (1 a 100, padrão 50) e `offset`. (A qualificação
opcional dos registros pelos layouts neutros, `ImportService::inspectInterchangeRecords`,
é somente leitura, exige `imports.read` e ainda não tem rota REST; ver
`MIGRATION-MAPPING-V1.md`.) Responde com um
plano determinístico e limitado: cada registro recebe uma classificação
(`standalone_movement`, `document_settlement`, `transfer_leg`, `transfer`,
`document`, `reconciliation`, `bank_evidence`), `counted` (um evento
econômico é contado uma única vez), datas, moeda, escala, `amountMinor` exato
em string, o estado original e `evidence` (por exemplo `partial_payment`,
`conflicting_allocation`, `shared_transaction_reference`, `duplicate_origin`,
`paired_transfer`, `transfer_leg_unpaired`, `destination_account_unmapped`,
`*_unresolved` e `*_collection_unknown`). `destination` traz o mapeamento
`lfm_records` e a identidade de staging (`stagingExternalId`). `controlTotals`
somam por conta e moeda em unidades menores exatas e `controlTotalCheck`
as confere com o `ControlTotalComparator`. Coleções inacessíveis aparecem em
`collections` com `known: false` e nunca como vazias. `readOnly` é sempre
`true`; nada é lançado, pago, conciliado ou ativado. Erros: 401, 403, 404, 422.

### Provedores de origem registrados (somente leitura)

`GET /spaces/{spaceId}/import-sources` (capacidade `imports.read`) lista os
provedores registrados por aplicativos instalados (`RegisterImportSourcesEvent`)
com `id`, `appId`, `contractVersion`, `formats`, `capabilities`, `legacy`,
`status` (`available`, `disabled`, `incompatible`, `unauthorized`, `duplicate`,
`invalid`), `reason` e `selectable`. Somente `available` é selecionável.

`POST /spaces/{spaceId}/import-sources/{sourceId}/preview` (`imports.read`) recebe
`format`, `bundleJson` (pacote já exportado, até 8 MiB), `pageSize` (1 a 100,
padrão 50) e `maxPages` (1 a 20, padrão 10; orçamento total de páginas de toda a prévia,
somando workspaces e todos os recursos, não por coleção) e devolve um inventário limitado
(`limits`, 10 s de tempo máximo, `readOnly: true`). Um provedor indisponível
responde 409 `import_source_unavailable`; desconhecido, 404
`import_source_not_found`; limites, formato ou pacote inválidos, 422. Não há rede,
credenciais, gravação nem lançamento automático.

## Relatórios e snapshots de origem: moeda e escala

`GET /spaces/{spaceId}/profit-loss`, `cash-flow`, `trial-balance` e
`GET /spaces/{spaceId}/source-accounts` retornam a moeda armazenada e sua
escala (`currencyPrecision`, com `currencyMetadataVersion`). Os valores
`*Minor` são inteiros exatos em unidades menores da moeda do livro; BRL usa
2 casas, JPY 0 e KWD 3. Em `trial-balance`, `currency`/`currencyPrecision`
descrevem a conta e `balanceCurrency`/`balanceCurrencyPrecision` descrevem o
saldo (soma dos lançamentos funcionais); nenhuma conversão é feita nem
inferida e moedas distintas nunca são somadas. `currencyPrecision: null`
significa escala desconhecida (moeda não reconhecida), nunca zero. Em
`source-accounts`, `currencyScaleVerified` só é verdadeiro quando o snapshot
está íntegro e a moeda de origem coincide com a da conta; os saldos de origem
seguem diagnósticos (`balanceReconciled: false`). Sem conta de destino ou sem
snapshot (`integrity: missing_target_or_snapshot`), escala e saldos são `null`
e `currencyScaleVerified` é `false`; isso é distinto de saldo zero.

Em `source-accounts`, o saldo do razão está na moeda funcional do espaço.
`unreconciledDifferenceMinor` (saldo atual de origem menos saldo do razão) só
é calculado quando `currencyScaleVerified` é verdadeiro e a moeda da conta é a
moeda do espaço, em qualquer escala registrada (0, 2 ou 3). Para moedas
distintas, não registradas ou evidência ausente, o valor é `null`; saldo zero
no razão produz uma diferença real (inclusive `0`), nunca `null`.

Operações ainda não qualificadas: consolidação multimoeda, conversão de moeda,
ativação de espaços não-BRL, aplicação de pacotes financeiros históricos e
novas demonstrações formais. A ativação é retida para combinações
moeda/domínio não suportadas, e escala desconhecida é `null`, nunca zero.

## Aging de contas a pagar e a receber

Relatório gerencial somente leitura, derivado das obrigações e do histórico
de baixas, sem adivinhar o estado de faturas. Exige a capacidade
`obligations.read` (a exportação exige também `reports.export`), verificada
pelo servidor em cada leitura, inclusive no detalhamento. O contato
(`partyId`) precisa pertencer à gestão; caso contrário retorna 404.

- `GET /spaces/{spaceId}/ageing-report?asOf=2026-03-31&direction=receivable`
  (`direction`: `payable` ou `receivable`; `partyId` e `currency` opcionais)
  retorna totais exatos por moeda, sem conversão.
- `GET /spaces/{spaceId}/ageing-report/detail` usa os mesmos filtros mais
  `afterId` e `limit` (1 a 50) e pagina por ID crescente (keyset estável).
  O cursor precisa ser um título do mesmo escopo e da mesma data de corte.
- `GET /spaces/{spaceId}/ageing-report/export` usa o mesmo construtor de
  escopo e corte, com páginas de até 250 títulos.

### Resumos de receitas, despesas, resultado e impostos (#402)

Somente leitura, módulo `librefinance_reports`.

- `GET /spaces/{spaceId}/financial-summary?report=&from=&through=` com
  `report` em `income`, `expense`, `income_expense`, `profit_loss` ou `tax`;
  filtros opcionais `basis` (`accrual`, padrão, ou `cash`), `source`
  (`ledger`, padrão, ou `invoices`; `tax` só aceita `invoices`), `categoryId`
  (só `ledger`), `partyId` (só `invoices`) e `currency`. Documentos em categoria
  com conta de ativo, passivo ou patrimônio líquido não são receita nem despesa e
  ficam fora dos totais de `invoices`, exceto no relatório `tax`.
- `GET /spaces/{spaceId}/financial-summary/detail` usa os mesmos filtros mais
  `snapshot`, `afterId` e `limit` (1 a 50) e lista as linhas que compõem os
  totais (detalhamento), por ID crescente.
- `GET /spaces/{spaceId}/financial-summary/export` exige `snapshot` e a
  capacidade `reports.export`, com páginas de até 250 linhas do mesmo escopo;
  um `snapshot` de totais anteriores a uma mudança responde 409.

Capacidades: `reports.read` em cada leitura (inclusive o detalhamento) e
`reports.export` na exportação; a fonte `invoices` exige também `invoice.read`.
Erros: 403 (capacidade ou módulo), 404 (gestão, categoria ou contato), 409
(snapshot defasado), 422 (relatório, regime, fonte, data, moeda, filtro, cursor
ou limite inválidos, ou escopo grande demais) e 429 (orçamento de leitura).

Valores são strings decimais em unidades menores, por moeda, sem conversão e
sem soma entre moedas. As fontes `ledger` (lançamentos contabilizados de
receita/despesa) e `invoices` (faturas e contas a pagar emitidas) nunca são
somadas, para não contar duas vezes uma venda faturada e recebida. Um estorno
contabilizado tem sinal oposto e já está no líquido. Quando a evidência é
incompleta o valor é omitido (`null` na linha, contado em `unavailableCount`) e
`limited` e `limitations` o declaram; `equivalence` é sempre `not_claimed`
(também onde a evidência histórica é incompleta; o status permanece Parcial).
Evidência de navegador (escrita, não resultado de execução):
[tests/e2e/general-ledger.spec.mjs](../tests/e2e/general-ledger.spec.mjs) cobre
filtros, detalhamento paginado, exportação CSV do proprietário, 403 do leitor
na exportação e descarte de respostas atrasadas.
Nas linhas de fatura/conta a pagar, `issueOn` é sempre a data de emissão e
`date` é a data de reconhecimento na base de competência; na base de caixa é a
data da baixa que completa o título quando ele fica quitado no período, ou a
data da última baixa dentro do período quando a quitação é parcial. Linhas
indisponíveis são identificadas por `evidence` diferente de `complete` (com
`unavailableReason`), nunca por `settledMinor` nulo: `settledMinor` é nulo nas
linhas de competência e nas linhas sem baixa verificada, e uma linha completa
de competência com `settledMinor` nulo está disponível. `date` recai em
`issueOn` quando não há data de reconhecimento nem de baixa conhecida. Linhas
de razão têm `issueOn` nulo. No relatório de impostos, os totais de cada direção
(vendas ou compras) só aparecem quando há evidência verificada nessa direção;
`netTaxMinor` exige ambas, e uma direção sem registros vale zero verdadeiro.

Regras: entram só títulos emitidos até `asOf` (inclusive). O saldo em aberto
é o valor original menos apenas as baixas com `paid_on` até `asOf`; o
`paid_minor` atual nunca é usado como saldo histórico (serve apenas para
provar que as baixas datadas estão completas). Faixas inclusivas por dias de
atraso na data de corte: `not_due` (0 ou menos), `days_1_30`, `days_31_60`,
`days_61_90` e `over_90`. Um título vinculado a fatura conta uma vez
(`linkedInvoiceId`). Totais são **strings decimais inteiras** em unidades
mínimas; valores por título são inteiros.

O esquema não guarda data de efeito de cancelamento ou estorno; a evidência é a
trilha de auditoria nativa (`obligation.cancelled`, gravada na mesma transação
do cancelamento) ou, no cancelamento comercial, o título cancelado, sem
pagamento nem baixas, cuja fatura vinculada está cancelada com evento
`invoice.cancelled` (com `obligation.invoice_cancelled`): é excluído quando a
data da auditoria é até o corte e continua em aberto para corte anterior, sem
ser `evidence_unavailable`. Um cancelamento nativo com exatamente um
evento, sem pagamento nem baixas, é comparado pelo dia UTC de `occurred_at`: dia
até o corte (inclusive) → `state: verified_cancelled`, saldo 0, sem faixa,
contado em `verifiedCancelledCount`; dia posterior → o título ainda estava em
aberto no corte (saldo = valor). Cancelamentos importados ou de ocorrência
(sem evento: `cancelled_without_effective_date`), com eventos duplicados
(`cancelled_without_verified_evidence`) ou com histórico de pagamento
(`settlement_history_incomplete`), e títulos cujas baixas datadas não somam o
valor pago registrado, retornam `state: evidence_unavailable`
(`unavailableReason`), com `outstandingMinor: null`, e são contados à parte em
`evidenceUnavailable`; nunca viram saldo zero. `verified_zero` só ocorre quando
as baixas provam o saldo zero. O relatório compartilha o orçamento de leitura do razão
(429 com `Retry-After`). Não há cobrança, lembrete nem lançamento.

### Controles de migração (somente leitura)

`GET /spaces/{spaceId}/migration-control-totals?cutoff=2026-03-31T00:00:00Z`
(o corte é o timestamp UTC do comparador, aceito apenas à meia-noite porque a
evidência é diária; o dia civil é inclusivo; outro horário retorna 422
`invalid_date`) retorna os
controles de destino no formato consumido pelo `ControlTotalComparator`:
`cutoff`, `scopes` (`workspaceId` como texto, `currency`, `scale` e `controls`
com `name` e `minor`), `diagnostics` (limitado a 100 itens, ordenado por moeda,
controle e motivo; `obligationIds` traz no máximo os 20 menores IDs não
verificados) e `diagnosticsTruncated`. O parâmetro opcional booleano
`includeBankClosing` (padrão `false`) acrescenta o controle independente
`bank_closing_balance` (saldo de fechamento bancário do razão, com sinal); sem ele
a resposta traz apenas recebível e pagável, mesmo havendo lançamentos bancários.
Com o parâmetro, `bank_closing_balance` é omitido em dois casos: quando o razão não
tem lançamentos bancários postados até o corte, e quando a evidência não é verificável
(moedas misturadas, escala desconhecida ou total que excede o limite exato), caso em
que um diagnóstico `unverified_control` traz o `reason`. A ausência significa
não verificado, nunca zero.
Ao comparar, entregue ao comparador
apenas `cutoff` e `scopes` (os demais campos são diagnóstico). Exige `reports.read` e
`obligations.read` da própria gestão (403 sem elas, 404 fora da gestão), usa o
orçamento de leitura (429 com `Retry-After`) e o limite de varredura (422
`ageing_scope_too_large`). Não escreve nada.

Convenção: `receivable_outstanding` e `payable_outstanding` são controles
separados, nunca compensados entre si nem somados entre moedas, ambos como
strings inteiras **não negativas** (a conta a pagar não é negada). Cada título
conta uma vez, emitido até o corte inclusive, valor original menos apenas as
baixas com `paid_on` até o corte, pela mesma classificação do ageing. Uma moeda
varrida sem títulos de uma direção retorna `"0"` verificado. Evidência não
verificada (saldo importado sem baixas datadas, histórico incompleto ou
contraditório, cancelamento sem evidência nativa verificada, escala de moeda
desconhecida) omite o controle e gera um diagnóstico `unverified_control`
com `reason`; nunca vira zero e nenhuma data é inferida. Um cancelamento nativo
verificado (um único evento de auditoria cujo dia UTC é até o corte) não é saldo
em aberto; se o dia for posterior ao corte, o título conta como em aberto. Um
título cancelado emitido após o corte não é varrido.

### Reconciliação de virada (somente leitura)

`POST /spaces/{spaceId}/cutover-reconciliation` compara totais de controle da
origem, informados de forma independente, com os totais de destino da gestão
`spaceId`. O POST só transporta os totais da origem; nada é escrito. Corpo:
`sourceWorkspaceId` (identificador da gestão de origem), `currency`, `scale`
(precisão), `cutoff` (UTC à meia-noite, `YYYY-MM-DDT00:00:00Z`; o dia civil é
inclusivo para todos os controles) e `sourceControls` (no máximo 4 itens
`{name, minor}`, `minor` em string inteira canônica não negativa, sem zeros à
esquerda nem decimais). Todos os campos são obrigatórios: pareamento, moeda,
precisão e corte nunca são deduzidos.

Os quatro controles são `receivable_outstanding`, `payable_outstanding`
(`MigrationControlTotalsService`), `ledger_debit_total` e `ledger_credit_total`
(`LedgerControlService`, dia efetivo inclusivo; o rótulo `T23:59:59Z` é
trocado pelo corte pedido, o mesmo dia). Uma única chamada do
`ControlTotalComparator` exige os quatro. A resposta traz `status` geral
(`matched`, `different` ou `unverified`, com a precedência do comparador),
`controls` (por controle: `name`, `status` `matched`/`different`/`unverified` e
`reason`), `diagnostics` (apenas `code`, `side` e `control`, sem valores
monetários, no máximo 64) e `limitations`.

Evidência ausente nunca vira zero: controle não informado, duplicado ou
indisponível no destino (saldo importado sem baixas datadas, moeda sem
obrigações varridas, total do razão indisponível) é `unverified`. Moeda
diferente da moeda funcional registrada, ou precisão diferente da registrada,
retorna 422 `incompatible_currency` / `incompatible_scale`. Outros 422:
`invalid_date`, `invalid_currency`, `invalid_scale`, `invalid_source_workspace`,
`invalid_source_controls`, `unsupported_source_control`. Exige `reports.read` e
`obligations.read` (403 sem elas, 404 fora da gestão), usa o orçamento de
leitura do razão (429 com `Retry-After`) e retorna 409 se o razão mudou durante
a leitura.

O razão é lido antes e novamente depois dos totais de recebíveis e pagáveis;
se os dois resultados diferirem, a resposta é 409 `ledger_report_changed` e
nada é comparado. Limitação residual: as leituras não compartilham uma única
transação nem uma revisão única do destino. Uma mudança que altere só os totais
de recebíveis/pagáveis, sem alterar o razão, durante a leitura não é detectada;
repita a reconciliação com o destino quiescente.

Limitações: a igualdade prova apenas os quatro controles declarados; não prova
cobertura da origem, não atesta a origem e não prova equivalência contábil. Só
a moeda funcional da gestão tem totais do razão, e a reconciliação cobre uma
moeda e um corte por chamada.

## Razão contábil por conta

`GET /spaces/{spaceId}/general-ledger?accountId=1&from=2026-01-01&through=2026-12-31`
consulta lançamentos efetivados da conta autorizada, inclusive inativa, por
data efetiva inclusiva e ID do registro contábil. A base
`posted_debit_positive` representa a escrituração atual: débito positivo,
crédito negativo. Não converte regime de caixa para competência e não
inclui compromissos, projeções ou extratos pendentes. O contrato atual é BRL
com duas casas decimais; moedas divergentes são recusadas, sem conversão
implícita. As políticas e a capacidade `reports.read` são verificadas pelo servidor.

O objeto retorna conta, moeda, precisão, período, `openingMinor`,
`closingMinor`, `pageOpeningMinor`, `rowCount`, `snapshot`, `rows` e
`nextCursor`. Valores monetários são **strings decimais inteiras** em
unidades mínimas, sem arredondamento; débitos/créditos são magnitudes não
negativas, `amountMinor` tem sinal e `runningMinor` é o saldo acumulado.
Saldo inicial soma registros anteriores a `from`; saldo final inclui
todos até `through`. A página contém até 50 registros, ordenados por
data efetiva e ID de registro; o saldo não depende do tamanho da página.
Para continuar, reenvie os mesmos filtros, `snapshot` e `afterDate`/
`afterId` de `nextCursor`. Um estado alterado retorna 409
(`ledger_report_changed`); reaplique o relatório. Não é um snapshot
histórico retido no servidor. Valores fora da faixa inteira de 64 bits
são recusados em vez de aproximados.

`GET /spaces/{spaceId}/ledger-controls?effectiveOn=2026-12-31` é um
controle aditivo, somente leitura, do razão de destino para a
conciliação independente de migração. O balancete
(`/trial-balance`) permanece inalterado. Exige `reports.read`, respeita o
isolamento do workspace e consome o `LedgerQueryBudget` (429 com
`Retry-After` quando esgotado). Convenção de sinais: somente lançamentos
efetivados; valor positivo é débito e negativo é crédito. `ledger_debit_total`
é a soma dos valores positivos e `ledger_credit_total` o valor absoluto da
soma dos negativos, calculados em consultas independentes, como textos
canônicos em unidades menores, na moeda funcional e na escala registrada
(0, 2 ou 3). Um total zero verificado é `"0"`.

Convenção de corte: `effectiveOn` é inclusivo e o `cutoff` é apenas o
rótulo do fim do dia UTC dessa data (`YYYY-MM-DDT23:59:59Z`); não converte
carimbos de data e hora de transações. O parâmetro opcional `cutoff` só é
aceito se for idêntico a esse rótulo; qualquer outro é recusado com 422
(`incompatible_cutoff`), nunca ajustado. A resposta traz `destination`
(`cutoff` e `scopes` com `workspaceId`, `currency`, `scale` e `controls`),
exatamente a forma consumida pelo `ControlTotalComparator`. Total
indisponível (estouro de 64 bits), moeda incompatível ou precisão
desconhecida omite o controle (ou o escopo) e aparece em `unavailable`:
o resultado fica não verificado, nunca zero.

`accounts` lista, ordenadas por identificador, até 50 contas por página
no mesmo corte, inclusive contas sem lançamentos (`"0"`), com
`debitMinor`, `creditMinor` e `balanceMinor` (nulos se não comprovados). O
`fingerprint` vincula a página às linhas efetivadas e contas relevantes;
`nextContinuation` é um token opaco que carrega esse vínculo. Uma
continuação obsoleta após mudança relevante do razão é recusada com 409
(`ledger_report_changed`); uma continuação malformada ou de outro workspace
ou corte é recusada com 422.

Paginação: quando `nextContinuation` não é nulo, o cliente repete a mesma
requisição, com o mesmo `effectiveOn`, enviando
`continuation=<nextContinuation>`. O cliente para quando
`nextContinuation` é nulo. Omitir `continuation` retorna novamente a
primeira página.

Limitação: totais de destino iguais, mesmo conferidos pelo
`ControlTotalComparator`, não provam cobertura da origem nem equivalência
contábil. Nenhuma escrita financeira é feita.

Resultados verificados de `ledger-controls`: 403 para um membro cujo módulo
de relatórios está desabilitado (sem `reports.read` utilizável); 404 para
quem não é membro do workspace; 409 (`ledger_report_changed`) para
continuação obsoleta; 422 para data inválida, `cutoff` incompatível ou
continuação malformada/de outro workspace ou corte; 429
(`ledger_report_busy`) quando o `LedgerQueryBudget` do workspace se esgota.

`GET /spaces/{spaceId}/audit-inconsistencies[?snapshot=<fingerprint>]` é a
auditoria somente leitura de inconsistências entre registros autoritativos.
Exige `reports.read`, respeita o isolamento do workspace e consome o
`LedgerQueryBudget` (429 com `Retry-After`). Nunca escreve, repara nem
oculta um achado. A resposta traz `checks` (uma entrada por verificação, com
`status` `checked`, `unverified` ou `unsupported` e um `reason`), `summary`
(contagem por severidade `error`, `warning` e `info`), `findings`
(até 500; `findingsTruncated` indica lista incompleta), `ledger` e o
`fingerprint` do resultado visível ao chamador. Cada achado tem `code`
estável, `severity`, `check`, `entity`, `evidence` (`amounts` como textos
decimais exatos na escala da moeda e `records` com tipo e id) e `drilldown`
(tipo, id e a capacidade exigida). Somente `checked` sem achado significa
ausência de achado: evidência truncada (`scope_too_large`), com estouro
(`money_overflow`), sem escala de moeda conhecida
(`unknown_currency_precision`), vínculo de obrigação com fatura ausente
das faturas carregadas (`dangling_invoice_link`) ou de tipos que o chamador
não pode ler (`permission_restricted`) torna a verificação `unverified`, nunca limpa.

Verificações com fonte autoritativa: `categories` (categoria pai ausente ou
em ciclo, conta ausente, lançamento com categoria ausente ou inativa),
`documents` (totais da fatura contra as linhas, alocação contra lançamento,
claim e posting bancário, claims e lançamentos órfãos, lançamento
desbalanceado ou sem postings), `settlements` (pagamento acima do total,
alocações e baixas contra o valor pago, baixa sem lançamento),
`fiscal_periods` (intervalo inválido, sobreposição, fechamento sem
`closed_at`/`cutoff`, lançamento criado após o fechamento) e `bank_lines`
(estado de conciliação, linha sem lançamento, claim ou valor divergente,
linhas duplicadas e não conciliadas). Evidência não suportada, informada
como `unsupported` e nunca como limpa: `fiscal_tax_postings`
(`no_tax_posting_policy`: o repositório não define política de tributos
contra postings), `bank_statement_balance`
(`no_persisted_statement_balance`: o `StatementBalanceDiagnostic` compara
apenas evidência fornecida na requisição; não há saldo de extrato
persistido para auditar), `member_capital` (`no_member_capital_source`) e
`annual_reserve` (`no_annual_reserve_source`): a tabela `lf_member_equity` e
o relatório de patrimônio de associados existem, mas esta auditoria não os
reconcilia com os lançamentos nem com política de reserva anual.

Achados cuja entidade principal o chamador não pode ler são omitidos, a
verificação vira `unverified` com `permission_restricted` e o `fingerprint`
não muda por registros ocultos, de modo que nem contagem nem id vazam a
existência. Com `snapshot` (o `fingerprint` anterior), mudança no resultado
visível retorna 409 (`ledger_report_changed`); `snapshot` string malformado retorna
422 (`invalid_cursor`) e um `snapshot` que não é string (por exemplo
`snapshot[]=x`) é rejeitado com 400 pelo despachante antes do serviço; 403 sem `reports.read`; 404 para quem não é membro.
O detalhamento de um lançamento usa a rota
`general-ledger/journals/{journalId}`, que revalida as permissões. A
exportação CSV do cliente (`auditInconsistenciesCsv`) lista todas as
verificações com seu status e cada achado, com valores decimais exatos.

`GET /spaces/{spaceId}/general-ledger/journals/{journalId}` revalida
as permissões de leitura e retorna o lançamento efetivado e seus lados
contábeis na gestão. Estornos permanecem separados do original, com
`reversedJournalId`; nenhum lançamento é removido ou duplicado.

#### Capital e reserva dos associados (#403)

Relatório somente leitura construído **apenas** a partir de atribuições
explícitas (`lf_member_equity`): contato do associado, ano/mês de competência,
classificação (`capital` ou `reserve`), origem (`production` ou `annual`) e a
referência de evidência de origem. Nada é inferido de descrição, data de
pagamento ou categoria contábil.

- `GET /spaces/{spaceId}/member-equity?year=2026[&contactId=]` (`reports.read`):
  totais exatos por associado e mês, em unidades menores como strings. O valor
  é o efeito a crédito no patrimônio líquido (integralização e retenção
  positivas, devolução negativa). A origem `production` tem prioridade sobre o
  complemento `annual` do mesmo associado, mês e classificação, sem contagem
  dupla (`supersededAnnualCount`, `overlapDifferenceMinor`). Lançamentos de contas
  de patrimônio líquido do ano sem atribuição, e atribuições cuja postagem,
  conta, contato, moeda ou evidência não podem ser verificados, aparecem em
  `unresolved` e `unavailable`; nunca são adivinhados, somados ou exibidos como
  zero (`amountMinor` indisponível é `null`).
- `GET /spaces/{spaceId}/member-equity/postings?year=&contactId=&month=&classification=&afterId=&limit=`
  (`reports.read` e `ledger.read`): detalhamento paginado (1 a 50) até a
  postagem, o lançamento e a evidência, com `counted` por linha.
- `GET /spaces/{spaceId}/member-equity/export` (`reports.export` e
  `ledger.read`): páginas de até 250 linhas; o cliente monta o CSV com
  `src/reportCsv.js`, que neutraliza injeção de fórmulas.

- `POST /spaces/{spaceId}/member-equity/attributions` (`reports.manage`):
  registra UMA atribuição explícita (`postingId`, `contactId`, `year`, `month`,
  `classification`, `origin`, `evidenceId`). A postagem deve ser de uma conta de
  patrimônio líquido, efetivada e na moeda do workspace; a evidência deve ser uma
  referência ativa do mesmo workspace. Uma postagem tem no máximo uma atribuição
  (409 `attribution_exists`). O razão e as linhas existentes nunca são alteradas.

Resultados: 403 sem capacidade ou módulo desabilitado; 404 para não membro,
postagem, evidência ou contato de outro workspace; 422 para ano, mês, classificação, cursor ou limite
inválidos; 429 (`ledger_report_busy`) quando o `LedgerQueryBudget` se esgota.

Diferenças intencionais em relação às referências AGPL
(`LibreCodeCoop/akaunting-reports`, `CapitalSocial` e `FrraAnnual`): sem
classificação por expressão regular de descrição, sem tabelas Akaunting e com
evidência explícita no lugar de heurísticas de prefixo ou nome de item. Os
sinais, a competência explícita e a prioridade de produção sobre o anual
seguem as referências.

`GET /spaces/{spaceId}/general-ledger/export` usa os mesmos parâmetros,
com `snapshot` obrigatório e capacidade `reports.export` em cada
página. Cada página de exportação contém até 250 registros para reduzir
as leituras repetidas; a paginação interativa continua limitada a 50.
O cliente nativo começa sem cursor, segue todos os cursores, confere
contagem, ordenação e saldos, e só então disponibiliza o CSV.
Não limita a exportação às linhas visíveis. A exportação reúne os
fragmentos CSV na memória do navegador; não é streaming para disco.
O CSV inclui linhas explícitas de abertura/fechamento e referências a
lançamentos, inclusive estornos. Importe colunas de valores como texto
em planilhas que arredondam inteiros extensos; descrições são escapadas
e neutralizadas contra fórmulas. Para grandes volumes, use paginação
da API e um consumidor incremental. Falha ou alteração durante a leitura
não gera arquivo parcial. Leitura e exportação compartilham um orçamento
por gestão: duas consultas simultâneas, até 120 reservas de início por
minuto (60 por slot), e quatro consultas simultâneas na instalação inteira.
A reserva é contabilizada antes da consulta, inclusive se o processo for
interrompido. No PostgreSQL, a confirmação da reserva é seguida de uma nova
aquisição dos bloqueios transacionais; se houver concorrência nesse intervalo,
a reserva permanece contabilizada, mas nenhuma consulta é iniciada.
O servidor retorna 429 com `ledger_report_busy` e
`Retry-After: 5` quando o orçamento está ocupado. Reenvie o mesmo
snapshot e cursor; o cliente nativo repete a página de exportação com
espera limitada e nunca baixa um arquivo incompleto. Os bloqueios não
expiram enquanto a consulta está em execução; o encerramento da conexão
(PostgreSQL/MariaDB) ou do processo (SQLite em host único) libera o slot,
sem depender do relógio de cada nó. Os arquivos de bloqueio SQLite ficam
no diretório de dados privado; não devem ser removidos enquanto houver
processos ativos. A saturação global pode causar 429 em outras gestões:
o limite não garante capacidade reservada por gestão nem um prazo máximo
de consulta. O orçamento não limita o número total de linhas.

## Evidência financeira (contrato v1)

Referências de evidência ligam um arquivo do Nextcloud Files a um
assunto explícito (`subjectType`, `subjectId`) de uma gestão. Do arquivo
são guardados apenas o ID, um identificador de versão imutável e opaco (`versionId`; veja a definição detalhada abaixo e não o reconstrua a partir de metadados do arquivo) e o SHA-256 calculado pelo servidor; nunca caminho,
nome ou bytes. Além desses valores, o registro mantém o vínculo com o
assunto (`subjectType`, `subjectId`), o tipo (`kind`, `derivativeId`) e o
ciclo de vida (`state`, revogação), criados no `link`. Rotas, relativas à base `/api` acima, sob
`/evidence/v1/spaces/{spaceId}`. Clientes com senha de aplicativo devem
enviar `OCS-APIRequest: true` em `link`, `read` e `revoke` (a proteção
CSRF permanece ativa); o `download` explícito não exige esse cabeçalho:

- `POST /evidence` (`evidence.link`): corpo `fileId`, `subjectType`,
  `subjectId`, `kind` (`original` padrão ou `derivative`) e, para
  derivados, `derivativeId` (ID da evidência original ativa do mesmo
  assunto, não um ID de arquivo). O ator precisa de acesso de leitura
  nativo tanto ao arquivo do derivado quanto ao arquivo da original; sem
  acesso à original, o `link` responde 404 `evidence_not_found`. Retorna 201 com os metadados e `status`. Se, após o commit,
  o acesso nativo ao arquivo ou o estado ativo não puder mais ser
  confirmado, o 201 traz apenas o núcleo redigido (`contractVersion`,
  `spaceId`, `evidenceId`, `state`, `status` `unavailable`, sem `fileId`,
  `versionId` nem `sha256`): o vínculo existe e não deve ser repetido.
- `POST /evidence/preview` (`evidence.link`): pré-visualização em lote, sem
  estado e somente leitura. Corpo `items`: de 1 a 50 pares explícitos
  `fileId`, `subjectType`, `subjectId` (nunca nomes de arquivo). Cada
  entrada é `ok`, `missing` (o ator não resolve o ID, qualquer que seja o
  motivo), `ambiguous` (o mesmo `fileId` aparece mais de uma vez; nenhum par
  é escolhido) ou `unavailable` (resolvido, mas sem uma versão exata
  observável). Uma entrada `ok` traz `versionId`, `sha256` e
  `expectedRevision` (`versionId:sha256`); a resposta traz
  `workspaceRevision` (escopo e papel do ator) e `summary`. Nenhum nome,
  caminho ou byte é devolvido. Sem `evidence.link`: 403; item inválido: 422.
- `POST /evidence/confirm` (`evidence.link`): corpo `workspaceRevision` e
  `items` com `expectedRevision`. Tudo é revalidado antes da primeira
  gravação (primeira etapa, tudo ou nada): `workspaceRevision` diferente retorna 409
  `evidence_stale_workspace` (também se o papel do ator mudar durante a
  verificação); `workspaceRevision` é lido do próprio corpo JSON, nunca da
  query (ausente: 422 `invalid_request`); do mesmo modo `items` de `preview` e
  `confirm` vem só do corpo JSON e deve ser um array JSON (um objeto, como
  `{"0": {...}}`, retorna 422 `invalid_evidence_reference`): ausente no corpo, mesmo presente na query,
  retorna 422 `invalid_evidence_reference` e nada é gravado (prévia e
  confirmação aceitam somente corpo JSON; requisições de formulário ou de consulta são recusadas com 422
  `invalid_evidence_reference`); arquivo ilegível ou sem a concessão
  de download vigente, 404 `file_not_found`; versão
  ou hash alterados, 409 `evidence_stale_revision`; `fileId` repetido, 422
  `evidence_ambiguous_selection`. Nesses casos nada é gravado. Cada par aceito
  passa por `link` (mesmas verificações e auditoria) e a resposta 200 traz
  `results` com `linked` ou `refused` e o código do erro por item. Uma recusa
  de `link` antes da primeira gravação do lote (arquivo trocado ou sem a
  concessão entre a pré-validação e a gravação, `evidence_stale_revision` ou
  `file_not_found`) recusa o lote inteiro com o erro tipado e nada é gravado.
  Na segunda etapa, depois da primeira gravação, cada item grava em transação
  própria: uma falha (incluindo erro inesperado, `evidence_link_failed`, ou
  versão que mudou nesse intervalo, `evidence_stale_revision`) é reportada
  apenas no item como `refused` e os vínculos anteriores permanecem; não há
  compensação. A versão aprovada compara a identidade base (sem o sufixo
  `-rN`, só de procedência) e o SHA-256 exato. Repetir a mesma confirmação
  devolve `linked` com a referência existente, sem segunda referência ativa,
  somente se ela passar de novo pela pré-validação atual: se o arquivo mudou
  depois da primeira confirmação, a repetição retorna 409
  `evidence_stale_revision` e o vínculo original continua listado. Quem perdeu
  a resposta deve listar as referências salvas (`GET /evidence`) para saber se
  a primeira requisição gravou. A verificação é repetida sob bloqueio da linha
  do espaço, então confirmações concorrentes geram uma só referência. Se o
  papel `evidence.link` ou a concessão de download se perder nesse intervalo
  antes do commit, o item é rejeitado e nada é gravado para ele: um item único
  retorna 404 `file_not_found` (perda da concessão) ou o erro de capacidade
  (perda do papel); no lote, a perda antes de qualquer gravação recusa o lote
  inteiro com o erro tipado e, depois da primeira gravação, o item aparece como
  `refused`. Só depois do commit, ou ao reaproveitar uma referência já gravada,
  a resposta traz o núcleo redigido (sem `fileId`, `versionId` nem `sha256`)
  com a referência já gravada. Em
  `fileId`, literais JSON integrais exatos (`7.0`, `7e0`) valem o inteiro
  correspondente; `7.5`, `7.00000000000000001`, `1e400` e `0.0` retornam 422
  `invalid_evidence_reference`.
- `GET /evidence?subjectType=&subjectId=[&limit=][&beforeId=]` (`evidence.read`):
  lista uma página (até 50, mais recentes primeiro) de referências do assunto
  na gestão, com `hasMore` e `nextCursor` (passe-o como `beforeId`; as páginas
  não se sobrepõem e as revogadas continuam listadas). É uma listagem barata:
  não lê nem calcula o hash do conteúdo e grava um único evento
  `evidence.read` por listagem. Os metadados armazenados (arquivo, versão e
  hash originais) só aparecem com acesso nativo ao arquivo e referência ativa,
  com `status` `unverified` (restrito a referências ativas e acessíveis); uma
  referência revogada ou um arquivo inacessível volta como núcleo redigido com
  `status` `unavailable`. A situação exata
  (`available`, alterado ou `unavailable`) vem de `GET /evidence/{evidenceId}`.
  A comparação de `subjectType` e `subjectId` diferencia maiúsculas de
  minúsculas. Ambos os filtros são obrigatórios (422); nunca retorna conteúdo.
- `GET /evidence/{evidenceId}` (`evidence.read`): metadados limitados e
  `status` `available` ou `unavailable`; nunca o conteúdo. Custo: para
  manter a garantia byte a byte, cada leitura relê o arquivo até três vezes (16 MiB cada, no máximo 48 MiB;
   com marcador de geração do backend bastam duas leituras, até 32 MiB
  no total) para recalcular o SHA-256; consumidores que listam muitas
  referências devem consultar sob demanda e evitar varreduras
  frequentes. O `download` repete a verificação sobre os bytes
  devolvidos. `subjectType`
  e `subjectId` opcionais permitem ao consumidor afirmar o próprio
  vínculo: devem ser enviados juntos (ambos não vazios) ou ambos
  omitidos; enviar só um retorna 422 `invalid_evidence_reference`. O
  mesmo vale para o download.
- `POST /evidence/{evidenceId}/revoke` (`evidence.revoke`): idempotente;
  a referência permanece registrada e passa a `unavailable`.
- `GET /evidence/{evidenceId}/download` (`evidence.read`): endpoint
  explícito; reverifica o SHA-256 exato sobre os mesmos bytes enviados.
  Serve apenas conteúdo original: uma referência `derivative` responde 409
  `evidence_unavailable` (seus metadados continuam legíveis). Por escrever
  um registro de auditoria, o download de uma sessão de navegador sem o
  cabeçalho `OCS-APIRequest: true` exige o cookie de sessão estrito
  (`SameSite=Strict`): uma navegação entre sites que só traga o cookie Lax
  é recusada antes de qualquer escrita; links do mesmo site funcionam sem
  token CSRF. Clientes de API que enviam `OCS-APIRequest: true` (por
  exemplo com Basic) não precisam desse cookie.

Depois das verificações do framework (autenticação e cookie estrito), a ação
recusa uma requisição `HEAD` à rota `download` com 405 e `Allow: GET`; um
`HEAD` nunca transfere bytes e nunca grava um evento `evidence.downloaded`.

Toda operação (exceto a revogação, abaixo) exige a capacidade vigente na
gestão (`evidence.read`: auditor, operador, gerente, dono; `evidence.link`:
operador, gerente, dono; `evidence.revoke`: gerente, dono) e, além dela,
acesso de leitura nativo do próprio usuário ao arquivo, com uma exceção: a
leitura (`read`) exige apenas a capacidade `evidence.read`; sem acesso
nativo ao arquivo ela responde HTTP 200 com os metadados reduzidos, e os
metadados completos exigem também esse acesso. `link` e `download`
exigem sempre os dois. Um ID de arquivo ou um link de compartilhamento
sozinho nunca concede acesso financeiro, e um papel na gestão sozinho
nunca concede acesso ao arquivo. Nem todo compartilhamento de leitura
equivale: um compartilhamento somente para visualização (download
desabilitado) não conta como acesso ao arquivo, e com o mesmo papel o
destinatário recebe só os metadados reduzidos e HTTP 409 no download.
A revogação exige apenas a capacidade,
para permanecer possível depois que o arquivo for apagado ou
descompartilhado; ela não revela nada sobre o arquivo.

Arquivo substituído, apagado, descompartilhado, versão ou hash
divergente e evidência revogada resultam em `unavailable`; uma
referência histórica jamais é reinterpretada como a versão nova (um novo
`link` registra a nova versão). Derivados têm `kind` próprio e nunca
substituem o original. Erros são genéricos: 401 (para clientes JSON, com a
`message` do framework; um navegador não autenticado com `Accept: text/html`
é redirecionado ao login), 412 em `link`, `read` e `revoke` quando nem o
cabeçalho `OCS-APIRequest` nem um `requesttoken` válido são enviados (o token
do navegador vai no cabeçalho HTTP `requesttoken`, como alternativa a
`OCS-APIRequest: true`; nunca no corpo JSON de `link`, cujo corpo fechado
responde 422 `invalid_request`; ao usar o cabeçalho, omita `requesttoken` da
query string e dos campos de formulário, pois o Nextcloud verifica primeiro o
token da query e um valor expirado ali retorna 412 antes do controlador; clientes
de API recebem o corpo JSON `{"message"}` do framework, não `{"error"}`; um
navegador autenticado que pede HTML recebe a página de erro HTML do framework;
se a verificação de cookie estrito falhar antes disso, o navegador pode ser
redirecionado em vez de receber 412; o download é isento de CSRF), 412
também nas quatro rotas, inclusive no download, quando o framework nega o
acesso por o app não estar habilitado para o usuário (mesmo corpo
`{"message"}` ou página HTML), 403
(`{"error":"permission_denied"}` quando a capacidade é negada pelo
controlador; quando o Nextcloud rejeita o pedido antes do controlador, por
exemplo com uma senha de aplicativo sem escopo para o LibreFinance, há duas
formas: com `Accept` que inclui `html` o 403 vem sem corpo, e com qualquer
outro `Accept` vem `{"message":"..."}`), 404
(`space_not_found`, `evidence_not_found`, `file_not_found`), 409
(`evidence_unavailable` no download) e 422. Eventos limitados em
`lf_audit`, só com identificadores e sem conteúdo: `evidence.linked`
apenas após um `link` bem-sucedido; `evidence.read` em uma leitura
bem-sucedida, inclusive a que retorna `unavailable`; `evidence.downloaded`
apenas quando o hash é verificado; `evidence.refused` em um download que
resulta em `unavailable` ou hash divergente; `evidence.revoked` apenas na
requisição que de fato muda o estado de `active` para `revoked`. Uma
revogação repetida é silenciosa, e falhas de autorização,
`evidence_not_found`, `file_not_found` e validações 422 não gravam
evento. Metadados do arquivo (`fileId`, `versionId`, `sha256`,
`subjectType`, `subjectId`, `kind`, `derivativeId`, `createdBy`,
`createdAt`) só são devolvidos no `link` e na leitura de quem também tem
acesso nativo ao arquivo e enquanto a referência está ativa. A leitura
sem acesso ao arquivo, de arquivo apagado ou descompartilhado, ou de
referência revogada, e a própria revogação, devolvem só `contractVersion`,
`spaceId`, `evidenceId`, `state` e `status`. O limite
de arquivo é 16 MiB. O `subjectId` é opaco: o consumidor responde por
sua existência. A identidade de comparação da versão é construída com a
data de modificação e o etag do nó e um componente derivado do digest do
conteúdo verificado (`-h` mais 16 hex do SHA-256) e, em armazenamento de
objetos que informa a própria geração do objeto, um componente `-g` derivado
dela. O `versionId` é opaco; a disponibilidade é decidida apenas pelo
`status` devolvido pelo servidor, nunca pela igualdade de `versionId` entre
chamadas. Internamente a comparação usa o `versionId` sem o sufixo
`-r<timestamp>`: a revisão do app Versions, quando disponível, é só
proveniência e nunca entra na comparação nem na disponibilidade. Os filtros `subjectType` e `subjectId` de leitura
e download são lidos apenas da query string, nunca de um corpo. O SHA-256 é a verificação autoritativa e o cache de
arquivos precisa estar atualizado contra o armazenamento, senão a
evidência fica `unavailable`. `fileId` deve ser um inteiro positivo em
JSON (também `7.0`, que o esquema OpenAPI trata como inteiro, desde que
a conversão seja exata; uma string como `"7"` é rejeitada com `Content-Type` JSON).
A representação publicada no contrato OpenAPI de `POST /evidence` é somente
JSON, com `fileId` inteiro positivo. Em formulário ou consulta, onde todo
valor chega como texto, o servidor tolera o decimal canônico (`7`, não
`07`). Valores de `fileId` acima de 9007199254740991 (2**53-1) devem ser
lidos das respostas com um decodificador JSON sem perdas antes de serem
armazenados ou reutilizados (um decodificador padrão, como o `JSON.parse` do
JavaScript, já arredonda o ID), mantidos como dígitos decimais exatos e
enviados como token numérico JSON, com
um serializador sem perdas (por exemplo, escritor JSON com BigInt); a
conversão por `Number` não é suportada, pois altera o ID, e uma string entre
aspas continua rejeitada, não sendo alternativa. Em sessão de navegador, o
Nextcloud distingue dois cookies same-site: a ausência do cookie lax resulta em
um redirecionamento 302 com `Location` igual à URI da requisição original
(o contrato OpenAPI não declara os resultados de middleware 302, 303 e 412;
consulte `docs/OPENAPI.md`); a ausência do cookie
strict resulta em um redirecionamento 303 para a raiz da instância em todas as ações de evidência,
inclusive o `download`: ele é isento apenas do token CSRF e exige o cookie
strict em separado, de modo que uma sessão com somente o cookie lax não
basta (a ação não é executada nem auditada); restaure os cookies e repita a
requisição. Também se aplica o redirecionamento de login para
sessão encerrada. Essas verificações não se aplicam
a um navegador autenticado que usa o fluxo documentado com o cabeçalho
`OCS-APIRequest: true`: nesse fluxo a ausência de um cookie same-site não
indica que a ação foi ignorada. Somente quando o redirecionamento descrito é
recebido, a ação não foi executada; então atualize o cookie e repita a
requisição original (um redirecionamento automático pode transformar o
POST de `link` ou `revoke` em GET). Um redirecionamento ao login ou à raiz
da instância, ou um POST de `link`/`revoke` reescrito como GET, não é um
sucesso: a página de destino não prova que a ação foi executada. Já um 302
para a mesma URL do `download` (cookie lax ausente) que, seguido com os novos
cookies, responde 200 com o arquivo é um sucesso e não deve ser repetido (uma
nova tentativa gravaria um segundo evento `evidence.downloaded`). Do mesmo
modo, um POST de `link` ou `revoke` preservado no redirecionamento seguido que
responde com uma resposta de sucesso de evidência, inclusive um 201 reduzido
(redacted) do `link`, está concluído e não deve ser repetido (repetir criaria
uma segunda referência); a repetição vale apenas se o redirecionamento não foi
seguido ou se o POST foi reescrito como GET. Se a mesma sessão e o mesmo
`requesttoken` continuam válidos (redirecionamento por cookie strict
ausente), restaure os cookies lax e strict e repita apenas a requisição
original. Se o redirecionamento levar a um novo login, a sessão é outra e o
`requesttoken` antigo não vale mais (a repetição pode falhar com 412):
reconstrua a requisição de `link`, `revoke` ou `read` com o `requesttoken` da
nova sessão (o `download` não usa token),
ou use o fluxo documentado com `OCS-APIRequest: true`. O `requesttoken` de
navegador vai somente no cabeçalho, sem repeti-lo na query nem no formulário.
Limite de recursos: um literal JSON de `fileId` com mais de 100000
dígitos na parte inteira, ou cuja parte fracionária, depois de removidos os
zeros finais, tenha mais de 100000 dígitos, ou com expoente de magnitude
acima de 100000, retorna 422 antes da normalização; uma parte fracionária
só de zeros finais (mesmo com mais de 100000 zeros escritos) é removida
antes da verificação e chega à mesma busca do inteiro simples. Abaixo disso,
as grafias equivalentes do mesmo inteiro (até 2**63-1) recebem a mesma
validação. Um membro `spaceId` no corpo JSON do `link` é tolerado e
ignorado por compatibilidade (o workspace da URL sempre prevalece); os
demais membros não declarados são rejeitados. Em
formulário ou consulta há leniência não publicada, fora do contrato OpenAPI, e clientes
gerados não devem depender dela; booleano, decimal ou texto como `7abc`
retorna 422. `subjectType`, `subjectId` e `derivativeId` seguem o token
limitado de 1 a 96 caracteres (`^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$`),
também no esquema OpenAPI. `link` e `revoke` gravam estado e auditoria na mesma transação; uma
revogação concorrente perdida não grava um segundo evento.

## Perfil cadastral de clientes e fornecedores (v1)

As rotas existentes GET/POST /spaces/{spaceId}/contacts e PUT
/spaces/{spaceId}/contacts/{contactId} mantêm os campos anteriores e
passam a retornar profile e a aceitar esse objeto opcional nas escritas, com os campos
contactPerson (160 caracteres), phone (60), website (255, HTTP/HTTPS),
billingAddress e shippingAddress. Cada endereço tem line1 e line2
(255 cada), city e region (120 cada), postalCode (32) e country
(código ISO 3166-1 alpha-2 em maiúsculas da lista já usada pelo sistema).
O endereço de cobrança não é copiado para o endereço de entrega.
A resposta sempre contém o objeto profile, com os objetos billingAddress
e shippingAddress. Seus campos escalares são string ou null; em contatos
antigos, os campos escalares ainda não preenchidos são null.
Na atualização, omitir profile ou um campo preserva o valor anterior;
null ou string vazia limpa um campo, null no endereço limpa somente
aquele endereço. Campos desconhecidos, tipo incorreto, caracteres de
controle e país não reconhecido retornam invalid_contact_profile (422).
Nenhuma jurisdição, identificação fiscal ou relação de identidade é
inferida dos endereços. Mesmo nome pode identificar registros distintos.
A referência estável continua sendo contactId; o arquivamento mantém
dados e vínculos. Faturas emitidas e lançamentos não são modificados.

## Sugestões de conciliação bancária

GET /spaces/{spaceId}/transactions/{transactionId}/reconciliation-candidates?windowDays=3&afterId=0
é uma consulta de revisão, sem criação de registros, lançamentos ou vínculos.
Requer as capacidades de conciliação, leitura e postagem do razão e uso da
conta bancária ativa. A conta, a moeda, o valor com sinal e a data são
obtidos exclusivamente do extrato pendente autorizado. A janela é inclusiva,
de zero a trinta dias para cada lado da data do extrato (padrão três).
A referência externa é devolvida como evidência, mas o identificador
idempotente do lançamento não equivale a uma referência de origem bancária:
sourceReferenceComparison é unavailable, sem associação inferida.

Os candidatos usam o mesmo espaço, conta, moeda e valor exato, com
lançamento efetivado dentro da janela. São excluídos estornos, originais
estornados, registros já conciliados e journals reivindicados pelo módulo
bancário. Vínculos independentes de outros módulos não são tratados como
conciliação. O resultado distingue unique, ambiguous, no_candidate e
incomplete_lookup. candidateStatus descreve a classificação do conjunto
filtrado, mesmo se uma página final contiver apenas um candidato;
nextAfterId permite continuar, com os mesmos parâmetros, em ordem de ID
e até 50 registros por página. Uma leitura não constitui reserva de
candidato: as condições podem mudar, e a confirmação continua exigindo
POST /transactions/{transactionId}/match, que revalida conta, valor,
estado, autorização e reivindicação em transação. A revisão manual permanece
disponível. A ausência de sugestões não prova que o dinheiro ainda não foi
lançado: a tela pede que a pessoa decida, e só então usa a operação abaixo.

### Lançar uma linha do extrato e conciliá-la

POST /spaces/{spaceId}/transactions/{transactionId}/record registra o dinheiro
de um item pendente do extrato que ainda não está no razão e concilia o item
com o novo lançamento. As duas coisas acontecem na mesma transação: se uma for
recusada, nada fica gravado. Conta, data e valor vêm sempre do extrato e não
são aceitos no pedido. Exige bank.reconcile e ledger.post.

- `kind`: `entry` (receita ou despesa, conforme o sinal), `transfer` (entre
  contas próprias) ou `payment` (baixa total ou parcial de uma conta em aberto).
- `operationKey`: chave idempotente de 12 a 55 caracteres. Repetir o mesmo
  pedido devolve o lançamento já gravado, com `replayed: true`.
- `categoryId`: categoria de um `entry`, do sentido do dinheiro; ela define a conta,
  inclusive de ativo, passivo ou patrimônio líquido (capital, adiantamento).
- `counterAccountId`: conta de receita ou despesa (`entry` sem categoria e
  `payment`, que também aceita a conta da categoria da fatura) ou a outra conta bancária (`transfer`).
- `obligationId`: conta a pagar ou a receber de um `payment`. A de uma fatura
  segue as regras de pagamento de faturas, inclusive as de retenções.
- `description`: texto de `entry` ou `transfer`; vazio mantém o do extrato.
- `separateMoney`: `true` depois que a pessoa confirma que não é o outro lado de
  uma transferência já lançada (veja transfer_already_recorded).

A resposta 201 é `{id, status:"matched", journalId, replayed, otherSideId}`. Respostas 409:
bank_transaction_matched (outra pessoa conferiu antes), transfer_already_recorded
(o extrato de outra conta própria já lançou uma transferência deste valor para
esta conta em datas próximas; vale para todos os `kind`),
amount_exceeds_balance e invoice_overpayment (o extrato tem mais que o saldo em
aberto), invoice_tax_allocation_required (a fatura exige informar as retenções)
e fiscal_period_closed.
### Os dois extratos de uma transferência entre contas próprias

Uma transferência é um só lançamento e aparece nos dois extratos. Cada linha é
conciliada com esse mesmo lançamento: a reivindicação bancária vale para a
partida de uma conta, então a mesma partida nunca é conciliada duas vezes.
Ao conciliar uma das linhas (match ou record), a outra é conciliada
junto quando não há dúvida: existe uma única linha pendente na outra conta com
o valor da partida e data até 5 dias distante, e este é o único lançamento
que serve para ela. `otherSideId` traz o id dessa linha, ou null. Quando há mais
de uma possibilidade, quando alguém já desfez essa mesma conciliação, ou quando o outro extrato chega depois, a linha fica
pendente e o lançamento aparece entre os candidatos dela. Desfazer a conciliação
de um lado (release-match) mantém a do outro. O lote
(reconciliation-matches/batch) concilia só os pares revisados.

### Desfazer uma conciliação incorreta

POST /spaces/{spaceId}/transactions/{transactionId}/release-match com
`{"reason":"...","expectedJournalId":N}` libera somente a reivindicação (`lf_journal_claims`) do
movimento bancário escolhido e devolve o item do extrato a `pending`, sem
alterar lançamentos, partidas ou saldos. Exige bank.reconcile e ledger.post
(403 sem elas) e um motivo obrigatório de até 500 caracteres
(invalid_release_reason, 422). `expectedJournalId` é o lançamento que o
operador confirmou como conciliação atual; sem ele a resposta é 422
(expected_journal_required). Respostas 409: not_matched (item pendente, já
liberado ou conciliado hoje com outro lançamento que não o confirmado, por
exemplo após liberar e reconciliar de novo; uma repetição ou liberação concorrente não grava um segundo registro
de auditoria), fiscal_period_closed (período do lançamento fechado) e
journal_claim_owner_mismatch (a reivindicação pertence a outro módulo ou
referência). A resposta 200 é `{id, status:"pending", releasedJournalId,
claimId}`. Depois da liberação, o fluxo normal de candidatos e de
`/match` pode conciliar o item com o lançamento correto. O histórico fica em
`lfb_match_releases`, somente de acréscimo.

### Confirmação em lote de pares revisados

POST /spaces/{spaceId}/reconciliation-matches/batch com
`{"pairs":[{"transactionId":1,"journalId":2}],"windowDays":3}` confirma pares
transação/lançamento explicitamente revisados. Exige bank.reconcile e
ledger.post (sem elas, 403 para todo o pedido). Limites: de 1 a 25 pares
(reconciliation_batch_too_large e invalid_reconciliation_batch, 422),
inteiros positivos estritos, sem transação ou lançamento repetidos
(duplicate_reconciliation_pair, 422) e windowDays de 0 a 30 (padrão 3).

Os pares são ordenados por transactionId e journalId, a ordem de bloqueio
determinística, e cada um é executado em sua própria transação pelo caminho
autoritativo BankingService::match, que revalida escopo, conta, valor com
sinal, moeda, período, estorno e reivindicação. Antes disso, a classificação
unique é revalidada com a mesma janela. A resposta 200 traz contractVersion,
windowDays, summary e results, com um resultado estável por par e na ordem
processada: matched, already_matched_by_this_request, stale, ambiguous,
no_candidate, wrong_account, wrong_currency, wrong_amount (inclui sinal
oposto), foreign_workspace, reversed, closed_period, denied e
competing_claim, unknown_commit e not_attempted.

Política de falha: um par rejeitado permanece inalterado e os demais podem
ser concluídos. Se a confirmação (COMMIT) de um par for interrompida, o
resultado é desconhecido: esse par retorna unknown_commit (pode já ter sido
aplicado), o processamento para e os pares restantes retornam not_attempted
(nunca tentados). Ambos são contados em summary.unverified, fora de matched e
de failed; o cliente deve reconsultar o estado antes de repetir. Uma repetição
exata (mesma transação conciliada com o mesmo
lançamento, reivindicação feita pelo mesmo usuário) retorna
already_matched_by_this_request sem nova reivindicação nem nova auditoria. Uma
conciliação de outro operador, ou com outro lançamento, é competing_claim e
nunca sucesso. O lote não lança, não paga, não concilia automaticamente e
nunca libera uma reivindicação existente. O caminho de conciliação individual
permanece inalterado. Sem migração: a idempotência decorre do estado
matched e da reivindicação existentes.

Mapeamento de denied: perda de permissão antes do pedido recusa o lote inteiro
(403/404) sem alterar linhas; permission_denied, module_disabled e
authentication_required lançados por par viram o resultado denied desse par e
os demais pares seguem (coberto por teste unitário, pois não é reproduzível
por HTTP no meio de um lote). Evidência de concorrência: cada par roda em
transação própria e a restrição única de reivindicação do razão garante que
só um lote vence; o outro recebe competing_claim (ou stale, se o commit do
vencedor ocorrer antes da revalidação do perdedor). Os testes instalados
enviam dois lotes simultâneos de operadores distintos para o mesmo lançamento
(TestHarness::parallel) e afirmam exatamente um matched, o outro como
competing_claim ou stale (nunca sucesso) e uma única reivindicação; também cobrem a intercalação sequencial (outro
operador reivindica primeiro, e a repetição de outro operador).


## Movimentações financeiras
`GET /spaces/{spaceId}/activity` aceita `from` e `through` como limites inclusivos opcionais em datas ISO gregorianas. A data filtrada é a data efetiva do lançamento, o vencimento do compromisso ou a data do extrato, conforme a origem de cada movimentação. Os limites são combinados com os filtros existentes antes da paginação; mantenha os mesmos filtros ao utilizar `nextCursor`. O filtro não altera os valores nem transforma compromissos ou evidências em lançamentos realizados.

### Filtro e colunas por campo personalizado

`GET /spaces/{spaceId}/activity` e `GET /spaces/{spaceId}/invoices` aceitam até cinco `customField[]=<fieldId>:<valor>` (combinados com E e com os demais filtros, antes da paginação; mantenha-os ao usar `nextCursor` ou `afterId`). O valor é `__any__` (o campo tem valor), `__none__` (não tem) ou um valor exato do tipo do campo: `true`/`false` para sim ou não, uma opção para seleção, o identificador para contato, o texto, número ou data como gravado. Em Movimentações valem só campos de lançamento (`journal`), e um filtro que não seja `__none__` deixa de fora compromissos e extratos, que não têm esses campos; em Documentos valem os campos do tipo filtrado (`invoice` ou `bill`, os dois sem `kind`). Campo desconhecido, inativo, de outro espaço ou de outra entidade, ou valor inválido, responde 422 (`invalid_activity_filter` ou `invalid_invoice_filter`). Cada item da atividade traz `customFields` (vazio fora de lançamentos) e cada documento `custom_fields`, por identificador do campo, para as colunas opcionais das listas. Nas telas o filtro fica na URL como `fields=<fieldId>:<valor codificado>,...`.

`PUT /spaces/{spaceId}/custom-fields/{entityKind}/values/{entityId}` com `{"values":{"<fieldId>":valor}}` grava valores de campos de módulo (ver "Module fields" em docs/MODULES.md) ao lado de um registro já existente, sem mudar valores nem lançamentos; `null` limpa. Exige `custom_fields.submit` e a capacidade que altera o registro (`ledger.post` para lançamento, `invoice.manage` para documentos e seus itens, `contacts.manage`, `items.manage`, `companies.manage`). Campo de espaço ou inexistente: 404 `custom_field_not_found`; registro inexistente: 404 `custom_field_entity_not_found`; campo de saída em entrada (ou o contrário): 422 `custom_field_not_applicable`. Campos de módulo não podem ser alterados por `PUT /custom-fields/{entityKind}/{fieldId}`: 409 `module_field_locked`.

## Previsão de recorrência
`GET /spaces/{spaceId}/obligations/{obligationId}/recurrence-preview?count=2&stepMonths=1&endOfMonth=clamp` prevê os próximos vencimentos de uma obrigação autônoma aberta e não paga. Os parâmetros são obrigatórios: count de 1 a 24, stepMonths de 1 a 12 e endOfMonth igual a clamp (ajustar para o último dia do mês) ou reject (rejeitar o dia indisponível). A previsão usa as datas originais de emissão e vencimento como âncoras, não cria títulos, não realiza lançamentos e não altera a obrigação consultada. Repetir a consulta com os mesmos dados retorna a mesma previsão. Entradas inválidas e modelos inelegíveis retornam 422; usuários sem acesso recebem 404.

## Geração de recorrência
**Regras de repetição (0.18.75).** Prévia, aprovação e revisão aceitam, além da forma mensal acima, uma regra no formato do RRULE (RFC 5545): `frequency` (`daily`, `weekly`, `monthly` ou `yearly`), `interval` (a cada N: até 366 dias, 52 semanas, 12 meses ou 10 anos), `limitBy` (`count` com `count` de 1 a 999, `until` com `untilOn` = última data possível, ou `never`), `endOfMonth` e `leadDays` (criar o título de 0 a 365 dias antes da data de emissão). Sem nenhum desses campos vale a forma antiga (mensal, `count` de 1 a 24). A prévia lista só datas posteriores a hoje (data de negócio do espaço), cada uma com `index`, `issuedOn`, `dueOn` e `generateOn`, até um horizonte de 760 dias depois de hoje (ou do início, se futuro); `complete=false` indica que a regra continua depois do horizonte, e o job grava as datas seguintes à medida que o tempo passa (`scheduledThrough` no modelo). Cada modelo traz `rule` (com `rrule`). Ocorrências que não puderem ser criadas ficam `blocked` e geram uma notificação nativa do Nextcloud para quem aprovou, quem criou e o dono do espaço, uma vez por ocorrência.

**Prévia, geração e pagamento são três etapas distintas.** A prévia (`recurrence-preview`) apenas calcula datas e não grava nada. Ativar a geração grava um modelo durável e as ocorrências futuras aprovadas como `pending`; ainda não existe nenhuma obrigação. A geração, feita pelo job nativo do Nextcloud, cria uma obrigação autônoma aberta e não paga na data de emissão de cada ocorrência. O pagamento continua sendo uma operação separada e explícita (liquidação, pagamento em caixa ou vínculo com lançamento existente): nenhuma etapa da recorrência liquida, lança no razão, gera instrução bancária, copia pagamento, chave de operação externa ou autorização fiscal.

| Rota | Capacidade | Efeito |
| --- | --- | --- |
| `GET /spaces/{spaceId}/recurrence-templates?sourceObligationId=&beforeId=` | `obligations.read` | Modelos (50 por página, mais recentes primeiro; `nextBeforeId` é o cursor da próxima página e `sourceObligationId` filtra pela obrigação de origem, sem depender da posição na lista) com contagem de ocorrências `pending`, `created`, `blocked` e `cancelled`, versão, estado, pausa, parada e progresso da última execução |
| `POST /spaces/{spaceId}/obligations/{obligationId}/recurrence-templates` | `obligations.manage` | Ativa a geração. Corpo: `count`, `stepMonths`, `endOfMonth`, `approvedIssuedOn` (as datas de emissão exatamente como previstas, em ordem) e `approvedAmountMinor`. Qualquer divergência com a prévia atual retorna 409 `preview_changed`; um modelo vivo para a mesma origem retorna 409 `recurrence_already_enabled`; sem nenhuma data futura retorna 422 `recurrence_not_future`. Somente datas posteriores à data atual (UTC) viram ocorrências |
| `POST /spaces/{spaceId}/recurrence-templates/{templateId}/revisions` | `obligations.manage` | Nova versão do modelo (mesmo corpo). Somente ocorrências `pending` ou `blocked` são substituídas (`cancelled`); obrigações já criadas e suas ocorrências ficam intactas e datas até a última criada não são recriadas |
| `POST .../recurrence-templates/{templateId}/pause` e `/resume` | `obligations.manage` | Pausa sem apagar nada; retomar reativa a geração e devolve ocorrências `blocked` da versão atual para `pending`. Modelo interrompido retorna 409 `recurrence_stopped` |
| `POST .../recurrence-templates/{templateId}/stop` | `obligations.cancel` | Interrompe definitivamente: cancela as ocorrências pendentes ou bloqueadas, registra `stopOn` e **nunca apaga** obrigações existentes. Repetir é seguro |
| `GET .../recurrence-templates/{templateId}/occurrences?afterId=` | `obligations.read` | Ocorrências (50 por página) com índice, versão, datas, estado, `obligationId` quando criada e `blockedReason` quando bloqueada |

Identidade da ocorrência: chave única `(template, versão, índice)` e também `(template, versão, data de emissão)`; a obrigação gerada recebe a referência determinística `LF-REC-{modelo}-V{versão}-{índice}`. O job (`GenerateRecurringObligationsJob`, `TimedJob` de 15 minutos, sem execução paralela, registrado pela migração `Version003000Date20261208123132` na instalação e na atualização) processa lotes de até 50 ocorrências com data de emissão menor ou igual a hoje, mais antigas primeiro, em no máximo 10 lotes por execução; execuções perdidas são compensadas na seguinte. A reivindicação condicional da linha (`status = pending`) torna idempotentes repetições, tentativas e trabalhadores concorrentes. Cada ocorrência atua como o último usuário que aprovou, alterou ou retomou o modelo e revalida moeda, existência da origem, período do modelo, escopo e a capacidade atual (via `ObligationService::create`). Se o usuário perdeu o acesso ou algo deixou de ser elegível, a ocorrência fica `blocked` com o motivo (`space_not_found`, `permission_denied`, `obligation_currency_mismatch`, `reference_conflict`, `actor_unavailable`…) e nenhuma obrigação é criada; `resume` por um usuário autorizado tenta de novo.

#### Faturas e compras recorrentes (#418)

Modelos aprovados geram **somente rascunhos** de fatura (`invoice`) ou compra (`bill`); nada é emitido, lançado, alocado ou pago. Todas as rotas ficam em `/api/spaces/{spaceId}/invoice-recurring-templates` e exigem o módulo de faturamento.

| Rota | Capacidade | Contrato |
|---|---|---|
| `GET .../invoice-recurring-templates?afterId=` | `invoice.read` | Modelos (50 por página) com linhas, agenda, estado (`active`, `paused`, `stopped`), aprovador, hora de aprovação e ocorrências |
| `POST .../invoice-recurring-templates/preview` | `invoice.read` | Prévia somente leitura: datas de emissão e vencimento e valores exatos (base, imposto, retenção, total) de cada ocorrência, calculados na data da ocorrência pelo mesmo cálculo de impostos do rascunho. Não grava nada |
| `POST .../invoice-recurring-templates` | `invoice.manage` | Aprova exatamente a prévia revisada (`approvedIssueOn`, `approvedTotalsMinor`); divergência retorna 409 `preview_changed`. `requestKey` (8 a 64 caracteres) torna a repetição idempotente e devolve o modelo já gravado |
| `POST .../invoice-recurring-templates/{templateId}/pause`, `/resume`, `/stop` | `invoice.manage` | Pausar, retomar e interromper; repetir é seguro e um modelo interrompido retorna 409 `recurrence_stopped`. Retomar torna quem retoma o novo aprovador e devolve ocorrências `blocked` para `pending`; interromper cancela as ocorrências abertas e mantém os rascunhos já gerados |

Faturas e compras recorrentes aceitam a mesma regra (`frequency`, `interval`, `limitBy`, `untilOn`, `leadDays`); aqui a contagem inclui a data inicial `startOn`. Com `leadDays` o rascunho é criado antes da data de emissão. `autoIssue=true` (desligado por padrão) emite cada rascunho automaticamente na sua data de emissão, com a permissão atual de quem aprovou; se a emissão falhar, o rascunho permanece, a ocorrência registra `autoIssueState=failed` e `issueError`, e uma notificação é enviada. Um rascunho já emitido, cancelado ou removido por alguém é deixado como está (`skipped`); um rascunho editado depois de gerado não é emitido automaticamente (`issueError=draft_changed`), fica para alguém revisar e emitir. Retomar o modelo tenta de novo as outras emissões que falharam e a extensão da janela que falhou (`extendError`). Com início no passado, `autoIssue` é recusado (`auto_issue_past_start`) e regras longas ou sem fim também (`recurrence_start_in_past`): só a forma curta (até 24 datas) recupera datas perdidas. Com `endOfMonth=reject`, todas as datas da regra são conferidas na prévia, inclusive as além da janela (`recurrence_day_unavailable`).

Parâmetros da agenda: `startOn` (primeira emissão), `count` (1 a 24), `stepMonths` (1 a 12), `endOfMonth` (`clamp` usa o último dia de meses mais curtos sem deriva, inclusive 29 de fevereiro em anos bissextos; `reject` recusa a agenda com `recurrence_day_unavailable`), `dueDays` (0 a 365) e `numberPrefix`. As datas vêm de `RecurrenceSchedule::dates`, o mesmo contrato das obrigações recorrentes.

Identidade da ocorrência: chave única `(template_id, occurrence_index)` em `lfi_rec_occurrences` e identidade de origem `librefinance.recurrence` / `template-{id}` / `invoice|bill` / `occurrence-{índice}` registrada por `OriginIdentityService`; o rascunho recebe o número determinístico `{prefixo}-{modelo}-{índice}`. O job `GenerateRecurringCommercialDocumentsJob` (`TimedJob` de 15 minutos, sem execução paralela, registrado pela migração `Version004300Date20261213043705` e na aprovação) processa até 50 ocorrências vencidas por lote, no máximo 10 lotes por execução. Cada ocorrência é reivindicada de forma condicional (`pending` → `claimed`; uma reivindicação abandonada há mais de 10 minutos é retomada), de modo que repetições e trabalhadores concorrentes não duplicam rascunhos. Atua como o aprovador atual e revalida capacidade `invoice.manage`, moeda, parte ativa e impostos aplicáveis (o total recalculado deve ser igual ao aprovado). Se algo falhar, a ocorrência fica `blocked` com código estável (`permission_denied`, `space_not_found`, `approver_unavailable`, `currency_mismatch`, `amount_changed`, `invoice_number_conflict`, `contact_not_found`, `tax_rule_not_found`…) e nenhum rascunho é criado. Um conflito de número com documento alheio bloqueia; só um rascunho idêntico sem nenhuma identidade (resto de uma tentativa interrompida) é adotado em vez de duplicado.

`GET /spaces/{spaceId}/invoices` aceita `issueFrom` e `issueThrough` como limites inclusivos opcionais em datas ISO gregorianas (`YYYY-MM-DD`). O filtro restringe a data de emissão (`issue_on`) antes da paginação e é combinado com kind, status e cursor. Datas inválidas ou intervalo invertido retornam o erro `invalid_invoice_period` (422).

#### Draft correction and removal

Both operations require the `invoice.manage` capability in the workspace, only apply to documents in `draft` status, and carry the revision the client displayed (`expectedVersion`, the `version` returned by `GET /spaces/{spaceId}/invoices/{invoiceId}`).

- `PUT /spaces/{spaceId}/invoices/{invoiceId}` accepts `expectedVersion`, `contactId`, `issueOn`, `dueOn`, `country`, optional `region`, `lines` and optional `customFields`, validated exactly as on creation (party, dates, currency, lines, tax snapshots). The totals are recomputed from the validated lines. The number, kind and ID never change. The response contains the new `version`. A stale revision returns `invoice_concurrent_change` (409) and invalid data returns 422, both before any write. An audit entry `invoice.draft_updated` is recorded.
- `DELETE /spaces/{spaceId}/invoices/{invoiceId}?expectedVersion=N` removes the draft from the active worklist. Nothing is physically deleted: the row becomes an audited tombstone (`status` `removed`, audit `invoice.draft_removed`) that keeps its ID, number (which stays reserved), lines and history, and is still readable by ID. Removed documents are excluded from `GET /spaces/{spaceId}/invoices` (including `status=draft` and `status=attention`) and can no longer be edited, issued or removed. Archived documents (history of documents deleted in the source system, imported with `status` `archived`) are listed only with `status=archived`, never with live documents or under `status=attention`; their detail reports `remaining_minor` 0, no obligation and `sourceEvidence.deletedAt` (present only on archived history, so live evidence keeps its shape). They are read-only: edit, issue, remove, cancel and allocation are refused by status, and a category change or a historical payment group is refused with `invoice_archived` (409). Obligation, allocation, journal-claim or settlement evidence blocks removal with `invoice_has_dependents` (409).
- Issued, partially paid, paid or removed documents are refused with `invoice_not_draft` (409); an unknown actor or workspace follows the usual authorization errors.
- Draft lines (`POST` and `PUT`) use one of two exclusive shapes. A legacy line sends only `taxRuleId` (single rule or `null`) and its payload and stored rule are unchanged. A component line sends exact integer minor-unit `discountMinor` (0 to the line gross) and an ordered, duplicate-free `taxRuleIds` list of up to 10 tax and withholding rules, never `taxRuleId`. The server alone calculates and persists `tax_snapshot` (`grossMinor`, `discountMinor`, `rules` and each component's `kind`, `code`, `rateBps`, `inclusive`, `taxableBaseMinor` and `amountMinor`) and the line `base_minor`, `tax_minor`, `withheld_minor` and `total_minor`; the native editor only displays them and performs no tax arithmetic. Reloading a component draft returns every rule in stored order and the discount, so saving it again loses nothing. Rejections are 422 with `invalid_discount` (negative or above gross), `invalid_tax_rule`, `unsupported_tax_combination`, `tax_jurisdiction_mismatch`, `tax_rule_not_effective` or `invalid_invoice_lines`; a missing rule ID returns 404 `tax_rule_not_found`; read-only roles and other workspaces are denied (403/404) and nothing is written. Percentage discounts, fiscal issuance and postings are not part of this contract.
- `POST /spaces/{spaceId}/invoices/{invoiceId}/issue` accepts an optional `expectedVersion`. When supplied, it must equal the draft's current revision (the one the approver reviewed); otherwise `invoice_concurrent_change` (409) is returned and nothing is written. A document that is not a draft when the request starts (removed or otherwise no longer a draft) returns `invoice_not_draft` (409); the status is checked before the revision, so a stale `expectedVersion` does not change that. A removal or edit committed during the request, after the read and before the conditional update, returns `invoice_concurrent_change` (409) and nothing is written. Clients should reload on `invoice_concurrent_change` and retry only if the document is still a draft and the new revision has been reviewed, and stop on `invoice_not_draft`. Issuing creates the obligation once and posts no journal entry. A database lock timeout or deadlock against a competing writer (including PostgreSQL SQLSTATE `55P03`) is reported after rollback as `invoice_concurrent_change`. Omitting it keeps the previous behavior. The detail read (`GET .../invoices/{invoiceId}`) re-checks the header revision after reading lines and custom fields, so it never mixes revisions; if the document keeps changing it returns `invoice_concurrent_change` (409).
- An issue and an edit or removal of the same draft are serialized by one compare-and-swap on status and version: exactly one can leave the observed revision, so no obligation is duplicated or orphaned and the ledger is not written before issuance.

#### Commercial cancellation of an issued unpaid document

`POST /spaces/{spaceId}/invoices/{invoiceId}/cancel` with `expectedVersion` (required, the `version` last read from the detail) and `reason` (required, 1 to 500 characters after trimming, valid UTF-8, no control characters) cancels an issued invoice or bill and its linked obligation. It requires the `invoice.manage` capability and is a **commercial** cancellation only: no refund, reversal, physical deletion, journal entry or fiscal transmission happens, and no payment journal is written. When the workspace uses accrual posting (below) and the document was recognized at the issue, that recognition is reversed.

`GET /spaces/{spaceId}/invoices/{invoiceId}` (capability `invoice.read`) also returns the read-only `sourceEvidence` (#435): `null` for a document that was not imported, otherwise `{number, notes, orderReference, status, reference}` with the original document number, notes and source-verified order reference exactly as the source supplied them (`number`, `notes` and `orderReference` are `null` for legacy imports). It is evidence only: the native `invoice.number`, totals, dates, `remaining_minor` and statuses are unchanged, no posting is created, and clients must render the values as escaped text. The neutral/normalized import accepts the optional `sourceNumber`, `notes` and `orderReference` (neutral fields `source_number`, `notes`, `order_reference` + `order_reference_verified`) on bills and sales invoices; `FinanceApi::importBill` and `importSalesInvoice` take an optional trailing `sourceEvidence` array (`number`, `notes`, `orderReference`) and reject invalid text with `invalid_source_evidence` (422). A replay with different evidence is a conflict (409) and writes nothing.

The same detail returns the optional read-only `historicalPayments` (#401): `null` unless a proven group exists, otherwise `{source: 'historical', live: false, totalMinor, payments: [{sourceId, bookingDate, direction, amountMinor, currency, scale, accountId}]}` ordered by date. It is dated **source history**, not a live payment: it never changes `paid_minor`, `remaining_minor`, allocations, obligations or any ledger balance, and no re-pay action is offered for it. Rows live in `lfi_hist_payments` (migration `Version005400Date20261215170000`; unique `(space_id, source_tx_id)`). A group is shown only when, on every read, its exact sum equals the immutable `lfi_bill_origins.source_paid_minor`, every direction matches the kind (bill `out`, invoice `in`), currency and scale are uniform and each source transaction is unique. `InvoiceService::recordHistoricalPayments` persists a group (reasons `historical_payment_*`: `incomplete`, `sum_mismatch`, `direction_mismatch`, `currency_mismatch`, `multiply_claimed`, `conflict`, `origin_missing`, `account_unknown`, `invalid`); no route and no neutral-bundle adapter calls it yet.

#### Accrual posting of invoices and bills

By default revenue and expense enter the ledger when the money moves. A workspace may choose a start date from which each sale or bill is recognized on its **issue date**, and its payments clear a receivable or payable account instead:

- `GET /spaces/{spaceId}/accruals/settings` (`accounts.read`) returns `enabled`, `startOn`, the accounts, `version` and how many documents are `pending`.
- `PUT /spaces/{spaceId}/accruals/settings` (`accounts.manage`) takes `startOn`, `receivableAccountId` (asset), `payableAccountId` (liability), the optional `salesTaxAccountId` (liability), `withheldAssetAccountId` (asset) and `withheldDebtAccountId` (liability), the optional `openingAccountId` (equity), and `expectedVersion`. The accounts are active leaves that are not bank accounts. `startOn` cannot change after a document was posted (409 `accrual_start_in_use`).
- With `openingAccountId`, documents issued before `startOn` that still had an amount open the day before wait to be posted too. Each one gets a journal dated that day, for the amount open at that time, between the receivable or payable and this account, without revenue or expense. Later payments clear it, and a cancellation takes it out against the same account. Without it, older documents stay on the cash basis. In the document detail, `accrual.opening` tells them apart.
- `DELETE /spaces/{spaceId}/accruals/settings` goes back to the default while nothing was posted.
- `GET /spaces/{spaceId}/accruals/pending?afterId=` (`accounts.read` and `invoice.read`) lists the documents that the ledger does not reflect yet, with a `reason` such as `category_missing`, `category_account_unresolved`, `accrual_tax_account_missing` or `fiscal_period_closed`.
- `POST /spaces/{spaceId}/accruals/post` (`ledger.post`) posts up to 100 of them per request and returns `posted`, `failed` and `nextAfterId`.

A sale debits the receivable (total) and the tax that the customer withheld, and credits the account of its category (amount without tax) and the tax charged. A bill debits the account of its category (amount with tax, part of the cost) and credits the payable (total) and the tax withheld from the supplier. The document detail returns `accrual` with `journalId` and `reason`, or null when the document is outside accrual posting.

Issuing, reclassifying and cancelling never fail because of the ledger: what cannot be posted waits with its reason. A payment of a recognized document always uses the receivable or payable account, whatever `counterAccountId` was sent, and documents with taxes can then be paid. A payment journal recorded before it was linked to the document is moved to that account by a second journal. A new category moves the recognized amount to its account. These journals are reversed only through the document. Reports on the cash basis take the revenue or expense of each payment from its share of the document. Documents issued before `startOn` stay on the cash basis.

### Cash-basis posting of imported history

A staged capture is posted to the ledger on a cash basis, as the source (Akaunting) books it. The history rows above stay read-only evidence; the journals are separate and deterministic:

- **Document payments**: when a document page records its `historicalPayments`, each payment becomes one journal on its own date, the bank account against the effective account of the payment transaction's own category (inflow for a sales invoice, outflow for a bill). The document itself posts no revenue or expense of its own, and `paid_minor`, `remaining_minor`, allocations and obligations are unchanged.
- **Movements** (`effects-apply`, resource `movements`): each movement becomes one journal (bank account against its category's effective account) and its statement row is matched to it (`bank:<id>` claim). A movement an operator already matched elsewhere is never re-matched or posted.
- **Transfer pairs** (`effects-apply`, resource `transfer_legs`): each pair becomes one journal (destination debited, source credited) bound to the pair, which moves to status `posted_imported` (`origin` stays `imported`, `journalId` is set).
- **Opening balances**: `POST /api/spaces/{spaceId}/source-accounts/opening-balances` (`sourceCompanyId`, `sourceSystem`, `equityAccountId`, `confirmed: true`) posts one journal per imported bank account with a non-zero source opening balance against the chosen active equity leaf account, dated on the account's earliest journal (the source opening has no date). Run it after the whole history is applied: the date is fixed by the first run, and a later run that would date or book the opening differently reports `journal_conflict` instead of replaying. Result `{posted, replayed, zero, unresolved: [{accountId, reason}]}`.
- **Statement closings** (`effects-apply`, resource `statement_closings`, layout `librefinance.neutral.statement_closing.v1`): each source reconciliation closing (account, `period_from`, `period_through`, closing balance, `reconciled`; `source_deleted_at` for one deleted at the source, record state `archived`) is stored as read-only statement history of its bank account (`lfb_statement_closings`, capability `bank.import_statement`). Nothing is posted or matched (each imported movement is already matched to its own journal). An exact replay counts as `replayed`; a different payload under the same source closing is reported `closing_conflict`, never overwritten; an account never imported or in another currency is reported like a movement. The page result adds `closings: {created, replayed, unresolved}`. `GET /api/spaces/{spaceId}/bank-accounts/{accountId}/statement-closings` (`bank.read`, active or inactive bank account) lists them oldest period first (at most 500, `truncated`) with the ledger balance of the account on each `periodThrough` (posted journals effective up to that day), `differenceMinor` (ledger minus closing) and `status` `matched`/`difference`. The banking screen shows them under the chosen account as "Imported reconciliation history".
- **Member capital positions** (`effects-apply`, resource `member_capital_positions`, layout `librefinance.neutral.member_capital_position.v1`): each source member capital position (cota parte: member contact reference `member`, `as_of`, money roles `subscribed` > 0 and `paid_in` (0..subscribed), and the ledger account codes `subscribed_account_code` and `unpaid_account_code` (active equity leaves) and `counter_account_code` (active non-bank leaf)) is posted as ONE historical journal on `as_of` (key `hmcp:`): unpaid +(subscribed - paid in), subscribed -subscribed, counter +paid in (zero legs omitted). Its subscribed and unpaid postings are attributed to the member in `lf_member_equity` (`capital`, `annual`, competence month of `as_of`) with evidence id `import:<key>`, which the member equity report accepts while the position exists, so the member's capital there equals the paid-in amount. The position is stored in `lf_member_capital_positions`. Reasons that write nothing: `contact_unmapped`, `account_code_unmapped`, `account_class_incompatible`, `amount_invalid`, `currency_not_functional`, `date_out_of_range` (`as_of` year outside 2000..2100, which the member equity report cannot read), `fiscal_period_closed`, `journal_custom_field_required`, `ledger_permission_denied`, `member_equity_permission_denied` (the importer lacks `reports.manage` or the reports module is disabled: attributions are written under the same gate as manual ones); an exact replay is `replayed`, also after its period was closed or an account archived, and a different payload under the same source position (source system, company and record) is `member_capital_conflict`, never overwritten. The page result adds `memberCapital: {created, replayed, unresolved}`. `GET /api/spaces/{spaceId}/member-capital/positions` (`reports.read`, `afterId`, `limit` 1..200) lists them with subscribed, paid-in and unpaid per member (exact minor-unit strings) and the workspace totals; the member equity screen shows them as "Imported capital subscriptions".

Every journal goes through the normal ledger boundary (`ledger.post`, fiscal period lock, replay by key) via `LedgerService::postHistoricalJournal`, with two narrow history allowances: a bank leg may be on an account inactive (archived at the source), which is locked but never reactivated, and the category may be inactive or a parent (`CategoryService::resolveForHistoricalPosting`); its effective account must still be an active leaf of the category's class. Keys: `hctx:` (one per source cash transaction: movement or document payment), `hctr:` (one per transfer pair), `hcop:` (one per opening), each a hash of the source system, company and record ID; an exact re-apply only replays. A row that cannot be posted keeps its evidence unchanged and is reported under `ledger.unresolved` (reasons `category_missing`, `category_unmapped`, `category_not_found`, `category_account_unresolved`, `category_account_incompatible`, `fiscal_period_closed`, `account_not_bank`, `counter_account_incompatible`, `currency_mismatch`, `bank_transaction_matched`, `transfer_journal_conflict`, `target_missing`, `amount_invalid`, `same_target_account`, `currency_not_functional` (an account in a currency other than the workspace's: the source gives no original amount and rate), `journal_conflict` (the key was already posted with another date, category, bank leg or, for transfers and openings, counter leg: the source record changed after posting), `opening_exists` (the account already has an opening, manual or imported), `journal_custom_field_required` (the workspace has an active required journal custom field, which historical journals cannot fill), `ledger_permission_denied` (the importer lacks `ledger.post`, `categories.use`, `bank.reconcile` or `bank.manage`; the evidence is still imported)). Posting is part of the staged effects and history apply: a workspace whose imported history was already booked by hand should not re-apply it. The category is optional on the `movements` and `historical_payments` layouts and never decides whether the evidence itself is imported. A movement without a category may instead name its counter ledger account by code in the optional `counter_account_code` field (a source category that is neither revenue nor expense, such as a one-sided transfer or a member advance); the account must be an active non-bank leaf in the workspace currency, otherwise the row reports `counter_account_unmapped` or `counter_account_incompatible`. The Akaunting adapter names one clearing account, `AKA-COMPENSACAO`, for every such category. Imported root categories name the counter account through the category layout `account_code`; children inherit it. The Akaunting adapter uses `AKA-RECEITAS` (revenue) and `AKA-DESPESAS` (expense): create both accounts before importing categories.


- Eligible: a document in `issued` status with `paid_minor` 0 whose single linked obligation is `open`, unpaid, and has no settlement, and with no allocation, journal claim or historical paid evidence (`lfi_bill_origins.source_paid_minor`).
- One transaction updates the document (`status` `cancelled`, `version`+1), the obligation (`status` `cancelled`, `version`+1) and the `lfi_audit` row `invoice.cancelled`, which stores the trimmed reason (nullable `reason` column; plus an `obligation.invoice_cancelled` obligation audit). Lines, totals, tax snapshots, issue date, `issued_at` and the origin identity are kept.
- The response (200) contains `id`, `number`, `kind`, `status`, `version`, `obligationId`, `obligationStatus`, `obligationVersion`, `reason` and `fiscalCancellation` (always `false`). The detail read then returns `cancellation` (`reason`, `cancelledBy`, `cancelledAt`, `fiscalCancellation`) and `remaining_minor` 0; the list accepts `status=cancelled`.
- Errors: `invalid_expected_version` and `invalid_cancellation_reason` (422); `invoice_concurrent_change` (stale revision or a competing writer, including lock conflicts), `invoice_not_cancellable` (draft, removed, partially paid, paid or already cancelled), `invoice_has_dependents` (allocation, settlement, journal claim or historical paid evidence), `invoice_obligation_unlinked` and `invoice_obligation_mismatch` (409); 403 without the capability; 404 for another workspace's document. Nothing is written on any error.
- A cancellation and an allocation of the same revision are serialized by the same compare-and-swap: exactly one wins. Allocation against a cancelled document returns `invoice_not_issued` (409) and a settlement of its obligation `invoice_payment_via_allocation` (409).
- Draft removal (`DELETE`) and standalone obligation cancellation (`POST /obligations/{obligationId}/cancel`, still refused for a document-linked obligation) are unchanged. Cancelled obligations never count in open balances; the ageing report omits an obligation only when its cancellation is verified (cancelled, unpaid, no settlement, linked to a cancelled document with its `invoice.cancelled` audit row).

#### Commercial duplicate candidates (read-only)

`GET /spaces/{spaceId}/invoice-duplicate-candidates` accepts either the
existing document's positive `invoiceId` alone (plus the optional `afterId`
cursor), or explicit evidence: `kind` (invoice/bill), `contactId` (active,
workspace-scoped party), optional `reference`, `issueOn` (canonical
Gregorian date) and `totalMinor` (canonical positive decimal integer string
at the current workspace currency precision). Existing-document mode derives
all evidence from the authorized stored document and excludes that document
from the candidates. Evidence overrides in this mode are invalid.

The lookup always matches the same workspace, kind, contact and currency.
A candidate must have the same normalized reference OR the same exact total
and an issue date within three calendar days inclusive. The returned
`matchReasons` enumerate the matched evidence; each row is only a
`possible_duplicate`, not proof of identical origin, fraud or invalidity.
The three-day window is an explicit heuristic; amount alone or date alone
is insufficient. Unknown/invalid contact IDs and inaccessible documents
are not accepted. `incomplete_evidence` is distinct from `no_candidate`.
`candidates` pages are ordered by ascending ID, up to 50 per page, with
`nextAfterId` for the next page using the same evidence. The absence of a
candidate is not certification that a document is unique.

`knownDocumentId` identifies only the already stored native document in
detail mode. The native document ID is never an external origin identity.

Optional query parameters `sourceNamespace`, `sourceCompany`, `resource` and
`sourceRecordId` form the full origin key. They must be supplied all together
or not at all (otherwise `422 invalid_duplicate_evidence`) and are rejected
with `invoiceId`. `originIdentityStatus` is:

- `verified_exact`: create mode; the key matches a recorded identity in this
  workspace. `originMatch` holds `invoiceId` (native ID) and `identity`
  (external key), kept separate. That document is reported only in
  `originMatch`, not among the possible duplicates, and the result is shown
  even when the party or reference evidence is incomplete.
- `not_found`: a complete key was supplied and no identity matches.
- `not_supplied`: no key was supplied.
- `verified` / `unknown`: detail mode; `knownDocumentOrigin` lists the known
  document's identities, or `unknown` when none is recorded.

Every candidate has `origin` (`status` `verified` or `unknown`, plus
`identities`), so documents without a recorded identity are explicitly
unknown-origin. A document number or reference is never an origin identity and
a possible match never asserts a source-system identity; `contractVersion`
remains 1 and the new fields are additive.
No invoice, obligation, settlement, journal, or balance is written or
deleted. Existing invoice number uniqueness rules remain unchanged.

#### Origin identities (authoritative)

An origin identity is the complete key `sourceNamespace`, `sourceCompany`,
`resource` and `sourceRecordId` within one workspace, mapped to exactly one
native commercial document. `sourceNamespace` and `resource` are normalized to
lower case; company and record ID are exact source values (surrounding
whitespace trimmed). Limits: namespace 64, company 128, resource 32 and record
ID 128 characters from a restricted ASCII set; violations return 422
(`invalid_origin_namespace`, `invalid_origin_company`,
`invalid_origin_resource`, `invalid_origin_record`).

`POST /spaces/{spaceId}/invoices/{invoiceId}/origin-identity` (capability
`invoice.manage`) records one identity atomically. It returns 201 for a new
identity and 200 with `replayed: true` when the identical mapping already
exists, including concurrent replays. Mapping an existing identity to a
different document, or giving a document a second identity for the same
namespace and company, returns 409 `origin_identity_conflict`; nothing is
overwritten or merged. A document outside the workspace returns 404
`invoice_not_found`.

`GET /spaces/{spaceId}/invoice-origin-identities?sourceNamespace=&sourceCompany=&resource=&sourceRecordId=`
(capability `invoice.read`) returns `{status: "verified", invoiceId, identity}`
for an exact match in that workspace only. A miss, including an identity that
exists in another workspace, returns 404 `origin_identity_not_found`.

Document detail (`invoice.origin`) and list rows (`origin`) expose
`{status: "verified"|"unknown", identities: [...]}`. Documents without a
recorded identity, including every historical document, are `unknown`: no
provenance is guessed or backfilled, and recording an identity never changes
amounts, status, numbers or the append-only history of a document.

`GET /spaces/{spaceId}/invoices/{invoiceId}/party-snapshot` (capability
`invoice.read`, like the list) returns `{invoiceId, status, snapshot}` with the
customer or supplier identity captured inside the issue transaction (issue #445):
`{contactId, version, name, kind, taxId, email, profile, contentHash, capturedBy,
capturedAt}`. It is separate from the live contact: editing or archiving the
contact never changes it, and `contactId` stays as the stable reference. A draft,
a document issued before snapshots existed and a historical import have
`status: "unknown"` and `snapshot: null`; nothing is backfilled from the current
contact. Issuing reads the contact under `contacts.read` (also when archived); a
conflicting concurrent issue returns 409 `invoice_concurrent_change` and a retry
of an issued document 409 `invoice_not_draft`, with no second snapshot. A stale
`expectedVersion` or a snapshot row already present for the document also returns
409 `invoice_concurrent_change`; the draft keeps its status, version and absent
obligation. Reading the snapshot without `invoice.read` (for example with the
invoicing module disabled in the workspace) returns 403 `module_disabled` or
`permission_denied` with no snapshot or identity fields, and a revoked member gets
404. Historical
import mapping, fiscal issuance and financial effects are out of scope; amounts
and status are untouched.

In the native create dialog, Check possible duplicates opens a read-only
review using the selected party, document number, issue date and optional
explicit source-document total (net of applicable withholdings and inclusive
of applicable taxes). The evidence amount is not a draft line or a stored
invoice total, and entering it is optional. In document details the review
derives the stored evidence on the server and allows opening an authorized
candidate through the usual detail action. Editing evidence invalidates
previous results. Neither absence of matches nor dismissing the review
changes the existing save/confirm/settlement behavior.



## Organizational dimensions
Scoped classifications (project, cost center, department, funding source, purpose) distinct from the chart of accounts and from categories. A definition or value **grants no access** to any record: every route reuses the workspace capabilities `categories.read` (lookup), `categories.use` (validation for new facts) and `categories.manage` (create, revise, archive), enforced on the server. Values are never deleted; archiving keeps them resolvable so facts that reference a stable ID stay valid. Identity is the string `id`; `label` is display text only and may change. Definition `code` values are unique (case-insensitive) within a workspace. Value `code` values are unique (case-insensitive) within their definition only, so the same value code may appear under different definitions: clients must key values by `id` or by the pair (definition, code), never by code alone.

Both list routes (definitions and values) return up to 50 records plus an integer `nextAfterId`. Start with `afterId=0`, pass the returned `nextAfterId` as `afterId` in the next request (keeping the other query parameters), and stop when `nextAfterId` is `null`.

`parentId` on value create and revise is a positive integer, a decimal string of 1 to 18 digits without leading zeros (so a value `id` returned by the API can be sent back unchanged), or `null`. On create, omitted and `null` both mean top level. On revise, omitting `parentId` keeps the current parent; only an explicit JSON `null` moves the value to the top level.

| Route | Purpose |
| --- | --- |
| `GET /spaces/{spaceId}/dimensions?afterId=` | Bounded (50) keyset list of definitions |
| `POST /spaces/{spaceId}/dimensions` `{code,label}` | Create definition (201); duplicate code 409 |
| `PUT /spaces/{spaceId}/dimensions/{definitionId}/archive` `{archived,expectedRevision}` | Archive or restore a definition (never deleted; values stay resolvable). While archived, values cannot be added or changed and `forNewFact` validation returns `dimension_definition_archived` (409). The definition `revision` also advances on every value-tree write; stale revision 409 |
| `GET /spaces/{spaceId}/dimensions/{definitionId}/values?afterId=&includeArchived=` | Bounded (50) keyset lookup; each value has `id`, `code`, `label`, `parentId`, `status`, `revision`, `effectiveFrom`, `effectiveTo`, `selectable` |
| `POST /spaces/{spaceId}/dimensions/{definitionId}/values` `{code,label,parentId?,effectiveFrom?,effectiveTo?}` | Create value (201); cycle, archived/foreign parent 422, duplicate code 409 |
| `PUT /spaces/{spaceId}/dimension-values/{valueId}` `{label,expectedRevision,parentId?\|null}` | Relabel/reparent; omitting `parentId` preserves the current parent, an explicit `parentId: null` makes the value a root; stale revision 409 |
| `PUT /spaces/{spaceId}/dimension-values/{valueId}/archive` `{archived,expectedRevision}` | Archive or restore |
| `GET /spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}?forNewFact=&onDate=` | Typed validation contract for postings, reports and migration |

Without `forNewFact`, any existing value in the workspace and definition resolves (historical meaning preserved). With `forNewFact=1`, an archived value, a value under an archived ancestor (`dimension_value_archived`) or, only when `onDate` is supplied, a value outside its effective range on that date (`dimension_value_not_effective`) is rejected. Without `onDate` effectiveness is not checked, so callers needing that guarantee must pass the fact date. A valid request to an inaccessible workspace returns HTTP 404 `space_not_found`. Malformed parameters (for example, an invalid cursor) can return 422 before the workspace check; validation of stored dimension data requires access to the workspace. Foreign definitions, values and parents are reported as `dimension_value_not_found`, `dimension_definition_not_found` (404) or `dimension_foreign_parent` (422).

### Idempotent invoice and bill payment allocation

`POST /spaces/{spaceId}/invoices/{invoiceId}/allocations` (capability `invoice.manage`) links an already posted bank journal to an issued document. It records a payment that already happened; it never instructs a bank, refunds, reverses or settles several documents. The body gains an optional `operationKey` (12 to 64 characters of `A-Z a-z 0-9 _ . : -`, the same rule as obligation settlement). Existing keyless clients are unchanged and still receive HTTP 201.

With a key, the capability and workspace scope are validated first. Inside the transaction the key is resolved in the workspace before the status, period and overpayment checks: an exact match of document, bank account, journal and amount returns the original allocation with `replayed: true` and HTTP 200 (also after full payment or period closure) without a new claim, audit entry or change to balance, status or version. A different payload under the same key returns HTTP 409 `idempotency_conflict`; a malformed key returns HTTP 422 `invalid_idempotency_key`. A new allocation returns `replayed: false` and HTTP 201 and keeps its existing errors (journal claim, overpayment, closed period). A replay reports the current status and `paidMinor` of the document.

### Posting dimension allocations

`POST /spaces/{spaceId}/journals` (capability `ledger.post`) accepts an optional `allocations` list, a flat list of `{legIndex, definitionId, valueId, amountMinor}`. `legIndex` is the 0-based position of the owning posting (two-leg journals: `0` is the debit posting, `1` the credit posting). All fields are integers; `amountMinor` is signed and has the sign of its posting (debit positive, credit negative), is never zero and is at most 9000000000000 in absolute value. Allocations are grouped by posting and dimension, and for every group the amounts must sum exactly to the posting `amountMinor`: a split of 100.01 into three parts is `3334 + 3334 + 3333` (minor units). A posting may be allocated to any subset of dimensions; a posting without allocations stays unallocated, and a request without `allocations` behaves exactly as before (category and custom fields are untouched and independent).

Validation runs inside the posting transaction, after replay detection and the fiscal-period check, and writes nothing on failure. Each value is resolved like `forNewFact=1` on the posting date (capability `categories.use`; archived definition/value/ancestor, effective range). Errors: `allocation_gap`, `allocation_over_allocated`, `allocation_sign_mismatch`, `allocation_zero_amount`, `allocation_ambiguous` (the same value twice in one group, or a value together with one of its ancestors), `invalid_allocation` (malformed structure or unknown `legIndex`, more than 200 rows), `invalid_amount` (422); `dimension_definition_not_found` and `dimension_value_not_found` for unknown, foreign-workspace or mismatched IDs (404); `dimension_value_archived`, `dimension_definition_archived`, `dimension_value_not_effective` (422/409 as for dimension validation); `fiscal_period_closed` (409). The allocation structure is part of the idempotency fingerprint (order-insensitive): an exact replay returns `replayed: true` without allocating again, a changed retry of the same key is `idempotency_conflict`. Allocation rows are inserted atomically with the posting, with a unique key per posting and dimension value.

Each allocation stores an immutable snapshot of the definition code and the value code, label and revision at allocation time, so later relabelling or archiving never changes history. Reversal (`POST .../journals/{journalId}/reverse`) writes one opposite allocation (negated `amountMinor`) per original allocation on the reversal postings, with `reversalOfId` linking the original row and the original snapshot copied verbatim; a reversal replay adds none. Historical postings are never backfilled.

| Request | Meaning |
| --- | --- |
| `GET /spaces/{spaceId}/journals/{journalId}/allocations?afterId=` | Allocations of every posting of a journal |
| `GET /spaces/{spaceId}/postings/{postingId}/allocations?afterId=` | Allocations of one posting |
| `GET /spaces/{spaceId}/dimensions/{definitionId}/values/{valueId}/allocations?afterId=` | Drill-down of one dimension value |

All three need `ledger.read`, are keyset-paginated (50 per page, `nextAfterId`, ascending `id`) and return `{allocations: [{id, journalId, postingId, definitionId, definitionCode, valueId, valueCode, valueLabel, valueRevision, amountMinor, reversalOfId, createdAt}], nextAfterId}`; dimension IDs are strings, `amountMinor` is an integer. An unknown or foreign ID yields an empty page, never data of another workspace. Dimension membership grants no access and no balance: account balances and every report stay derived from the unchanged posting amounts, and extension apps read the same contract through `FinanceApi::postingAllocations`, `journalAllocations` and `valueAllocations`. Budget policy, regulatory funding states and report UI are out of scope.

## Erros
`{"error":"permission_denied"}` 403; `{"error":"space_not_found"}` 404; `{"error":"idempotency_conflict"}` 409; entrada inválida 422.
Falhas internas não devem revelar SQL, caminhos do host nem configurações.

## Fluxo de caixa realizado por conta
`GET /spaces/{spaceId}/cash-flow?from=2026-11-01&through=2026-11-30` mantém a agregação de todas as contas bancárias e de caixa. Informe `bankAccountId` para restringir os saldos e os movimentos mensais à conta bancária autorizada, inclusive inativa para consulta histórica. O resultado informa `bankAccountId` (0 para todas). Uma transferência interna é neutra na visão consolidada; na visão de uma conta, sua respectiva entrada ou saída compõe o saldo. Não são considerados compromissos futuros nem extratos pendentes.

### Fluxo de caixa projetado

`GET /spaces/{spaceId}/projected-cash-flow?months=6&includeDrafts=true` (módulo `librefinance_reports`, exige `reports.read` e `obligations.read`) projeta, a partir da data de referência `asOf` (padrão: hoje, na data de negócio do espaço; datas passadas são recusadas, pois situação e valores pagos são os atuais), o que entra e sai por mês de vencimento: títulos a receber e a pagar abertos ou parcialmente liquidados pelo valor ainda em aberto (inclusive os gerados ao emitir faturas e contas) e, com `includeDrafts`, vendas e compras em rascunho pelo total, em colunas próprias (`draftReceivableMinor`, `draftPayableMinor`). O saldo inicial é o saldo realizado das contas bancárias até `asOf`; cada mês traz `netMinor` e o saldo projetado acumulado `balanceMinor`. Itens com vencimento anterior a `asOf` ficam em `overdue` (totais completos somados no banco; a lista traz só os 500 mais recentes de cada origem, com `overdueItemsTruncated`) e não entram no saldo projetado. `months` vai de 1 a 24; apenas a moeda do livro é projetada (`otherCurrencyCount` conta o resto, sem conversão). Com `includeScheduled` (padrão `true`), as ocorrências de recorrências aprovadas que ainda não viraram título ou rascunho entram pelo valor aprovado em `scheduledReceivableMinor` e `scheduledPayableMinor` (itens com `source=scheduled`); depois de geradas passam a contar como título ou rascunho, nunca duas vezes. Sem o módulo de faturamento, `draftsAvailable` e `scheduledDocumentsAvailable` são `false`. `items` lista cada título ou rascunho considerado, com `period` (`YYYY-MM` ou `overdue`). Somente leitura.

## Datas financeiras na agenda (CalDAV, 0.18.76)

Cada pessoa escolhe, por espaço, como os vencimentos aparecem nas suas agendas, sem depender do app Calendar: qualquer cliente CalDAV (o app Calendar do Nextcloud, Thunderbird, celulares) os vê. Entram os títulos a receber e a pagar em aberto (valor em aberto), os documentos em rascunho e as ocorrências aprovadas de recorrências ainda não geradas, de 180 dias atrás até o horizonte das recorrências (no máximo 3000 eventos por espaço). Cada evento é de dia inteiro, transparente (não ocupa a agenda), com contato, referência, valor e situação; o UID é estável (`librefinance-{espaço}-{chave}@librefinance`). Exige `obligations.read`; rascunhos e documentos recorrentes só aparecem com `invoice.read`.

- `GET /calendar-feeds` lista os espaços da pessoa com `mode` (`off`, `calendar` ou `copy`), o endereço CalDAV (`davUrl`) e, no modo cópia, `calendarId`, `lastSyncAt` e `lastError`; `calendars` traz as agendas próprias da pessoa que aceitam eventos e `copyAvailable` diz se a cópia está disponível.
- `PUT /spaces/{spaceId}/calendar-feed` com `mode`: `calendar` publica uma agenda própria do espaço, somente leitura, na casa de agendas da pessoa (integração de agendas do app dav, como faz o Deck; URI `app-generated--librefinance--space-{id}`); `copy` copia os eventos para a agenda `calendarId` da pessoa, ou para uma agenda nova criada para o espaço com `calendarId=0`; `off` desliga. Os modos são exclusivos, então um evento nunca aparece duas vezes. Na cópia, só objetos `librefinance-{espaço}-*.ics` são criados, alterados ou removidos; os outros eventos da agenda nunca são tocados. O job `SyncCalendarsJob` (15 minutos) refaz a cópia a partir dos lançamentos, então edições feitas no cliente não permanecem; se o acesso ao espaço for perdido, os eventos copiados são removidos e `lastError` registra o motivo. Desligar remove os eventos copiados e mantém a agenda.

## Contratos não implementados
Permissões granulares adicionais, estoque, contabilidade de múltiplas moedas, notas fiscais efetivamente emitidas, sincronização bancária online, migração integral do Akaunting, fechamento fiscal e demonstrações contábeis formais continuam fora desta versão. A importação pertence ao core; a NFS-e brasileira permanece um aplicativo opcional independente. A interface IA usa `OCP\\TaskProcessing` com prévia de dados e consentimento; o transporte MCP oferece quatro ferramentas de leitura, sem ferramentas de pagamento/contabilização. Ver [OpenAPI](OPENAPI.md), [MCP/IA](MCP-AI.md) e [testes](TESTING.md).


## Core normalized import contract

The manager-only core API accepts normalized JSON to preview and confirm
catalog, historical bank statement and paired-transfer imports. Source
identity coverage is read-only, including account references and audit
snapshots. Apply requires the exact returned preview hash and explicit
confirmation. Existing mapped records remain idempotent, source conflicts
are rejected, and bank movements are not posted to the ledger automatically.

A `contacts[]` row may also carry the optional contact profile keys
`contactPerson`, `phone`, `website`, `billingAddress` and `shippingAddress`
(address: line1, line2, city, region, postalCode, country), validated by the
same rules as `POST /spaces/{spaceId}/contacts`. Absent keys stay absent and
are never inferred or copied between addresses. The profile is written when
the contact is created and is returned in the preview `records[].profile` and
included in the replay fingerprint. An identical replay is skipped; a changed
profile for an already mapped contact is a `source_record_changed` conflict and
the existing contact is not modified. An invalid field returns
`invalid_import_contact`. Batches without profile keys behave as before.

Akaunting API client, remote connection setup, credentials, direct
extraction and full migration are not part of this PR. Source mapping
and historical reconciliation will be implemented separately.

## Immutable exchange-rate evidence (contract v1)

GET /spaces/{spaceId}/exchange-rates?afterId=0 returns the supported currency
metadata version, its deliberately bounded currency/precision map, up to
50 authorized rate snapshots in ID order and a nextAfterId cursor.

For dated selection, provide all three parameters together:
`sourceCurrency=JPY&targetCurrency=KWD&asOf=2026-11-24`.
Codes are trimmed and normalized to uppercase, then checked against the
bounded registry; the date is a canonical Gregorian date. Optionally add
`sourceType=manual` or `sourceType=imported`. Selection returns every
eligible snapshot for that exact directed pair with effectiveOn <= asOf,
without choosing the newest, inverting a rate or resolving ambiguity.
Filtering precedes ID-ordered pagination; use the same parameters with
each nextAfterId. The response includes the normalized selection (sourceType
is null for all sources); an authorized empty result is HTTP 200 with
rates=[], not an authorization failure. Partial/invalid selection is 422.
Omitting all selection parameters retains the existing historical list.
A caller without workspace capability receives the existing denial.

POST /spaces/{spaceId}/exchange-rates records a quote using sourceCurrency,
targetCurrency, rate (a positive exact decimal string), effectiveOn (a real
calendar date), sourceType (manual or imported) and sourceRef (a bounded
non-secret provenance identifier). Rate means target major units per source
major unit. The server resolves and stores both precisions. A successful
recording returns HTTP 200 with rate and replayed; a canonical equivalent
quote in the same book returns the original record. Corrections append
new snapshots; there is no update/delete endpoint or automatic rate choice.

Read requires currency.rates.read; recording requires currency.rates.manage
(manager or owner). Financial membership and SaaS restrictions remain
authoritative. Unrelated books do not share rates. Source references are
not credentials or URLs. No historical balance is converted, no journal is
created, no bank/FX provider is contacted. Ledger activation and mixed
currency posting remain separate deliverables.

### Accounting periods and closure

These routes define fiscal years and periods of one workspace and close or
reopen periods. **Defining, editing or preparing a period does not block a
posting; closing a period does** (see "Closure and posting enforcement").
Periods are separate from bank review periods,
due dates and agreement eligibility. Every route requires the workspace
capability `workspace.configure` (manager or owner) and is scoped by
`spaceId`; a viewer or operator receives 403 and a non-member 404. Identifiers
of another workspace return 404 (`fiscal_year_not_found`,
`fiscal_period_not_found`).

Dates are canonical calendar days (`YYYY-MM-DD`, years 1900-2100, 29 February
only in leap years) and **both bounds are inclusive**. A key matches
`[a-z0-9][a-z0-9._-]{0,63}` and is unique per workspace and table; labels have
up to 120 characters.

| Route | Purpose |
| --- | --- |
| `GET /spaces/{spaceId}/fiscal-years?afterId=` | Up to 50 years by ID cursor (`nextAfterId`), each with its periods, `status`, `revision` and `contiguous` |
| `POST /spaces/{spaceId}/fiscal-years` | `key`, `label`, `startsOn`, `endsOn`; creates a `draft` (201) |
| `PUT /spaces/{spaceId}/fiscal-years/{yearId}` | `label`, `startsOn`, `endsOn`, `expectedRevision`; draft only |
| `DELETE /spaces/{spaceId}/fiscal-years/{yearId}?expectedRevision=` | Draft only; removes its periods |
| `POST /spaces/{spaceId}/fiscal-years/{yearId}/periods` | `key`, `label`, `startsOn`, `endsOn`, `expectedRevision` (of the year) |
| `PUT /spaces/{spaceId}/fiscal-periods/{periodId}` | `label`, `startsOn`, `endsOn`, `expectedRevision` (of the period) |
| `DELETE /spaces/{spaceId}/fiscal-periods/{periodId}?expectedRevision=` | Draft year only |
| `POST /spaces/{spaceId}/fiscal-years/{yearId}/prepare` | `expectedRevision`; draft to `ready_for_closure` |
| `POST /spaces/{spaceId}/fiscal-years/{yearId}/reopen` | `expectedRevision`; back to `draft`; reverses the result closing of the year, if any (needs `ledger.reverse`) |
| `GET /spaces/{spaceId}/fiscal-periods/lookup?date=` | Year and period covering the date (each null when absent) |
| `POST /spaces/{spaceId}/fiscal-periods/{periodId}/close` | `expectedRevision` (of the period), `reason`; requires a `ready_for_closure` year |
| `POST /spaces/{spaceId}/fiscal-periods/{periodId}/reopen` | `expectedRevision`, `reason`; explicit, audited |

Lifecycle: `draft` -> `ready_for_closure` -> `draft`. Only a draft can be
edited or deleted. Preparing requires at least one period, the first starting
on the year start, every next period starting the day after the previous end,
and the last ending on the year end (`fiscal_year_not_contiguous`, 422);
preparing is a marker, not a lock. Changes to a year or its period set
increase the year `revision`; a stale `expectedRevision` returns 409
`revision_conflict`. Overlapping years or periods return 409
(`fiscal_year_overlap`, `fiscal_period_overlap`), a duplicate key 409
`fiscal_key_conflict`, a non-draft year 409 `fiscal_year_not_draft`; invalid
dates, ranges, keys or periods outside their year return 422. A year holds at
most 60 periods. Each mutation is serialized per workspace, runs in a
transaction and writes `lf_audit` rows (`fiscal_year.*`, `fiscal_period.*`).

#### Period lookup contract and posting-lock handoff

`FiscalPeriodService::resolve(spaceId, date)` returns `{year, period}` for a
`YYYY-MM-DD` effective date using `starts_on <= date <= ends_on` (inclusive
at both ends), or nulls when the date is outside every definition. It checks
no capability: the posting path authorizes its own actor first. The HTTP
lookup requires `workspace.configure` and reports
`postingEnforcement: "closed_periods"`. Each period exposes `status`
(`open` or `closed`), `revision`, `closedAt`, `closedBy`, `reason`,
`closeRevision` and `cutoff` (the period's last day) from the server.

#### Closure and posting enforcement

`FiscalPeriodService::assertPostingAllowed(spaceId, date)` runs inside the
caller's authoritative transaction, after its capability check and after its
idempotent-replay lookup. It row-locks the covering period (the single write
lock on SQLite) and throws `fiscal_period_closed` when it is closed. A date
outside every definition stays allowed. Lock order everywhere: period row,
then account rows (ascending id), then journal, claim and payment rows. A
concurrent close and post therefore serialize; the loser sees fresh state.
Enforced in: `POST /journals` (and so payments that post a cash journal),
`POST /journals/{id}/reverse` (the reversal is dated today, or on the closing date for a year-end closing, and is denied when a
closed period covers today; no period needs to be defined), journal claims (`FinanceApi::claimJournal`) and linking an
existing journal to an obligation. The current normalized imports create no
journal (they register mappings and pending bank rows), so no import path
posts into a period.

* A new operation dated in a closed period returns **409
  `fiscal_period_closed`** (recovery: correct with a linked reversal or an
  adjustment dated in an open period, or have a manager reopen the period).
  Balances, journals and audit rows are unchanged.
* An exact replay (same idempotency key and content, or an already reversed
  journal, or an already recorded settlement) returns the prior result with
  `replayed: true`, no new posting and no new audit row, even after closure.
* Close/reopen require `workspace.configure`, a non-empty `reason` (max 255,
  422 `invalid_fiscal_reason`) and the current period `expectedRevision`
  (409 `revision_conflict`). Closing an already closed period is 409
  `fiscal_period_already_closed`; reopening an open one 409
  `fiscal_period_not_closed`; closing in a draft year 409
  `fiscal_year_not_prepared`; returning a year with a closed period to draft
  409 `fiscal_year_has_closed_periods`.
* Each close/reopen writes an `lf_audit` row (`fiscal_period.closed`,
  `fiscal_period.reopened`) and an append-only `lf_fiscal_period_events` row
  with actor, reason, resulting revision, cutoff and the audit id. Reopening
  changes only the period state and grants no access.

Supported workflow: define and prepare the year, close the period, post
corrections as linked reversals or adjustments in an open period, reopen
explicitly (with a reason) only when a historic fact must be added, and close
again. Downstream apps call `FinanceApi::periodState(spaceId, moduleId, date)`
(advisory; capability `ledger.post`) and must treat the core
`fiscal_period_closed` as the authoritative answer. It is HTTP 409 on the
journal, fiscal-period, banking, invoice and obligation routes and every
controller using the shared `ApiController` error map.
Lock order, shared by every writer: covering period row, then accounts in
ascending id order, then journal and claim rows. A module that reserves
accounts and then claims a journal (for example an invoice allocation) calls
`FinanceApi::lockJournalPeriod(spaceId, moduleId, journalId)` first, inside its
transaction, so a concurrent close and a post or claim serialize instead of
deadlocking.

### Native exchange-rate history

Financial members can open Exchange rates under Manage / Finance and tax.
Managers and owners can append rate evidence using the native Nextcloud
dialog. The supported currency list is obtained from the scoped API; the
form accepts a decimal string with a single decimal point or comma and
sends a canonical decimal-point string, never a floating-point number.
The read-only table displays the stored exact rate, quote ID, date, currency
pair, both stored precisions, provenance and actor. To find dated evidence,
select the source and target currencies, accounting date and optionally the
source type, then choose Find rates. The list contains all matching immutable
candidates, in pages of 50, without automatically choosing a rate. Select
Preview conversion on a particular row and enter a signed amount in that
snapshot's source currency (including zero, with a decimal point or comma
and no grouping). The server verifies that the explicit ID still qualifies
for the applied selection, calculates the exact target minor units using
stored precision, and the interface displays the result at target precision.
Changing the filters invalidates preview actions until they are reapplied;
changing the amount invalidates its previous result. An empty selection
is distinct from a failed or unauthorized request; permission loss clears
visible evidence. No financial records are modified. A correction adds another immutable record. The
screen does not change the ledger currency, choose a rate for a posting or
convert balances. Workspace changes discard in-flight UI results.

GET /spaces/{spaceId}/exchange-rates/{rateId}/preview?sourceMinor=1000
is an authenticated read-only conversion using one explicitly selected,
immutable snapshot within the current book. The amount is a canonical
signed minor-unit integer (including zero); decimal/exponent forms and
out-of-range input are rejected. Conversion uses the stored source and
target precisions, never the current currency metadata or locale. The
result contains the original snapshot, sourceMinor, targetMinor,
rounding=half_away_from_zero and postingCreated=false. A missing or
foreign snapshot returns 404, including when the caller may access both
books. No rate is selected automatically and no accounting state changes.
For an explicit dated selection, pass the same sourceCurrency,
targetCurrency, asOf and optional sourceType query parameters to preview.
The selected ID must satisfy the same predicate; a future, wrong-pair or
wrong-source snapshot returns the same 404 as a missing/foreign ID.
Without these parameters the backward-compatible historical preview is
unchanged. The selection result is not a posting authorization.

#### Native OpenAPI for these three operations

The official Nextcloud extractor is exercised by `composer openapi:check`
in CI; see [OPENAPI.md](OPENAPI.md#gerar-e-validar).
The strict check compares the generated operation inventory and checks key
request and response contracts. The installed
`tests/integration/currency-rate-history.php` suite independently verifies
real HTTP behavior. Recording returns 200 for new and replayed quotes.
The public specification is generated directly by the official Nextcloud
extractor without changing the runtime API.

### Native OpenAPI group: accounts, journals, activity, movements, transfers and payment methods

The same strict native generation also covers the 20 operations of
`AccountController`, `JournalController`, `ActivityController`,
`MovementController`, `TransferController` and `PaymentMethodController`;
the complete operation inventory is in the generated
[full OpenAPI specification](../openapi-full.json). See
[OPENAPI.md](OPENAPI.md#gerar-e-validar) for generation and validation.
URLs, verbs, parameter names, access rules and amounts are unchanged:
account creation, journal posting and payment-method creation answer 201,
every other success (including applying a movement or transfer import)
answers 200, and errors keep the `{"error": code}` envelope with 401, 403,
404, 409 and 422 where the existing error map returns them.

Reconciliation of native manual transfers (`POST /spaces/{spaceId}/transfers`
with `confirmed: true` and an `idempotencyKey`): the transfer posts one
balanced journal with both bank postings and stays `posted_unreconciled`.
Each of the two statement movements is matched to that journal through its own
claim, one per bank posting; matching a second movement of the same account
answers `journal_already_claimed`.

Compatibility note: `GET /spaces/{spaceId}/journals` returns `created_at` as
an integer and `reversed_journal_id` as an integer for a reversal journal and
`null` otherwise. The controller normalizes these two fields because the
service returns the raw database scalars; clients that already treated them
as numbers see no change.

## Proposed versioned monetary contract

The [functional/original currency design](SCHEMA.md#proposed-functional-and-original-currency-ledger-contract-v2)
records the future v2 ledger boundary. It does not change these implemented
endpoints or activate foreign currencies. Existing BRL v1 monetary fields
remain exact integer minor units with their current semantics. A future
explicitly negotiated version must expose original and functional amount,
currency and stored precision separately; quote identity, provenance,
effective date, and adjustment/rounding policy are part of the immutable
financial fact. A functional-only adjustment is distinguished from an
original-unit movement. Never add unlike original units or present an
unsupported mixed-currency journal as a two-leg BRL entry. Preserve
authorization, idempotency and error semantics; unsupported v2 operations
through v1 must fail explicitly. Versioned OpenAPI changes, migration and
full writer/reader qualification are separate implementation work.
