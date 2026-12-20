<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Como usar o Financeiro

> **Registrar x instruir o banco.** Vincular um lancamento ja registrado a uma
> fatura ou conta apenas registra um pagamento que aconteceu; nenhuma instrucao e
> enviada ao banco. Se a resposta se perder, repita o mesmo formulario: a chave de
> operacao pendente faz o sistema devolver a alocacao original sem duplicar o
> efeito financeiro. Alterar o valor, a conta ou o lancamento inicia nova tentativa.

O LibreFinance abre com uma unica **Visao geral**. A operacao diaria acontece
em **Financeiro > Movimentacoes**. Quando o recurso opcional esta habilitado,
**Financeiro > Faturas** apresenta vendas e compras na mesma pagina.

Os nomes das telas nao sao nomes de tabelas ou termos contabeis. A pessoa
escolhe o que deseja fazer e o sistema utiliza os registros financeiros
correspondentes sem duplicar valores.

## Registrar uma entrada ou saida

1. Abra **Movimentacoes** e clique em **Registrar**.
2. Escolha **Entrada** (dinheiro que recebo) ou **Saida** (dinheiro que pago).
3. Escolha **Ja aconteceu** ou **Vai acontecer**, quando agendamentos estiverem
   habilitados na gestao.
4. Informe descricao, valor e data. Quando o dinheiro ja movimentou, informe
   a conta financeira e, se houver mais de uma opcao, a categoria.

O sistema escolhe a unica classificacao possivel quando isso e seguro.
Nao inventa a conta quando existem varias opcoes validas. Se a operacao
ainda nao aconteceu, registra somente o valor previsto. O registro previsto
nao altera o saldo contabilizado. A operacao ja realizada registra uma
movimentacao contabil de verdade.

Se a conta ou cobranca ja aparece na lista, utilize **Pagar** ou **Receber**
na propria linha. Isso registra o pagamento e vincula a operacao original,
sem cadastrar uma segunda receita ou despesa. Valores parcialmente pagos
continuam com o saldo previsto na lista.

### Prévia de recorrência

Em uma movimentação prevista autônoma ainda aberta e sem pagamento,
selecione **Pré-visualizar recorrência**. Escolha de 1 a 24 ocorrências,
intervalo de 1 a 12 meses e a regra para datas que não existem no mês
de destino (usar o último dia ou rejeitar). A prévia mostra o valor
original e as datas de emissão e vencimento calculadas a partir das
âncoras originais. Ao alterar uma opção, solicite uma nova prévia.
Por exemplo, um vencimento em 31/01/2028, com intervalo mensal e ajuste,
prevê 29/02/2028 e 31/03/2028. A consulta não cria títulos, não registra
pagamentos nem altera o saldo; a opção não aparece para faturas vinculadas
ou obrigações parcialmente pagas.

## Faturas e compras recorrentes

Em **Faturas**, a seção **Faturas e compras recorrentes** cria rascunhos em datas fixas.

1. Escolha **Nova recorrência**, informe cliente ou fornecedor, primeira emissão, número de ocorrências, intervalo, regra de fim de mês e as linhas.
2. **Pré-visualizar datas e valores** mostra cada data de emissão e vencimento e o total exato, sem gravar nada. Em meses curtos, a regra usa o último dia (29 de fevereiro em anos bissextos) e volta ao dia original depois; a outra regra recusa a agenda.
3. **Aprovar recorrência** grava exatamente o que foi revisado. Se a prévia mudou, a tela pede nova revisão.
4. Na data de cada ocorrência, a rotina em segundo plano cria **somente um rascunho**, uma única vez, mesmo com repetições ou execuções simultâneas. Emitir, lançar e pagar continuam ações manuais; saldos e lançamentos não mudam.
5. Antes de criar, a rotina revalida a permissão atual do aprovador, o cliente ou fornecedor, a moeda e os impostos aplicáveis. Se algo mudou, a ocorrência fica **Bloqueada** com o motivo, e **Retomar** por alguém autorizado tenta de novo.
6. **Pausar** suspende a geração, **Retomar** a reativa e **Encerrar** cancela as datas abertas definitivamente, mantendo os rascunhos já criados.

Erros aparecem em regiões anunciadas por leitores de tela (`aria-live`).

## Entender a lista

- **Prevista:** dinheiro que ainda falta pagar ou receber. Nao entra no saldo.
- **Realizada:** dinheiro efetivamente registrado em uma conta ou caixa.
- **A conferir:** movimento vindo do extrato bancario que ainda nao foi
  relacionado a um registro; nao e nova receita ou despesa.
- **Transferencia:** dinheiro saiu de uma conta propria e entrou em outra.
  Nao e uma nova receita ou despesa do conjunto.

A lista contem uma unica linha para cada movimento contabilizado e uma
linha para cada valor previsto ainda aberto, inclusive quando o valor
foi criado por uma fatura. Extratos pendentes aparecem identificados, sem
participar do saldo contabilizado. Depois da conciliacao, a evidencia
externa nao aparece como um segundo pagamento.

A barra superior filtra por conta, situacao e entrada/saida, e pesquisa pela
descricao. Esses filtros sao aplicados no servidor antes da paginacao.
Sem registros, sao ocultados; o Nextcloud mostra o estado vazio apropriado.
A tela ocupa a largura disponivel do aplicativo, incluindo monitores grandes.

## Vendas e compras detalhadas

Abra **Faturas** somente quando for necessario discriminar produtos, servicos,
quantidades, tributos ou manter um documento comercial detalhado.
A lista e unica e, quando existem registros, oferece o filtro **Tipo**:
**Todas**, **Vendas** e **Compras**. Esse filtro consulta o servidor antes da
paginacao; nao sao abas ou dois CRUDs diferentes.

Para criar, clique sempre em **Nova fatura**. A primeira etapa do mesmo dialogo
pergunta se a fatura e uma **Venda** ou **Compra**. Somente depois aparecem
os campos do documento e os itens. O filtro aplicado a listagem nao decide o
tipo do novo documento: isso precisa ser uma escolha explicita de quem cadastra.

Confirmar um documento cria a conta ou cobranca prevista vinculada quando
o modulo de obrigacoes estiver ativo. O documento nao significa que
o dinheiro entrou, nem significa nota fiscal autorizada pelo governo.

Quando houver pagamento, utilize o saldo em Movimentacoes. O vinculo com
o documento permanece disponivel sem outra entrada de receita ou despesa.
Se o documento tiver tributos ou retencoes, as salvaguardas do servico
contabil permanecem: nao e permitido presumir uma classificacao incorreta
somente para simplificar a interface.

Para desfazer um pagamento registrado por engano ou devolvido ao pagador, abra o
documento, procure o pagamento em **Recebimentos registrados** (ou **Pagamentos
registrados**) e clique em **Estornar**, informando o motivo. Um lancamento
inverso e feito na data de hoje e o documento volta a ficar em aberto nesse
valor; o estorno fica listado no documento. O estorno nao devolve dinheiro no
banco: para devolver um Pix use **Pix recebidos** em Bancos. Se o pagamento
estiver em um periodo fechado, reabra o periodo antes de estornar.

## Contas, bancos, extratos e transferencias

O cadastro **Gerenciar > Cadastros > Contas e bancos** identifica onde o
dinheiro fica, incluindo dinheiro em caixa. A pessoa informa o nome da
conta; o codigo interno necessario para os registros e gerado pela interface,
sem exigir conhecimento contabil.

Em **Movimentacoes**, o controle **Todas as contas** faz parte dos filtros
da propria lista, junto de Tipo (Entrada/Saida), Situacao e Pesquisa.
Selecionar uma conta nao abre outro modulo: apenas limita o historico
consultado, e mostra seu saldo contabilizado, se houver.

O menu **Importar extrato** tem duas opcoes: **Arquivo CSV** e **Arquivo OFX**.
Ambas usam o seletor de arquivos nativo do Nextcloud, sem gravar a copia
original no Files. O CSV inclui o botao **Baixar exemplo de CSV**.
Quando existem varias contas, a pessoa precisa selecionar explicitamente
qual recebeu o arquivo. O arquivo nao registra outro pagamento:
cada movimento importado aparece em Movimentacoes com situacao
**A conferir**. Na propria linha, clique em **Conferir** e vincule
a uma movimentacao ja registrada com mesmo valor e conta. Ao confirmar,
a evidencia pendente deixa de aparecer como segunda linha. Se nenhum
registro correspondente foi encontrado, procure em movimentacoes mais
antigas ou registre o dinheiro uma unica vez antes de conferir.
Nao ha um novo CRUD, lista paralela nem tela obrigatoria de conciliacao.

Para detalhes de formatos, privacidade e configuracao dos campos internos,
consulte docs/OFX-AND-CUSTOM-FIELDS.md.

Quando houver pelo menos duas contas, a acao **Transferir entre contas**
registra uma transferencia ja realizada em uma unica operacao balanceada.
Ela nao envia dinheiro por qualquer banco real.

**Conexao automatica com bancos ainda nao esta disponivel.**
Instituicao, agencia, numero da conta, consentimento, credenciais seguras
e sincronizacao sao trabalho separado; nao informe senhas no cadastro.
Os contratos de providers atuais incluem apenas um adaptador manual.

## Recursos opcionais e gestoes distintas

Movimentacoes funciona mesmo sem o recurso de faturas ou agendamentos,
porque utiliza o livro contabil nativo. Quando o modulo de agendamentos
esta desativado, a opcao de dinheiro futuro nao aparece. Sem modulo
bancario, a conferencia de extratos nao aparece. Campos e acoes de
gerenciamento respeitam as permissoes de cada gestao.

Cada gestao financeira possui contabilidade e acesso isolados.
Gerenciar > Financeiro e fiscal mantem as ferramentas contabeis avancadas,
mas nao apresenta outro CRUD concorrente de entradas e saidas.
O backend e a fonte de verdade sobre permissoes, saldos, idempotencia,
liquidacoes, audibilidade e vinculacao documental.

## Para desenvolvedores: contrato da lista consolidada

GET /api/spaces/{spaceId}/activity

Parametros: cursor (opcional), direction=all|in|out,
state=all|planned|posted|pending, accountId (opcional), search (opcional).
Resposta: items e nextCursor. O cursor e composto por data, prioridade
da fonte e ID do registro. O backend ordena todas as fontes pelo mesmo
criterio, nunca junta paginas locais soltas do Vue.

Fontes, sem alterar tabelas ou migracoes:

- journals + postings de contas financeiras: fonte journal, efetivo,
  com countsAsCash=true;
- obligations abertas/parciais: fonte obligation, saldo previsto,
  com countsAsCash=false; documentos confirmados se vinculam a elas;
- movimentacoes de extrato pendentes: fonte statement, evidencia,
  com countsAsCash=false.

As consultas verificam a gestao e o modulo habilitado no servidor,
filtram antes da paginacao e nao presumem conciliacao automatica.
Ao selecionar uma conta especifica, a lista nao atribui arbitrariamente
uma conta bancaria a obrigacoes futuras ainda nao liquidadas.

A API continua somente leitura. Criar, pagar, conciliar e transferir
reutiliza os servicos e endpoints existentes com verificacao de permissao,
protecoes contra duplicidade, valores monetarios inteiros, auditoria
e verificacoes de concorrencia. A experiencia de usuario nao requer
nem substitui os detalhes contabeis de implementacao.

## Para desenvolvedores: contrato de calculo comercial generico (v1)

Versao: `librefinance.commercial-calculation.v1`. E um contrato comercial
generico; nao e qualificacao fiscal, nao afirma aliquotas legais e nao emite
NFS-e/NF-e (`isFiscalDocument` e sempre `false`).

### Implementado

`TaxCalculator::calculateComponents(quantity, unitPriceMinor, discountMinor,
rules)`, funcao pura, com inteiros em unidades menores:

1. `gross = quantity * unitPriceMinor`; o desconto de linha (0..gross) e
   subtraido primeiro, resultando no valor liquido.
2. Desconto de documento: o chamador aloca explicitamente em cada linha como
   desconto de linha. Nao ha proporcao presumida.
3. Componentes seguem a ordem informada (maximo 10) e sao independentes:
   tributos aditivos, sem composicao; todos incidem sobre a mesma base.
   A ordem define apenas a sequencia (`position`), nao o resultado.
4. Tributo exclusivo: `round(base * rate / 10000)`. No maximo um tributo
   inclusivo por linha, que nao pode ser misturado com exclusivos:
   `tax = round(net * rate / (10000 + rate))`, `base = net - tax`.
5. Retencao e sempre exclusiva, incide sobre a base tributavel (liquido menos
   tributo inclusivo) e e subtraida do total.
6. Arredondamento: divisao inteira half-up por componente, sem ponto
   flutuante. Taxa em bps (0..100000); `rate_bps` fracionario ou nao
   numerico e `kind` nao textual sao rejeitados (`invalid_tax_rule`).
7. `total = base + tributos - retencoes`, entre 0 e `MAX_MINOR`
   (9000000000000); fora disso, `invalid_invoice_total`.
8. Erros: `invalid_line_amount`, `invalid_discount`, `invalid_tax_rule`,
   `unsupported_tax_combination`, `invalid_invoice_total`.

Cancelamento comercial (#374): uma fatura de venda ou de compra emitida, nao paga
e com obrigacao vinculada aberta pode ser cancelada com `invoice.manage`,
`expectedVersion` e um motivo de 1 a 500 caracteres
(`POST /spaces/{spaceId}/invoices/{invoiceId}/cancel`). Em uma unica transacao o
documento e a obrigacao passam a `cancelled` (versao +1) e a auditoria
`invoice.cancelled` guarda o motivo. Linhas, totais, snapshots de tributo, data de
emissao e identidade de origem sao mantidos. Nenhum lancamento, estorno,
reembolso, exclusao fisica ou transmissao fiscal ocorre, e as tabelas de diario
nao sao alteradas. Parcial, paga, com alocacao, baixa, reivindicacao de diario ou
evidencia historica de pagamento e recusada (`invoice_not_cancellable`,
`invoice_has_dependents`); revisao antiga ou concorrente retorna
`invoice_concurrent_change`. Uma alocacao posterior contra o documento
cancelado e recusada. Obrigacoes canceladas deixam de compor saldos em aberto e o
relatorio de aging omite a obrigacao cancelada verificada. A remocao de rascunho
e o cancelamento de obrigacao avulsa permanecem inalterados. Cancelamento
comercial nao e cancelamento fiscal.

Compatibilidade: `calculate()` (regra unica opcional) permanece inalterada e
e usada por linhas com `taxRuleId`. Linhas com `taxRuleIds` ou `discountMinor`
usam o contrato v1; combinar com `taxRuleId` e rejeitado. O snapshot da linha
guarda `contractVersion`, `grossMinor`, `discountMinor`, as regras resolvidas
na data de emissao e cada componente (`position`, `ruleId`, `code`, `kind`,
`rateBps`, `inclusive`, `taxableBaseMinor`, `amountMinor`). Snapshots emitidos
nao sao recalculados.

Exemplo sintetico: 2 x 10000, desconto 5000, VAT 2000 bps, outro 500 bps,
retencao 1000 bps: base 15000; 3000 + 750; retencao 1500; total 17250.
Inclusivo + retencao: 12000 com 2000 bps inclusivo e retencao 1500 bps:
tributo 2000, base 10000, retencao 1500, total 10500.

### Decisoes ainda nao resolvidas (rejeitadas, nao presumidas)

- Proporcao automatica de desconto de documento entre linhas.
- Composicao (tributo sobre tributo) e ordem legal de precedencia.
- Varios tributos inclusivos ou mistura inclusivo/exclusivo.
- Arredondamento no nivel do documento e alocacao de residuos.
- Regras por pais/municipio e qualquer aliquota estatutaria.

### Futuro (nao implementado)

Editor nativo de documentos e alocacao contabil dos componentes usarao este
contrato versionado; nenhum lancamento contabil fiscal e ativado por ele.

A refatoracao nao introduz migracoes, nao modifica o plano de contas
historico e nao habilita integracoes bancarias ou emissoes fiscais.
