#!/bin/sh
# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
# Runs once inside the new Nextcloud, as the web server user. Everything that could reach the
# outside or show one visitor to another is turned off. The demo stays closed.
set -eu
cd /var/www/html
occ() { php occ "$@"; }

for app in activity appstore bruteforcesettings circles cloud_federation_api comments contactsinteraction dashboard federation \
  files_downloadlimit files_reminders files_sharing files_trashbin files_versions firstrunwizard nextcloud_announcements \
  notifications oauth2 photos privacy recommendations related_resources sharebymail support survey_client systemtags text \
  twofactor_backupcodes twofactor_nextcloud_notification twofactor_totp updatenotification user_status weather_status \
  webhook_listeners app_api office files_pdfviewer; do
  occ app:disable "$app" >/dev/null 2>&1 || true
done
occ config:system:set appstoreenabled --type boolean --value false
occ config:system:set has_internet_connection --type boolean --value false
occ config:system:set mail_smtpmode --value null
occ config:system:set updatechecker --type boolean --value false
occ config:system:set defaultapp --value librefinance
occ config:system:set skeletondirectory --value ''
occ config:system:set templatedirectory --value ''
occ config:system:set session_lifetime --type integer --value 7200
occ config:system:set remember_login_cookie_lifetime --type integer --value 0
occ config:system:set auth.webauthn.enabled --type boolean --value false
occ config:system:set default_language --value pt_BR
occ config:system:set default_locale --value pt_BR
occ config:system:set default_timezone --value America/Sao_Paulo
occ config:system:set loglevel --type integer --value 2
occ config:app:set core shareapi_enabled --value no
occ config:app:set core shareapi_allow_links --value no
occ config:app:set core shareapi_allow_share_dialog_user_enumeration --value no
occ config:app:set files default_quota --value '20 MB'
occ background:cron
occ app:enable librefinance
occ app:enable librefinance_demo
