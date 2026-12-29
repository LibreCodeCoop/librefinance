<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Estratégia de qualidade — Nextcloud 35 e 36

## Ambientes e segurança

O sistema sob teste usa revisões oficiais fixadas do
`nextcloud/server` para Nextcloud 35 e 36, com PHP/Apache fornecidos pela imagem Docker e a árvore
real do servidor montada somente leitura. O código é integralmente PHP
(serviços e contratos OCP) e Vue 3 compilado antes do uso, sem Python ou
sidecars em produção.

NUNCA executar a suíte contra a instância real da cooperativa: o script de
laboratório cria usuários sintéticos, um banco descartável, senhas aleatórias
temporárias, várias empresas e movimentos contábeis de teste, e elimina
os volumes ao concluir. A NFS-e continua opcional e externa; o esquema histórico do antigo Import
é exercitado por fixtures descartáveis em testes de atualização. A instalação limpa deve
funcionar apenas com o núcleo, incluindo o motor de importação.

A suíte usa um bloqueio exclusivo não bloqueante (`flock`) em
`tests/ci/.runtime-config/.smoke.lock`: **não execute matrizes de banco simultaneamente
no mesmo checkout**, pois compartilham configuração mutável e a árvore do
Nextcloud. Uma segunda execução sai imediatamente com código 75, sem alterar
contêineres. Para paralelismo no CI, utilize checkouts independentes.
O Compose de laboratório limita CPU/memória dos serviços para não concorrer sem
limites com outros trabalhos da máquina. Em falhas, o script registra o estado
dos contêineres e sinais de OOM antes da limpeza; não oferece repetição
automática de requisições financeiras.

## Regra de atualização de evidências

A evidência por caso de uma revisão só vale quando atribuída ao ID do job de CI
que a observou (revisão exata, execução e job). Sucesso de job, contagens de
asserções ou de casos e caminhos de regressão nunca contam como prova de um caso
nomeado. Os caminhos de regressão existentes, como
`tests/integration/saas-native-subadmin.php`,
`tests/integration/saas-access.php`, `tests/integration/saas-lifecycle.php` e
`tests/e2e/saas-real-authority.spec.mjs`, são apenas citados como caminhos, sem
alegação de aprovação por caso, salvo quando o recibo traz o caso com o ID do
job. Itens sem recibo ficam registrados como não atribuídos, nunca como
aprovados. Qualquer mudança relevante de código exige nova qualificação.
O ponto de partida atual está em `docs/SAAS-CONTRACTS.md` (revisão `72a05697`,
execução `48302515701`); a evidência por caso de PHP, smoke, OpenAPI e PHPUnit
dessa revisão não consta do recibo e permanece registrada como bloqueio.

## Testes unitários PHP

Na raiz do repositório, execute `composer install` e `composer test:unit`.
O plugin `bamarni/composer-bin-plugin` instala as dependências de teste
isoladamente em `vendor-bin/phpunit/`, com seu próprio `composer.lock`
e sem misturá-las às dependências de produção.
A configuração `phpunit.xml` descobre as classes em `tests/php/Unit/`, sem
instalar o Nextcloud. O workflow `php-unit.yml` executa essa suíte na matriz
de versões PHP suportadas pelo aplicativo.

Os testes unitários espelham o caminho e o namespace de uma classe existente
em `lib/`. Por exemplo, `lib/Domain/Currency/ExactConversion.php` corresponde
a `tests/php/Unit/Domain/Currency/ExactConversionTest.php`, no namespace
`OCA\\LibreFinance\\Tests\\Unit\\Domain\\Currency`. Não crie classes de teste
genéricas ou sem uma classe de produção correspondente.

## API: PHPUnit/integração e Behat por shards

O laboratório executa suites nativas PHP HTTP separadas por regras e
interfaces dos aplicativos. Behat roda contra o mesmo Nextcloud e usa
somente contas sintéticas, sem simular controlador nem pular regras de
autorização.

```sh
cd tests/behat
composer install --no-interaction --prefer-dist
sh run-shards.sh 1/2
sh run-shards.sh 2/2
```

Os shards 1/2 e 2/2 são identificados explicitamente nas features
`@shard1` e `@shard2`, com contextos PHP reais. Como a credencial e
`LF_BASE_URL` são fornecidas **somente pelo laboratório**, essas chamadas
isoladas não podem ser executadas contra uma produção sem adaptar o
script. O fluxo recomendado é `bash tests/ci/smoke.sh` em instalações
descartáveis com os checkouts Nextcloud 35 e 36 fixados e extensões instaladas. A matriz integrada testa também os provedores Akaunting e Sicoob habilitados e desabilitados. O runtime fiscal instala SOAP; nenhuma dependência é ignorada. Nos testes históricos de NC35, apenas a declaração de versão do fixture antigo, originalmente exclusivo de NC36, é adaptada para criar os dados sintéticos.

### Conjunto completo e conjunto reduzido

O workflow `finance-integration.yml` escolhe as combinações com
`tests/ci/plan-matrix.py`:

| Conjunto | Quando | O que roda |
| --- | --- | --- |
| Completo | `main`, toda noite, execução manual e PRs que mudam migrações, a CI ou código específico de banco (SQL direto, bloqueios, verificação do banco em uso) | Todas as versões do Nextcloud e todos os bancos |
| Reduzido | Os demais PRs com código | Todos os shards com PostgreSQL (Nextcloud 36), MariaDB (Nextcloud 35) e SQLite sem apps opcionais (Nextcloud 36); navegador no Nextcloud 36 |
| Documentação | PRs que só mudam `docs/` ou arquivos `.md` | Só contratos e build |

O conjunto reduzido não prova MySQL, SQLite com os apps opcionais nem o navegador
no Nextcloud 35. O resumo da execução lista cada combinação que não rodou.

Para rodar o conjunto completo em um PR, quem tem permissão de escrita executa
`gh workflow run finance-integration.yml --ref <branch>`. O resultado aparece
no mesmo commit do PR.

Uma falha na `main` ou à noite abre a issue "Integration tests are failing on
main", ou comenta nela; o próximo sucesso a fecha. A publicação na App Store
exige uma execução completa aprovada do commit da tag.

### Shards da integração PHP

`tests/ci/smoke.sh` continua executando toda a integração em ordem quando
`LF_INTEGRATION_SHARD` não é informado (`all`). A CI distribui a mesma
cobertura em quatro grupos independentes, por versão do Nextcloud e banco:

| Seletor | Cobertura |
| --- | --- |
| `core` | API, autorização, contabilidade, cadastros, catálogo e concorrência do núcleo |
| `finance` | Bancos, provedores, obrigações, faturamento e pagamentos |
| `reports-import` | Relatórios, importação, reconciliação, identidade de extratos e orçamento do ledger |
| `governance` | Políticas e ciclo SaaS, Behat, integrações opcionais e regressões de política |

Por exemplo, `LF_INTEGRATION_SHARD=reports-import bash tests/ci/smoke.sh`
executa apenas esse grupo em um laboratório descartável. O script rejeita
seletores desconhecidos e combinações com execução de navegador antes de
iniciar o ambiente. Cada job tem uma instalação e volumes próprios; para
executar shards simultaneamente no mesmo host, use também checkouts e
árvores de servidor independentes. Não compartilhe estado financeiro entre
jobs. O lock do checkout e a inspeção de mounts impedem reutilizar a
configuração de um container sobrevivente, inclusive após interrupção ou
falha no teardown. Nesse caso, identifique e remova apenas o projeto
descartável anterior antes de tentar novamente. O fragmento `banking-provider-staging.php` é executado e verificado
dentro de `banking.php`, sem uma segunda execução do teste bancário inteiro.

Os logs registram `LF_INTEGRATION_SHARD_START/PASS` e
`LF_INTEGRATION_SUITE_START/PASS` com o caminho e a contagem positiva de
asserções observadas. O término de uma suíte exige exit status zero e um
único marcador de conclusão; ausência, duplicidade ou falha impedem a
aprovação. As validações `tests/ci/test-integration-shards.py` e
`tests/ci/test-plan-matrix.py` conferem a matriz, a seleção e a cobertura das suítes. Os marcadores são evidência de
execução, não certificação de comportamento financeiro ou de dados reais.

## Playwright: Chromium com navegação nativa real

```sh
npm ci --include=dev
npm run build
npx playwright install --with-deps chromium
LF_RUN_PLAYWRIGHT=1 bash tests/ci/smoke.sh
```

Os bundles `js/` e `css/` não são versionados. A CI compila ambos antes dos testes de navegador; as suítes exclusivamente de API e migração não dependem de Node.js. O job de contratos também gera e verifica o pacote App Store sem assinatura, incluindo os avisos de licença e excluindo dependências de desenvolvimento.

O script descobre a porta local publicada pelo Docker e configura o domínio
confiável **no laboratório**. Localmente, o padrão são dois shards sequenciais.
Na CI, **três jobs independentes** executam `--shard=1/3`,
`--shard=2/3` e `--shard=3/3`, cada qual com um banco PostgreSQL
descartável. O banco e a seleção do usuário não são compartilhados entre
shards; aumentar o número de workers em um único banco seria arriscado.
As suites verificam login real, criação de organização, navegação em apps
instalados, categorias, troca rápida de espaços, layout móvel, fluxo de caixa
realizado e consentimento para IA. Os casos marcados com `@extensions`
dependem dos módulos adicionais e só são excluídos quando o laboratório
é executado deliberadamente com `LF_E2E_CORE_ONLY=1`. Ao rodar
individualmente, a variável `LF_PLAYWRIGHT_SHARD=1/2` escolhe o shard.

Em Ubuntu 26.04, os instaladores de certas versões do Playwright podem
não oferecer binário compatível. Em ambiente de desenvolvimento, é possível usar o
Chromium **já instalado** na máquina por meio de
`LF_E2E_CHROMIUM_PATH`, sem compartilhar credenciais. Essa escolha é
somente para ambiente de desenvolvimento; o CI Ubuntu deve usar a
instalação padrão `npx playwright install --with-deps chromium`.

**Segurança:** a configuração desativa screenshots, gravações e traces
automáticos por padrão; relatórios JSON e diretório de testes ficam
ignorados no Git para não expor capturas ou dados fictícios em PRs.

### Matriz de autorização SaaS no navegador

Além dos testes de apresentação Vue que isolam o contrato visual com
respostas simuladas, `tests/e2e/saas-real-authority.spec.mjs` usa três
sessões Nextcloud independentes, cookies e token CSRF reais, dois ambientes
e três livros jurídicos independentes. O laboratório cria grupos exclusivos
para esse caso e fornece a credencial temporária da instância apenas ao
processo de teste. O cenário exige opt-in explícito, restringe a URL ao
loopback e restaura a configuração de governança em `finally`.

| Ator | Ambiente/livro | Operação real | Resultado exigido |
| --- | --- | --- | --- |
| Delegado B, sem papel financeiro | A/A1 | Consultar contas | 404, apenas código de erro |
| Administrador da instância, sem concessão | A/A1 | Consultar lançamentos | 404, apenas código de erro |
| Delegado A, sem papel financeiro | B/B1 | Consultar lançamentos | 404, apenas código de erro |
| B, operador | A/A1 | Lançar e consultar | 201/200; ação disponível na tela |
| B, visualizador | A/A2 | Lançar | 403; ação ausente inclusive em tela móvel/escura |
| B, operador de A1 | A/A1 com contas de A2 | Lançar com IDs forjados | 404, sem dados de A2 |
| B, visualizador | A/A2 | Elevar a própria função | 403, sem alteração |
| B, revogado de A1 e visualizador de A2 | A/A1 e A/A2 | Próxima consulta e URL direta | 404/200; A1 e seus lançamentos não aparecem |
| A, proprietário | A/A1 | Consultar após revogar B | 200; lançamento original preservado |

O teste compara os códigos HTTP e a apresentação dos registros na sessão
real, sem interceptar respostas. Os testes PHP de integração continuam
responsáveis pela cobertura mais ampla de todos os domínios instalados,
corridas de concessões, políticas restritivas, convites, exclusão de
grupo, arquivos, MCP, resultados assíncronos de IA e NFS-e de rascunho.
A matriz acima é o critério executável, não uma certificação de produção
ou de acessibilidade integral.

**Regra de atualização de evidências.** Evidência de CI pertence somente à
revisão exata (SHA), à execução (run) e ao job em que foi observada; toda
afirmação deve ser atribuída a esses três identificadores, e cada caso de
navegador ou de PHP deve citar `caminho:linha` e o ID do job. Ao mudar a revisão
integrada, requalifique-a em vez de reaproveitá-la. Registre apenas IDs de
jobs, suítes e casos efetivamente atribuídos, trate o que não foi atribuído
como "não atribuído nesta revisão" e a revisão manual de acessibilidade como
pendente. A evidência por caso de uma revisão deve ser atribuída a IDs de
job; sucesso de job, contagens e caminhos de regressão nunca contam como prova
de um caso nomeado. Um job bem-sucedido não prova casos ignorados ou não
identificados, e uma contagem não prova uma asserção nomeada. Quando o recibo
da revisão não trouxer a evidência por caso de PHP, smoke, OpenAPI ou PHPUnit,
registre o bloqueio em vez de inventá-la. O documento não
deve conter o hash do próprio commit que o carrega. O ponto de controle
vigente está em `docs/SAAS-CONTRACTS.md`, seção "Requalification against
integrated main (#330)". Os caminhos de regressão existentes para isolamento
entre espaços, revogação de papéis e suspensão são
`tests/integration/saas-access.php`,
`tests/integration/saas-native-subadmin.php`,
`tests/integration/saas-lifecycle.php` e
`tests/e2e/saas-real-authority.spec.mjs`; são citados como caminhos, sem
afirmação de aprovação por caso além da atribuída naquele documento.

## Contrato das rotas declaradas nos controllers

As rotas do núcleo (incluindo importação) e as rotas do aplicativo
opcional NFS-e são declaradas por
`#[FrontpageRoute]`, não em `appinfo/routes.php`. A suíte mantém um snapshot
dos contratos históricos em `tests/ci/routes-expected.json` e executa
`occ router:list <apps> --index --output=json` contra o **Nextcloud
instalado**, comparando nome, método HTTP e URL em
`tests/ci/check-route-contracts.py`. O teste falha em rotas ausentes,
renomeadas, duplicadas ou inesperadas. O OpenAPI também é produzido a partir
dos atributos e falha diante de uma rota mutável sem contrato declarado.

Para alterar deliberadamente um endpoint, atualize o snapshot e o OpenAPI
no mesmo PR, com teste HTTP de compatibilidade; não apenas mude a fixture
para esconder uma regressão.

## Migrations e atualização

O núcleo possui uma baseline de desenvolvimento seguida de migrations
incrementais; a NFS-e conserva suas próprias migrations. A suíte valida a
instalação limpa em SQLite, PostgreSQL e MariaDB, os contratos de rotas
e as tabelas de governança, importação e concessões. Os jobs históricos
de Import verificam a preservação de registros e mapeamentos no upgrade.
Os mesmos três jobs executam também um upgrade real da versão pré-SaaS
0.18.5 (commit de referência 192bfb0b) para a versão atual, com dois livros,
duas identidades jurídicas em um livro legado (uma inativa), lançamentos,
estorno, contas, concessões individuais e de grupo e trilha de auditoria.
O snapshot compara todas as linhas históricas desses domínios antes e
depois, exige que nenhum ambiente/vínculo SaaS seja inferido e verifica
pela API os saldos, isolamento, permissões e indicação administrativa
de revisão pendente. O teste não autoriza dividir ou reclassificar livros.

A contagem atual de migrations e rotas é obtida com
`python3 tests/ci/coverage-inventory.py`.

Não confundir a fixture histórica de Import com uma homologação de todos
os caminhos de upgrade. Novas migrations devem ser incrementais,
portáveis e preservar dados e identificadores. Qualquer consolidação
pré-release exige uma avaliação separada de equivalência de esquema,
instalação limpa e dos caminhos de atualização suportados. Em uma release
pública, não reescrever migrations já distribuídas.

### Runbook de qualificação de restauração (ensaio descartável)

Escopo: ensaio repetível e independente de release, **somente com dados
sintéticos e ambientes descartáveis**. Não é backup de produção, não cria
infraestrutura de backup, não ativa produção e não certifica o produto.

Estado atual, sem alegar o que não existe: `tests/ci/upgrade-import.sh` prova
upgrade (SQLite, PostgreSQL e MariaDB via `LF_TEST_DATABASE`). Sucesso de
upgrade, sozinho, não é prova de recuperabilidade. O cenário opt-in
`LF_UPGRADE_SCENARIO=restore` (ver abaixo) automatiza este roteiro em
instâncias descartáveis; o roteiro manual continua válido para os demais casos.

Execução automatizada (opt-in, local; os cenários `import` e `saas` seguem
inalterados): `LF_UPGRADE_SCENARIO=restore LF_TEST_DATABASE=<sqlite|pgsql|mariadb>
bash tests/ci/upgrade-import.sh`, com os mesmos `LF_NEXTCLOUD_SOURCE` e
`LF_UPGRADE_OLD_CORE_SOURCE` do cenário `saas`. O script reutiliza semente,
snapshot e `verify` do cenário `saas` e então: (1) captura o snapshot pré-backup
e a evidência independente (saldos 12345 e 6789, fatura 12345, imposto 2000,
obrigação paga 12345, SHA-256 do logotipo e SHA-256 das linhas de extrato
armazenadas); (2) com modo de manutenção, faz o backup pelo próprio motor
(`pg_dump` para pgsql, `mariadb-dump` para mariadb, cópia do arquivo para
sqlite) mais `data/` e `config.php`, em diretório de rascunho sob
`~/projects/.tmp/agent-tmp`; (3) sobe um segundo projeto compose, com volumes,
diretório de configuração e senha de banco próprios, restaura nele e reescreve
`dbhost`, `dbname`, `datadirectory` e a senha do banco antes de `occ upgrade`
(os segredos da instância, `secret` e `passwordsalt`, são preservados, pois
os dados restaurados dependem deles); (4) compara snapshot byte a byte,
totais, hashes, `verify` de propriedade/revogação, repetição das chaves
`upgrade-saas-receipt`, `upgrade-saas-expense` e `upgrade-personal-receipt`
(sem novos lançamentos) e revoga `lfmaintestB` apenas na cópia; (5) confirma
que a original não mudou; (6) remove os dois projetos e o diretório de
rascunho. Ferramenta ou motor ausente encerra com mensagem
`UNSUPPORTED restore combination` e status 3: registre-o como combinação não
suportada, não como aprovada. Isto não é backup de produção nem certificação.

1. **Origem descartável.** Instale uma instância isolada (compose de
   `tests/ci`, volumes únicos) e crie, pela API, ao menos dois livros com
   lançamentos, obrigações, evidências de extrato, mapeamentos de importação
   e concessões (incluindo uma revogada). Use apenas valores sintéticos
   determinísticos. O snapshot histórico do passo 2 só cobre a conta com
   código `UPG_BANK_A`: use esse código na conta histórica a comparar; contas
   com outros códigos devem ser comparadas pela referência independente.
    Inclua também, na origem, uma conta dedicada, ativa e com saldo
    exatamente zero (sem lançamentos), com código sintético próprio (por
    exemplo `UPG_ZERO_A`), e registre o seu ID antes do backup: o passo 5 usa
    essa conta para a verificação de desativação no código anterior à
    hierarquia. Se todas as contas ativas tiverem saldo diferente de zero, a
    desativação responde 409 e a verificação não pode ser feita.
    Antes do backup, registre também uma gravação com chave de idempotência
    (guarde a chave, o corpo exato da requisição e o ID/resposta do registro
    criado) para repeti-la após a restauração.
2. **Referência independente antes do backup.** Calcule fora da aplicação
   (não a partir do resultado a verificar) IDs, referências, saldos em
   centavos exatos por livro e hashes SHA-256 das evidências originais. Para
   os registros históricos use o snapshot de linhas
   `tests/ci/upgrade-snapshot.php` (saída ordenada e comparável byte a byte), executando-o uma vez para cada
    livro necessário, com `LF_UPGRADE_SPACE_ID` igual ao ID desse livro, e
    guarde cada saída separadamente para comparar byte a byte após a
    restauração.
3. **Backup.** Com escritas pausadas (modo de manutenção), copie juntos o
   banco, o diretório de dados e `config/config.php` da instância
   descartável, usando o procedimento suportado pelo motor (`pg_dump`,
   `mysqldump` ou cópia do arquivo SQLite) e registre as revisões do
   Nextcloud e do aplicativo. Concluído o backup, execute
   `occ maintenance:mode --off` na origem (a API dela precisa responder no
   passo 5) e mantenha os dados sintéticos da origem inalterados até o fim da
   comparação.
4. **Restauração separada.** Restaure em outra instância/volume, nunca sobre
   a original, com as mesmas versões. Antes de qualquer `occ upgrade` ou outro
    comando `occ`, ajuste o `config/config.php` restaurado conforme abaixo e
    confirme os alvos; só então execute `occ upgrade`, e apenas se a
   versão do código diferir. No `config/config.php` restaurado, aponte
   `dbhost`, `dbname` e `datadirectory` para o banco e o volume restaurados e
   confirme com `occ config:list system` antes do passo 5 (senão a
   comparação lê a origem e a gravação de idempotência pode alterá-la).
   Execute `occ maintenance:mode --off` na instância restaurada antes das
   verificações, inclusive quando `occ upgrade` for dispensado. Não faça
   rollback destrutivo de registros não relacionados.
5. **Comparação.** Na instância restaurada confirme (o snapshot de
   `upgrade-snapshot.php` cobre apenas registros de importação, auditoria,
   origens de liquidez, contatos e a conta `UPG_BANK_A`; obrigações e
   lançamentos, com seus valores em centavos exatos, devem ser comparados
   entre a instância original e a restaurada pela API de cada uma, contra a
   referência independente do passo 2): o snapshot de linhas é
   idêntico; contagens, saldos exatos e hashes das evidências coincidem com
   a referência do passo 2; proprietários e concessões ativas/revogadas
   continuam impostos pelo servidor (acesso negado a outro livro e a
   concessões revogadas); a repetição de uma gravação com a mesma chave de
   idempotência devolve o registro existente, sem duplicar lançamentos; use a
    chave e a requisição gravadas antes do backup (passo 1), para provar que o
    estado de idempotência anterior ao backup foi restaurado. Antes de reabrir
    as edições de conta no código restaurado, bloqueie os clientes e
    integrações da versão nova ou comprove que todo cliente liberado usa o
    contrato legado, com `active` sempre explícito (a API atual preserva o
    status quando `active` é omitido ou nulo; um gravador legado pode assumir
     ativo). Se o código restaurado for o atual, com uma conta inativa na
    cópia, envie um PUT somente com `name` e confirme que ela continua
    inativa. Se o código restaurado for anterior à hierarquia, não use o PUT
    somente com `name` (o gravador legado reativaria a conta e a verificação
     falharia numa restauração correta): use a conta ativa com saldo zero
     criada e registrada no passo 1 (não procure uma após a restauração; a
     desativação exige saldo zero e, com saldo diferente de zero, a
     API responde 409) e envie um PUT com o `name` existente dessa conta e
     `active` explicitamente `false`; confirme que o status mudou como
     esperado. Um 409 causado por saldo diferente de zero indica que a conta
     errada foi escolhida, não uma restauração com falha. Em ambos os casos,
     confirme também que nenhuma conta
    inativa da cópia restaurada foi reativada. Nesse código anterior à
    hierarquia de contas, recuse, antes do gravador legado,
    criações token-less com `kind` ou `parentId` (inclusive null explícito),
    que não podem criar nada. Se a restauração usar o código atual (mesma
    versão migrada), não imponha essa recusa externa: verifique o
    comportamento suportado, isto é, a criação de grupo (`kind` group) e de
    conta com pai (`parentId`), a rejeição de pai inválido e a idempotência
    com `clientRequestId` (a repetição devolve o mesmo registro, sem
    duplicar).
6. **Evidência.** Guarde apenas a referência sintética, as saídas de
   comparação e o motor/versões usados. Combinações não executadas devem
   ser declaradas como não verificadas, não como suportadas.

Fixture sintética já existente para os registros financeiros: o cenário
`LF_UPGRADE_SCENARIO=saas` de `tests/ci/upgrade-import.sh` usa
`tests/ci/upgrade-saas-seed.php` (dois livros independentes, lançamentos com
chaves de idempotência `upgrade-saas-receipt`/`upgrade-saas-expense`, um
estorno, linhas de extrato casadas e pendentes, fatura com obrigação vinculada
e liquidada, concessões individual e de grupo e logotipo com SHA-256
conhecido) e `tests/ci/upgrade-saas-snapshot.php`, que emite, ordenadas e
comparáveis byte a byte, todas as linhas de livros, contas, lançamentos,
lançamentos contábeis, concessões, auditoria, extratos, faturas, obrigações e
liquidações. Para o ensaio, use esse snapshot (com `LF_SYNTHETIC_SAAS_UPGRADE=yes`
e `LF_UPGRADE_PHASE=after`) como saída de referência do passo 2 e repita-o na
instância restaurada. A fase `before` é reservada à captura do esquema legado
antes da atualização; não a use para o ensaio de restauração de uma instância
já migrada. Ele cobre todos os livros do banco, não um livro por
vez; as colunas de perfil de contato aditivas são tratadas no próprio script.
Os valores esperados (por exemplo 12345 e 345 centavos) vêm do seed e devem
ser recalculados de forma independente, não lidos do resultado a verificar.

Execução em CI: o passo do workflow que roda `LF_UPGRADE_SCENARIO=saas` em
`tests/ci/upgrade-import.sh` agora executa, ao final do seu próprio
`ALL CHECKS PASSED`, o mesmo ensaio de restauração, sem alteração de workflow,
em cada banco da matriz (SQLite, PostgreSQL e MariaDB). Para executar somente a
verificação de atualização, defina `LF_UPGRADE_RESTORE=no` (o padrão é
executar o ensaio no `saas`). Por padrão, tanto `LF_UPGRADE_SCENARIO=restore`
quanto o `saas` encadeado são estritos: ferramenta ausente encerra com código 3
e a mensagem `UNSUPPORTED restore combination`, de modo que um job `saas` verde
significa que aquele motor gerou `RESTORE-EVIDENCE` com
`snapshot_byte_comparison=identical`. Somente a opção explícita
`LF_UPGRADE_RESTORE=optional` mantém o comportamento anterior: imprime
`UNSUPPORTED restore combination` em stderr, stdout e `GITHUB_STEP_SUMMARY` e
encerra com 0. Uma divergência real de dados sempre reprova. Antes de
encerrar, o script confere o próprio bloco de evidência (marcadores BEGIN/END,
`snapshot_byte_comparison=identical`, `engine_version`, `nextcloud_version` e
valores independentes não vazios, sem linha `UNSUPPORTED`) e reprova se
estiver incompleto.

Dois caminhos distintos (issue #420). (a) Histórico pré-SaaS (`192bfb0b`): as
tabelas SaaS permanecem vazias e idênticas byte a byte após o upgrade. (b)
Encadeado, pela versão intermediária SaaS 0.18.38 (commit
`6c828473b763f92f62229097a13bb019d00fe0a6`): quando
`LF_UPGRADE_INTERMEDIATE_SOURCE` está definido, `tests/ci/upgrade-import.sh`
exige versão estritamente anterior à de destino, confere `installed_version`,
executa `postseed`, o snapshot `post_saas:` idêntico byte a byte e `postverify`.
O workflow existente (`.github/workflows/finance-integration.yml:243-258`)
fornece essa variável no passo "Verify legacy accounting rows and grants
survive SaaS upgrade". Sem o checkout intermediário a fase é apenas o ensaio
de reinício/idempotência descrito a seguir e não pode ser relatada como
transição de versão. A linha `RESULT|upgrade-post-saas-summary` traz
`engine=` e `intermediate_phase=yes|no` para distinguir os dois casos.

Ensaio pós-SaaS de reinício/idempotência (mesma fonte, sem transição de versão,
usado quando não há checkout intermediário; issue #420): depois das asserções legadas do cenário
`saas` (que permanecem inalteradas), `tests/ci/upgrade-import.sh` executa, na
mesma instância descartável e a partir da revisão de esquema SaaS que o
primeiro upgrade acabou de instalar, a sequência (o segundo `occ upgrade` usa a
mesma fonte, pois `LF_UPGRADE_CORE_SOURCE` não muda; não é um upgrade de versão): (1) `postseed` em
`tests/ci/upgrade-saas-seed.php` cria, pelos serviços existentes e com contas
sintéticas dedicadas (`lfpostsaasP`, `lfpostsaasQ`), um ambiente suspenso, um
suspenso e recuperado (motivo tipado `group_admin_restored`), um com grupo
Nextcloud realmente excluído e um convite pendente cujo prazo é vencido antes
da aceitação; (2) um snapshot `post`; (3) segundo `--force-recreate` e
`occ upgrade` com o mesmo laço de tentativas; (4) novo snapshot, que deve ser
idêntico byte a byte; (5) `postverify`, que confirma estados, histórico de
auditoria e fronteiras de autorização (proprietário e leitor legados sem acesso,
delegado sem acesso financeiro implícito, convite expirado recusado e fora da
lista do destinatário, nenhuma função concedida). Concorrência de provisionamento,
suspensão/recuperação e exclusão de grupo não foram duplicadas: seguem em
`saas-lifecycle.php` e `saas-group-delete.php`.

Guarda escopada: `tests/ci/upgrade-saas-snapshot.php` mantém a verificação de
tabelas vazias (`lf_environment_spaces`, `lf_saas_company_workspaces`,
`lf_environments`) na execução somente-legada, que continua provando que
nenhuma propriedade é inferida. Somente `LF_UPGRADE_POST_SAAS=yes` a dispensa e,
nesse caso, o snapshot emite também linhas `post_saas:<tabela>|...` ordenadas
por id (ambientes, grupos, espaços, delegados, convites/concessões, auditoria e
políticas). Como o ensaio de restauração encadeado compara a instância já com
esses dados, o script passa o mesmo sinalizador ao snapshot da cópia restaurada.

Caso de regressão de expiração: `tests/integration/saas-access.php` cobre agora
um convite pendente (`invited`) que expira antes da aceitação: a aceitação é
recusada (409 `invitation_expired`), o convite some da lista do destinatário, o
proprietário ainda pode revogá-lo e nenhum papel é concedido. O caso anterior
(concessão aceita expirada) permanece inalterado.

Teste executor por critério (issue #420): suspensão, recuperação e exclusão de
grupo: `tests/integration/saas-lifecycle.php` e
`tests/integration/saas-group-delete.php` (que imprime
`RESULT|saas-group-delete|database=<motor>|status=passed` somente após todas as
asserções); concorrência de provisionamento:
`saas-lifecycle.php` (asserção de um ambiente ativo, uma entrada de auditoria
`environment.activated` e nenhuma linha implícita de espaços, pois essas linhas só
existem após a criação de um workspace); fase `postseed`/`postverify` e expiração de convite
(rótulos `EXPIRY-01` a `EXPIRY-06`): `tests/integration/saas-access.php` e
`tests/ci/upgrade-import.sh` (linha `RESULT|upgrade-post-saas-summary|engine=...`
por motor, com `intermediate_phase`). A asserção de concorrência está em
`saas-lifecycle.php:231` e, depois dela, a suíte imprime
`RESULT|saas-lifecycle-provisioning-concurrency|database=<motor>|status=passed`;
a expiração de convite está em `saas-access.php:972-992` (409
`invitation_expired`, fora da lista do destinatário, sem acesso ao diário,
ainda revogável). Nenhuma aprovação manual de acessibilidade foi realizada
nem é afirmada.

Matriz de execução (revisão × motor). Só consta evidência existente; "não
observado" significa que nenhuma linha de log foi fornecida (não é PASS nem FAIL):

| Revisão / execução | Motor | postseed | snapshot `post_saas` | postverify | `RESULT\|upgrade-saas-seed-postverify\|status=passed` | Resultado do job |
| --- | --- | --- | --- | --- | --- | --- |
| `f079dd7f253a963283611c568c34cf8970a89b41`, run `47011184385` | SQLite | não observado | não observado | não observado | não observado | sucesso (apenas nível de job) |
| `f079dd7f253a963283611c568c34cf8970a89b41`, run `47011184385` | MariaDB | não observado | não observado | não observado | não observado | sucesso (apenas nível de job) |
| `f079dd7f253a963283611c568c34cf8970a89b41`, run `47011184385` | PostgreSQL | não observado | não observado | não observado | não observado | sucesso (apenas nível de job) |
| run `49103372905` | SQLite | não observado | não observado | não observado | não observado | não registrado aqui |
| run `49103372905` | MariaDB | não observado | não observado | não observado | não observado | não registrado aqui |
| run `49103372905` | PostgreSQL | não observado | não observado | não observado | não observado | não registrado aqui |

A matriz por revisão e motor da execução `49210182864` (revisão
`5798e3eb16445ab05fd748eaba93abae440ee885`) está em `docs/SAAS-CONTRACTS.md`
(seção "Revision/engine matrix"). Nessa execução a atualização encadeada
0.18.38 -> 0.18.40 (origem `6c828473`; `tests/ci/upgrade-import.sh`, fases
postseed, snapshot `post_saas` byte a byte e postverify) e a comparação
`before`/`after` de `tests/ci/upgrade-saas-snapshot.php` foram observadas como
aprovadas em SQLite, MariaDB, PostgreSQL e MySQL. As contagens de asserções por
suíte (`saas-lifecycle` 24, `saas-group-delete` 18, `saas-native-subadmin`
146 ou 133 sem extensões, `saas-access` 422 ou 394 sem extensões) estão
registradas lá e mapeiam: suspensão, recuperação e concorrência de
provisionamento para `saas-lifecycle.php`; exclusão de grupo para
`saas-group-delete.php`; expiração de convite para `saas-access.php`. As linhas
literais `RESULT|...` por caso não foram fornecidas e não são afirmadas. A
aprovação manual de acessibilidade não foi realizada. O CI do commit que traz
esta documentação ainda não foi executado.

Lacunas remanescentes, declaradas: as linhas de log por caso da run
`49103372905` em SQLite, MariaDB e PostgreSQL não foram fornecidas, logo nenhum
PASS é registrado para elas (nem para as linhas `RESULT|upgrade-post-saas-summary`
e `RESULT|saas-lifecycle-provisioning-concurrency`); a
aprovação manual de acessibilidade não foi realizada e não é alegada; o
ensaio de restauração só cobre o estado pós-SaaS se o segundo upgrade e a
verificação forem concluídos antes dele; dados de produção não são usados.

Escopo dos registros de mapeamento de importação: no seed `saas` eles aparecem
apenas como correspondências de extrato; não há outro mapeamento de importação
no ensaio.

Evidência retida: ao concluir, o ensaio emite o bloco `RESTORE-EVIDENCE`
(motor e versão, versão do Nextcloud, valores de referência independentes,
hash das linhas de extrato, resultado da comparação byte a byte do snapshot,
chaves de repetição e resultado da revogação), sem credenciais. Ele fica
retido no log do job e no resumo do passo (`GITHUB_STEP_SUMMARY`). Um motor só
é considerado verificado para restauração quando a execução registrada dele
mostra `RESTORE-EVIDENCE`; qualquer outro motor é uma combinação
`UNSUPPORTED` explícita. Nenhuma execução é declarada aqui antes de existir.

Pressupõe que os arquivos compose de `tests/ci` isolam dados e configuração
por projeto (volume nomeado de `data`, diretório `LF_UPGRADE_CONFIG_DIR`) e que
não publicam portas fixas no host; se isso não valer, o segundo projeto falha
explicitamente. O diretório temporário do ensaio fica em
`$HOME/projects/.tmp/agent-tmp` (criado com `mkdir -p`) e é removido ao final.
Isto não é backup de produção, não é certificação e não é ativação.

## Contratos OpenAPI

```sh
composer openapi:check
npm run test:openapi
```

O `composer openapi:check` regenera os três arquivos com o openapi-extractor
oficial travado, compara cada artefato byte a byte com o versionado e confere
a paridade com o inventário de rotas de `tests/ci/routes-expected.json`
(`page.index` é excluída explicitamente). Uma especificação desatualizada
falha o CI obrigatório. A checagem de rotas instaladas separa as rotas do
núcleo das de aplicativos opcionais, que têm contratos próprios.

`npm run test:openapi` valida o formato com o parser e executa um autoteste
negativo: copia os três JSONs para um diretório temporário, altera uma
operação e um byte nas cópias e exige que a mesma comparação (bytes e
inventário) rejeite as cópias alteradas e aceite as originais. O diretório é
removido ao final e os arquivos versionados não são alterados. Nenhum
resultado de execução é declarado aqui; ele vem do CI. Não tratar quantidade
de rotas como medida de maturidade.

## Gates de entrega

- Instalação limpa e isolamento em SQLite, PostgreSQL e MariaDB
- Testes de acesso negativo para empresa, grupo, módulo e perfil
- Idempotência e condições de corrida para lançamentos, impostos e importações
- Paginação por cursor das gestões administrativas SaaS: 52 livros em A (50+2), sem limite silencioso, sem duplicações e sem vazamento do ambiente B; acesso revalidado antes de cada página, teste móvel Playwright para carregar mais e trocar ambiente
- Bootstrap SaaS de empresa jurídica: livro/contas/identidade/vínculo/auditoria na mesma transação; cadastro inválido não deixa livro órfão; replay preserva companyId, alteração da identidade com a mesma chave retorna 409; gestões sem empresa e POST de empresa legado continuam compatíveis
- Revisão otimista das concessões internas SaaS: duas alterações simultâneas com a mesma versão (uma aceita, outra HTTP 409), falta de precondição (HTTP 428), revogação seguida de regrant obsoleto, segregação entre livros e manutenção do modo legado; migration aditiva validada com rollback em SQLite, PostgreSQL e MariaDB
- NFS-e opcional: acesso HTTP real em ambientes A/B e livros A1/A2, vínculo de empresa, políticas restritivas de ambiente/livro, funções financeiras distintas, revogação e suspensão; somente rascunhos, sem emissão fiscal
- Behat com cenário executado em ambos os shards, sem skips disfarçados
- Playwright com browser real, teclado, telas móveis e troca rápida de estado
- Lint PHP 8.3/8.5, build e testes Vue, licenças REUSE e verificação de OpenAPI
- PHPUnit/PSALM ou PHPStan, acessibilidade completa, migrações de atualização,
  matriz de perfis de carga, auditoria e validação com especialista fiscal:
  **ainda pendentes**, a menos que relatórios comprovem sua execução

Sem login de servidor de produção, sem mudança de rulesets e sem merge
automático. Só aprovar um PR depois de rever as verificações de todos os
jobs necessários no mesmo SHA.

## CI integrada e workflows organizacionais

Os workflows comuns de lint PHP, validação de manifesto, build npm, REUSE e
sincronização são cópias gerenciadas do catálogo público
`LibreCodeCoop/.github/workflow-templates/`, rastreadas em
`.github/actions-lock.txt`. Não edite as cópias diretamente; use o mecanismo
de atualização por PR e patches locais quando necessários.

O workflow **específico** `.github/workflows/finance-integration.yml` fixa o
Nextcloud Server e o SHA da **NFS-e**. A matriz financeira
instala o núcleo e a NFS-e; jobs separados verificam instalação apenas
do núcleo e preservação do esquema histórico de Importação. A matriz
integrada mantém testes HTTP/PHP, autorização, concorrência e
Behat em SQLite, PostgreSQL e MariaDB, **sem instalar Node/Chromium**.
Os quatro shards PHP executam em cada célula da matriz; a instalação sem
módulos também é dividida nesses mesmos grupos.
Em paralelo, a matriz Playwright distribui os mesmos testes de navegador
por três jobs PostgreSQL isolados; cada um instala Nextcloud e executa
seu próprio shard, sem depender dos dados dos testes PHP. Não se perde
nenhum cenário de navegador ou banco. O check obrigatório
`LibreFinance integrated CI` exige sucesso de **contratos, todos os shards PHP
em todos os bancos, todos os shards de navegador, instalação sem módulos
e upgrade histórico**; resultados ausentes, cancelados, ignorados
ou com falha impedem o merge. Os workflows organizacionais de lint e
build continuam independentes. O workflow deve ser validado em execução remota no mesmo SHA
antes de servir como requisito de merge.

Atualize o SHA do aplicativo opcional com revisão e CI antes de integrar mudanças
entre repositórios. O app permanece em desenvolvimento: testes no laboratório
não certificam conexão bancária, emissão fiscal ou migração de dados reais.

### Medição de latência da CI

Para diagnosticar a demora de um PR sem confundir um job em andamento
com uma falha, use os metadados de um run específico:

```sh
gh run view RUN_ID -R LibreCodeCoop/librefinance \
  --json databaseId,attempt,headSha,status,conclusion,createdAt,startedAt,updatedAt,jobs \
  | python3 tests/ci/report-timing.py
PYTHONDONTWRITEBYTECODE=1 python3 tests/ci/test-report-timing.py
```

O relatório preserva SHA, tentativa, estado e conclusão, distingue
tempos ausentes de zero e mede o intervalo observado do run, o job mais
longo e a preparação anterior à primeira etapa de trabalho conhecida
(`setup_before_work_seconds`). Quando o último passo de trabalho conhecido
foi executado e seu intervalo está contido no do job, `post_work_tail_seconds`
mede do fim desse passo até a conclusão do job.

Em runs concluídos, `job_parallelism` mede do primeiro início à última
conclusão dos jobs observados (`job_span_seconds`) e soma suas durações
(`sum_job_runtime_seconds`). `busy_seconds` conta o tempo com pelo menos um
job ativo e `overlap_seconds` conta o tempo com dois ou mais. O pico
(`peak_parallel_jobs`) considera simultaneidade durante um intervalo de
tempo. A média (`average_parallel_jobs`) divide a soma das durações pelo
intervalo observado, incluindo eventuais lacunas. Esses valores descrevem
os jobs observados, sem estimar ocupação da capacidade total dos runners.

As contagens indicam quantos jobs foram medidos, ignorados (`skipped`) ou
ficaram sem medição por estado ou timestamps. `measured` cobre todos os
jobs fornecidos que não foram ignorados. `partial` cobre apenas os que
têm intervalos válidos. Runs em andamento (`run_incomplete`) e runs sem
intervalos válidos (`no_measurable_jobs`) retornam `null` nas métricas.
Um job com início e fim iguais é medido com duração zero e não aumenta o
pico. A média é `null` quando o intervalo total é zero.

O intervalo entre criação e início do run usa os timestamps do próprio
run. Os metadados disponíveis são insuficientes para medir a espera de cada
job ou reconstruir o caminho crítico do DAG. Em novas tentativas, o tempo
desde a criação original pode incluir tentativas anteriores. Compare a
tentativa e os tempos dos jobs. O script lê somente o JSON fornecido e
serve como diagnóstico inicial. A qualificação de release segue os checks
de integração e o processo do épico #70.

Baseline observado: [run 45451932591](https://github.com/LibreCodeCoop/librefinance/actions/runs/45451932591),
SHA `c8c7de5629930c3acb461fa1f82ba941adafdf13`, tentativa 1,
12 jobs concluídos com sucesso. O intervalo criação-atualização final
foi de 427 segundos; o atraso observado até o início foi de 0 segundos.

| Job | Duração | Preparação antes do trabalho | Etapa mais longa |
| --- | ---: | ---: | ---: |
| SQLite integrado | 419 s | 20 s | 396 s |
| MariaDB integrado | 402 s | 22 s | 377 s |
| PostgreSQL integrado | 350 s | 17 s | 329 s |
| SQLite sem extensões | 375 s | 14 s | 358 s |
| Chromium 1/3 | 279 s | 50 s | 225 s |
| Chromium 2/3 | 296 s | 41 s | 251 s |
| Chromium 3/3 | 255 s | 41 s | 210 s |
| Upgrade histórico (três bancos) | 83-100 s | 13-15 s | 39-47 s |
| Contratos | 33 s | não medida | 6 s |

Neste run, o job mais longo foi o laboratório integrado com SQLite.
O próximo experimento deve medir as suítes internas do smoke antes de
propor mudanças de cache ou paralelismo. Para avaliar uma melhora, compare
runs com revisões e cobertura equivalentes, mantendo todos os bancos,
checks e isolamento.
