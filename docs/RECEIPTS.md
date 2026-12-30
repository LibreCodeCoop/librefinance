<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Recibo em impressora térmica

Imprime um recibo **não fiscal** de um pagamento registrado, em papel de 58 mm ou
80 mm, pelo navegador e pelo driver da impressora instalado no computador.

## Na tela

Em **Movimentações**, abra **Ver detalhes** de uma entrada ou saída e escolha
**Imprimir recibo**. A janela mostra o recibo como será impresso. Gestores encontram ali
as **Configurações de recibo desta gestão**: largura do papel, logotipo, mensagem de
encerramento e documento do cliente.

## Regras

- Valor, data, número, contato e forma de pagamento são lidos do lançamento no servidor.
- O recibo sempre diz **NÃO É DOCUMENTO FISCAL**. Um pagamento estornado sai com o aviso
  de que o recibo não é válido.
- A primeira impressão é a original. As seguintes saem como **CÓPIA**. A contagem começa
  quando a janela de impressão abre, porque o navegador não informa se o papel saiu.
- Imprimir grava só a contagem em `lf_receipt_prints`. Nenhum lançamento, documento ou
  saldo muda.
- O documento do cliente não é impresso. A gestão pode mostrar os quatro últimos
  caracteres; o número completo nunca é enviado à tela do recibo.
- Quem vê o pagamento (`ledger.read`) pode imprimir. Só `workspace.configure` muda o
  layout.
- Transferências entre contas próprias e estornos não têm recibo.

## Preparar a impressora

Orientação geral, **ainda não testada em impressoras reais** neste projeto.

| Passo | Windows | Linux |
|---|---|---|
| Driver | Instale o driver do fabricante | Adicione a impressora no CUPS com o driver do fabricante |
| Papel | Nas preferências, escolha a bobina de 58 mm ou 80 mm | Nas opções da fila, escolha a mesma largura |
| Teste | Imprima a página de teste do sistema | Imprima a página de teste do CUPS |

Na janela de impressão do navegador, escolha a impressora térmica, margens **Nenhuma**,
escala **100%** e desligue cabeçalhos e rodapés.

A área impressa é de 48 mm no papel de 58 mm e de 72 mm no de 80 mm. São valores
usuais; se o texto sair cortado, confira a área imprimível no manual da impressora.

## Impressão direta, corte e gaveta

Estudo de 29/12/2026, feito só por leitura.

| Caminho | O que permite | Limite |
|---|---|---|
| Navegador e driver (adotado) | Imprime em qualquer navegador e sistema | Mostra a janela de impressão. Corte e gaveta dependem das opções do driver |
| [WebUSB](https://developer.mozilla.org/en-US/docs/Web/API/WebUSB_API) ou [Web Serial](https://developer.mozilla.org/en-US/docs/Web/API/Web_Serial_API) | Envia comandos direto à impressora | A MDN informa que não são Baseline: faltam em navegadores muito usados. Exigem HTTPS e permissão da pessoa |
| Programa local | Imprime sem janela, corta o papel e abre a gaveta | É mais um programa para instalar, proteger e atualizar em cada computador |

O corte e a gaveta usam comandos próprios da impressora, como `GS V` e `ESC p` na
[referência ESC/POS da Epson](https://download4.epson.biz/sec_pubs/pos/reference_en/escpos/commands.html).
Uma página web não envia esses comandos pelo driver.

**Recomendação:** ficar com o navegador e o driver, e ligar o corte automático no próprio
driver quando ele oferecer. Um programa local só se justifica se lojas reais precisarem
imprimir sem confirmação ou abrir a gaveta pelo LibreFinance.

## Reutilizar o layout

`src/thermalPrint.js` recebe a largura e uma lista de blocos (imagem, título, linha de
rótulo e valor, total, aviso) e não conhece pagamentos. `src/receipt.js` descreve os
blocos do recibo. Outro documento impresso, como a NFC-e em estudo na #619, precisa só
descrever os próprios blocos; o QR code pode entrar como imagem.
