=== Performant Serial Numbers ===
Contributors: performantweb
Tags: serial numbers, serial number tracking, woocommerce, order, warranty
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Record the serial number of every unit you ship against its WooCommerce order line, then find any serial in seconds. Nothing leaves your site.

== Description ==

Performant Serial Numbers is in development and not yet released.

It needs WooCommerce. Without WooCommerce it records nothing and shows a red status under Tools → Serial Numbers.

== How to enter serial numbers ==

Open an order and find the Serial numbers box. Click Enter serials on a line, then paste or scan the serials into the box, one per line, and click Save. Serials that were refused (already used on another order, repeated in your list, and so on) stay in the box with the reason, so you can fix them and save again. To load a list from a file, use Import CSV: the first column is read, a header named serial is skipped, up to 5,000 rows and 1 MB, read in your browser (the file is never uploaded). A file with no serials in it leaves the box as it was. Review the serials, then Save. Under the box, each saved serial can be marked returned or removed.

== Frequently Asked Questions ==

= What does "Refused" mean when I import a supplier's file? =

Each row of the file gets a verdict before anything is saved. A row is refused with one of these reasons: "No order #n", "SKU x is not a line of order #n that needs serial numbers", "SKU x is on more than one line of order #n: enter these on the order screen", "empty", "longer than 80 characters", "more than the line's quantity (m)". When you save, a row can also be refused with "Already shipped on order #n" or "repeated in this list". Refused rows are listed under the table as CSV, with the reason, for you to copy.

== Changelog ==

= 0.1.0 =
* In development.
* Import a supplier's file of order numbers, SKUs and serials for many orders at once, read in your browser and never uploaded.
* Recall by range: list and download every serial of a product between two serial numbers.
* Download the serial numbers of a search as a CSV file from WooCommerce → Serial Numbers.
* Serial numbers that differ only by a minus sign (−) and a dash now count as the same serial.
* Release check: Plugin Check on the release zip (every category) reports no errors; the serials queries escape their table names. No change in behaviour.
* The entry panel on the order screen: paste, scan or import a CSV of serials, see what was refused, mark returned or remove. It loads only on the order edit and new-order screens, not on the orders list; removing the last serial of the last page shows the new last page.
* The serials table, created on activation (on every site of a network, and on new sites), removed on uninstall unless "keep data" is on.
* The `perfserial_lookup` filter: other plugins look a serial up by its key and get its matches (serial, product, order and order date, status). No customer data is returned.
* A green, amber or red status header on the Serial Numbers screen: WooCommerce missing, table missing (with a Repair button), row limit reached, and completed orders with fewer serials than units. Without WooCommerce the screen is under Tools.
* Copy diagnostics on WooCommerce → Serial Numbers: a plain-text block of versions, counts, settings and detected problems to paste into a support request. It never holds a serial, an order, a person or a full URL. Its "Scheduled events" line names the plugin's own scheduled events with their next run, and says none when there are none. The same facts appear in Site Health → Info, with a Site Health test for the serial numbers table.
* WooCommerce → Serial Numbers: search by a serial or its first 3 characters, filter by status, and a switch to keep the data when the plugin is deleted.
* Privacy: Tools → Export Personal Data lists a customer's serial numbers (serial, product, order number, status); Erase Personal Data removes the link to their orders and keeps each serial number and its product. Suggested text for the privacy policy.
