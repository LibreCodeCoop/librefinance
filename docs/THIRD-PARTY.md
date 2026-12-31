<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Bibliotecas JavaScript distribuídas

O bundle de produção do LibreFinance é gerado com Vite a partir do código-fonte do projeto, Vue e bibliotecas públicas Nextcloud. Ele não contém qualquer código copiado de softwares financeiros de terceiros.

Dependências declaradas de produção e suas licenças informadas nos manifests locais:

| Pacote | Licença | Observação |
| --- | --- | --- |
| Vue 3 / bibliotecas @vue | MIT | Interface reativa |
| @nextcloud/axios | GPL-3.0-or-later | Cliente HTTP Nextcloud |
| @nextcloud/l10n 3.4.1 | GPL-3.0-or-later | Localização nativa de strings Nextcloud (dependência transitiva já existente) |
| @nextcloud/router | GPL-3.0-or-later | Geração de rotas no Nextcloud |
| @nextcloud/vue 9.14.1 | AGPL-3.0-or-later | Componentes oficiais de navegação, formulários, diálogos e acessibilidade |
| @mdi/js 7.4.47 | Apache-2.0 | Caminhos vetoriais de ícones Material Design via NcIconSvgWrapper |
| vue-advanced-cropper 2.8.9 | MIT | Recorte de imagens de contas, contatos e empresas; traz classnames, debounce e easy-bem (MIT) |
| axios | MIT | Dependência transitiva do cliente HTTP |

Os textos integrais MIT, GPL, AGPL e Apache-2.0 são mantidos em LICENSES/. Os pacotes transitivos devem ser reavaliados a cada alteração do lock de dependências. A existência deste inventário não substitui uma auditoria independente de todas as licenças e avisos dos artefatos gerados.

# PHP libraries in the package

`make appstore` installs `composer.lock` without development tools and puts it in `vendor/`. Only the PDF of customer
documents uses it. Each package keeps its own licence file there.

| Package | Licence | Use |
| --- | --- | --- |
| dompdf/dompdf 3.1.6 | LGPL-2.1 | Lays out the HTML of a document as PDF |
| dompdf/php-font-lib 1.0.2 | LGPL-2.1-or-later | Reads and subsets fonts |
| dompdf/php-svg-lib 1.0.2 | LGPL-3.0-or-later | Dependency of dompdf |
| masterminds/html5 2.15.1 | MIT | Dependency of dompdf |
| sabberworm/php-css-parser 9.5.0 | MIT | Dependency of dompdf |
| DejaVu Sans, regular and bold | Bitstream Vera and Arev licences, public domain changes | Text of the PDF: Latin, Greek and Cyrillic |

The package leaves out the other fonts of dompdf. The library runs without network access, PHP or scripts in the
document (`lib/Domain/Documents/PdfRenderer.php`).

See [Localization](LOCALIZATION.md) for the native translation workflow.

## Optional WebDAV dependency security maintenance

The optional Nextcloud Files dependency uses WebDAV 5.11.0. The npm override
scopes minimatch 11.0.10 to WebDAV because its upstream range still resolves
the vulnerable 9.x series. This patched release also addresses the later
matcher advisories GHSA-cf2h-pxjq-68xw, GHSA-c859-jr93-m5j4 and
GHSA-3924-r96c-gp9w. The matcher and its nonrecursive glob dependency
use BlueOak-1.0.0; brace-expansion and balanced-match use MIT. The optional
dependency is exercised under Node 24 (including actual WebDAV path and
filename filtering); the production bundles are checked under Node 22 and
24. Remove or revise the override
when a compatible upstream WebDAV release includes a patched matcher.
