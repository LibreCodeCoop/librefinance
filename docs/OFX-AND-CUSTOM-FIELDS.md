<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Importação de extratos e campos personalizados

> Migração (#442): definições e valores de campos personalizados de contatos,
> itens, contas a pagar e faturas entram pelo mesmo fluxo confirmado de
> migração neutra (revisão, plano, aplicação), com identidade de origem
> durável. Tipos e valores são mantidos exatamente; uma definição ou valor
> conflitante é informado e nunca sobrescrito; tipos não suportados, entidades
> não mapeadas, campos obrigatórios e o limite de 30 definições por entidade
> são diagnósticos distintos. Exige `imports.read`/`imports.apply` e
> `custom_fields.manage`. Veja `docs/MIGRATION-MAPPING-V1.md`.

## Como importar extratos

Em Financeiro > Movimentações, escolha Importar extrato > Arquivo CSV,
Arquivo OFX ou Arquivo CAMT.053 ou MT940. Escolha a conta à qual pertence o arquivo, quando houver
mais de uma. O seletor nativo NcFilePicker lê um arquivo local; não o
salva automaticamente no aplicativo Files.

A tela oferece Baixar exemplo de CSV. Esse exemplo sintético utiliza
as colunas id,date,amount,description e valores no formato 25.90 ou
-25.90 (saída), com datas YYYY-MM-DD. CSV deve ser UTF-8 e usar
identificadores externos estáveis.

OFX 1.x (SGML) e OFX 2.x (XML) são aceitos com um único BANKTRANLIST.
São reconhecidas codificações UTF-8, Windows-1252 e ISO-8859-1 conforme
o cabeçalho. Valores com mais de duas casas decimais só são aceitos
quando todas as casas extras são zero; não há arredondamento bancário.
Cada STMTTRN precisa conter FITID, DTPOSTED, TRNAMT e MEMO ou NAME.
O cabeçalho CURDEF, quando presente, deve indicar a moeda da gestão.
A data é a data bancária exportada, sem ajuste automático de fuso.
Arquivos com extensões proprietárias, múltiplas listas, DTD ou entidades
externas são recusados. Limites: 256 KiB e 500 movimentos por arquivo.

A importação cria somente evidências pendentes A conferir. Na mesma
lista, use Conferir para vincular a movimentação financeira já
registrada. Não há contabilização automática, transferência entre
bancos nem criação de duplicatas. Reimportações idênticas são ignoradas;
se um mesmo identificador indicar outro valor, data ou descrição,
todo o lote é recusado atomicamente.

O endpoint POST /api/spaces/{spaceId}/imports preserva o contrato
CSV com bankAccountId e csv. Para OFX aceita bankAccountId, format
igual a ofx, e a chave ofx com o conteúdo original. A operação exige
autenticação e acesso de operador à gestão e ao módulo bancário.

### CAMT.053 e MT940

São extratos oficiais de fim de dia, úteis quando o banco não oferece OFX.
O formato é reconhecido pelo conteúdo, não pela extensão. Limites: 2 MiB
(MT940: 1 MiB) e 500 movimentos por arquivo.

- **Saldos.** Saldo inicial mais lançamentos precisa ser igual ao saldo
  final, em cada página e entre uma página e a seguinte. Um centavo de
  diferença, uma página perdida ou um saldo ausente recusa o arquivo todo.
- **Conta e moeda.** O arquivo deve ter uma única conta, na moeda da conta de
  destino. O número é comparado com o IBAN ou o número salvo nos dados
  bancários; se for outro, o arquivo é recusado. Sem dados salvos, a prévia
  avisa que a conta não foi conferida.
- **Sinais.** Em CAMT vale o `CdtDbtInd` do próprio lançamento, também nos
  estornos (`RvslInd`). Em MT940, `RC` é saída e `RD` é entrada.
- **Lotes.** Um lançamento em lote é uma linha, como no saldo do banco.
  Lançamentos pendentes (`PDNG`) não são importados.
- **Duplicatas.** O identificador vem da data, do valor e da referência do
  banco (ou do texto, sem referência), então o mesmo lançamento em outro
  extrato é reconhecido. Entre formatos diferentes, cada linha nova é pareada
  com uma já gravada de mesmo valor e data (contábil ou valor). O pareamento é
  um a um: dois pagamentos iguais no mesmo dia continuam dois. Se o banco usar
  datas diferentes em cada formato, o par não é reconhecido. A sincronização
  automática por conector não usa esse pareamento.
- **Original.** Os bytes exatos ficam nos Arquivos de quem importou, em
  `LibreFinance/Statements`, ligados aos movimentos com o hash SHA-256. Mover
  ou renomear o arquivo não desfaz o vínculo.
- **Segurança.** DTD e entidades são recusadas, nada é buscado na rede, e
  arquivos grandes, cortados ou profundos demais falham sem gravar nada.

Testado somente com arquivos sintéticos: `camt.053.001.02` e
`camt.053.001.08` (as demais versões `camt.053.001.xx` são lidas pelos mesmos
campos), em UTF-8, ISO-8859-1, Windows-1252 e UTF-16; MT940 com e sem
envelope SWIFT, com `:86:` numerado (`?20`), codificado (`/REMI/`) e livre, em
UTF-8 e Windows-1252. Nenhum extrato de um banco real foi testado ainda. Fora
do escopo: CAMT.052, MT942, CNAB e arquivos de pagamento.

Na API, envie `format` igual a `camt053`, `mt940` ou `auto` e o arquivo em
`statementBase64`. Veja `docs/API.md`.

## Campos personalizados

Gerenciar > Campos personalizados lista definições agrupadas por
local de uso. Novo campo abre um diálogo que primeiro pergunta onde
o campo será utilizado:

- Empresa ou organização.
- Clientes e fornecedores (pessoas e estabelecimentos na gestão pessoal).
- Produtos e serviços.
- Faturas de venda.
- Faturas de compra.
- Movimentações já realizadas.

O usuário informa nome e tipo; um identificador técnico estável pode
ser gerado a partir do nome ou definido na seção avançada. É possível
configurar texto de ajuda, opções, largura, posição e ativação. Há até
30 definições por entidade, em cada gestão independente.

Os valores são preenchidos nos próprios formulários das entidades,
inclusive ao cadastrar uma fatura ou uma movimentação já realizada.
Uma conta prevista ainda não é um lançamento contábil e, por isso,
não usa os campos da entidade Movimentações realizadas. Campos internos
podem ser preenchidos pelos gestores nos mesmos formulários; não
exigem planilhas ou importação especial.

## Visibilidade e autorização

Mostrar no formulário é independente de Disponível na API comum.
O primeiro controla os formulários operacionais de não gestores.
O segundo controla o acesso a definições e valores para não gestores
autenticados. Para manter a privacidade, ao ocultar um campo na interface
a opção da API é desativada por padrão; pode ser explicitamente ativada
depois. Integrações antigas que omitam apiVisible recebem o mesmo
comportamento anterior: apiVisible acompanha visible na criação.

Gestores autenticados podem ler e editar inclusive campos internos,
restritos à API comum, dentro da própria gestão. A API administrativa
continua sendo uma API: a configuração não criptografa ou torna
os valores secretos. Campos não disponíveis para os operadores
não podem ser obrigatórios ao salvar, pois impediriam seu uso.

Desativar um campo mantém os valores históricos; não altera
automaticamente o comportamento contábil ou fiscal.

## Migração e compatibilidade

A migration Version000600Date20261122235500 cria a coluna
lf_custom_fields.api_visible com padrão verdadeiro. Na migração,
campos que anteriormente eram ocultos recebem api_visible falso
para preservar a restrição anterior.

Os endpoints de definição aceitam apiVisible opcional em POST/PUT.
A criação de fatura também recebe customFields, um mapa de ID de
definição para valor tipado, e devolve custom_fields nas leituras.

Referência conceitual: Field Studio for Akaunting, da LibreCode,
sob AGPL-3.0-or-later. A implementação Nextcloud não declara
paridade integral com os 14 tipos de campo ou com toda a API de
histórico, buscas e concorrência do módulo Akaunting.
