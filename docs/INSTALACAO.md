<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Instalar o LibreFinance

Guia curto para quem administra um Nextcloud.

> **Versão de desenvolvimento.** Instale em um servidor de testes, com dados fictícios.

## Antes de começar

- Nextcloud 35 ou 36, com PHP 8.3 a 8.5.
- Acesso ao servidor por linha de comando.
- Uma cópia de segurança do banco de dados e dos arquivos do Nextcloud.

O aplicativo usa o banco de dados do próprio Nextcloud e não precisa de outro serviço.

## Instalar

Ainda não há versão na loja de aplicativos. Por enquanto, a instalação é pelo código. Você
precisa do Git e do Node.js no computador onde vai montar o pacote, não no servidor.

1. Baixe o código e monte o pacote:

       git clone https://github.com/LibreCodeCoop/librefinance.git
       cd librefinance
       npm ci --include=dev
       npm run build
       make appstore

2. Copie `build/artifacts/librefinance.tar.gz` para o servidor e extraia-o em uma pasta de
   aplicativos do Nextcloud, por exemplo `custom_apps`. O resultado é `custom_apps/librefinance`,
   e os arquivos devem pertencer ao usuário do servidor web.
3. Na pasta do Nextcloud, como o usuário do servidor web, ative o aplicativo:

       php occ app:enable librefinance

4. Abra o Nextcloud e escolha **LibreFinance** no menu. Crie um espaço financeiro e cadastre a
   primeira conta.

## Atualizar

1. Faça uma nova cópia de segurança.
2. Troque a pasta `librefinance` pela nova.
3. Rode `php occ upgrade`.

Não desinstale para atualizar. Se você usou os aplicativos antigos de módulos, leia antes
[MODULES.md](MODULES.md).

## Problemas

Veja o registro do Nextcloud em **Configurações de administração → Registro** e
[abra uma questão](https://github.com/LibreCodeCoop/librefinance/issues). As questões são públicas:
retire nomes, valores e senhas antes de enviar.
