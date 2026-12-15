<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance API e OpenAPI

O único gerador de OpenAPI é o pacote oficial nextcloud/openapi-extractor,
com dependências travadas em vendor-bin/openapi-extractor/composer.lock.
Os atributos FrontpageRoute, OpenAPI e RequestHeader, o PHPDoc dos
controllers e os tipos compartilhados em lib/ResponseDefinitions.php
são a fonte da especificação. Não editar os JSONs produzidos nem manter
um gerador alternativo ou uma tabela paralela de contratos.

A liberação de uma conciliação bancária incorreta (#419) é a operação tipada
`BankingController::releaseMatch` (`POST /api/spaces/{spaceId}/transactions/{transactionId}/release-match`,
parâmetros `reason` e `expectedJournalId`, ambos obrigatórios), com o tipo `LibreFinanceBankMatchRelease` em
`lib/ResponseDefinitions.php` e os erros 401, 403, 404, 409 e 422 declarados no
PHPDoc. Os três arquivos oficiais são regenerados apenas pelo
nextcloud/openapi-extractor; `tests/openapi/native-pilot.mjs` valida o contrato.

As rotas do relatório de capital e reserva dos associados (#403) são operações tipadas de
`ReportController`: `memberEquity`, `memberEquityPostings`, `memberEquityExport` e `memberEquityAttribute`
(`/api/spaces/{spaceId}/member-equity`, `/postings`, `/export` e `/attributions`), com os tipos
`LibreFinanceMemberEquity*` em `lib/ResponseDefinitions.php` e os erros 403, 404,
422 e 429 declarados no PHPDoc. Totais são strings exatas, `currencyPrecision` e
`amountMinor` indisponíveis são nulos. Os arquivos oficiais são regenerados
apenas pelo nextcloud/openapi-extractor; `tests/openapi/native-pilot.mjs` valida
o contrato e a verificação negativa de especificação desatualizada.

As rotas de faturas e compras recorrentes (#418) são operações tipadas de
`InvoiceController`: `recurringIndex`, `recurringPreview`, `recurringApprove`,
`recurringPause`, `recurringResume` e `recurringStop`, com os tipos
`LibreFinanceRecurringInvoice*` em `lib/ResponseDefinitions.php`. A aprovação declara
`requestKey`, `approvedIssueOn` e `approvedTotalsMinor` obrigatórios; as respostas não
têm membros de emissão, lançamento ou pagamento. Os artefatos OpenAPI são gerados
apenas pelo nextcloud/openapi-extractor a partir dos metadados do controlador.

As rotas de ciclo de vida da recorrência (#176) são operações tipadas de
`ObligationController`: `recurrenceTemplates`, `approveRecurrence`,
`reviseRecurrence`, `pauseRecurrence`, `resumeRecurrence`, `stopRecurrence` e
`recurrenceOccurrences`, com os tipos `LibreFinanceRecurrenceTemplate*` e
`LibreFinanceRecurrenceOccurrence*` em `lib/ResponseDefinitions.php`. A aprovação
declara `approvedIssuedOn` (lista de strings) e `approvedAmountMinor` (inteiro)
obrigatórios; as ocorrências não têm membros de pagamento, lançamento ou
autorização fiscal. `tests/openapi/native-pilot.mjs` valida o contrato e inclui a
verificação negativa deliberada de uma especificação desatualizada.

A confirmação do vínculo da instância de origem (#368) é a operação tipada
`ImportController::confirmSourceBinding` (`POST /api/spaces/{spaceId}/source-bindings`),
com o tipo `LibreFinanceSourceBinding` em `lib/ResponseDefinitions.php` e os
erros 401, 403, 404, 409 e 422 declarados no PHPDoc. Os três arquivos oficiais
são regenerados apenas pelo nextcloud/openapi-extractor; `tests/openapi/native-pilot.mjs`
valida o contrato.

O inventário somente leitura de moedas e escalas (#436) é
`ImportController::currencyInventory` (`POST /api/spaces/{spaceId}/neutral-import/currency-inventory`),
com o tipo `LibreFinanceNeutralCurrencyInventory` em `lib/ResponseDefinitions.php`
(`total`, `returned`, `nextOffset`, `truncated`, `registryVersion`, `coverage`, `evidenceComplete`, `unavailableResources`, `inventoryHash` e `writes`;
recursos indisponíveis, como um chunk ausente, aparecem em `coverage` e nunca como ausência de evidência);
`tests/openapi/native-pilot.mjs` valida o contrato e rejeita deliberadamente uma
especificação desatualizada. Os três JSON oficiais são regenerados apenas pelo extrator.

O inventário de moedas por página de uma captura em estágio verificada (#436) é
`ImportController::stagedCurrencyInventory`
(`GET /api/spaces/{spaceId}/staged-captures/{captureId}/currency-inventory`), com o tipo
`LibreFinanceStagedCurrencyInventory` em `lib/ResponseDefinitions.php`. Os artefatos
OpenAPI gerados e `tests/ci/routes-expected.json` pertencem ao operador e devem ser
regenerados apenas pelo extrator oficial; até lá o contrato gerado não inclui esta rota.

A importação de pacote neutro (#369) são as operações tipadas
`ImportController::neutralReview`, `neutralPlan` e `neutralApply`
(`POST /api/spaces/{spaceId}/neutral-import/{review,plan,apply}`), com os tipos
`LibreFinanceNeutralImportReview` e `LibreFinanceNeutralImportPlan` em
`lib/ResponseDefinitions.php` (a aplicação usa `LibreFinanceImportPlannedApplied`, em que `replayed`,
`planHash`, `offset` e `items` são obrigatórios e `nextOffset` está presente
enquanto a aplicação está incompleta) e
os erros 401, 403, 404, 409 e 422 no PHPDoc. As rotas constam em
`tests/ci/routes-expected.json`; `tests/openapi/native-pilot.mjs` valida o contrato e
inclui a verificação negativa deliberada de uma especificação desatualizada. Os
três arquivos oficiais são regenerados apenas pelo nextcloud/openapi-extractor.
Os campos personalizados neutros (#442) também não adicionam rotas nem tipos:
as definições e os valores usam `records` (mapa genérico por recurso) e os
diagnósticos tipados da revisão, e as rotas
`/api/spaces/{spaceId}/custom-fields/{entityKind}` mantêm as respostas de
capacidade 403; `tests/openapi/native-pilot.mjs` verifica ambos com uma
verificação negativa deliberada de especificação desatualizada.
Os anexos neutros (#443) são as operações tipadas `ImportController::attachmentsPlan` e
`attachmentsLink` (`POST /api/spaces/{spaceId}/neutral-import/{attachments-plan,attachments-link}`),
com os tipos `LibreFinanceNeutralAttachmentsPlan` e `LibreFinanceNeutralAttachmentsLinked`
(entradas `LibreFinanceNeutralAttachmentEntry` com os estados `verified`, `missing`, `mismatch`
e `unsupported`) em `lib/ResponseDefinitions.php` e os erros 401, 403, 404, 409 e 422 no PHPDoc.
As rotas constam em `tests/ci/routes-expected.json` e o contrato em `tests/openapi/native-pilot.mjs`
(com a verificação negativa deliberada preservada); os arquivos oficiais não são editados à mão.
As faturas de venda neutras (#400) não adicionam rotas nem tipos: `records` e
`controls` de `LibreFinanceNeutralImportReview` são mapas genéricos que passam a
incluir `invoices`, `invoice_lines`, `invoices_total` e `invoices_outstanding`, e
`native-pilot.mjs` tem a verificação negativa deliberada dos controles exatos.

O cancelamento comercial de um documento emitido e não pago (#374) é a operação
tipada `InvoiceController::cancel` (`POST /api/spaces/{spaceId}/invoices/{invoiceId}/cancel`),
com o tipo `LibreFinanceInvoiceCancelled` (resposta 200) e o campo `cancellation`
de `LibreFinanceInvoiceDetail` (objeto tipado anulável, sem envoltório `allOf`), ambos em
`lib/ResponseDefinitions.php`. `expectedVersion` e `reason` são obrigatórios; os erros
401, 403, 404, 409 e 422 estão no PHPDoc. A rota consta em `tests/ci/routes-expected.json`.
Os três arquivos oficiais são regenerados apenas pelo nextcloud/openapi-extractor;
`tests/openapi/native-pilot.mjs` valida o contrato e falha com uma mensagem explícita
de especificação desatualizada quando a operação não existe.

O editor nativo de rascunhos com desconto exato e vários componentes de imposto (#444)
não adiciona rotas nem tipos: usa `InvoiceController` (`POST`/`PUT` de faturas) e os tipos
existentes `LibreFinanceInvoiceLineInput` (`taxRuleId?`, `taxRuleIds?`, `discountMinor?`),
`LibreFinanceTaxSnapshot` e `LibreFinanceTaxComponent` em `lib/ResponseDefinitions.php`.
Nenhum arquivo gerado é editado; o nextcloud/openapi-extractor segue como único gerador.

A evidência do documento original de faturas importadas (#435) é o campo somente
leitura `sourceEvidence` de `LibreFinanceInvoiceDetail` (`GET /api/spaces/{spaceId}/invoices/{invoiceId}`,
capacidade `invoice.read`): objeto tipado anulável, sem envoltório `allOf`, com
`number`, `notes`, `orderReference` e `reference` anuláveis e `status` obrigatório;
é `null` para documentos não importados. Nenhuma rota nova foi criada, portanto
`tests/ci/routes-expected.json` não muda. Os três arquivos oficiais são regenerados
apenas pelo nextcloud/openapi-extractor; `tests/openapi/native-pilot.mjs` falha
deliberadamente quando a especificação foi gerada antes de `sourceEvidence`.

A confirmação em lote de conciliação (#375) é a operação tipada
`ReconciliationController::confirmBatch` (`POST .../reconciliation-matches/batch`),
com os tipos `LibreFinanceReconciliationBatch*` em `lib/ResponseDefinitions.php`;
`tests/openapi/native-pilot.mjs` valida o corpo e os resultados por par, inclusive
os resultados `unknown_commit` (COMMIT interrompido, estado desconhecido) e
`not_attempted` (par nunca tentado), contados em `summary.unverified`.

## Gerar e validar

    composer install --working-dir=vendor-bin/openapi-extractor
    npm ci
    composer openapi
    composer openapi:check
    npm run test:openapi

O comando Composer executa diretamente generate-spec em OpenAPI 3.0.3,
como no LibreSign. Versionar os três arquivos oficiais: [escopo padrão
](../openapi.json), [administração](../openapi-administration.json) e
[especificação completa](../openapi-full.json). Todos integram o pacote
do aplicativo. A versão do documento é independente da versão do app.

A exportação OFX derivada (`GET /spaces/{spaceId}/transactions/export`) é
uma operação tipada em `BankingController::exportOfx`: parâmetros
`bankAccountId`, `from`, `through`, `correctionSourceId` e `requireVerified`,
resposta 200 `application/x-ofx` (`DataDownloadResponse`, cabeçalhos
`X-LibreFinance-Derived: true` e `X-LibreFinance-Source-Status`) e erros
estáveis `LibreFinanceError`. O diagnóstico de saldo de extrato (`POST /spaces/{spaceId}/statement-balance`,
`BankingController::statementBalance`, somente leitura, `bank.read`) retorna
`LibreFinanceBankStatementBalance`, com valores desconhecidos como `null` e
`certified` sempre falso (`pendingLedgerOnlyMinor` e os demais totais são `?int`:
`null` quando não avaliados ou fora do intervalo exato). O corpo
`statementBalanceMinor` é declarado como `int|null` (opcional; omissão, `null` e
`0` são válidos) e lido sem tipo nativo para que o framework não trunque valores
fracionários; o esquema publicado e gerado é somente `integer|null`. Texto
inteiro canônico é uma tolerância de compatibilidade em qualquer tipo de corpo,
lido exatamente, mas não declarada no esquema gerado (clientes gerados devem
enviar inteiros). Qualquer outro valor (inclusive texto vazio) retorna 422 `invalid_statement_amount`. A importação aceita `sourceFileId` e
`supersedesSourceId`; os tipos `LibreFinanceBankStatementSource`,
`LibreFinanceBankTransaction` e `LibreFinanceBankImportResult` vêm de
`lib/ResponseDefinitions.php`. Os JSONs são regenerados apenas pelo extrator.

As alocações de dimensão em lançamentos são tipadas em `JournalController`:
`create` aceita `allocations` (`list<LibreFinancePostingAllocationInput>`,
opcional) e três leituras paginadas por `afterId` (`journalAllocations`,
`postingAllocations`, `valueAllocations`) retornam
`LibreFinancePostingAllocationPage` (`allocations`, `nextAfterId` ou `null`;
`amountMinor` inteiro, IDs de dimensão em texto, `reversalOfId` anulável).
O contrato é descrito em [API](API.md#posting-dimension-allocations);
`tests/openapi/native-pilot.mjs` rejeita uma especificação desatualizada.

O check executa novamente o extrator em um diretório temporário, compara
todos os artefatos byte a byte e verifica a cobertura exata do inventário
de rotas, além dos contratos de domínio. Não ignorar documentação ausente
nem substituir a validação por um pós-processador.

Verificação negativa de especificação desatualizada: npm run test:openapi
copia os três arquivos para um diretório temporário, altera uma operação
e um byte nas cópias e confirma que a comparação byte a byte e de inventário
rejeita as cópias alteradas e aceita as originais. Os arquivos versionados
não são modificados.

## Autenticação, autorização e tipos

- As rotas usam o formato nativo Nextcloud /index.php/apps/librefinance/api/.
  A autenticação é a do Nextcloud, incluindo senha de aplicativo e os
  cabeçalhos exigidos pelo framework.
- Usar o escopo padrão para APIs normais e o administrativo para as
  operações administrativas. Excluir páginas HTML explicitamente.
  O escopo de documentação não altera as permissões do serviço.
- Declarar os status HTTP, os corpos, os erros e os tipos MIME reais.
  Os controllers de logos documentam também os cabeçalhos de cache.
- Manter campos opcionais, nulabilidade, valores monetários exatos e
  requisitos de acesso em conformidade com o comportamento do código.
- Os aplicativos opcionais possuem contratos próprios. O teste de rotas
  instaladas confere o núcleo e as extensões habilitadas separadamente.

## Restrições do extrator oficial

A versão atual não representa todas as restrições de negócio em campos
estruturados. A exigência do cabeçalho MCP 2025-06-18, o limite de 32768
bytes e o identificador hexadecimal de 64 caracteres da prévia de IA
são documentados nos controllers e exigidos pelos serviços. Os testes HTTP
verificam essas condições, incluindo o consentimento explícito. O corpo
MCP documenta JSON-RPC 2.0, identificadores inteiros ou strings e os
parâmetros do método. As ferramentas disponíveis são somente de leitura.

Limitações verificadas do extrator oficial, sem alteração do comportamento
em execução:

- O parâmetro de cabeçalho mcp-protocol-version é emitido como opcional e
  o extrator avisa que cabeçalhos personalizados deveriam começar com x-.
  O cabeçalho é obrigatório: sem ele o servidor responde 400 com id nulo.
- O mapa vazio de custom_fields, codificado pelo PHP como [], é publicado
  como array de strings, pois o OpenAPI 3.0.3 exige items em todo array e o
  extrator não expressa maxItems 0 com items válido. O esquema é mais amplo
  que o contrato real, que continua sendo somente []; essa exigência é
  mantida nesta prosa e nos testes HTTP.
- Valores nulos em custom_fields (campo limpo, por exemplo {"7":null}) e o
  id nulo de erros MCP comuns (por exemplo id booleano, HTTP 200 com erro
  -32600) são representados com null em uma alternativa tipada, via o alias
  LibreFinanceNullableString (?string), e não com nullable em uma união sem
  tipo. As demais alternativas (string, inteiro, número, booleano) não mudam.
- expectedRevision dos dois DELETE de períodos fiscais é obrigatório no
  esquema oficial. A assinatura aceita null apenas para converter uma
  requisição sem revisão no erro de domínio 422 invalid_revision, tal
  como a revisão 0. O mínimo 1 é documentado; não usar a anotação
  positive-int, pois o dispatcher rejeitaria valores inválidos antes do
  serviço e mudaria o contrato HTTP de 422 para 400.
- O id nulo dos erros de transporte MCP (400, 403, 413) é emitido como
  nullable sem tipo: o extrator não gera uma restrição somente-nula (enum
  [null]) a partir de um tipo PHP. A definição de origem permanece id: null;
  a suíte HTTP verifica o identificador explicitamente nulo em erros 400 e
  413. O id das respostas MCP comuns é inteiro ou string, ou null nos erros
  de requisição inválida (por exemplo id booleano), como descrito acima.
- previewHash e consent de ai/analyze e a data da consulta de períodos
  fiscais são obrigatórios no esquema. As assinaturas recebem null para
  manter as respostas de domínio existentes quando o cliente omite um
  parâmetro: 409 ai_preview_changed ou 422.
- Na atualização de preços e na revisão do pai de uma dimensão, constantes
  de omissão com valor PHP null mantêm a compatibilidade do dispatcher.
  O extrator oficial não emite default para essas expressões simbólicas.
  Assim, um cliente não recebe uma instrução de limpar o valor por padrão.
  A presença efetiva da chave, não o valor padrão PHP, determina se o campo
  deve ser preservado ou limpo.
- Os campos de perfil de contato e taxRuleId em linhas de documento aceitam
  null explícito, além de manter os tipos anteriores quando informados.
- parentId de valores de dimensão aceita inteiro, string decimal (por
  exemplo "42") ou null. A anotação PHPDoc (?int)|string mantém nullable
  na alternativa inteira de oneOf, em vez de no invólucro, preservando
  os três tipos em OpenAPI 3.0.3 sem transformar a saída do extrator.
  Omitir o campo na atualização mantém o pai atual; null move ao topo.
  O servidor valida os limites e o formato decimal do identificador.
- O corpo MCP, jsonrpc e method são obrigatórios no esquema de requisições
  conformes; id e params continuam opcionais (notificações não têm id).
  Por compatibilidade, o controlador mantém o HTTP 202 sem corpo para
  notifications/initialized mesmo se um cliente legado omitir ou enviar
  outra versão de jsonrpc. As demais requisições continuam validadas pelo
  serviço; isso não concede acesso nem executa uma ferramenta.
- Os identificadores de definições e valores de dimensões são strings nas
  respostas, mas os parâmetros de caminho são inteiros no roteamento; o
  cliente deve enviar o valor decimal.
- Operações de administração de grupos SaaS e de políticas de instância
  permanecem no escopo padrão; o acesso exige administrador da instância
  no serviço, independentemente do escopo da documentação.

## Hierarquia de contas

O grupo de contas e razão inclui mudança de tipo, movimentação de pai,
listagem, prévia e aplicação de modelos. A aplicação retorna 201 quando
cria contas, ou 200 na confirmação sem contas a criar. Se uma aplicação
criou contas e a resposta se perdeu, reenviar o mesmo previewHash retorna
422 preview_stale, não 200: o cliente deve solicitar uma nova prévia e
inspecionar create. Enquanto as contas criadas existirem, o mesmo digest
continua obsoleto (422). Se elas e seus grupos forem excluídos e o estado
coberto voltar ao da prévia, o hash antigo volta a coincidir e recriaria
as contas (201); após qualquer resultado incerto, solicite uma nova
prévia e confira sua lista create antes de confirmar. O servidor
exige o campo parentId em PUT /accounts/{accountId}/parent: null move à
raiz e omissão retorna 422 invalid_parent. O extrator pode representar
um parâmetro PHP anulável como opcional. Na edição combinada, omissão
preserva o pai e null move à raiz; não publicar default null nessa
operação. parentId aceita apenas inteiro positivo até 9007199254740991
ou null. clientRequestId é opcional, tem de 8 a 64 caracteres de
A-Z, a-z, 0-9, sublinhado ou hífen, e o serviço valida essas restrições.
Os valores exatos de rollup_minor_exact são strings; rollup_minor é
anulável quando o total excede o intervalo inteiro. As regras de
idempotência, autorização, ciclos e limites são verificadas nos testes
HTTP de account-deletion.php e não dependem do esquema gerado.

## Evidencia financeira

As operacoes de EvidenceController usam os tipos PHP
LibreFinanceEvidence, LibreFinanceEvidenceRedacted e
LibreFinanceEvidenceRevoked. Link (201) e read (200) retornam uma
referencia completa ou a forma redigida de cinco campos
(contractVersion, spaceId, evidenceId, state, status). A forma redigida
nao inclui identificador de arquivo, hash, caminho ou bytes; status e
sempre unavailable. Revoke (200) e idempotente e retorna somente a forma
revogada. Download (200) de original usa application/octet-stream,
Cache-Control: private, no-store, Content-Disposition: attachment e
X-Content-Type-Options: nosniff; uma versao indisponivel ou referencia
derivada retorna 409 evidence_unavailable.

A listagem por assunto (GET /evidence) usa LibreFinanceEvidenceList, paginada
por cursor (limit, beforeId; hasMore e nextCursor na resposta), sem leitura do
conteudo. O status unverified vale apenas para referencias ativas cujo arquivo
o ator ainda acessa nativamente; referencias revogadas ou arquivos inacessiveis
retornam uma entrada redigida com status unavailable.
Cada item do confirm e linked (apenas evidence, objeto completo ou redigido) ou
refused (apenas error, codigo string). Nenhum dos dois declara membro somente
null, que o extrator publicaria como {nullable: true} sem tipo e aceitaria
qualquer valor; o esquema nao aceita string em evidence.

Preview (POST /evidence/preview) e confirm (POST /evidence/confirm) usam
LibreFinanceEvidencePreview, LibreFinanceEvidenceConfirm e os itens
LibreFinanceEvidencePreviewItem e LibreFinanceEvidenceConfirmItem. O preview
e somente leitura e nunca devolve nome, caminho ou bytes; o confirm declara 409
(evidence_stale_workspace, evidence_stale_revision) e 422
(evidence_ambiguous_selection). Os tres artefatos OpenAPI sao regenerados
pelo extrator oficial, nunca editados.

O limite de 1 a 50 itens de items (preview e confirm): o tipo non-empty-list
faz o extrator oficial emitir minItems: 1 nos dois corpos de requisicao, mas
o limite superior maxItems 50 nao e expressavel no esquema gerado. O servidor
impoe o limite e responde 422 invalid_evidence_reference para 0 ou 51 itens.
Nenhum esquema gerado foi editado a mao para expressar o limite.

O servidor aplica as regras de kind/derivativeId e do par
subjectType/subjectId, inclusive 422 para combinacoes invalidas. O ID de
arquivo e um inteiro JSON exato de 1 a 9223372036854775807; clientes
devem preservar literais maiores que Number.MAX_SAFE_INTEGER, sem
arredondar nem converter em string. Os identificadores de assunto
respeitam o token de 1 a 96 caracteres do servidor. O extrator 3.0.3
gera o corpo plano e a alternativa nullable tipada para derivativeId;
nao expressa integralmente as condicoes entre campos, o limite exato
de todos os inteiros ou additionalProperties: false nas formas
redigidas. A fonte dessas regras continua sendo o codigo PHP; os testes
HTTP de company-logo.php e saas-image-responses.php verificam os
contratos reais e os controles de autorizacao.

O cabeçalho OCS-APIRequest em link, read e revoke e declarado pelo
extrator como obrigatorio. O middleware Nextcloud tambem aceita
requesttoken valido junto da sessao autenticada; o token nao autentica
sozinho. Download dispensa CSRF e aceita autenticacao nativa. Os
cookies sao especificos da instalacao. O framework pode retornar 401
com message, 403 com message ou sem corpo se Accept inclui html, ou
redirecionar (302/303) antes de executar a acao; 412 tambem pode ser
gerado pelo middleware CSRF. Nao confundir estes retornos com os erros
JSON do controller. Em redirecionamentos, confirmar a sessao e repetir
a solicitacao original quando necessario, sem presumir que o POST
foi executado. Ver docs/API.md para os detalhes de cada resposta.

## Plano de mapeamento de importação

A operação auditInconsistencies de ReportController
(`GET /api/spaces/{spaceId}/audit-inconsistencies`) é somente leitura e usa o
tipo LibreFinanceAuditInconsistencies de lib/ResponseDefinitions.php com as
respostas 200/403/404/409/422/429 declaradas no PHPDoc. O extrator oficial do
Nextcloud é o único gerador; tests/openapi/native-pilot.mjs inclui uma
verificação negativa de especificação desatualizada.

A operação mapping-plan de ImportController (importação de origem) usa os
tipos LibreFinanceImport* de lib/ResponseDefinitions.php e os atributos do
controller como única fonte do contrato. É uma prévia sem escrita: não altera
registros financeiros nem cadastros, e a aplicação confirmada continua sendo
a operação import, que aceita opcionalmente planHash, destinationCompanyId,
cutoff, limit e offset e devolve replayed, planHash, offset, nextOffset e items
(campos opcionais, compatíveis). A operação report (import-report) é somente
leitura. O extrator oficial do Nextcloud é o único gerador; o teste
tests/openapi/native-pilot.mjs inclui uma verificação negativa de
especificação desatualizada. Faturas de compra históricas (`bill`) reutilizam as
mesmas operações, sem rota nova: os tipos LibreFinanceImportCoverage,
LibreFinanceImportMappingRecord (campo opcional `unmappedFields`) e
LibreFinanceImportReport ganham o tipo `bill`, e os rótulos 409
(`import_bill_total_mismatch`, `import_bill_status_review`) vêm do controller.
O perfil de contato histórico (#434) reutiliza as mesmas operações, sem rota nova:
`LibreFinanceImportRecord` ganha o campo opcional `profile`
(`LibreFinanceImportContactProfile`, com `LibreFinanceImportContactAddress`)
em lib/ResponseDefinitions.php. O corpo `batch` continua um objeto genérico; a
regeneração do OpenAPI é feita somente pelo extrator oficial.
Ver [mapeamento de migração](MIGRATION-MAPPING-V1.md).

## Provedores de origem de importação

`GET .../import-sources` e `POST .../import-sources/{sourceId}/preview` são
operações somente leitura do `ImportController`, tipadas por
`LibreFinanceImportSourceList` e `LibreFinanceImportSourcePreview` em
`lib/ResponseDefinitions.php`. Os três arquivos OpenAPI são gerados
exclusivamente pelo extrator oficial (`composer openapi`); nunca edite o JSON.
`tests/openapi/native-pilot.mjs` falha deliberadamente se a especificação gerada
estiver desatualizada e verifica que o descritor de provedor não tem campo de
escrita, credencial ou URL.

## Resumos financeiros (#402)

As operações financialSummary, financialSummaryDetail e financialSummaryExport
de ReportController usam os tipos LibreFinanceFinancialSummary*,
LibreFinanceSummary* de lib/ResponseDefinitions.php e os atributos do
controller como única fonte do contrato; o extrator oficial gera o JSON e
nenhum arquivo gerado é editado à mão. Totais são strings decimais inteiras
(`incomeMinor`, `expenseMinor`, `resultMinor`, `outputTaxMinor`, …), campos
que não se aplicam ao relatório são omitidos, os valores de uma linha cuja
evidência é indisponível são `null`, e `limited`/`limitations`/`equivalence`
declaram os limites. As rotas respondem 403, 404, 409 (detalhe e exportação),
422 e 429 (com `Retry-After`). tests/openapi/native-pilot.mjs verifica o
contrato e inclui verificações negativas de especificação desatualizada; as
rotas estão em tests/ci/routes-expected.json.

## Aging de contas a pagar e a receber

As operações ageing, ageingDetail e ageingExport de ReportController usam os
tipos LibreFinanceAgeing* de lib/ResponseDefinitions.php e os atributos do
controller como única fonte do contrato; o extrator oficial gera o JSON e
nenhum arquivo gerado é editado à mão. Totais por moeda e por faixa são
strings decimais inteiras (`outstandingMinor`), os limites das faixas são
expostos em `bucketBoundaries`, e `outstandingMinor` por título é `null`
quando a evidência histórica está indisponível. As três rotas respondem 403,
404, 422 e 429 (com `Retry-After`). O teste tests/openapi/native-pilot.mjs
verifica o contrato e inclui uma verificação negativa de especificação
desatualizada. A rota de inventário está em tests/ci/routes-expected.json.

A operação migrationControlTotals de ReportController
(`GET /spaces/{spaceId}/migration-control-totals?cutoff=`) usa o tipo
LibreFinanceMigrationControlTotals de lib/ResponseDefinitions.php; o extrator
oficial gera o JSON. `minor` é string decimal inteira, `scale` é inteiro e as
respostas são 200, 403, 404, 422 e 429 (com `Retry-After`). O teste
tests/openapi/native-pilot.mjs verifica o contrato e uma especificação
desatualizada.

A operação cutoverReconciliation de ReportController
(`POST /spaces/{spaceId}/cutover-reconciliation`, somente leitura) usa o tipo
LibreFinanceCutoverReconciliation de lib/ResponseDefinitions.php; o extrator
oficial gera os três artefatos. O corpo traz `sourceWorkspaceId`, `currency`,
`scale`, `cutoff` e `sourceControls` (`name` e `minor` em string). O resultado
é `matched`, `different` ou `unverified` por controle; as respostas são 200, 403,
404, 409, 422 e 429 (com `Retry-After`). A igualdade prova apenas os quatro
controles declarados, sem equivalência contábil nem atestação da origem. O
teste tests/openapi/native-pilot.mjs verifica o contrato e a ausência da rota; a
rota está em tests/ci/routes-expected.json.

A operação partySnapshot de InvoiceController
(`GET /spaces/{spaceId}/invoices/{invoiceId}/party-snapshot`, somente leitura,
issue #445) usa o tipo LibreFinanceInvoicePartySnapshot de
lib/ResponseDefinitions.php (`status` `verified` ou `unknown`, `snapshot`
anulável); o extrator oficial gera os três artefatos. As respostas são 200, 401,
403, 404 e 422. O teste tests/openapi/native-pilot.mjs verifica o contrato e a
verificação negativa deliberada de especificação desatualizada; a rota está em
tests/ci/routes-expected.json.

As seis rotas de conexão bancária (#332: `connections`, `connection`,
`createConnection`, `pauseConnection`, `resumeConnection`, `revokeConnection`
em `BankingController`) são descritas apenas por atributos e tipos de
`ResponseDefinitions` (`LibreFinanceBankConnection*`); o extrator oficial gera
os três artefatos. `native-pilot.mjs` exige `expectedVersion` nas ações,
rejeita campos de credencial bruta no corpo de criação e inclui a verificação
negativa de especificação desatualizada. Handoff público: o corpo aceita
somente a referência `provedor/space-N/account-N`; a execução por um futuro
worker usa um ator de serviço próprio (ver [módulos](MODULES.md)). Em #387 o corpo
de `createConnection` ganha `providerAccountRef` **opcional** (1–20 dígitos, não
secreto, autorização do operador e não verificação de titularidade) e a resposta
`LibreFinanceBankConnection` ganha `providerAccountBound` e `providerAccountMask`;
o valor completo nunca é retornado. A rota
`setConnectionAutoSync` (#372, `POST .../connections/{connectionId}/auto-sync`,
corpo `enabled` e `expectedVersion`) e o campo `autoSync` de
`LibreFinanceBankConnection` também vêm só dos atributos e tipos do controlador;
`native-pilot.mjs` exige o corpo da rota. O extrator oficial regenera os artefatos.

Ver [MCP e IA](MCP-AI.md), [contratos HTTP](API.md) e
[testes](TESTING.md). Uma especificação válida isoladamente não
comprova autorização nem equivalência contábil. As suítes de integração,
Behat e E2E continuam necessárias.

## Fechamento e reabertura de períodos fiscais

`FiscalPeriodController::closePeriod` (`POST .../fiscal-periods/{periodId}/close`)
e `reopenPeriod` (`POST .../fiscal-periods/{periodId}/reopen`) exigem a
capacidade `workspace.configure`, uma `expectedRevision` e um `reason`
obrigatórios. Revisão defasada responde 409; a ausência de motivo ou de
revisão responde 422. A reabertura nunca concede acesso adicional ao
espaço. Um lançamento, estorno ou vínculo novo datado em período fechado
responde 409 `fiscal_period_closed` nas rotas de lançamento e estorno
(`JournalController`) e também nas rotas de pagamento e de obrigação
(mapa compartilhado de `ApiController`). `expectedRevision` e `reason`
são anuláveis na assinatura apenas para que a omissão chegue ao serviço
e responda 422 (`invalid_revision`, `invalid_fiscal_reason`), como nas
rotas DELETE. Contenção transitória no
fechamento ou na reabertura é repetida pelo servidor, de forma limitada, em
nova transação; só se persistir após as tentativas responde 409
`fiscal_period_busy`, e então basta repetir a requisição. Na criação de
lançamento, repetir a mesma requisição com o mesmo `externalKey` e conteúdo
idêntico devolve o lançamento anterior (`replayed: true`) sem novo lançamento.
O estorno não tem chave do cliente: repetir o pedido autorizado de estorno do
mesmo lançamento original devolve o estorno existente, sem novo lançamento.
A alocação manual de pagamento de fatura (`POST .../invoices/{invoiceId}/allocations`)
ganha o campo opcional `operationKey` e o campo de resposta `replayed`, de forma
aditiva: o replay exato responde 200 (novo registro 201), uma carga diferente com a
mesma chave responde 409 `idempotency_conflict` e uma chave inválida 422
`invalid_idempotency_key`. Os artefatos OpenAPI são regenerados apenas pelo
extrator oficial a partir dos metadados do controlador.
um fechamento ou uma reabertura já confirmada com o mesmo
`expectedRevision` responde 409 `revision_conflict`; recarregue o período
antes de agir de novo. Os tipos de resposta ficam em
`lib/ResponseDefinitions.php`; o extrator oficial gera os três arquivos
a partir deles, sem edição manual.
