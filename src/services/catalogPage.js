// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { financeApi, financeError } from './api.js'

const api = (spaceId, path = '', method = 'GET', data = undefined) => financeApi('librefinance', spaceId, '/catalog-page' + path, method, data)

export const catalogPage = spaceId => api(spaceId)
export const saveCatalogPage = (spaceId, data) => api(spaceId, '', 'PUT', data)
export const replaceCatalogLink = spaceId => api(spaceId, '/link', 'POST')
export const revokeCatalogLink = spaceId => api(spaceId, '/link', 'DELETE')
export const publishItem = (spaceId, itemId, published) => api(spaceId, '/items/' + itemId, 'PUT', { published })
export const saveItemImage = (spaceId, itemId, imageBase64) => financeApi('librefinance', spaceId, '/items/' + itemId + '/logo', imageBase64 ? 'POST' : 'DELETE', imageBase64 ? { imageBase64 } : undefined)
export const previewUrl = spaceId => generateUrl('/apps/librefinance/spaces/' + Number(spaceId) + '/catalog-preview')

export function catalogPageError(error) {
  return {
    catalog_links_not_allowed: t('librefinance', 'The administrator does not allow this kind of public link.'),
    catalog_link_not_found: t('librefinance', 'This page has no link yet.'),
    catalog_item_inactive: t('librefinance', 'An inactive item cannot be published.'),
    invalid_catalog_title: t('librefinance', 'Write the name of the page in one line, up to 120 characters.'),
    invalid_catalog_contact: t('librefinance', 'Check the contact. A website starts with https://.'),
    company_not_found: t('librefinance', 'This company has no logo.'),
    invalid_item_logo: t('librefinance', 'Invalid image.'),
  }[error?.response?.data?.error] || financeError(error)
}
