# SPEC: Performant Serial Numbers

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-serial-numbers` (free on WordPress.org when checked 2026-12-25; recheck before submission). Display name on WordPress.org: **Performant Serial Numbers for WooCommerce** (NAMING rule 4) |
| Status | draft |
| Category | store-operations |
| Last updated | 2026-12-28 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce: the current release and the one before it (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-serial-numbers.md` (figures of 2026-12-25) |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfserial_` (options, hooks, table, transients); REST `performant-serial/v1`; namespace `Performant\SerialNumbers`; no CLI in v0.1 |

## 1. One-liner

Record the serial number of every unit you ship against its WooCommerce order line, then find any serial in seconds. Nothing leaves your site.

(139 characters.)

## 2. The problem and who has it

A store that sells physical goods with serial numbers (tools, electronics, machines, building products) has to answer, months later, "which order did serial 12345 ship on, and to whom?" for a warranty claim, a theft report or a recall. Today the serials sit in a spreadsheet, on paper packing lists, or in an order note nobody can search. Entering them is slow too: one pallet can carry 200 units.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Warehouse or packing staff (shop manager) | Record the serials of the units packed on an order line | Scans or pastes 200 serials in one go, sees "200 of 200 entered", duplicates are refused with the reason |
| Support or warranty staff | Find the order a serial shipped on | Types the serial (or its start), sees the order, product, date and status |
| Site owner | Keep the record correct through refunds, cancellations and deleted orders | Nothing is lost; returned units are marked, not deleted |
| Site owner's privacy contact | Answer a data request | WordPress's own Export and Erase Personal Data tools cover the plugin |

## 3. Evidence: the pains we fix

Every serial-number plugin found on WordPress.org manages **digital licence keys** emailed on purchase (§4); none records the serial of a physical unit shipped against an order line. So there are no low-star reviews about this job to quote, and we say so rather than invent quotes. Each pain below is a failure mode of the job, from the research's build notes.

| # | Pain | Source | Our answer |
| --- | --- | --- | --- |
| P1 | Typing hundreds of serials one by one into an order takes too long and goes wrong | research, "Entry is the hard part" | Paste a list or import a CSV per line, scanner-friendly, with an "n of m entered" count (F1, F2) |
| P2 | The order screen becomes slow when an order holds hundreds of serials | research, "Entry is the hard part" | Serials live in their own table, not order item meta; the order screen loads counts only (F1, §10) |
| P3 | The same serial is recorded on two orders and nobody notices | research, "Uniqueness" | A serial is unique per product among shipped units; a duplicate is refused naming the other order (F3) |
| P4 | A refund or cancellation wipes out the record of what shipped | research, "Editing after shipping" | Refunded and cancelled lines mark serials `returned`; nothing is deleted by an order change (F4) |
| P5 | Nobody can find which order a serial shipped on | research, "Search" | Search by exact serial or by its start, by index (F5) |
| P6 | Serial and order data has no way to be exported or erased on request | research, "Privacy"; STANDARDS §5.4 | Exporter and eraser; erasing keeps the serial and product and drops the order link (F7) |

## 4. Competitors and our angle

Public facts only. Figures are from the WordPress.org API read 2026-12-25 (research file).

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [License Manager for WooCommerce](https://wordpress.org/plugins/license-manager-for-woocommerce/) | 5,000+ | 2026-12-21 | 92% (147 ratings) | Generates or stores licence keys and delivers them on purchase | Built for digital keys; does not record a shipped unit's serial against an order line |
| [Serial Numbers – Ultimate License Manager](https://wordpress.org/plugins/wc-serial-numbers/) | 1,000+ | 2026-12-14 | 94% (78 ratings) | Pre-loaded or generated keys assigned to orders and sent to the customer | The same: licence delivery, not a shipping record |
| [Serial Codes Generator and Validator](https://wordpress.org/plugins/serial-codes-generator-and-validator/) | 700+ | 2026-12-23 | 92% (13 ratings) | Generates codes and checks them | Checks codes; no order-line record |
| [Key Manager](https://wordpress.org/plugins/wc-key-manager/) | 200+ | 2026-12-13 | 100% (3 ratings) | Licence keys for WooCommerce | Digital keys |
| [Felix Serial Number Warranty and License](https://wordpress.org/plugins/felix-serial-number-warranty-license/) | 10+ | 2026-11-20 | 100% (1 rating) | Mentions warranty and serials | Very small; its job is licences and warranty, not a shipping record |
| [WP Inventory Manager](https://wordpress.org/plugins/wp-inventory-manager/) | 1,000+ | 2026-12-24 | 92% (32 ratings) | An inventory list | Not tied to WooCommerce order lines |

**Our angle in one sentence:** the maker's own record of which physical unit went on which order line, fast to enter at packing time and searchable later, with no emails and no outside service.

**Parity with the closest competitor's free version.** The closest by name and reach is Serial Numbers – Ultimate License Manager. Its job (deliver a key to the buyer) is a different one; the rows below are what the research recorded of its free version on 2026-12-25 and our answer for each. The page was not re-read for this spec (§15.4).

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Keys attached to WooCommerce orders | v0.1: serials attached to order lines | F1 |
| Keys pre-loaded in bulk | v0.1: paste or CSV import per order line | F1, F2 |
| Keys generated automatically | not doing (a physical serial comes from the unit, not from us) | §7 |
| Keys sent to the customer by email and shown in their account | not doing (§6.1) | §6 |
| Search and list of keys in the admin | v0.1: search by exact serial and begins-with | F5 |
| Key validation for software through an API | not doing (no public route; §6.4) | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | serial numbers |
| Tags (up to 5) | serial numbers, serial number tracking, woocommerce, order, warranty |
| Other phrases for the readme | record serial numbers on orders, track shipped serial numbers, serial number lookup, scan serial numbers, import serial numbers CSV |

How these were chosen: the research's competitor names and the job's own words; no search volumes were measured.

## 6. Must never

On top of STANDARDS.md §1. Each is tested (§12).

1. **Email or show a serial to a customer.** No email of ours, nothing added to WooCommerce's emails, the order-received page, My Account or the Store API. (Test: every WooCommerce email and those pages are rendered for an order with serials, and no serial appears; no `wp_mail` call of ours exists.)
2. **Call any outside service.** (Test: the outbound-request logger sees nothing during every flow.)
3. **Query WooCommerce's order tables directly.** Orders and order items are read only through WooCommerce's functions (`wc_get_order`, `wc_get_orders`, `WC_Order_Item`), with HPOS on and off. Our own table is queried directly. (Test: a static check that no SQL of ours names an order table, plus every flow run with HPOS on and off.)
4. **Add a public route or front-end code.** Every REST route needs a logged-in user with the capability in §9. (Test: each route returns 401 or 403 when logged out.)
5. **Delete a serial because an order changed.** Refunds, cancellations, status changes and deleted orders mark or unlink; rows go only by the owner's delete, the eraser's unlink rule (F7) or uninstall. (Test: each order change in F4 and F6 leaves the row count unchanged.)
6. **Store serials in order item meta or post meta.** (Test: after entering 200 serials, the order item has no meta key of ours.)
7. **Require Performant Warranty Registration**, or break when it is absent. The link is one filter (F8).

## 7. Scope

All of it free.

| Capability | In v0.1 |
| --- | --- |
| A "Serial numbers" box on the order edit screen (HPOS and legacy screens) with an "n of m entered" count per line | Yes |
| Paste a list (one per line; a scanner's Enter starts a new line) per order line | Yes |
| CSV import per order line (first column; a header row is skipped) | Yes |
| Uniqueness per product among shipped units, compared by the serial key; refusal names the other order | Yes |
| Remove a serial entered by mistake | Yes |
| Mark a serial `returned`, by hand or when the line is refunded or the order cancelled or refunded | Yes |
| Search screen: exact key and begins-with, filter by status | Yes |
| `perfserial_lookup` filter for other plugins (Warranty Registration) | Yes |
| Personal-data exporter and eraser, suggested privacy text | Yes |
| Status header on our screen | Yes |

**Not doing (v1), and why:**
- Emailing or showing serials to customers: §6.1; this is not licence delivery.
- Generating serials, licence keys, activation APIs: a different job (§4).
- Printing serials on packing slips or invoices: not doing. The slip goes to the customer, which is §6.1.
- Entry outside the order screen (a packing app, a phone camera): not doing yet; a new surface with no research pain behind it. Revisit after the first users' feedback (ROADMAP Next).
- Export of serials to CSV, recall by range, import of a supplier's file for many orders at once: **v0.3**, free, in that order (F10, F11, F12). Not built in v0.1.
- Serials on orders created by other plugins' order types (subscriptions renewals, etc.): only `shop_order` in v0.1.
- Stock or inventory tracking per serial: a different job.

## 8. User flows and acceptance criteria

Code lives in namespace `Performant\SerialNumbers` under `src/`; the admin script under `assets/`.

**Definitions used below.**
- **Serial:** text the user enters, trimmed, 1 to 80 characters, no control characters. Stored as typed (after trimming).
- **Serial key:** the serial trimmed, upper-cased (`mb_strtoupper`), with every space (any Unicode white space, including U+00A0, U+2007, U+202F and U+3000) and dash (hyphen-minus U+002D, U+2010 to U+2015, and the minus sign U+2212) removed. The minus sign is in the rule because keyboards, spreadsheets and label printers put it where a dash was meant, so `AB−1234` and `AB-1234` are the same unit. This is the comparison rule of Performant Warranty Registration's F3, which must strip the same characters. A serial whose key is empty is refused.
- **Tracked line:** an order line item of type `line_item` whose product exists and is not virtual. A filter `perfserial_tracked_product( bool $tracked, WC_Product $product )` can change this. A line whose product was deleted keeps any serials already entered and shows them, but accepts no new ones.
- **m (the count to enter):** the line's quantity minus the quantity refunded on it (`$order->get_qty_refunded_for_item()`), never below 0.
- **Product id:** the product id of the line, or the variation id when there is one. Uniqueness is per that id.
- **Status:** `shipped` (the default when entered) or `returned`.

**F1 Enter serials on an order line (paste).** Components: `Order\SerialsBox`, `Order\EntryPanel`, `Entry\Parser`, `Rest\SerialsController`, `Serial\Repository`.
The box lists each tracked line: product name, SKU, "n of m entered" and an **Enter serials** button. It shows counts only; the serials of a line load when its panel opens. The panel has one textarea (one serial per line; a hand scanner that ends each scan with Enter fills it a line at a time and the focus stays in the textarea), a **Save** button and the line's serials already entered (25 per page, with Remove and Mark returned).
- [ ] Given an order with a tracked line of quantity 20 and none entered, when the order screen opens, then the box shows "0 of 20 entered" and no serial is loaded.
- [ ] Given that line, when the user pastes 20 distinct serials and saves, then 20 rows are stored with status `shipped`, linked to the order id and order item id, and the count reads "20 of 20 entered" without reloading the page.
- [ ] Given blank lines and spaces around serials in the paste, when saved, then blank lines are ignored and each serial is trimmed.
- [ ] Given the same serial key twice in one paste, when saved, then the first is stored and the second is listed as "repeated in this list".
- [ ] Given 18 of 20 already entered, when 5 more are pasted, then the first 2 are stored and 3 are listed as "more than the line's quantity (20)"; nothing else is refused for that reason.
- [ ] Given some serials in a paste are refused (empty key, too long, duplicate, over quantity), when saved, then the valid ones are stored, the refused ones stay in the textarea, and each refused one shows its reason.
- [ ] Given a paste of 200 serials, when saved, then the browser sends them in requests of at most 500 serials and the save finishes within the budget of §10.
- [ ] Given a serial `<img src=x onerror=alert(1)>` or `' OR 1=1 --`, when saved and shown, then it is stored as text and shown escaped.
- [ ] Given a user without `edit_shop_orders` (an editor or a customer), when they call the save route, then the answer is 403 and nothing is stored; a missing or wrong REST nonce is refused.
- [ ] Given a line that is not tracked (a virtual product, a fee, shipping), when the order screen opens, then it is not listed.
- [ ] Given an order with no tracked lines, when the order screen opens, then the box says "No lines on this order need serial numbers."
- [ ] Given an order not yet saved (a new order being created by hand), when the box shows, then it says to save the order first and offers no entry.
- Edge cases: right-to-left and non-Latin serials stored and compared by the key rule; a line quantity of 0 after a full refund ("0 of 0", entry refused as over quantity); two staff saving the same line at once (the database unique index decides; the second sees the duplicate reason).

**F2 Import serials from a CSV file for one order line.** Components: `Order\EntryPanel`, `Entry\Parser`, `Rest\SerialsController`.
The panel has a **Import CSV** file field next to the textarea. The file is read in the browser and its first column is put into the textarea; the user reviews it and saves as in F1. The file is never uploaded to the server or stored.
- [ ] Given a CSV whose first column holds 50 serials and a header row named `serial` (any case), when imported, then the textarea holds the 50 serials and not the header.
- [ ] Given a CSV with no header, when imported, then every row's first column is used.
- [ ] Given a file of more than 5,000 rows or more than 1 MB, or not text, when imported, then nothing is put in the textarea and a message says the limit.
- [ ] Given a file with no serials (empty, header only, or empty first cells), when imported, then the textarea keeps what was typed in it and a message says no serial numbers were found.
- [ ] Given quoted cells, a UTF-8 byte-order mark, semicolon separators or Windows line endings, when imported, then serials come out clean.
- [ ] Given a cell starting with `=`, when imported and saved, then it is stored as text (it never runs anywhere; serials are never exported to a spreadsheet in v0.1; F10 adds export in v0.3 with a formula guard).

**F3 Uniqueness.** Components: `Serial\Key`, `Serial\Repository`, `Serial\Table`.
A serial key may be `shipped` at most once per product id. A `returned` row does not count, so a returned unit can ship again on a new line; its old row stays as history. The database enforces this with a unique index on (`product_id`, `active_key`), where `active_key` holds the key while the row is `shipped` and is `NULL` when `returned`.
- [ ] Given `ab-123 4` shipped for product 10 on order #100, when `AB1234` is entered for product 10 on order #200, then it is refused with "Already shipped on order #100" and a link to that order.
- [ ] Given `AB1234` shipped for product 10, when `AB1234` is entered for product 11, then it is stored.
- [ ] Given `AB1234` for product 10 is `returned`, when it is entered on a new line for product 10, then it is stored as `shipped`, and a search for it shows both rows.
- [ ] Given the other row's order link was removed (F6, F7), when the duplicate is refused, then the message says "Already shipped (order no longer linked)".
- [ ] Given the other row is on the same line, when entered again, then it is refused as "already on this line".
- [ ] Given a returned row, when the user sets it back to `shipped` while another `shipped` row has its key, then the change is refused naming the other order.

**F4 Returns, refunds and cancellations.** Components: `Order\ReturnsWatcher`, `Serial\Repository`, `Order\EntryPanel`.
- [ ] Given an order with serials, when its status becomes `cancelled` or `refunded`, then every row of that order becomes `returned` with the time stored, and none is deleted.
- [ ] Given a line of quantity 3 with 3 serials, when a refund of 1 unit of that line is made, then no serial changes by itself; the line's count reads "3 of 2 entered: 1 unit refunded, mark which serial came back" until the user marks one serial `returned`.
- [ ] Given a line fully refunded, when the refund is made, then every serial on that line becomes `returned`.
- [ ] Given a `returned` row, when the user sets it to `shipped` again, then it changes if F3 allows and the status time is updated.
- [ ] Given a cancelled order that is set back to `processing`, when that happens, then rows stay `returned` (the user re-marks them by hand), and the box says so.
- [ ] Given a user removes a serial with **Remove** (a typing mistake, not a return), when the confirmation ("Remove this serial? Use Mark returned for a unit that came back.") is accepted, then that row is deleted and the count drops by one. Without the confirmation nothing is deleted.

**F5 Search.** Components: `Admin\SearchScreen`, `Serial\Repository`.
One submenu: WooCommerce → Serial Numbers. Capability `edit_shop_orders`.
- [ ] Given a search term, when the user searches, then its key is computed and rows match where `serial_key` equals it or begins with it, using the index (§10); begins-with needs at least 3 characters of key, otherwise only exact matches are shown and the screen says so.
- [ ] Given matches, when the results show, then each row has serial (as typed), product name (or "deleted product #id"), order number linked to the order screen (or "not linked"), order date, status and status date; 25 per page, exact matches first, then by serial key.
- [ ] Given a status filter, when applied, then only rows of that status show.
- [ ] Given no rows in the table at all, when the screen opens, then it shows the empty state: "No serial numbers yet. Open an order and use the Serial numbers box." with a link to the orders screen.
- [ ] Given no match, when searched, then it says "No serial matches" and repeats the key it searched for.
- [ ] Given a user without `edit_shop_orders`, when they open the screen, then it is refused (403) and the menu item is not shown.
- [ ] Given a term of `%` or `_`, when searched, then they are matched as literal characters (escaped with `$wpdb->esc_like`).

**F6 Deleted orders, items and products.** Components: `Order\DeletionWatcher`.
- [ ] Given an order with serials, when WooCommerce deletes the order (trash emptied, or HPOS delete), then its rows keep serial, key, product id and status, and lose order id and order item id; the row count is unchanged.
- [ ] Given an order line with serials, when the line is removed from the order, then those rows lose their order item id and order id the same way.
- [ ] Given an order moved to the trash (not deleted), when that happens, then nothing changes; restoring it shows the serials again.
- [ ] Given a product deleted, when its serials are searched, then they show "deleted product #id" and stay searchable.

**F10 Export serials to CSV (v0.3, not in v0.1).** Components: `Admin\CsvExport`, `Serial\Repository`.
A **Download CSV** button on the search screen (F5) exports the rows of the current search and status filter, all pages. Same capability and nonce as the screen.
- [ ] Given a search and filter, when the user clicks Download CSV, then the file has a header row and one row per match with columns serial, product, SKU, order number, order date, status, status date; the order of F5.
- [ ] Given a cell whose first character is `=`, `+`, `-` or `@` (also after a tab or carriage return), when exported, then it is prefixed with `'` so a spreadsheet does not run it.
- [ ] Given 50,000 matching rows, when exported, then the file is streamed in batches of at most 1,000 rows by the index, memory stays flat, and no file is kept on the server.
- [ ] Given a user without `edit_shop_orders`, or a bad nonce, then the download is refused (403).
- [ ] Given a deleted product or an unlinked row, then the cells read "deleted product #id" and empty, as on screen.
- [ ] Given the export, then no customer name, email or address is in it, and nothing is sent off the site.

**F11 Recall by range (v0.3, not in v0.1).** Components: `Admin\SearchScreen`, `Serial\Repository`.
The search screen gains a **Range** mode: a product and two serials, **from** and **to**. It lists every row of that product whose `serial_key` is between the two keys, so a batch recall finds every order. Uses the (`serial_key`, `product_id`) index (§10).
- [ ] Given a product with serials `A100` to `A199` on 30 orders, when the user searches from `A120` to `A140`, then every row whose key is between the two keys (inclusive) shows, with its order, 25 per page.
- [ ] Given `from` after `to`, when searched, then the screen says so and runs no query.
- [ ] Given a missing product or either end empty, then it asks for them and runs no query.
- [ ] Given a range, when the results show, then F10 can download the same rows.
- [ ] Given keys compared as text, then the screen says the range is alphabetical by key (`A9` sorts after `A100`), so the user can pick the ends.
- [ ] `EXPLAIN` of the range query uses the index.

**F12 Import a supplier's file for many orders (v0.3, not in v0.1).** Components: `Admin\ImportScreen`, `Entry\Parser`, `Rest\SerialsController`.
A screen under WooCommerce → Serial Numbers reads a CSV with columns order number, SKU, serial in the browser (never uploaded), shows a preview with a verdict per row, and saves the accepted rows through the F1 route in chunks of at most 500.
- [ ] Given a file with a header row and 300 rows over 40 orders, when read, then the preview lists each row as ready or refused with its reason.
- [ ] Given an order number that does not exist, or a SKU that is not a tracked line of that order, then the row is refused with that reason.
- [ ] Given a serial that is a duplicate (F3), over the line's quantity, empty or too long, then the same refusal and wording as F1 apply; the other rows are still saved.
- [ ] Given a cell starting with `=`, `+`, `-` or `@`, then it is stored as text.
- [ ] Given the file is saved, then nothing is stored on the server but the serial rows, and the refused rows can be copied back out.
- [ ] Given a user without `edit_shop_orders`, then the screen and routes are refused.

**F7 Privacy: export, erase, policy text.** Components: `Privacy\Exporter`, `Privacy\Eraser` (through CORE C13).
A serial joined to an order is personal data through the order's customer. The tools find the person's orders through `wc_get_orders( [ 'billing_email' => $email ] )` and, for a registered customer, by customer id, 20 orders per page.
- [ ] Given orders for `a@example.com` with serials, when an administrator runs Export Personal Data for that address, then the file has a "Serial numbers" group listing, per row, the serial, product name, order number and status.
- [ ] Given the same address, when they run Erase Personal Data, then each of those rows loses its order id and order item id and keeps serial, key, product id and status; the message says how many serials were unlinked and that the serials themselves were kept.
- [ ] Given no orders or no serials for the address, when either tool runs, then it reports nothing found and no error.
- [ ] Given more than 20 matching orders, when either tool runs, then it pages and finishes.
- [ ] Given the Privacy Policy guide page, when it loads, then it suggests text saying the plugin stores serial numbers of the units shipped on each order, that they stay on the site, and that erasing a customer keeps the serial and product but removes the link to their order.

**F8 Lookup for other plugins (`perfserial_lookup`).** Components: `Lookup\Filter`, `Serial\Repository`.
Another plugin calls `apply_filters( 'perfserial_lookup', null, string $serial, int $product_id = 0 )`. When this plugin is active, the filter returns an array (possibly empty) of matches, exact key only, newest first, at most 20: each `[ 'serial' => string, 'product_id' => int, 'order_id' => int|null, 'order_date' => string|null (ISO 8601, site timezone), 'status' => 'shipped'|'returned' ]`. When it is not active, the caller gets `null` and knows the plugin is missing. The result never holds a customer's name, email or address.
- [ ] Given a shipped row for `AB1234`, when `apply_filters( 'perfserial_lookup', null, 'ab-12 34' )` runs, then it returns one match with that order id and date.
- [ ] Given `$product_id` 11 and the only row for product 10, when the filter runs, then it returns an empty array.
- [ ] Given an unknown serial, when the filter runs, then it returns an empty array, not `null`.
- [ ] Given a caller passes a non-string or an empty serial, when the filter runs, then it returns an empty array and no warning.
- [ ] Given the plugin is deactivated, when the filter runs, then `null` comes back (nothing of ours is hooked).
- Performant Warranty Registration's side (showing "shipped on order #n" to the owner only) is that plugin's change, not this one.

**F9 Status header.** Components: `Status\Header`, `Serial\Table`. Our screen opens with a status header (green, amber, red) from CORE C3.
- [ ] Given WooCommerce is not active, when the plugin is active, then Tools → Serial Numbers shows red "WooCommerce is needed" (the WooCommerce screen does not exist then) and no order hooks are added; nothing fatal.
- [ ] Given the table is missing or the wrong version, when the screen opens, then it is red with the cause and a **Repair** action that runs the migration.
- [ ] Given the table holds the row cap (1,000,000 by default, `perfserial_row_cap` filter), when a save is tried, then it is refused with that reason and the screen is amber.
- [ ] Given completed orders in the last 30 days with tracked lines short of serials, when the screen opens, then it is amber and shows how many such lines and orders (a bounded count over at most 500 recent orders through `wc_get_orders`), with a link to the first.
- [ ] Given a healthy install, when the screen opens, then it is green and shows serials in total, shipped, returned, and entered this month.

## 9. Design

- **Components** (18 in v0.1, 20 with v0.3's; one job each; CORE C1–C14 excluded):
  1. `Serial\Table`: schema, creation and repair through C12.
  2. `Serial\Repository`: insert in batches, find by line, count by order, search, status change, unlink, delete; all SQL prepared, only our table. `Serial\Finder` (its helper) holds the reads.
  3. `Serial\Key`: the serial-key rule and the serial's own validation.
  4. `Entry\Parser`: splits a paste into serials, drops blanks, flags repeats within the list (PHP; the same rule is in the script for the CSV read).
  5. `Order\SerialsBox`: the box on the order edit screen (HPOS and legacy), counts per line.
  6. `Order\EntryPanel`: the admin script and its markup: textarea, scanner focus, CSV read in the browser, chunked save, refused list, the line's serial list.
  7. `Rest\SerialsController`: the routes below. `Rest\Refusals` (its helper) words each refusal, builds the shared 401/403, 404 and status-change errors, and links the other order.
  8. `Order\LineResolver`: which lines are tracked, m per line, product id per line; through WooCommerce's functions only.
  9. `Order\ReturnsWatcher`: order status changes and refunds (F4).
  10. `Order\DeletionWatcher`: deleted orders and removed lines (F6).
  11. `Admin\SearchScreen`: WooCommerce → Serial Numbers, search, filter, empty state, keep-data switch. `Admin\ResultsTable` (its helper, a `WP_List_Table`) prints the results. `Admin\RangeForm` (its helper) is the Range mode: switch, form, messages, results (F11).
  12. `Lookup\Filter`: `perfserial_lookup`.
  13. `Privacy\Exporter`: export by email.
  14. `Privacy\Eraser`: unlink by email, and the policy text.
  15. `Status\Header`: the checks of F9.
  16. `Compat\WooCommerce`: HPOS and block-checkout compatibility declarations, and the "WooCommerce missing" guard.
  17. `Status\Diagnostics`: the Copy diagnostics text (versions, counts, settings, detected problems; never a serial, order, person, full URL or another plugin's option) and `assets/js/diagnostics.js` (the copy button).
  18. `Status\SiteHealth`: the Site Health → Info section and the table test (`perfserial_table`), on WordPress's own screen.
  19. `Admin\CsvExport` (v0.3): streams the F10 download.
  20. `Admin\ImportScreen` (v0.3): the F12 screen and its browser-side CSV read.
- **Data.** One custom table `{prefix}perfserial_serials`:
  `id` bigint unsigned auto-increment primary key; `serial` varchar(80); `serial_key` varchar(80); `active_key` varchar(80) NULL; `product_id` bigint unsigned; `order_id` bigint unsigned NULL; `order_item_id` bigint unsigned NULL; `status` varchar(20); `created_gmt` datetime; `status_gmt` datetime.
  Indexes: unique (`product_id`, `active_key`) (uniqueness, F3); (`serial_key`, `product_id`) (exact and begins-with search, lookup); (`order_id`, `order_item_id`) (the order screen counts and the line list); (`status`, `serial_key`) (the status filter). Row cap 1,000,000 (filter). No user id, no IP, no customer name or email: the only link to a person is `order_id`.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Serials | the custom table | none | Yes, unless "keep data" is ticked |
| "Keep data on uninstall" | option `perfserial_keep_data`, autoload off | off | Yes |
| Table version | option `perfserial_db_version`, autoload off | | Yes |
| The F9 "lines short of serials" count | transient `perfserial_short_lines`, 1 hour, cleared on any save | | Yes |

No settings screen in v0.1; the only choice is "keep data on uninstall", on our screen.

- **Hooks and REST.** All routes need a logged-in user with `edit_shop_orders` and the REST nonce; errors use C4's shape.
  - `GET /performant-serial/v1/items/{item_id}/serials?page=n`: the line's serials, 25 per page, with the line's n and m.
  - `POST /performant-serial/v1/items/{item_id}/serials` body `{ "serials": [string, ...] }` (at most 500): stores what it can; returns `{ "stored": [...], "refused": [ { "serial", "reason", "order_id"? } ], "entered": n, "expected": m }`.
  - `POST /performant-serial/v1/import/lines` body `{ "rows": [ { "order", "sku" } ] }` (1 to 500): reads only; returns `{ "lines": [ { "order", "sku", "item_id", "order_id", "entered", "expected", "reason"?, "message"? } ] }` in request order; reasons `no_order`, `no_line`, `many_lines` (F12). `Rest\ImportLines` holds the lookup.
  - `PATCH /performant-serial/v1/serials/{id}` body `{ "status": "shipped"|"returned" }`.
  - `DELETE /performant-serial/v1/serials/{id}`: Remove (F4).
  The `item_id` must belong to an order the user can edit (checked through `wc_get_order_id_by_order_item_id()` and `current_user_can( 'edit_shop_order', $order_id )`).
  Actions: `perfserial_stored( array $ids, int $order_item_id )`, `perfserial_status_changed( int $id, string $status )`. Filters: `perfserial_lookup` (F8), `perfserial_tracked_product`, `perfserial_row_cap`. Public API (STANDARDS N7).
  WooCommerce hooks used: `add_meta_boxes` (with `wc_get_page_screen_id( 'shop-order' )`), `woocommerce_order_status_cancelled`, `woocommerce_order_status_refunded`, `woocommerce_order_refunded`, `woocommerce_before_delete_order`, `woocommerce_delete_order_item`, `before_delete_post` for the legacy store (the developer confirms the set; §15.2).
- **Headless (DECISIONS row 133):** not applicable; the plugin has no storefront feature and adds nothing to the front end or the Store API (§6.1).
- **Admin UI.** The box on the order edit screen, and one submenu WooCommerce → Serial Numbers (STANDARDS N2) with the status header, the search and the "keep data" switch. Empty, loading and error states from C3: the panel shows a spinner while saving, and a failed request keeps the textarea's content and shows the error. No notice outside our screen and the order screen, no dashboard widget.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Serial/*` | F1, F3, F4, F5, F6, F8 | shop_manager, administrator |
| `src/Entry/Parser` | F1, F2 | shop_manager |
| `src/Order/SerialsBox`, `assets/` (EntryPanel) | F1, F2, F4 | shop_manager, administrator, editor (must be refused) |
| `src/Order/LineResolver` | F1, F4, F9 | shop_manager |
| `src/Order/ReturnsWatcher` | F4 | shop_manager |
| `src/Order/DeletionWatcher` | F6 | administrator |
| `src/Rest/SerialsController` | F1, F3, F4 | shop_manager, editor and logged-out (must be refused) |
| `src/Admin/SearchScreen` | F5 | shop_manager, editor (must be refused) |
| `src/Admin/CsvExport` (v0.3) | F10, F11 | shop_manager, editor (must be refused) |
| `src/Admin/ImportScreen` (v0.3) | F12 | shop_manager, editor (must be refused) |
| `src/Lookup/Filter` | F8 | administrator (through Warranty Registration's screen, or a test) |
| `src/Privacy/*` | F7 | administrator |
| `src/Status/Header`, `src/Compat/WooCommerce` | F9 | administrator |
| `src/Status/Diagnostics`, `src/Status/SiteHealth` | F9 | administrator |

## 10. Performance budget

Ceilings are starting points. The developer confirms them on the first measurement; a change to a number is a SPEC change (§15.1).

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Order edit screen, order with 200 serials on one line | +2 queries at most (one grouped count by `order_id`; one for the box's state), no serial rows loaded, no order item meta of ours; same with 0 serials; our script loads only on the order edit screen | query count on the large fixture |
| Saving 200 serials on one line (the product's job) | one request; ≤ 6 queries (one select of existing keys for the product with `IN`, one multi-row insert, counts); ≤ 500 ms of our code | a test on that request |
| Search on 1,000,000 rows | ≤ 3 queries, each using an index (`EXPLAIN` shows no full scan), ≤ 200 ms | the large fixture, nightly for time |
| An order cancelled or refunded with 200 serials | one `UPDATE` by `order_id` | query count in a test |
| `perfserial_lookup` | one indexed query | query count in a test |
| Background work | none; no scheduled event | a test |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors (WordPress 6.8, PHP 8.0) and matrix; WooCommerce current and previous release.
- Runs alongside: the conflict set; WooCommerce PDF invoice and packing-slip plugins (independent; we add nothing to their output); Performant Warranty Registration (F8); Performant Order Tracking and Made to Order (independent).
- HPOS: declared compatible; every flow tested with HPOS on, off, and with sync on. Block checkout: declared compatible (we add nothing to checkout).
- Multisite: supported. Each site has its own table, created on activation and by `wp_initialize_site`, removed by `wp_uninitialize_site` and uninstall.
- Block editor, classic editor, shortcodes, widgets: none (admin only).

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F1 | PHPUnit `ParserTest`, `SerialsControllerTest`; Playwright `entry.spec` | every F1 criterion; 200 pasted, count updates, refused list shown |
| P1, F2 | Playwright `csv-import.spec`; JS unit test for the CSV read | header, no header, limits, BOM, separators |
| P2 | PHPUnit `OrderScreenQueriesTest` | query count with 0 and 200 serials within §10; no order item meta of ours |
| P3, F3 | PHPUnit `KeyTest`, `UniquenessTest` | key rule cases; refusal names the order; returned may reship; the unique index rejects a concurrent duplicate |
| P4, F4 | PHPUnit `ReturnsTest` | cancel, refund full and partial, status back; row count unchanged |
| P5, F5 | PHPUnit `RepositorySearchTest`; Playwright `search.spec` | exact, begins-with, 3-character rule, `%` literal, `EXPLAIN` uses an index |
| P6, F7 | PHPUnit `PrivacyTest` | export group, unlink keeps serial, paging, empty case, policy text |
| F10 (v0.3) | PHPUnit `CsvExportTest` | columns, formula prefix, streaming in batches, 403, no customer data |
| F11 (v0.3) | PHPUnit `RangeSearchTest`; `LargeTableSearchTest` (`EXPLAIN`) | inclusive ends, from after to, `EXPLAIN` uses the index |
| F12 (v0.3) | Playwright `supplier-import.spec`; PHPUnit `SupplierImportTest` | per-row verdicts, refusals as F1, chunks, 403 |
| F6 | PHPUnit `DeletionTest` (HPOS on and off) | delete order, remove line, trash and restore, deleted product |
| F8 | PHPUnit `LookupFilterTest` | each F8 criterion; no personal field in the result |
| F9 | PHPUnit `StatusTest`, `LifecycleTest` | WooCommerce missing, repair, cap, short lines |
| §6.1 | PHPUnit `NoCustomerExposureTest` | no serial in any WooCommerce email, order-received page, My Account order view or Store API order response |
| §6.2 | org suite: outbound-request logger | nothing during any flow |
| §6.3 | static check `no-order-table-sql`; whole suite with HPOS on and off | no SQL of ours names an order table |
| §6.4 | PHPUnit `RoutePermissionsTest` | 401 logged out, 403 for editor and customer, nonce checked, item of another order refused |
| §6.5 | PHPUnit `ReturnsTest`, `DeletionTest` | row count unchanged by order changes |
| §6.6 | PHPUnit `OrderScreenQueriesTest` | no meta of ours on items or posts |
| §14 | upgrade suite; leftover scan | table and options gone after uninstall; kept when "keep data" |

Edge cases to test: an order with 0 tracked lines; a line with quantity 1,000; a serial of exactly 80 characters and of 81; non-Latin and right-to-left serials; serials that differ only by dashes or case; a variable product (uniqueness per variation id); two tabs saving the same line; an editor, a customer and a logged-out visitor calling every route; WooCommerce deactivated with rows stored; multisite activation on a new site; HPOS sync on with legacy and HPOS screens.

## 13. Privacy, security and outside connections

- **External requests: none.** No feature calls any outside service, so the readme has no External services section. The "Learn more" links on our screen open a documentation page only when the owner clicks them; no data is sent. No email is sent.
- **Personal data stored:** none directly. A serial joined to an order id is personal data through that order's customer. Kept until the owner deletes it or uninstalls. Registered with the WordPress exporter and eraser (F7); erasing unlinks and keeps the serial and product. Described in the suggested privacy policy text.
- **Security:** every route and screen needs `edit_shop_orders` (and `edit_shop_order` for the order in question) and the REST nonce; input is validated by `Serial\Key` and stored with prepared statements; output escaped on every screen. The CSV is read in the browser only and never uploaded. The lookup filter returns no customer field.
- **Cookies:** none. **Telemetry:** none.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates the table and verifies it (STANDARDS §5.1); a failure shows red on our screen, not a fatal. Declares HPOS compatibility. Without WooCommerce it activates, shows the red status of F9, and adds nothing else.
- **Upgrade:** versioned, idempotent migrations through C12, tested from every released version. A migration never deletes a serial or changes its key rule without a SPEC change (a new rule would re-compute every key in batches, and is out of v0.1).
- **Deactivate:** removes nothing; the box, screen, routes and filter stop. `perfserial_lookup` then returns `null` to callers.
- **Uninstall:** removes the table, options and transients on every site of a multisite, unless "keep data on uninstall" is ticked; then nothing is removed.

## 15. Open questions

1. **Budget numbers (§10):** the developer measures the order screen, the 200-serial save and the search on the first working build and proposes final numbers in the PR that adds the budget test. Resolves: developer; a change to a number is approved as a SPEC change.
2. **The exact WooCommerce hooks for refunds, deleted orders and removed lines** with HPOS on, off and syncing (§9): the developer confirms each fires once per change, in the supported WooCommerce versions. Resolves: developer.
3. **The serial-key rule must match Performant Warranty Registration's implementation** character for character (spaces and which dashes). If that plugin's code differs from §8's definition, the developer opens an issue to align both. Resolves: developer. **Decided 2026-12-30 (#101):** §8 adds U+2212 (the minus sign), which Warranty Registration already strips; that plugin's whitespace class is checked in its own repo.
4. **The parity table (§4)** is from the research of 2026-12-25; the developer or the planner re-reads the competitor's page only if a row is in doubt. Resolves: planner.

## 16. Sources

- WordPress.org plugin pages and API for each plugin in §4, read 2026-12-25 (factory `research/performant-serial-numbers.md`).
- WooCommerce's HPOS rule (orders only through WooCommerce's functions): WooCommerce developer documentation on High-Performance Order Storage, not re-read for this spec (§15.2).
- WordPress personal-data exporter and eraser: [Plugin Handbook, Privacy](https://developer.wordpress.org/plugins/privacy/).
- Performant Warranty Registration's spec (F3, the serial key), factory `specs/performant-warranty-registration.md`.
- Factory documents: `STANDARDS.md` §1, §3, §5; `CORE.md` C3, C4, C12, C13; `research/PRODUCTION_PROFILE.md`.
