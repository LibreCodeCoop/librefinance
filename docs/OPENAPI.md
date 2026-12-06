<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# LibreFinance API e OpenAPI 3.1

A API nativa usa atributos `#[FrontpageRoute]` nos métodos dos controllers
PHP do núcleo e do aplicativo opcional NFS-e. Não existe arquivo
`appinfo/routes.php`: o controller define a rota. A especificação
[openapi.json](../openapi.json) é gerada a partir dos atributos reais e dos
contratos JSON declarados; o gerador falha diante de um formato não
reconhecido, em vez de omitir silenciosamente uma operação.

## Autenticação e autorização

- A API não é pública. Requer identidade Nextcloud, sessão autenticada com
  proteção CSRF própria do Nextcloud ou senha de aplicativo para clientes API
  (incluindo Behat/MCP). Nunca implemente autenticação paralela por empresa.
- Os parâmetros `spaceId`, `contactId`, `journalId`, etc. não concedem
  permissão. PHP verifica o papel no espaço e a entidade associada ao espaço
  antes de selecionar, criar ou atualizar dados.
- Um recurso de outro espaço pode retornar 404 para não permitir sua
  enumeração. Erros de estado/duplicação usam 409 e validações de negócio 422.
- Operações `POST`, `PUT` e `DELETE` não aceitam ignorar CSRF na
  interface. Não instale outros provedores de autenticação por conta própria.
- A documentação cobre as operações extraídas diretamente dos controllers na revisão
  atual; cada PR deve verificar contagem e diferença real de rotas.

### Gerar e validar

No diretório do núcleo, sem exigir aplicativos opcionais:

```sh
composer openapi
composer openapi:check
npm ci --include=dev
npm run test:openapi
```

O segundo comando falha quando uma mudança de rota torna o JSON obsoleto.
O arquivo gerado e versionado fica em `openapi.json` na raiz do
aplicativo, como esperado pelo OCS API Viewer. A instalação Nextcloud recebe
o arquivo pronto; não há geração no runtime nem escrita no diretório do app.
O CI gera/valida a especificação durante o desenvolvimento e rejeita
alterações de controllers sem atualização da especificação.
As extensões opcionais mantêm especificações próprias em seus repositórios.
Quando o código NFS-e está disponível, a opção `--check-extensions`
verifica os contratos agregados sem incorporá-los ao OpenAPI do núcleo.
O gerador também rejeita novas rotas mutáveis não declaradas na tabela de
contratos. O terceiro valida OpenAPI 3.1 via biblioteca Swagger Parser e
verifica segurança, parâmetros, consentimento IA e leitura MCP.

### Extrator nativo (piloto do histórico de taxas)

O pacote oficial `nextcloud/openapi-extractor` está isolado em
`vendor-bin/openapi-extractor`, com dependências travadas no composer.lock
e sem dependência de runtime. Os controllers declaram os atributos
`OpenAPI`, os parâmetros, os status e os tipos de resposta em PHPDoc;
`lib/ResponseDefinitions.php` define os tipos compartilhados
`LibreFinance<Domínio><Forma>`, importados por `@psalm-import-type`.
O padrão é o mesmo do LibreSign: o comando oficial `generate-spec`
é a fonte da especificação nativa.

Para executar o piloto e os testes de contrato:

```sh
composer install --working-dir=vendor-bin/openapi-extractor
npm ci --include=dev
composer openapi:pilot
```

O teste `tests/openapi/native-pilot.mjs` agora executa o extrator oficial
sobre o aplicativo completo, não sobre cópias parciais de controllers.
Em diretórios temporários descartáveis, gera os escopos padrão,
administração e completo em OpenAPI 3.1.0 e 3.0.3 (este último mantém as
verificações existentes de nulabilidade do grupo comercial). Em cada
dialeto, verifica que os escopos são disjuntos e que a especificação
completa contém exatamente todas as operações de API do inventário
versionado de rotas instaladas. A única exclusão no núcleo é a página
HTML. Também compara a identidade das operações com a especificação
legada e conserva as verificações de cada grupo. O teste não altera o
`openapi.json` público e não substitui as suítes HTTP instaladas.

#### Cobertura completa de rotas, antes do corte definitivo (#188)

Os controllers de IA, MCP e candidatos à conciliação também possuem
metadados nativos. A anotação `RequestHeader` documenta os cabeçalhos
MCP usados no controller, com os mesmos nomes HTTP (sem distinção de
maiúsculas/minúsculas), protocolo 2025-06-18 e limite de 32768 bytes.
Não foram alterados autenticação, autorização, parâmetros PHP, regras
de validação nem os envelopes JSON-RPC.

O teste de inventário completo protege contra rotas perdidas, mas não
constitui prova de equivalência semântica dos schemas. Antes da troca
de `composer openapi` e `composer openapi:check`, ainda é necessário:

- Representar o corpo JSON-RPC lido por `IRequest::getParams()`, a
  obrigatoriedade e o valor aceito do cabeçalho de protocolo MCP, e o
  contrato de ferramentas somente leitura sem perder a informação
  legível por clientes. O extrator travado documenta os cabeçalhos por
  descrição, mas não infere o corpo lido dessa forma.
- Preservar as restrições de consentimento, fingerprint de 64
  caracteres hexadecimais, datas, moedas e limites relevantes das
  respostas. A documentação nativa já declara os literais e intervalos
  expressáveis pelo PHPDoc; isso não substitui as restrições que a
  versão travada ainda não representa.
  Em parâmetros de entrada, `int<min, max>` e aliases como
  `non-negative-int` também são interpretados pelo dispatcher do Nextcloud:
  não podem substituir a validação do serviço quando isso muda 422 para
  400. A janela de conciliação e o cursor mantêm o tipo PHPDoc `int` e
  documentam os limites e a rejeição 422 na descrição; as restrições dos
  valores de resposta continuam expressas nos tipos.
- Qualificar a mudança de caminhos/base URL, IDs das operações,
  esquemas de autenticação, status reais (em vez dos provisórios do
  legado) e nulabilidade no dialeto escolhido. O resultado 3.1.0
  ainda pode usar `nullable`, palavra-chave de 3.0.
- Verificar as respostas ainda genéricas, por exemplo as do período
  fiscal, com os contratos efetivamente retornados pelos serviços.
  Reexecutar os testes de rotas instaladas, compatibilidade com apps
  opcionais e rejeição deliberada de especificação obsoleta na revisão
  integrada.

Até comprovar esses requisitos, manter o contrato público existente;
não modificar o runtime para acomodar limitações de documentação, não
ignorar erros do extrator e não introduzir um segundo gerador.

A suíte HTTP instalada `tests/integration/currency-rate-history.php`
continua obrigatória para comprovar comportamento, autorização,
validação e respostas reais. O piloto não prova paridade completa:
o legado registra 201 para criação de taxa (o HTTP retorna 200), marca
`sourceMinor` obrigatório (o PHP aceita ausência e o serviço rejeita com
422) e omite 401. O extrator também gera a descrição de autenticação e
o cabeçalho OCS-APIRequest conforme suas convenções; a equivalência
desses metadados, nulabilidade, limites e demais restrições do contrato
público deve ser verificada antes do corte final. Não alteramos URLs,
envelopes, métodos nem autenticação para acomodar o extrator.

### Grupo nativo: importação bancária, relatórios, importação de origem e inventário (#186)

Os controllers `BankingController`, `ReportController`,
`SavedReportController`, `ImportController` e `InventoryController`
declaram `#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]`, PHPDoc de parâmetros
e tipos de resposta `LibreFinance<Domínio><Forma>` em
`lib/ResponseDefinitions.php` (`LibreFinanceBank*`, `LibreFinanceReport*`,
`LibreFinanceLedger*`, `LibreFinanceSavedReport*`, `LibreFinanceImport*`,
`LibreFinanceInventory*`; o erro compartilhado é `LibreFinanceError`).
Código PHP executável, URLs, métodos, nomes de parâmetros e regras de acesso
não mudaram. As 22 operações do grupo são: banking (6: providers,
transactions, transfers, imports/preview, imports, match), relatórios (6:
profit-loss, trial-balance, cash-flow, general-ledger, export e journal),
relatórios salvos (5), importação de origem (4: source-accounts, coverage,
preview, import) e inventário (1: inventory-preview).

O teste `tests/openapi/native-pilot.mjs` executa, em um segundo diretório
temporário, o mesmo `generate-spec` travado sobre esses cinco
controllers, junto com `ApiController` e `RateHistoryController`: o
`ResponseDefinitions.php` é compartilhado e o extrator rejeita esquemas
não usados (`ExchangeRate*`) quando o controller de taxas não é
varrido. As operações de taxas são excluídas das asserções do grupo, que valida o inventário de rotas (22 operações), parâmetros e
corpo, status, campos obrigatórios das respostas, o formato de erro e a
semântica de valores exatos (valores monetários do razão em string
decimal, inteiros em unidades menores nos demais relatórios).
Semânticas preservadas e documentadas:

- `POST /imports` responde 201 e `POST /saved-reports` responde 201; os
  demais sucessos respondem 200 (inclusive `POST /import` de origem).
- O razão geral e sua exportação podem responder 409 (`ledger_report_changed`)
  e 429 com o cabeçalho `Retry-After: 5` (`ledger_report_busy`).
- A prévia de importação bancária devolve 200 com `fileError` e
  `ready: false` para arquivo malformado ou não suportado.
- O mapeamento de erros de `ReportController` não retorna 401
  (`authentication_required` cai em 422 no código existente); isso não foi
  alterado. O extrator pode acrescentar 401 por convenção própria.
- Nenhuma rota do grupo devolve binário ou HTML; todas são JSON.

Limites reais deste grupo: a rota
`GET .../transactions/{transactionId}/reconciliation-candidates`
(`ReconciliationController`) pertence ao domínio de conciliação, mas não
está entre os arquivos adaptados aqui; permanece somente na especificação
pública legada e deve ser adaptada antes do corte da issue #188. As
suítes HTTP instaladas existentes continuam sendo a evidência de
comportamento; este teste não executa respostas reais contra os esquemas.
O `openapi.json` público e a CI não foram alterados.

### Grupo nativo: contas, lançamentos, atividade, movimentações, transferências e formas de pagamento (#184)

Os controllers `AccountController`, `JournalController`,
`ActivityController`, `MovementController`, `TransferController` e
`PaymentMethodController` declaram `#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]`
em cada método com `#[FrontpageRoute]`, PHPDoc de parâmetros e tipos de
resposta em `lib/ResponseDefinitions.php` (`LibreFinanceAccount*`,
`LibreFinanceJournal*`, `LibreFinanceActivity*`, `LibreFinanceMovement*`,
`LibreFinanceTransfer*`, `LibreFinancePaymentMethod*`), reutilizando
`LibreFinanceError`. URLs, métodos, nomes de parâmetros, regras de acesso e
lógica de negócio não mudaram; o atributo `NoAdminRequired` já existia em todos
os métodos. Não há rota nova, portanto `tests/ci/routes-expected.json` não
mudou.

Inventário (20 operações, todas JSON, sem binário nem HTML):

| Controller | Operações | Sucesso |
| --- | --- | --- |
| Account (5) | GET/POST `/accounts`, PUT/DELETE `/accounts/{accountId}`, GET `/accounts/{accountId}/deletion` | POST 201; demais 200 |
| Journal (3) | GET/POST `/journals`, POST `/journals/{journalId}/reverse` | POST `/journals` 201; estorno 200 |
| Activity (1) | GET `/activity` | 200 |
| Movement (4) | POST `/movement-preview`, POST `/movement-import`, GET `/movement-coverage`, GET `/movement-reconciliation` | 200 (inclusive a importação) |
| Transfer (3) | POST `/transfer-preview`, POST `/transfer-import`, GET `/transfer-coverage` | 200 (inclusive a importação) |
| PaymentMethod (4) | GET/POST `/payment-methods`, PUT/DELETE `/payment-methods/{methodId}` | POST 201; demais 200 |

Semânticas preservadas:

- Erros usam o envelope `{"error": "<código>"}`; 401, 403, 404, 409 e 422
  são declarados conforme o mapa de erros existente de cada operação (por
  exemplo, 409 para `account_has_balance`, `account_in_use`,
  `idempotency_conflict`, `journal_claimed` e `payment_method_in_use`).
- O acesso é decidido no servidor pela capacidade do espaço
  (`accounts.read|manage`, `ledger.read|post|reverse`, `workspace.read`,
  `payment_methods.read|manage`; importações exigem módulo habilitado). Um
  recurso de outro espaço responde 404.
- Valores monetários são inteiros em unidades menores (`amountMinor`,
  `balance_minor`); nenhuma operação do grupo usa decimal em string.
- Campos de banco opcionais na criação e na atualização de conta só aparecem
  quando enviados em `bankDetails`; na listagem são sempre presentes e
  anuláveis. Os itens de atividade têm campos opcionais por origem
  (`totalMinor`, `paidMinor`, `reference`, `reversal`).

**Nota de compatibilidade (lançamentos).** `LedgerService::journals()` devolve
`created_at` e `reversed_journal_id` como saem do banco. Como o serviço não
foi alterado nesta etapa, `JournalController::index` normaliza apenas esses
dois campos: `created_at` como inteiro e `reversed_journal_id` como inteiro ou
`null` (o nulo é preservado). Em instalações cujo driver já devolvia números,
o JSON não muda; onde devolvia texto, passa a ser número. Os testes
`tests/integration/journal-reversal.php` verificam o inteiro de um estorno e o
`null` de um lançamento não estornado.

**Nota de compatibilidade (contas).** `LedgerService::accounts()` devolve
`logo_version` como sai do banco (texto numérico em alguns drivers). Como o
serviço não é alterado, `AccountController::index` normaliza apenas esse campo
para inteiro e preserva `null`, o mesmo padrão já usado por `CompanyService`.
`tests/integration/account-deletion.php` verifica que o campo é `null` ou
inteiro em toda conta listada.

O teste `tests/openapi/native-pilot.mjs` executa, em um terceiro diretório
temporário, o mesmo `generate-spec` travado sobre estes seis controllers,
`ApiController`, `ResponseDefinitions.php` e os grupos já adaptados, e valida o
inventário contra `tests/ci/routes-expected.json`, parâmetros, corpos, status,
campos obrigatórios, nulabilidade e os 201. Os controllers deste grupo agora
também são varridos pelas duas execuções anteriores, porque o arquivo de tipos
é compartilhado. Rotas excluídas explicitamente: `PageController`
(`librefinance.page.index`, HTML) e as rotas dos controllers ainda não
adaptados, listadas abaixo; nenhuma rota deste grupo é excluída.

**Conclusão do grupo: suíte que prova cada operação e qual runner a executa.**
Todas as suítes abaixo são scripts PHP executados por `tests/ci/smoke.sh` no
mesmo runtime do Nextcloud via `assert_integration_complete`, que exige o
marcador `ALL CHECKS PASSED`.

| Operações | Suíte | Runner |
| --- | --- | --- |
| Account (5): GET/POST `/accounts`, PUT/DELETE `/accounts/{accountId}`, GET `/accounts/{accountId}/deletion` | `tests/integration/account-deletion.php` (403/404/409 e tipos de `logo_version`); a corrida de exclusão em `account-deletion-race.php` | `basic.php` (lista da linha 355), que exige `journal-reversal.php`, que por sua vez exige estas suítes com o `TestHarness` compartilhado; elas também continuam executáveis isoladas (harness e marcador próprios) e `account-deletion` e `account-deletion-race` seguem na lista do bloco `LF_WITH_EXTENSIONS` |
| Journal (3): GET/POST `/journals`, POST `/journals/{journalId}/reverse` | `tests/integration/journal-reversal.php` | `basic.php` (lista da linha 355) |
| Activity (1): GET `/activity` | `tests/integration/activity-feed.php` (inclui os tipos int/null dos itens) | `basic.php`, via `journal-reversal.php`; seus checks entram no único `ALL CHECKS PASSED: N` do `basic.php` |
| Movement (4) e Transfer (3) | `tests/integration/domains/import.php` | lista de domínios da linha 359 |
| PaymentMethod (4) | `tests/integration/payment-methods.php` | lista da linha 355 |

`account-deletion-race.php` usa `TestHarness::parallel()`, isto é, requisições
`curl_multi` em um único processo, sem `fork` nem `exit` próprio; por isso foi
ligada da mesma forma. Nenhum controlador, `ResponseDefinitions`,
`routes-expected.json`, `native-pilot.mjs` ou `generate.php` mudou. Se a
revisão exigir que `smoke.sh` liste `activity-feed` e `account-deletion`
explicitamente, é preciso acrescentá-los à lista da linha 355 em
`tests/ci/smoke.sh`, que não é editável neste escopo.

Rotas excluídas do grupo: `PageController` (`librefinance.page.index`, HTML) e
as rotas do `ReconciliationController`, que continuam fora deste grupo e são
tratadas na issue seguinte.

Rotas restantes antes da issue #188 (os controllers de espaço, ambiente e
cadastros foram adaptados pelo grupo #187 abaixo): `TaxController`,
`InvoiceController`, `PaymentWorkflowController`, `ObligationController`,
`ReconciliationController`, `AiController` e `McpController`. O
`openapi.json` público, o `tests/openapi/generate.php` e a CI não foram
alterados.

### Grupo nativo: autoridade de espaço e ambiente, cadastros e logos (#187)

Os 17 controllers `CategoryController`, `CompanyController`,
`CompanyLogoController`, `BankAccountLogoController`, `ContactController`,
`CustomFieldController`, `DashboardLayoutController`, `EnvironmentController`,
`GovernanceController`, `ItemController`, `ModuleController`,
`SaasExternalInvitationController`, `SaasPolicyAuditController`,
`SaasPolicyController`, `SaasWorkspaceController`, `SearchController` e
`SpaceController` declaram `#[OpenAPI]` em cada método, PHPDoc de
parâmetros, status e tipos `LibreFinance<Domínio><Forma>` de
`lib/ResponseDefinitions.php` (`Category`, `Company`, `Contact`, `Item`,
`CustomField`, `DashboardLayout`, `Module`, `Search`, `Space`, `Governance`,
`Environment`, `SaasWorkspace`, `Invitation`, `Policy`, `PolicyAudit`; o erro
compartilhado continua sendo `LibreFinanceError`). `ApiController` é a classe
base, não tem rotas e não precisou de mudança. Código executável, URLs,
métodos, nomes de parâmetros e regras de acesso não mudaram.

As 89 operações do grupo: categorias (3), empresas (3), logo de empresa (3),
logo de conta bancária (3), contatos (3), campos personalizados (6), layout
do painel (3), ambientes (6), governança (13), itens (3), módulos (2),
convites externos (6), auditoria de políticas (4), políticas (16),
workspaces SaaS (2), busca (1) e espaços (12).

Semânticas preservadas e documentadas:

- As 11 rotas `/api/admin/...` de `GovernanceController` usam
  `OpenAPI::SCOPE_ADMINISTRATION`; o extrator as grava em
  `openapi-administration.json`, fora da especificação padrão. As rotas
  `GET /api/governance/capabilities` e `GET /api/spaces/{spaceId}/governance`
  ficam no escopo padrão. As rotas `/api/saas/v1/admin/...` de
  `EnvironmentController` e `SaasPolicyController` permanecem no escopo
  padrão, conforme o handoff acima (somente `/api/admin/...` é administração);
  a decisão pode ser revista na issue #188.
- Criações respondem 201 (categoria, empresa, contato, item, campos
  personalizados, espaço, workspace SaaS, convite, delegado, contexto
  gerenciado); os demais sucessos respondem 200 (inclusive upload e remoção
  de logo, que retornam `{companyId|accountId, logoVersion}`).
- `GET .../logo` devolve binário (`DataDisplayResponse`, `image/png`,
  `image/jpeg` ou `image/webp`) com `Cache-Control: private, no-store` e
  `X-Content-Type-Options: nosniff`; os erros 401/403/404/422 são JSON
  `{error}`. São as únicas rotas `NoCSRFRequired` do grupo (logo de empresa e
  de conta bancária); por isso o extractor oficial não emite o cabeçalho
  `OCS-APIRequest` nelas, e o teste do piloto afirma essa ausência.
- Na resposta de atualização de empresa, os campos de perfil (`contact_email`,
  `contact_phone`, `website`, `address_line1/2`, `city`, `region`,
  `postal_code`) só aparecem quando enviados; foram tipados como opcionais e
  anuláveis (`?string`), de modo que podem ser omitidos ou devolvidos como
  `null` quando o valor é limpo. `brand_color` é tipado como opcional e não
  anulável.
- Os status vêm de `ApiController::respond` e dos serviços: 409 para
  conflitos de código, SKU, chave de campo, empresa já existente em
  workspace SaaS, arquivamento e revisão; 423 (`environment_suspended`) em
  habilitação, recuperação e ativação de ambiente; 428
  (`grant_revision_required`) em concessão e revogação de membro.
- Valores monetários de itens são inteiros em unidades menores
  (`unit_price_minor`, `sale_price_minor`, `purchase_price_minor`);
  campos anuláveis (`parent_id`, `description`, `nextAfterId`, `acceptedAt`)
  continuam anuláveis no esquema.
- `unitCode`, `unitLabel`, `salePriceMinor` e `purchasePriceMinor` de itens
  continuam lidos do corpo bruto da requisição (distinção entre ausente,
  nulo e zero), mas são declarados como parâmetros `mixed` opcionais nas
  rotas de criação e atualização de item, sem coerção do framework, para o
  extrator os emitir como propriedades opcionais do corpo. O teste nativo
  valida essas quatro propriedades nas duas rotas.

O teste `tests/openapi/native-pilot.mjs` executa, em um terceiro diretório
temporário, o mesmo `generate-spec` travado sobre esses 17 controllers e os
grupos anteriores (o `ResponseDefinitions.php` é compartilhado, então os
dois testes anteriores também varrem este grupo e excluem estas rotas das
suas asserções). Valida: inventário completo de todos os controllers varridos
(comparado antes de selecionar o grupo; 89 rotas do grupo, incluindo o arquivo
de administração), parâmetros de caminho, consulta e corpo, status declarados,
campos obrigatórios, formato de erro `{error}`, cabeçalhos de segurança do
extrator e a exclusão da rota de página HTML. A suíte HTTP instalada
(`tests/integration/*.php`) continua sendo a evidência de comportamento.

Limites reais deste grupo:

- Tipos de `custom_fields`: o PHP serializa um mapa vazio como `[]`; o tipo
  declara `array<string, string|bool|null>` (objeto). Clientes devem aceitar
  lista vazia.
- A lista de espaços retorna as colunas de `lf_spaces`; só os campos estáveis
  (`id`, `name`, `kind`, `role`, `accent_color`, moeda e metadados) estão
  tipados, as demais colunas internas não são parte do contrato.
- `nextCursor` de `GET /api/saas/v1/environments` é sempre `null` hoje.
- O valor efetivo de política é `bool|int|list<string>` conforme o tipo da
  política (`boolean`, `ceiling`, `allowed_set`).
- O extrator acrescenta 401 e o cabeçalho `OCS-APIRequest` por convenção
  própria (como nos grupos anteriores). `ApiController::respond` mapeia
  `authentication_required` para 401, portanto o 401 declarado é real.
- Os campos de perfil da empresa (`contact_email`, `contact_phone`,
  `website`, `address_line1`, `address_line2`, `city`, `region`,
  `postal_code`) nas respostas de criação e atualização são declarados como
  opcionais e anuláveis (`?string`): o serviço omite a chave quando o perfil
  não a envia e pode devolver `null` quando o cliente a limpa
  explicitamente. `brand_color` é opcional e não anulável. O teste do piloto
  afirma ambos os contratos.
- `PUT .../admin/groups/{gid}/enablement` declara 409 (alteração
  concorrente ao suspender), conforme o controller.
- Nenhuma rota nova foi criada; `routes-expected.json` e o `openapi.json`
  público não foram alterados. As rotas restantes do inventário
  (`AiController`, `FiscalPeriodController`, `InvoiceController`,
  `McpController`, `ObligationController`, `PaymentWorkflowController`,
  `ReconciliationController`, `TaxController` e `PageController`, esta
  última HTML e excluída) pertencem a outros grupos.

Nas issues #184 a #187, adaptar os controllers e tipos de cada domínio
e validar os grupos com o extrator oficial. Usar os escopos nativos,
incluindo administração e exclusão explícita de páginas HTML, e os tipos
de resposta binária quando aplicáveis (detalhes na próxima seção). Não adicionar modos, parsers
ou funções de geração ao script legado; apenas manter os dados mínimos
de contrato das rotas durante a transição. Na issue #188, verificar a
paridade de todas as rotas e respostas na revisão integrada, substituir
o comando Composer e a CI por `generate-spec` sobre o aplicativo real,
versionar a saída completa e remover o gerador e o teste de projeção
transitórios. Não publicar uma especificação incompleta.

#### Handoff concreto para as issues #184 a #187

O código-fonte não registra qual issue cobre qual domínio; a divisão
entre #184, #185, #186 e #187 deve ser confirmada nas próprias issues.
O inventário abaixo, extraído dos atributos `#[FrontpageRoute]` atuais
em `lib/Controller/`, é a lista completa a distribuir entre elas. O piloto
(`RateHistoryController`) e o `FiscalPeriodController` já declaram
`#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]` em cada método; os demais
controllers ainda não o declaram.

Controllers de API a adaptar (escopo `OpenAPI::SCOPE_DEFAULT`, com status,
cabeçalhos e tipos `LibreFinance<Domínio><Forma>` em
`lib/ResponseDefinitions.php`):

- Contabilidade e cadastros: `AccountController`, `CategoryController`,
  `CompanyController`, `ContactController`, `CustomFieldController`,
  `ItemController`, `PaymentMethodController`, `TaxController`,
  `FiscalPeriodController`, `JournalController`, `MovementController`,
  `TransferController`.
- Faturamento, pagamentos e obrigações: `InvoiceController`,
  `PaymentWorkflowController`, `ObligationController`,
  `InventoryController`, `ReconciliationController`, `BankingController`,
  `ImportController`.
- Relatórios, busca e atividade: `ReportController`, `SavedReportController`,
  `SearchController`, `ActivityController`, `DashboardLayoutController`,
  `EnvironmentController`, `ModuleController`.
- Espaços, SaaS, IA e MCP: `SpaceController`, `SaasWorkspaceController`,
  `SaasPolicyController`, `SaasPolicyAuditController`,
  `SaasExternalInvitationController`, `AiController`, `McpController`.
- Administração: `GovernanceController` (ver abaixo).
- Logos: `CompanyLogoController` e `BankAccountLogoController` (ver abaixo).

`ApiController` é classe base e `RateHistoryController` já é o piloto; não
precisam de nova migração de escopo. Antes de adaptar, conferir na lista
de controllers do repositório se há controllers adicionados após esta
revisão.

**Escopo de administração.** Somente `GovernanceController` expõe rotas
`/api/admin/...`. O escopo nativo do extrator para elas é
`#[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]`, constante do atributo
`OCP\AppFramework\Http\Attribute\OpenAPI` do Nextcloud (conferir o nome
na versão do OCP instalada, pois o checkout não contém o stub). As
operações são:

| Método | URL |
| --- | --- |
| GET | `/api/admin/governance` |
| PUT | `/api/admin/governance` |
| GET | `/api/admin/groups` |
| GET | `/api/admin/groups/{gid}/delegates` |
| POST | `/api/admin/groups/{gid}/delegates` (201) |
| DELETE | `/api/admin/groups/{gid}/delegates/{uid}` |
| GET | `/api/admin/contexts` |
| POST | `/api/admin/contexts` (201) |
| POST | `/api/admin/contexts/{spaceId}/archive` |
| POST | `/api/admin/contexts/{spaceId}/restore` |
| PUT | `/api/admin/contexts/{spaceId}/group` |

Essas rotas usam `#[NoAdminRequired]` e verificam o administrador da
instância no serviço (`GovernanceService`); delegados de grupo não podem
chamá-las. O escopo muda apenas a documentação gerada: não remover
`#[NoAdminRequired]` nem alterar a autorização.

*Arquivos gerados por escopo.* Com mais de um escopo, o extrator grava o
escopo padrão em `openapi.json` e cada escopo não padrão em arquivo próprio
com sufixo (`openapi-<escopo>.json`, por exemplo
`openapi-administration.json`), além de um arquivo agregado com todos os
escopos (`openapi-full.json`, convenção do extrator oficial; confirmar os
nomes exatos na versão travada no composer.lock). Portanto, versionar
somente `openapi.json` omitiria as rotas de `GovernanceController`.
Versionar os três arquivos não altera o conteúdo de `openapi.json`: o
OCS API Viewer lê `openapi.json` na raiz do aplicativo, então a
especificação completa é `openapi-full.json` e o Viewer só a exibirá se
receber esse agregado. A issue #188 deve (1) versionar todos os arquivos
gerados; (2) definir explicitamente qual arquivo o Viewer carrega e como
recebe o agregado (por exemplo, gerando o `openapi.json` publicado a
partir do conteúdo de `openapi-full.json`, ou configurando o Viewer para
`openapi-full.json`, conforme o suporte da versão do Viewer e do
extrator travada); e (3) incluir uma verificação automática de que a
entrada real do Viewer contém todas as rotas, inclusive `/api/admin/...`,
comparando-a com o inventário de rotas. Nenhuma publicação parcial
antes do corte. As demais rotas de
`GovernanceController` (`GET /api/governance/capabilities` e
`GET /api/spaces/{spaceId}/governance`) ficam no escopo padrão. Os 401/403/404/422
reais de cada rota devem constar como status tipados.

**Rotas binárias e não JSON (logos).** Para cada recurso há três rotas na
mesma URL:

| Controller | URL | Método | Resposta planejada |
| --- | --- | --- | --- |
| `CompanyLogoController` | `/api/spaces/{spaceId}/companies/{companyId}/logo` | POST (`upload`, corpo `imageBase64`) | `JSONResponse` 200 com tipo compartilhado do logo; erros JSON |
| `CompanyLogoController` | idem | DELETE (`delete`) | `JSONResponse` 200 com tipo compartilhado; erros JSON |
| `CompanyLogoController` | idem | GET (`image`) | `DataDisplayResponse` 200 binário (`Content-Type` dinâmico da imagem) com cabeçalhos `Cache-Control: private, no-store` e `X-Content-Type-Options: nosniff`; erros 401, 403, 404 e 422 como `JSONResponse` `{error}` |
| `BankAccountLogoController` | `/api/spaces/{spaceId}/accounts/{accountId}/logo` | POST (`upload`) | idem ao logo da empresa |
| `BankAccountLogoController` | idem | DELETE (`delete`) | idem ao logo da empresa |
| `BankAccountLogoController` | idem | GET (`image`) | idem ao logo da empresa |
O GET retorna `Response` e é `#[NoCSRFRequired]`. Declarar o tipo binário
(`@return DataDisplayResponse<Http::STATUS_OK, array{Content-Type:
'image/png'|'image/jpeg'|'image/webp', Cache-Control: string,
X-Content-Type-Options: string}>`). O extrator só lê tipos MIME de valores
literais; `string` geraria `*/*`. Os literais são os três formatos aceitos
pelos serviços de logo; conferir que o conteúdo gerado da resposta
corresponde a eles. Documentar o erro
JSON separadamente, em vez de usar `JsonObject`. Os formatos efetivos do
retorno de `upload` e `remove` devem ser lidos nos serviços
`CompanyLogoService` e `BankAccountLogoService` e cobertos pelos testes
de integração antes de fixar o tipo compartilhado; nenhum corpo ou URL
muda.

**Rotas de evidência financeira (#189).** O download de evidência usa
`DataDownloadResponse` com `application/octet-stream`, e não o
`DataDisplayResponse` de imagem dos logos acima.

| Controller | URL | Método | Resposta planejada |
| --- | --- | --- | --- |
| `EvidenceController` | `/api/evidence/v1/spaces/{spaceId}/evidence` | POST (`link`, corpo `fileId`, `subjectType`, `subjectId`, `kind?`, `derivativeId?`) | `JSONResponse` 201 com `LibreFinanceEvidence` ou, quando o acesso nativo ou o estado ativo não é mais confirmado após o commit, `LibreFinanceEvidenceRedacted` (cinco campos, `status` `unavailable`; o vínculo existe, não repetir); erros 401, 403, 404, 422 |
| `EvidenceController` | `/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}` | GET (`read`, consulta `subjectType?`, `subjectId?`) | `JSONResponse` 200 com `LibreFinanceEvidence` (referência completa, sem conteúdo) ou `LibreFinanceEvidenceRedacted` (`status` sempre `unavailable`, sem campos derivados do arquivo), a segunda quando falta acesso nativo ao arquivo ou a referência não está ativa |
| `EvidenceController` | `/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/revoke` | POST (`revoke`) | `JSONResponse` 200 com `LibreFinanceEvidenceRevoked` (apenas `contractVersion`, `spaceId`, `evidenceId`, `state` sempre `revoked`, `status` sempre `unavailable`), idempotente |
| `EvidenceController` | `/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download` | GET (`download`, `#[NoCSRFRequired]`) | `DataDownloadResponse` 200 `application/octet-stream` com `Cache-Control: private, no-store` e `X-Content-Type-Options: nosniff`; 409 `evidence_unavailable` quando a versão ou o SHA-256 não conferem; os demais erros devolvidos pelo controlador (403, 404, 409, 422) como `JSONResponse` `{error}`; um 403 gerado antes do controlador pelo framework (por exemplo senha de aplicativo restrita a outros aplicativos) tem duas formas: sem corpo quando o `Accept` da requisição inclui `html` e `{message}` em qualquer outro caso (distinto do `{error: permission_denied}` do controlador), e o esquema legado do 403 é um `oneOf` das formas JSON. O 401 de uma requisição sem sessão é gerado antes pelo middleware de segurança do Nextcloud, com o campo JSON `message` (não `error`), e não passa pelo controlador |

As quatro rotas de evidência (#189) usam os tipos compartilhados
`LibreFinanceEvidence`/`LibreFinanceEvidenceRedacted` (`link` e `read`) e
`LibreFinanceEvidenceRevoked` (`revoke`). O esquema legado de `link` limita `subjectType`, `subjectId` e
o `derivativeId` do derivado ao token do servidor (1 a 96 caracteres,
`^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$`) e as quatro operações documentam 401 e o 303 de redirecionamento ao login. Elas entram no grupo estrito de `native-pilot.mjs`. O
`openapi.json` raiz legado deve ser regenerado pelo coordenador, depois de alterar a fonte: além das tabelas
de entrada, os blocos específicos de evidência de `tests/openapi/generate.php`
(`librefinance:evidence#...`) definem autenticação, redirecionamentos e
respostas de erro (401, 302, 303, 404, 409, 412, 422), cabeçalhos e tipo de mídia
do download e os esquemas de resposta fechados (`EvidenceLinked`,
`EvidenceRedacted`, `EvidenceRevoked`); as tabelas mínimas de contrato
apenas registram o corpo
de `link` (duas formas aceitas via `oneOf`: original que omite `derivativeId`
ou o envia como `null` explícito, ou derivado com `kind` e `derivativeId`),
os parâmetros de consulta e o
parâmetro de caminho textual `evidenceId`. No contrato legado o download
declara 200 binário, 409 JSON `{error: evidence_unavailable}` e, além do 401,
um 303 com `Location` para a navegação de navegador sem sessão (o
framework redireciona ao login) e, para uma sessão já autenticada que envia
`requesttoken` e o cookie lax mas omite o cookie estrito, um 303 que aponta
para a raiz da instância (não para o login: a sessão continua válida), além de
um 302 com `Location` pelo middleware do cookie lax quando falta o cookie
same-site: em todos esses redirecionamentos a ação não foi executada, e um cliente que segue o redirecionamento
automaticamente pode transformar o POST de `link` ou `revoke` em GET, de modo
que a mutação não é aplicada; atualize o cookie e repita a requisição original; o `revoke` usa o esquema legado
`EvidenceRevoked` (`state` sempre `revoked`). As
descrições de leitura e download dizem que `subjectType` e `subjectId`
vão juntos ou ambos omitidos (só um retorna 422
`invalid_evidence_reference`). O extrator nativo gera o corpo de `link`
plano a partir da assinatura do controlador; a regra de `kind` e
`derivativeId` é imposta pelo servidor (422 `invalid_evidence_kind`).
O cabeçalho `OCS-APIRequest` de `link`, `read` e `revoke` é necessário para
clientes com senha de aplicativo; um cliente de sessão do navegador pode enviar
em seu lugar um `requesttoken` válido do Nextcloud, enviado no cabeçalho HTTP
`requesttoken` (nunca no corpo JSON de `link`, cujo corpo fechado responde 422
`invalid_request`), ou o próprio
`OCS-APIRequest: true`, enviado junto com o conjunto de cookies da sessão já
autenticada (os nomes dos cookies são específicos da instalação e o contrato
não os fixa nem os declara como esquema de segurança; o token sozinho não
autentica). O download não precisa de token e aceita a mesma sessão (o
middleware aceita ambos e não foi alterado). No esquema legado, o parâmetro de cabeçalho
`OCS-APIRequest` é opcional (`required: false`, com descrição) e existe apenas em `link`, `read` e
`revoke`; o `download` não o declara. A exigência de segurança dessas três operações, porém, ainda
combina `NextcloudAppPassword` e `OcsApiRequest`: um cliente gerado com senha de aplicativo deve
configurar `OcsApiRequest` como `true`. No `download`, Basic sozinho basta. A receita de sessão do
navegador (`requesttoken`) é separada. O extrator nativo mantém a convenção de cabeçalho obrigatório.
O download serve apenas evidência original: uma requisição válida (`subjectType`
e `subjectId` juntos ou ambos omitidos) para uma referência `derivative`
responde 409 `evidence_unavailable` (repetir não adianta), e seus metadados continuam
legíveis por `read`. `subjectType` e `subjectId` de `read` e `download` não publicam
valor padrão (o padrão do controlador é `null`); valores vazios enviados
explicitamente retornam 422 `invalid_evidence_reference`. `fileId` aceita todo
inteiro exato até 2**63-1, inclusive escrito como `9223372036854774784.0`.
Clientes devem decodificar sem perda os IDs numéricos recebidos em respostas de
`link` ou `read` antes de reutilizá-los: o decodificador JSON padrão do
JavaScript arredonda `9007199254740993` para `9007199254740992`, e converter
esse valor já arredondado em `BigInt` não recupera o ID original (use um
analisador JSON que preserve o literal). Clientes devem preservar IDs acima de
`Number.MAX_SAFE_INTEGER` (2**53-1):
serialize o ID como literal numérico JSON exato (sem passar por `Number`, por
exemplo montando o corpo JSON bruto `{"fileId":9007199254740993,"subjectType":"invoice","subjectId":"INV-123"}` ou com um
serializador que emita o `BigInt` como número sem aspas; `JSON.stringify`
lança `TypeError` para `BigInt` e converter o ID em string gera a forma entre
aspas) e sem aspas; em um corpo JSON, uma string
entre aspas é rejeitada com 422 `invalid_evidence_reference`. Um ID arredondado
por `Number` pode ligar outro arquivo legível.
No esquema legado, `EvidenceLinked` liga `derivativeId` a `kind` (original: `null`;
derivado: o `evidenceId` do original, não vazio). O `maximum`
9223372036854775807 (o maior inteiro nativo de 64 bits) de `fileId` vale nas duas
variantes do corpo da requisição de `link` e também em `EvidenceLinked`, de modo que
o mesmo limite se aplica nas duas direções. O extrator nativo fixado
emite a palavra-chave 3.0 `nullable` também no documento 3.1; portanto o esquema
de resposta 3.1 é inventário das operações, não contrato de rede para um
`derivativeId` nulo, e o contrato exato é o esquema legado. Da mesma forma, o
extrator fixado não emite `additionalProperties: false` para os tipos psalm
`array{...}`: as variantes nativas redigidas listam apenas os cinco campos
(`contractVersion`, `evidenceId`, `spaceId`, `state`, `status`) mas permanecem
abertas, então um validador do esquema nativo não rejeitaria `fileId` extra. A
garantia de que nenhum campo derivado do arquivo acompanha uma resposta
redigida está nos esquemas legados fechados (`additionalProperties: false`) e
na verificação do piloto, que confere apenas que o esquema legado redigido é
fechado; ela não valida uma resposta real do controlador contra esse esquema.
O esquema fechado apenas rejeita campos extras nesse ramo: ele não verifica o
controle de acesso, e uma referência completa devolvida por engano a uma leitura
sem acesso nativo ainda seria aceita pelo ramo `EvidenceLinked` de
`EvidenceReference`. Quem verifica que o controlador escolhe o ramo correto é o
teste HTTP de integração (`tests/integration/company-logo.php`), que afirma os
campos de uma resposta redigida real para uma leitura sem acesso nativo.
Nenhum modo ou função nova foi adicionada ao gerador legado.


**Páginas HTML excluídas.** `PageController::index`
(`GET /`, `TemplateResponse` do template `index`) é a única rota HTML
e não é API. Deve ser excluída explicitamente do OpenAPI, usando o
escopo de exclusão nativo do atributo `OpenAPI` (`OpenAPI::SCOPE_IGNORE`
na versão atual do OCP; confirmar o nome), e não pode aparecer no
`openapi.json` nem receber tipo de resposta. Qualquer novo
`TemplateResponse` ou rota de página recebe o mesmo tratamento.

Cada grupo só é considerado pronto quando o teste estrito do extrator
(sem ignorar documentação ausente), a suíte HTTP instalada do domínio e
a comparação com o inventário de rotas passam. O corte final continua
na issue #188.

#### Grupo nativo: faturas, obrigações, pagamentos e regras de imposto (#185)

`InvoiceController`, `ObligationController`, `PaymentWorkflowController` e
`TaxController` declaram `#[OpenAPI(scope: OpenAPI::SCOPE_DEFAULT)]`, PHPDoc
com parâmetros, status e tipos `LibreFinance<Domínio><Forma>` importados de
`lib/ResponseDefinitions.php` (`LibreFinanceError` continua sendo o único
envelope de erro compartilhado). URLs, verbos, nomes de requisição,
autorização e corpos de resposta não mudaram; o `openapi.json` completo e
a CI atual permanecem intactos até o corte da #188.

Inventário (22 operações, comparado a `tests/ci/routes-expected.json` por
`tests/openapi/native-pilot.mjs`, que executa o `generate-spec` travado
sobre uma cópia isolada dos arquivos do grupo):

| Controller | Operações |
| --- | --- |
| `InvoiceController` | `GET invoices`, `GET invoice-duplicate-candidates`, `GET invoices/{invoiceId}`, `POST invoices` (201), `PUT invoices/{invoiceId}` (rascunho revisionado; 409 para revisão defasada), `DELETE invoices/{invoiceId}` (remoção auditada de rascunho), `POST invoices/{invoiceId}/issue` (`expectedVersion` opcional no corpo), `POST invoices/{invoiceId}/allocations` (201), `POST invoices/{invoiceId}/origin-identity` (201; 200 em reexecução idêntica), `GET invoice-origin-identities` |
| `ObligationController` | `GET obligations`, `GET obligations/{obligationId}`, `GET .../recurrence-preview`, `POST obligations` (201), `POST .../settlements` (201; 200 em reexecução idempotente), `POST .../cancel`, `GET .../settlements` |
| `PaymentWorkflowController` | `POST invoices/{invoiceId}/cash-payments`, `POST obligations/{obligationId}/cash-payments`, `POST obligations/{obligationId}/existing-journal-payments` (todas 201, inclusive em reexecução) |
| `TaxController` | `GET tax-rules`, `POST tax-rules` (201) |

Todas sob `/apps/librefinance/api/spaces/{spaceId}/`. Não há rota fora da
API neste grupo, portanto nenhuma exclusão (`SCOPE_IGNORE`) foi necessária.
Valores monetários permanecem inteiros em unidades menores, como nas
respostas atuais; os pagamentos e as obrigações não retornam bytes nem
cabeçalhos próprios.

Limites reais deste grupo (comportamento atual preservado, não alterado):

- Os erros dos pagamentos vêm de `ApiController::respond`, cujo mapa não
  inclui `obligation_not_found` nem `invoice_not_found`: esses códigos
  respondem 422, e assim foram documentados.
- Os campos `space_id`, `created_at` e `issued_at` do detalhe da fatura,
  do detalhe da obrigação e das liquidações são lidos sem conversão
  (`SELECT *`/colunas cruas) e podem ser inteiro ou texto conforme o
  driver; por isso são tipados `int|string`. O detalhe da obrigação lista
  as colunas conhecidas das migrações; colunas futuras exigem atualizar o tipo.
- `custom_fields` é um mapa de identificador do campo para texto, booleano
  ou nulo; sem valores, o PHP serializa `[]` em vez de `{}`.
- `tax_snapshot` das linhas é uma regra de imposto legada, o snapshot
  multicomponente v1 ou nulo.
- As duas operações de identidade de origem são mais novas que o
  `openapi.json` completo e existem apenas na especificação nativa até o corte.
- Os identificadores bancários de `LibreFinanceAccountCreated` e
  `LibreFinanceAccountUpdated` permanecem opcionais **e anuláveis**
  (`institution_name?: ?string` etc.), como na `main`: o servidor omite a chave
  quando não enviada e devolve `null` se enviada vazia. O contrato não foi
  estreitado para silenciar avisos. O extrator v1.9.1 emite avisos para campos
  opcionais anuláveis, mas isso não faz a geração falhar.
- As permissões por capacidade (`invoice.*`, `obligations.*`,
  `invoices.tax.manage`) continuam aplicadas somente nos serviços; os
  textos 403 apenas as descrevem.
- `taxRuleId`, `taxRuleIds` e `discountMinor` de
  `LibreFinanceInvoiceLineInput` são apenas opcionais
  (`taxRuleId?: int` etc.); omitir a chave é a forma documentada de não
  informá-la. Limitação real: o servidor ainda trata um `null` explícito como
  chave omitida (`??`), mas o contrato não o anuncia, porque o extrator
  rejeita "nullable e não obrigatório" simultaneamente. O `native-pilot.mjs`
  (extraído como OpenAPI 3.0.3) afirma que as chaves continuam opcionais,
  aceitam valores válidos e rejeitam inválidos.
- Nulabilidade: este grupo é extraído como OpenAPI 3.0.3, dialeto em que
  `nullable: true` só acrescenta `null` quando o mesmo Schema Object declara
  `type`. `nextAfterId` é representável (`type` + `nullable`). Em
  `tax_snapshot` (`LibreFinanceTaxRule|LibreFinanceTaxSnapshot|null`), o extrator
  emitia `nullable: true` ao lado de um `anyOf` sem `type`, que validadores
  3.0.3 não aceitam. A declaração agora é
  `LibreFinanceNullableTaxRule|LibreFinanceTaxSnapshot`, onde
  `LibreFinanceNullableTaxRule` repete inline o formato de
  `LibreFinanceTaxRule` seguido de `|null` (um alias referenciado seria
  embrulhado em `allOf` sem `type`). O extrator emite então `type: object` +
  `nullable: true` em uma alternativa, e o `native-pilot.mjs` exige aceitação
  estrita de `null` nos dois campos, sem tratar o marcador `nullable` como
  prova. O envelope JSON público não muda. Custo: o formato da regra fiscal
  está duplicado em `LibreFinanceTaxRule` e `LibreFinanceNullableTaxRule` e
  precisa ser mantido em sincronia. Uma string continua rejeitada em ambos os
  campos.
- Contas (`LibreFinanceAccountCreated`/`Updated`): os campos bancários
  (`iban`, `institution_name`, `institution_code`, `branch_number`,
  `account_number`, `account_type`, `swift_bic`) só aparecem quando enviados e
  um valor vazio é normalizado para `null` por `LedgerService`. O contrato os
  anuncia como `?string` opcional, preservando esse `null`. Limitação real: o
  extrator v1.9.1 avisa sobre "nullable e opcional" e pode não representar a
  combinação de forma estrita; isso é registrado, não contornado.
- Evidência comportamental: os status e corpos vêm das suítes HTTP já
  instaladas do domínio e do mapa de erros de cada controller. Esta
  mudança não as reexecutou.

### Limites

- **Não é garantia de equivalência contábil ou fiscal.** A descrição de
  `invoice#issue` é de fatura comercial, não NFS-e autorizada.
- Seis operações críticas têm respostas tipadas (lançamento, resultado,
  fluxo de caixa, prévia/solicitação de IA e MCP). As demais ainda utilizam
  o objeto genérico `JsonObject`. Faltam tipagem e exemplos completos de
  cada saída, respostas OCS versionadas e a adoção do extrator oficial do
  Nextcloud nos demais grupos (somente o histórico de taxas é piloto
  nativo), incluindo validação automática de respostas HTTP reais contra
  os respectivos esquemas. Já são nativos o piloto de taxas, o grupo de
  bancos, relatórios, relatórios salvos, importação e inventário (#186) e
  o grupo de faturas, obrigações, pagamentos e regras de imposto (#185);
  esta lista descreve o `openapi.json` legado, ainda publicado até a #188.
- Não há garantia de estabilidade da API antes de versão 1.0, nem uma
  implementação de todos os endpoints do ERP de origem.
- O HTTP MCP é apenas o subconjunto stateless 2025-06-18 documentado
  separadamente; compatibilidade com outras versões/clientes não foi
  certificada.

A suíte HTTP de integração e Behat constitui evidência separada sobre
permissões e regras de negócio. Uma especificação válida isoladamente não
prova funcionamento do serviço.
