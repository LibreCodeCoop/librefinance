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

O check executa novamente o extrator em um diretório temporário, compara
todos os artefatos byte a byte e verifica a cobertura exata do inventário
de rotas, além dos contratos de domínio. Não ignorar documentação ausente
nem substituir a validação por um pós-processador.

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

Ver [MCP e IA](MCP-AI.md), [contratos HTTP](API.md) e
[testes](TESTING.md). Uma especificação válida isoladamente não
comprova autorização nem equivalência contábil. As suítes de integração,
Behat e E2E continuam necessárias.
