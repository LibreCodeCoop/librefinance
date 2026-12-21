// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

export const LOGO_TYPES = 'image/png,image/jpeg,image/webp'
// The chosen file only has to be reasonable to open: what is sent is the cropped image.
const MAX_SOURCE_BYTES = 20 * 1024 * 1024
// Limits of the cropped image; the server refuses more than 512 KB.
const MAX_BYTES = 524288
export const LOGO_MAX_SIDE = 512

/** Address of the image stored for an account or a contact ('accounts' | 'contacts' | 'companies'); empty without one. */
export function recordLogoUrl(spaceId, kind, record) {
  return record?.logo_version && spaceId
    ? generateUrl('/apps/librefinance/api/spaces/' + Number(spaceId)
      + '/' + kind + '/' + Number(record.id) + '/logo?v=' + Number(record.logo_version))
    : ''
}

/** Whether this file can be opened to be cropped (the server validates the result). */
export function acceptedLogoFile(file) {
  return Boolean(file) && LOGO_TYPES.split(',').includes(file.type) && file.size > 0 && file.size <= MAX_SOURCE_BYTES
}

/**
 * Cropped canvas as an image within the size limit. PNG stays lossless when it fits; other
 * images become WebP, or JPEG over white in browsers that cannot write WebP.
 */
export async function croppedLogoFile(canvas, sourceType) {
  const types = [...(sourceType === 'image/png' ? ['image/png'] : []), 'image/webp', 'image/jpeg']
  for (const type of types) {
    if (type === 'image/jpeg') {
      const context = canvas.getContext('2d')
      context.globalCompositeOperation = 'destination-over'
      context.fillStyle = '#fff'
      context.fillRect(0, 0, canvas.width, canvas.height)
    }
    const blob = await new Promise(resolve => canvas.toBlob(resolve, type, 0.92))
    // A browser without WebP support answers with a PNG, which also serves when it fits.
    if (blob && blob.size <= MAX_BYTES) return blob
  }
  throw new Error(t('librefinance', 'Invalid image.'))
}

/** Base64 content of a cropped image. */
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
