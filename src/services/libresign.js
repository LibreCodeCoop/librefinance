/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'

// The documented OCS API of LibreSign, version 1, called as the person who is signed in:
// LibreSign decides who may ask for signatures and who sees each request.
const api = path => generateOcsUrl('/apps/libresign/api/v1' + path)
const OPEN = [0, 1, 2]

/** Requests of one file that the person made or has to sign. */
async function requestsOf(fileId) {
  const { data } = await axios.get(api('/file/list'), { params: { nodeIds: [Number(fileId)], details: 1 } })
  return (data?.ocs?.data?.data || []).filter(item => Number(item.nodeId) === Number(fileId))
}

/** The request as LibreSign has it now, or null when it is not there for this person. */
export async function readRequest({ fileId, requestId }) {
  const found = (await requestsOf(fileId)).find(item => Number(item.id) === Number(requestId))
  return found ? {
    status: String(found.statusText), open: OPEN.includes(Number(found.status)), signed: Number(found.status) === 3,
    requestedBy: String(found.requested_by?.userId || ''),
    signers: (found.signers || []).map(signer => ({ id: Number(signer.signRequestId), name: String(signer.displayName || signer.email || ''),
      status: String(signer.statusText), refused: Number(signer.status) === 3, comment: signer.rejection?.commentPrivate ? '' : String(signer.rejection?.comment || '') })),
  } : null
}

/** What to send for one signer: an account of this Nextcloud or an e-mail address. */
export const signer = ({ uid, email }) => ({
  identifyMethods: [{ method: uid ? 'account' : 'email', value: uid || email, requirement: 'required' }],
})

/**
 * Asks for the signatures. A request that the person has open for this file comes from a try whose
 * answer was lost: it is used instead of making another one.
 */
export async function requestSignatures({ fileId, name, signers, self }) {
  const lost = (await requestsOf(fileId)).find(item => OPEN.includes(Number(item.status)) && item.requested_by?.userId === self)
  if (lost) return { requestId: Number(lost.id), found: true }
  const { data } = await axios.post(api('/request-signature'), { file: { nodeId: Number(fileId) }, name, signers, status: 1 })
  return { requestId: Number(data.ocs.data.id), found: false }
}

/** Removes the request from LibreSign. The file stays. */
export const cancelRequest = requestId => axios.delete(api('/sign/file_id/' + Number(requestId)))

/** The reason that LibreSign gave to refuse a request, or an empty text when there was no clear answer. */
export function refusal(error) {
  const status = error?.response?.status
  return status >= 400 && status < 500 ? String(error.response.data?.ocs?.data?.message || '') : ''
}
export const wasRefused = error => error?.response?.status >= 400 && error?.response?.status < 500
