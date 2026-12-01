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

O extrator 1.9.1 não oferece filtro de controller. Por isso, somente
durante a migração, o teste `tests/openapi/native-pilot.mjs` copia o
controller de taxas, sua classe base, as definições de resposta e o
manifesto para um diretório temporário descartável do sistema. Executa
`generate-spec` diretamente, em modo estrito, sem modificar os
controllers, sem ignorar documentação ausente e sem escrever no
`openapi.json` público. A CI executa esse teste. O teste valida a
especificação gerada, a identidade das três operações no inventário
de rotas, os parâmetros, os status e os campos essenciais dos contratos.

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

Nas issues #184 a #187, adaptar os controllers e tipos de cada domínio
e validar os grupos com o extrator oficial. Usar os escopos nativos,
incluindo administração e exclusão explícita de páginas HTML, e os tipos
de resposta binária quando aplicáveis. Não adicionar modos, parsers
ou funções de geração ao script legado; apenas manter os dados mínimos
de contrato das rotas durante a transição. Na issue #188, verificar a
paridade de todas as rotas e respostas na revisão integrada, substituir
o comando Composer e a CI por `generate-spec` sobre o aplicativo real,
versionar a saída completa e remover o gerador e o teste de projeção
transitórios. Não publicar uma especificação incompleta.

### Limites

- **Não é garantia de equivalência contábil ou fiscal.** A descrição de
  `invoice#issue` é de fatura comercial, não NFS-e autorizada.
- Seis operações críticas têm respostas tipadas (lançamento, resultado,
  fluxo de caixa, prévia/solicitação de IA e MCP). As demais ainda utilizam
  o objeto genérico `JsonObject`. Faltam tipagem e exemplos completos de
  cada saída, respostas OCS versionadas e a adoção do extrator oficial do
  Nextcloud nos demais grupos (somente o histórico de taxas é piloto
  nativo), incluindo validação automática de respostas HTTP reais contra
  os respectivos esquemas.
- Não há garantia de estabilidade da API antes de versão 1.0, nem uma
  implementação de todos os endpoints do ERP de origem.
- O HTTP MCP é apenas o subconjunto stateless 2025-06-18 documentado
  separadamente; compatibilidade com outras versões/clientes não foi
  certificada.

A suíte HTTP de integração e Behat constitui evidência separada sobre
permissões e regras de negócio. Uma especificação válida isoladamente não
prova funcionamento do serviço.
