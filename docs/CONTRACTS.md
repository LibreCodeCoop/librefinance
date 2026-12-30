<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contratos

Um **contrato** guarda o que foi combinado com um cliente ou fornecedor: partes,
vigência, itens, preços, periodicidade e prazo. Ele alimenta uma fatura ou conta
recorrente e mostra o que foi contratado, faturado, pago e o que está em aberto.

## Na tela

Menu **Financeiro > Contratos** (com o módulo de faturamento ativo).

1. **Novo contrato** cadastra um rascunho. Nada é cobrado ainda.
2. **Colocar em vigor** mostra as datas e os valores que serão cobrados; ao
   confirmar, a recorrência é criada. Se já existe uma recorrência ativa da mesma
   parte, ela pode ser vinculada em vez de criar outra.
3. **Registrar aditivo** reajusta os preços por um percentual, troca itens, preços
   ou prazo, ou muda o término. A mudança aparece período a período antes da
   aprovação.
4. **Suspender**, **Retomar** e **Encerrar** controlam a cobrança e pedem o motivo.
5. **Contrato assinado e aditivos** vincula os arquivos do Nextcloud.
6. **Histórico** lista cada versão com autor, data e motivo.

O filtro **Que pedem atenção** lista os contratos em vigor que entraram no período
de aviso ou passaram do término.

## Decisões

| Pergunta | Decisão |
|---|---|
| No núcleo ou em um aplicativo opcional? | No núcleo, junto do módulo de faturamento. O contrato só reúne faturas recorrentes, contatos e arquivos que já estão aqui, e usa as mesmas permissões (`invoice.read` e `invoice.manage`) |
| Quem é o dono do contrato quando há um CRM? | O CRM é dono da negociação. O LibreFinance é dono das condições financeiras assinadas e da cobrança. Um CRM deve cadastrar o contrato depois de fechado, sem cobrar por conta própria |
| E os itens recorrentes pendentes em um aditivo? | Mudam só os períodos com emissão a partir da data do aditivo que ainda não têm documento. Rascunhos e documentos emitidos ficam como estão |
| E na suspensão? | A recorrência para. Os períodos com data durante a suspensão não são cobrados quando o contrato é retomado |
| E no encerramento antecipado? | Os períodos abertos são cancelados. Os documentos existentes ficam, e os rascunhos deixam de ser emitidos automaticamente |

## Regras

- Cada mudança cria uma versão completa em `lfi_contract_versions`, que só recebe
  acréscimos.
- Um período é uma linha única `(recorrência, número do período)`. Aditivos alteram
  a mesma recorrência, então repetições e aditivos não cobram um período duas vezes.
- O percentual é aplicado ao preço unitário e aos descontos com aritmética inteira,
  arredondando a metade para longe de zero. O usuário informa o índice e o
  percentual; o LibreFinance não baixa índices nem escolhe o reajuste.
- O LibreFinance nunca renova um contrato. A renovação é um aditivo de término.
- Partes, primeira data e periodicidade não mudam por aditivo: encerre o contrato e
  cadastre outro.
- Uma recorrência vinculada só é suspensa, retomada ou encerrada pelo contrato. As
  recorrências sem contrato continuam como antes.
- Os totais somam os documentos da recorrência vinculada e as alocações deles. Nada
  é copiado para o contrato. "Contratado" vai até o último período já agendado.
- O número é único por gestão e tipo. A pessoa responsável é um texto livre, sem
  efeito nas permissões.

A API está em [API.md](API.md#contratos-608) e as tabelas em [SCHEMA.md](SCHEMA.md).
