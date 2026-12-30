<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Public catalog page

A workspace can show chosen products and services on a public page (#602). The page is
off until a manager turns it on, and no item is published on its own.

## Using it

1. In **Products and services**, open **Public page**.
2. Write the name shown on the page. Choose a contact, a company logo and whether to show
   sale prices. Save.
3. Find the items and publish them one by one. Add an image if you want one.
4. Open the preview. Only managers see it.
5. Turn the page on and copy its link.

Unpublishing an item, making it inactive, turning the page off, or replacing or revoking
the link takes effect on the next request, including for images.

## Decisions

These were chosen for the first version and **need the confirmation of a maintainer**.

| Question | Choice | Reason |
| --- | --- | --- |
| Core or optional app | Core | It reads only the catalog, and a separate app would need access to core tables. It has no effect until a manager turns it on |
| Address | Hard to guess: 32 random letters and digits | A readable address would reveal which organizations use the server, and could be guessed |
| Search engines | Not indexed (`X-Robots-Tag: noindex, nofollow`) | The link is shared by the organization. Indexed content outlives its removal |
| Roles | Managers and owners | Publishing exposes the organization to the public. Operators record daily work |

## What a visitor receives

Name, kind, description, unit and image of each published and active item; the sale price
when the page shows prices and the item has one; and the name, contact and logo chosen
for the page. The default price of an item is not used as a sale price.

`PublicPageRules::item()` names each field, so a new column of the catalog is not published
by accident. The page is HTML made on the server, without the scripts of the app.

## Security review

Reviewed by the author of the change, with the tests below. **A review by another person is
still needed before a release.**

| Risk | Protection | Test |
| --- | --- | --- |
| Reading more than what was published | Visitors only reach `visit()` and `visitImage()`. They take the link, never a workspace or item number | Purchase price, default price, SKU, custom field, other items, other workspaces, workspace name and people are searched for in the page |
| Finding hidden data through the search | The search looks only at the name and the description of published items | Searches for a SKU, a custom field and a hidden item |
| Guessing links | 190 bits of randomness, 60 pages and 300 images per minute for each address, and Nextcloud's protection against brute force | The declaration of the limits. They are turned off in the test server |
| Learning whether a link existed | Unknown, disabled, revoked and archived links run the same code and give the same 404 | All answers are compared |
| A page that stays after a decision | Nothing is cached (`no-store`), and each request reads the current state | Each way of closing the page, for the page and its images |
| Place and person inside a photo | Images are drawn again before they are sent, so their metadata is lost | A PNG with a text block, a JPEG with a comment |
| Script in a name or contact | The template escapes every value. A contact is an e-mail, a phone or an `https` address | HTML in a name, `javascript:` in a contact |
| Going around the administrator | The page needs public links to be allowed for the person who published it, and is closed where links must have a password or an end date | Each setting turned off, and the person disabled |

Known limits:

- Someone who has the link can share it. Replace the link to stop that.
- Copies that a visitor made cannot be removed.
- The page belongs to the last person who saved it. When that account is disabled, or loses
  the right to share links, the page closes until another manager saves it again.
- A workspace in a hosted environment ([ADR-0004](ADR-0004-saas-environments-and-authority.md))
  cannot have a page yet, because the environment can be suspended by rules the page does
  not check.

## Accessibility

The page works without scripts and in one column on a phone. It has a main landmark,
headings, labels on every field, a visible focus and targets of at least 24 pixels. Colours
come from the theme of the server, so their contrast depends on that theme.

## Not included

- **Available or unavailable.** It depends on stock control (#601). The page must then show
  only the two words, never the quantity.
- Cart, orders, payments, customer accounts, reviews and custom domains.
