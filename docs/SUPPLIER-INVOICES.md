<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Invoices from suppliers

LibreFinance reads the XML of a Brazilian NF-e or NFC-e received from a supplier and
prepares the bill (#649). It belongs to the invoicing feature and works only in a
workspace in Brazilian reais.

## Using it

1. In **Invoices**, open **Invoices from suppliers** and import the XML the supplier
   sent.
2. Check the supplier, the buyer, the lines and the installments.
3. Choose the supplier, or register it from the invoice. Adjust the number and the
   due date, and create the draft bill.
4. Review the draft and issue it in **Invoices**. Only then does it become a payable.
5. When the supplier cancels an invoice, import the XML of the cancellation. The
   invoice is flagged, and the screen says which bill to remove or cancel.

## Rules

- **Once.** The access key identifies the invoice. The same key is never imported
  twice in a workspace, even from a changed copy, and has one bill at a time.
- **The original is kept** in the database, byte by byte, with its SHA-256. Anyone who
  can read invoices can download it.
- **A person decides.** Importing creates no bill, payable, contact or entry.
- **The total is the one of the invoice.** An item whose quantity or price does not fit
  a bill (whole units, prices in cents) becomes one unit with its net value. Freight
  and taxes on top come in one line. A discount on the whole invoice gives one line.

## What is accepted

An authorized NF-e (model 55) or NFC-e (model 65) with its authorization (`nfeProc`),
of production, of type output, ordinary or complementary; and a registered
cancellation (`procEventoNFe`). Returns, adjustments, test invoices, files without
authorization and any other document are refused with the reason.

## Security

- A file has at most 2 MB. A DTD or entity is refused, nothing is fetched, and PHP's
  native limits of depth and size stay on.
- The access key, its check digit, the model, the series, the number and the
  authorization must agree.
- **The digital signature is not verified and the tax authority is not consulted.** A
  forged file can look right, so the screen asks a person to check it.
- No certificate is needed or stored.

## Not included

- **CT-e and NFS-e.**
- **Matching items and purchase orders.** Bills have no catalog item yet. Purchase
  orders (#628) can be matched once both changes are in the same version.
- **Automatic retrieval from the tax authority.** It needs a company certificate and
  contact with an external service, so it belongs in an optional app. That app has to
  store the certificate encrypted, never log it, and can hand each XML to the same
  import.
