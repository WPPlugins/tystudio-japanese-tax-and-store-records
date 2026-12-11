=== TYStudio Japanese Tax and Store Records ===
Contributors: tystudiojp
Tags: japan, consumption tax, invoice, woocommerce, welcart
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

For shops in Japan on WooCommerce or Welcart: record tax per order, issue qualified invoices, and preview prices for a consumption tax change.

== Description ==

For shops in Japan that sell with WooCommerce or Welcart. With WooCommerce, the plugin records each order's tax category and line taxes at checkout, issues qualified invoices, qualified credit notes, receipts, delivery notes and gift delivery notes, and previews price changes before a tax rate change. With Welcart, it shows SKU prices and the tax rates saved on orders.

It does not decide the tax treatment of your products. Prices, tax rates and documents change only after you review and confirm each change. The bundled rules include the proposed two-year reduction of the consumption tax rate on food from April 1, 2027 (bill stage). Bill-stage rates are used only in private previews. Checkout uses the tax rates saved in WooCommerce. For decisions about individual transactions, consult a tax professional.

Japanese instructions are in readme-ja.txt, which is included in the plugin ZIP.

= What changes when you activate the plugin =

* WooCommerce order emails include a tax breakdown by rate (net amount and tax). This applies to orders in Japanese yen whose saved tax lines can be read. Otherwise the email is unchanged. If an order line has no tax category recorded at purchase, the breakdown is left out and a private order note says so, once per order.
* At checkout, each order line keeps the product's tax category and transaction type and the taxes WooCommerce saved. Customers do not see these records.
* The admin menu TYStudio Japanese Tax and new checks in Tools > Site Health are added. A notice links to the setup screen. It appears on the Dashboard, the Plugins screen and this plugin's screens other than the setup screen, and you can dismiss it.
* With WooCommerce active, a weekly background check reviews the orders of the previous week (Monday to Sunday, Japan time). It does not change orders. Its findings are listed in Order audit.
* Japanese checkout fields, delivery preferences, domestic payment methods, login and access restrictions, and update notices stay off until you turn them on.

= Prices and tax rates (WooCommerce) =

* On the plugin's main screen, look up a product by SKU to see its regular and sale prices. For a product with a tax-inclusive regular price in yen, compare two delivery dates. For each date you see the rate and its basis, and the price if you keep the net price or the tax-inclusive price. Only staff see these estimates. The comparison needs a tax category and the transaction type Ordinary sale saved for the product in Product changes and history.
* In Product changes and history, filter products and preview changes to regular prices, tax categories and transaction types. Set a price directly or use an amount, percentage, arithmetic expression or rounding function. A product whose current sale would end because of the change is marked for review and left out of the price change.
* Save the full preview as a CSV file, schedule the job, review applied changes, conflicts and regular-price differences, and restore eligible items job by job. Staff can ask for a result email for a single job.
* In Tax rates CSV, export the WooCommerce tax rates of each tax class and compare them with a CSV file on your computer. After the preview, you can add new rows. Rows that may share an area and priority with existing rows are held for review and are not added. Rows edited by hand after the import are protected when the import is undone.
* In Purchase tax calendar, choose a WooCommerce tax rate and enter a rate your shop has confirmed, the first day, and, if needed, the first day back at the original rate. New purchases use it from midnight Japan time. The original WooCommerce rate and existing payments are kept. If that rate or its locations change, the period is suspended.

= Orders, documents and reports (WooCommerce) =

* The order screen shows the tax category and line taxes recorded at checkout. Lines of older orders without a record are marked "Not recorded", and you can record them as they appear now.
* In Deliveries and receipts, staff record the delivery date and quantity, or the date and yen amount received, for each line.
* In Order documents, issue a qualified invoice, qualified credit note, receipt, delivery note or gift delivery note. You check a preview before issuing, and a copy of the issued document is saved. Qualified invoices and credit notes need your registration number (T followed by 13 digits). Where the saved amounts can be reconciled, documents show the discount included in each rate's total.
* Customers with an account can open their documents from the order details page, print them, or save a PDF from the browser.
* When the rate at delivery differs from the rate at purchase, the order keeps the amount paid and document issuing is put on hold. In Delivery settlement, staff compare the original payment, the calculated difference and the money actually collected or refunded, and record their approval. The shop handles the payment or refund itself and prepares any corrected documents separately.
* In Order audit, check past orders for a period, compare recorded lines with the current order, and print the findings.
* In Monthly sales and refunds, see paid orders and refunds for a month in Japan time, grouped by recorded tax rate and category, and save a CSV file. A refund made in a later month appears in the report for that month.

= Checkout and store settings =

* In step 2 of Shop dashboard and setup, turn on Japanese name and address fields and requested delivery dates and times. These fields work when the WooCommerce store country is Japan. Use one name reading field or separate family and given name readings. The delivery date and the delivery time can each be required. Set an order cutoff in Japan time, the days before the first delivery date, how many days are offered, and weekdays without delivery. Enter closed periods one per line and check the dates before saving. The WooCommerce order list shows the customer's choice in a Delivery preferences column.
* In Domestic manual payments, add the branch and account type to a WooCommerce bank transfer account, accept postal transfers or payment at the store, and add a fixed cash-on-delivery fee with its tax treatment and an amount above which the fee is waived. Payment instructions are saved with each order and shown on the order received page and in emails while the order awaits payment. If the cart can include other fees, such as gift wrapping, enter the fee IDs your shop has confirmed.
* If Japanized for WooCommerce is active, its address, delivery and payment settings take precedence, and these checkout and payment settings of this plugin do not apply.
* Add the Mail-order disclosures block to a page to show the disclosures required under Japan's Act on Specified Commercial Transactions. After the page is published, other pages can show these details only if you allow reuse in the block.
* Tools > Site Health shows HTTPS settings, public PHP error display, saved update checks, common backup and log files, PHP-related filenames in uploads, whether the login "admin" can manage the shop, file editing permissions, and automatic updates for shop plugins. It also lists your access restrictions and where to confirm two-factor authentication for administrators.
* In Login and access restrictions, choose each restriction separately: sign-in for user profiles through the REST API, dashboard file editing, XML-RPC sign-in, XML-RPC pingbacks, repeated password failures (five failures lock that login and connection for 15 minutes), and numeric author lookups with generic sign-in errors. If the saved choices cannot be read, all of these restrictions apply until the settings are restored.

= Prices on posts and pages =

* Use the Tax-inclusive price block or the shortcode `[tytj_price net="1000" category="reduced_food"]` to show a single price or separate eat-in and takeaway prices. While the bundled rules are at the bill stage, visitors see "Please check the selling price with the store." instead of a price.
* In Preview a page at a future date, see a page as it would look on a selected date. In Tax change rehearsal, check the effective date with ten sample transactions. These previews do not change published pages or orders.
* In Published prices, find yen prices in posts and pages, approve each replacement, and restore the changes if needed.

== Installation ==

1. In WordPress, open Plugins > Add New Plugin and search for "TYStudio Japanese Tax and Store Records", or select Upload Plugin and choose tystudio-japanese-tax-and-store-records.zip. Install and activate the plugin.
2. Open TYStudio Japanese Tax > Shop dashboard and setup and go through the three steps: 1. Business type, 2. Checkout and delivery, 3. Update notices and customer notice drafts. On each step, select Preview settings, check the current and new values, and select Confirm and save. Nothing changes until you save.

== Frequently Asked Questions ==

= Will my shop's tax rates change automatically on April 1, 2027? =

No. Bill-stage rates are used only in previews in the admin screens. Checkout uses the tax rates saved in WooCommerce. They change only when you edit them, or for a period you register in Purchase tax calendar.

= Does the plugin decide which products are reduced-rate? =

No. You set each product's tax category yourself in Product changes and history. The plugin keeps the category you set with each order line at checkout. Shop dashboard and setup shows how many published products have no tax category.

= Does the plugin send data anywhere? =

No. It makes no requests to outside services. It sends email through WordPress only when you choose to: update notices for the bundled rules, and result emails for product change jobs.

= What happens to my data if I delete the plugin? =

Order tax records, delivery and payment records, copies of issued documents and the plugin's settings stay in the shop database. Deleting the plugin does not remove them. Deactivating it stops scheduled jobs.

= Does it work without WooCommerce? =

Without WooCommerce you can still view the bundled rules and their sources, use Tax simulation, Tax change rehearsal and Preview a page at a future date, add the price block and the Mail-order disclosures block, search published prices, and use the Site Health checks and Login and access restrictions. With Welcart, Welcart records shows SKU prices and the tax rates saved on order lines. Lines without a saved rate are marked "No saved tax rate". Order records, documents, product changes and checkout settings need WooCommerce.

= Why are bulk product changes unavailable on my site? =

Bulk product changes, scheduling and restoration need InnoDB tables on MySQL or MariaDB. They do not run on SQLite, including the WordPress Playground demo, or with an external object cache such as Redis or Memcached. The screen shows a message instead.

= Is there a paid add-on? =

Yes. TYStudio Japanese Tax Pro is a separate paid add-on for WooCommerce stores that adds automatic and bulk document issuing, carrier shipping CSV export (Yamato B2, Sagawa e-Hiden III, Japan Post Yu-Pri R and Click Post formats) with a picking list, unpaid payment reminders and overdue batch cancellation, buyer self-service receipts with date-range document archive ZIPs, accounting journal CSV export (Yayoi Desktop, freee and Money Forward formats), monthly sales material ZIPs, bank statement deposit matching, custom document design (logo and seal), multi-store price and tax rate management, and WP-CLI commands. Everything described on this page is free and stays free, with no order or time limits. A 14-day free trial without a card and a 14-day full refund are available. Screenshots and prices (in Japanese): https://tystudio-jp.github.io/shohizei-navi/

== External services ==

This plugin does not contact any external services. The admin screens link to source documents on the websites of Japan's National Tax Agency and Consumer Affairs Agency. Those pages open only when you select the links.

== Compatibility and support ==

On SQLite, including the WordPress Playground demo, WooCommerce itself may fail to update a block checkout draft even with this plugin deactivated. Use MySQL or MariaDB to test purchases.

For help using the plugin, use its WordPress.org support forum. Keep order numbers, names, addresses and other personal information out of support posts. Support covers how the plugin works. For advice on an individual product's tax treatment, consult a tax professional.

== Planned features ==

The following features are planned after this release. Their scope and order may change.

* Catalog-wide price recalculation across a rate change, with bulk approval to keep net or tax-inclusive prices.
* Price suggestions such as 980 yen, bulk sale prices and dates, and approval and application of new prices by SKU from CSV.
* Audit checks for shipping tax rates, rounding settings, and product tax classifications.
* Read contract and payment dates from WooCommerce Subscriptions.
* Bulk printing for filtered orders, access to document copies for guest customers, and tiered cash-on-delivery fees.
* Select custom post types in the admin screen when searching for published prices.
* Personal data export and erasure requests, removal of stored data after review, and saving diagnostics for support.

== Screenshots ==

1. Main screen with SKU price comparison across two delivery dates (comparing tax rates and tax-exclusive vs. tax-inclusive regular prices).
2. Shop dashboard and three-step initial setup showing store status, uncategorized product count and Japanese checkout options.
3. Order documents: qualified invoice showing issuer registration number, 8% reduced-rate and 10% standard-rate line items, and tax summary by rate.
4. Monthly sales and refunds grouped by recorded tax rate and classification, with refund totals and CSV export.
5. Effective-date tax change rehearsal verifying ten sample transactions against National Tax Agency references.
6. Preview a page at a future date: see how a Tax-inclusive price block renders on a selected date without changing published pages.
7. Japanese checkout and domestic manual payments: bank branch and account type, postal transfer, payment in store and cash-on-delivery fee settings.

== Changelog ==

= 1.0.0 =
* Added tax simulation, SKU price previews, and per-line delivery and payment records for WooCommerce orders.
* Added product change previews, scheduling and restoration, checkout classification and tax records, price blocks, private page previews, and effective-date rehearsal.
* Added Japanese checkout delivery dates, time slots, closure periods, and order records for bank transfer, postal transfer, payment in store, and cash on delivery.
* Added issuing and retrieving five types of order documents, monthly reporting by tax rate and classification, and audits of store settings and orders.

== Upgrade Notice ==

= 1.0.0 =
Initial release for WordPress.org, tested up to WordPress 7.2.
