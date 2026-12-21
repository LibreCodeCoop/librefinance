<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Meus dados de pagamento (portal)

Cooperados (e outros contatos com acesso ao portal) informam pelo próprio portal a chave Pix ou a conta
bancária em que a cooperativa deve pagá-los, por exemplo a produção do mês. O financeiro confere e confirma
antes de qualquer pagamento. Nada aqui move dinheiro: os pagamentos continuam saindo pelos
[lotes de pagamento](PAYMENT-BATCHES.md), com as aprovações de sempre. API em [API.md](API.md#dados-de-pagamento-do-favorecido).

## Para o cooperado

1. Entre no LibreFinance com a sua conta do Nextcloud. Com acesso de portal, a página inicial é o portal.
2. No quadro **Meus dados de pagamento** aparecem os dados que a cooperativa já tem para você, sempre
   **mascarados** (por exemplo `***.982.247-**` ou `756 ag 0001 cc ****5678-9`), qual deles é usado nos
   pagamentos e se cada um está **Confirmado** ou **Aguardando confirmação do financeiro**.
3. **Adicionar dados de pagamento**: escolha chave Pix (CPF, CNPJ, e-mail, celular ou chave aleatória) ou
   conta bancária (Pix por dados bancários, TED ou transferência no mesmo banco: banco, agência, conta, dígito,
   tipo, nome e CPF/CNPJ do titular). A conta precisa estar **no seu nome**, com o mesmo CPF/CNPJ do seu
   cadastro na cooperativa; uma chave CPF/CNPJ também. Marque **Usar nos pagamentos quando confirmado** para
   passar a receber por ela depois da confirmação.
4. **Usar nos pagamentos** em um dado já confirmado vale na hora; em um dado aguardando confirmação, vale
   quando o financeiro confirmar.
5. **Remover** arquiva um dado que você enviou. Os dados cadastrados pelo financeiro só o financeiro altera.

Depois de enviar, você vê apenas a forma mascarada: o LibreFinance nunca mostra de volta a chave, a conta ou o
CPF/CNPJ completos no portal. Até 5 dados podem aguardar confirmação ao mesmo tempo.

## Para o financeiro

- Quem tem `payees.read` vê a fila **Dados de pagamento aguardando confirmação** em Equipe e personalização > Portal e
  widgets da página inicial, com o contato e os dados completos; e, na ficha do contato (Dados de pagamento), o aviso
  "Enviado pelo cooperado, aguardando confirmação".
- Quem tem `payees.manage` (gerente e dono) **confirma** ou **recusa** (com motivo, que fica só para o
  financeiro; o dado é arquivado). Confira com o cooperado por um canal já conhecido, ou consulte a chave Pix
  no banco quando a conexão oferecer a consulta ("Consultar chave Pix no banco"), antes de confirmar.
- Um dado aguardando confirmação nunca é preferencial e um lote cujo item aponta para ele (`destinationRef`)
  não pode ser submetido (`payee_destination_unconfirmed`). Ao confirmar, ele vira o preferencial se o
  cooperado pediu ou se o contato não tinha outro.
- Corrigir um dado enviado pelo cooperado confirma-o em nome de quem corrigiu.
- Cada envio, pedido de preferência e remoção do cooperado, e cada confirmação e recusa, fica na auditoria
  (`lf_audit`) com a conta e o horário.
- Avisos (notificações do Nextcloud) ainda não são enviados: o aplicativo ainda não tem notificações. Consulte a
  fila de confirmação.

## LGPD

Chave Pix, conta bancária e CPF/CNPJ são dados pessoais do cooperado, tratados para pagar o que a
cooperativa deve a ele. No portal, cada conta vê somente o contato ao qual o financeiro deu acesso e, mesmo
desse contato, só valores mascarados; dentro do espaço, só `payees.read` vê os dados completos. Nada é apagado
(o histórico de pagamentos continua apontando para o destino usado): um dado removido ou recusado é arquivado.
Revogar o acesso de portal encerra a visão do cooperado na hora; excluir a conta do Nextcloud apaga os acessos
de portal dela.
