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

Ver [MCP e IA](MCP-AI.md), [contratos HTTP](API.md) e
[testes](TESTING.md). Uma especificação válida isoladamente não
comprova autorização nem equivalência contábil. As suítes de integração,
Behat e E2E continuam necessárias.
