<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Signature requests with LibreSign

LibreSign is optional. Without it, files, evidence and everything else work the same, and no signature action is shown.

## Use

1. Link the file to the record: "Files" in the details of an invoice or bill, or "Evidence files" of a movement.
2. Choose "Request signatures" below the file. Give the document a name that the signers will read, choose members of the workspace, or type the e-mails of other people.
3. LibreSign sends the invitations and shows the file to the signers. They sign in LibreSign.
4. The same place shows the status of the request and of each signer.

**Cancel.** Whoever asked can cancel while the document is not fully signed. LibreSign deletes the request with the signatures it already has. The file stays.

**Refused.** LibreSign closes the request and shows who refused. LibreSign does not accept another request for the same file: correct the document, link the new file and ask again.

**Signed.** LibreSign saves the signed file next to the original, with another name. Choose it in Files to keep it in the record. The original stays linked.

**File changed.** Each link keeps the SHA-256 of the file. If the content changes after the request, a warning appears. A changed file cannot start a request: link its current version first.

**After a failure.** Try again. LibreFinance reserves the file before asking, so nobody else can ask at the same time, and an open request that LibreSign already received is used instead of a new one. A reservation without an answer is released to other people after 10 minutes.

## What the status means

The status is the answer of LibreSign at that moment, in its own words. LibreFinance does not store it, and does not check signatures. An image of a signature, or the name of the file, proves nothing. To check a signed file, use the validation page of LibreSign.

A signature never approves, posts or pays anything in LibreFinance.

## Access

The person needs a role that can link files to ask or cancel, and one that can read files to see requests. The file must also be open to that person in Nextcloud Files. LibreSign has its own rules: its administrator decides who may ask for signatures, and only whoever asked and the signers see a request. Other members see only that a request exists.

## API used, and its limits

LibreSign publishes an OCS API, version 1, with an OpenAPI document (`openapi.json` of LibreSign 15.0.13, for Nextcloud 35, read on 2026-12-29). The browser calls it as the person who is signed in. The LibreFinance server never calls LibreSign and keeps only the number of the request.

| Need | In the API | In LibreFinance |
| --- | --- | --- |
| Ask for signatures of a file that is in Nextcloud | Yes | Yes |
| Status of the document and of each signer | Yes, for whoever asked and for signers | Yes |
| Cancel | Yes, by deleting the request | Yes |
| Deadline for one request | No. The administrator sets one validity for all requests | Not offered |
| Status "expired" | No. An expired request still appears as ready to sign | The form says so |
| Number of the signed file in Files | No | The person chooses the file |

An answer that says when a request expires, and the file number of the signed document, would have to come from LibreSign first.
