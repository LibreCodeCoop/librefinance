// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

export const LOGO_TYPES = 'image/png,image/jpeg,image/webp'
const MAX_BYTES = 524288

/** Address of the image stored for an account or a contact ('accounts' | 'contacts'); empty without one. */
export function recordLogoUrl(spaceId, kind, record) {
  return record?.logo_version && spaceId
    ? generateUrl('/apps/librefinance/api/spaces/' + Number(spaceId)
      + '/' + kind + '/' + Number(record.id) + '/logo?v=' + Number(record.logo_version))
    : ''
}

/** Whether the server would accept this file (it validates the content again). */
export function acceptedLogoFile(file) {
  return Boolean(file) && LOGO_TYPES.split(',').includes(file.type) && file.size > 0 && file.size <= MAX_BYTES
}

/** Base64 content of an accepted image file. */
export async function readLogoFile(file) {
  const data = await new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result))
    reader.onerror = () => reject(new Error(t('librefinance', 'Failed to read the image.')))
    reader.readAsDataURL(file)
  })
  const match = /^data:image\/(?:png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$/.exec(data)
  if (!match) throw new Error(t('librefinance', 'Invalid format.'))
  return match[1]
}

/** Preview of a file that is not saved yet; browsers read the real type from its bytes. */
export const logoPreviewUrl = base64 => base64 ? 'data:image/png;base64,' + base64 : ''
