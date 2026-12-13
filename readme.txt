=== Pricetrail ===
Contributors: ravxvx
Tags: omnibus, lowest price, price history, woocommerce, eu
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Omnibus lowest price history: show the lowest price from the 30 days before a discount, as EU law requires. Lightweight and honest.

== Description ==

Since May 2022 every shop selling to consumers in the European Union has to show the **prior price** when it announces a price reduction: the lowest price the product had in the 30 days before the discount (Article 6a of Directive 98/6/EC, added by the Omnibus Directive 2019/2161). Pricetrail records the price history of your WooCommerce products and shows that price next to every discounted product automatically.

Pricetrail is made by SmartSite.ie. It is not affiliated with WooCommerce or Automattic.

= Why Pricetrail =

* **Correct reference price.** By default the lowest price is taken from the 30 days *before the promotion started*, not including the sale price itself. The reference stays the same for the whole promotion, also when you deepen the discount step by step, as the directive allows.
* **Catches every price change.** Product editor, quick and bulk edit, CSV import, REST API, scheduled sales and spreadsheet-style bulk editors that write prices directly to the database. An hourly background check catches anything else, for example changes made directly in the database or by an ERP sync.
* **Small database footprint.** Only changes are stored, in one indexed table. No extra posts, no growing post meta. Old history is cleaned up automatically, but rows that a running promotion still needs are always kept.
* **Honest when history is missing.** Pricetrail never invents earlier prices. For the first weeks after installing it shows "Lowest price since [date]" (or hides the message, your choice). For a promotion that started before Pricetrail was installed, you can enter the known reference price in the product.
* **Compliance overview.** One screen lists every discounted product and variation with its regular price, sale price, 30-day lowest price, the *real* reduction and the status. It flags "discounts" where the sale price is not lower than the reference price, which consumer authorities treat as misleading.

= Features =

* Lowest price message on the single product page and, optionally, in shop and category lists, related products and product blocks
* Variable products: message per selected variation, and one message for the whole product when all variations share the same reference price
* Respects your tax display settings (prices including or excluding tax)
* "Omnibus lowest price" block and `[pricetrail_lowest_price]` shortcode for custom layouts and page builders
* Configurable period (30 days by default) and message text with `{price}`, `{days}` and `{date}` placeholders, translation-ready
* Two reference modes: before the promotion started (recommended) or rolling
* Price history box in the product editor with a chart of the last 90 days
* Optional manual reference price per product and variation
* CSV export of the full history, for example as evidence for a consumer authority
* WP-CLI: `wp pricetrail status`, `wp pricetrail show <id>`, `wp pricetrail snapshot`, `wp pricetrail prune`
* Compatible with WooCommerce High-Performance Order Storage (HPOS) and the Cart and Checkout blocks
* Developer filters: `pricetrail_reference`, `pricetrail_message_html`, `pricetrail_reconcile_batch_size` and the `pricetrail_price_recorded` action
* No external services, no tracking, no ads, no upsell

= Who needs it =

Any WooCommerce store that sells to consumers in the EU or EEA and runs promotions: Poland (najniższa cena z 30 dni), Germany (niedrigster Preis der letzten 30 Tage), France, Italy, Spain, Ireland, the Netherlands and all other member states.

This plugin helps you display the information the law requires. It is not legal advice; national rules can differ (for example for perishable goods or new products), so check with your adviser if you are unsure.

== Installation ==

1. Install and activate WooCommerce.
2. In WordPress go to Plugins › Add New, search for "Pricetrail" and click Install, then Activate. Or upload the zip file in Plugins › Add New › Upload Plugin.
3. Pricetrail records the current price of every product in the background right after activation.
4. Open WooCommerce › Omnibus prices to see the overview and adjust the settings.

== Frequently Asked Questions ==

= Does Pricetrail know my prices from before I installed it? =

No. No plugin can know prices it did not see. Pricetrail starts recording on activation. Until it has 30 days of history it shows "Lowest price since [date]" (you can change this to hide the message). If a promotion was already running when you installed Pricetrail, the overview marks it and you can enter the reference price manually in the product (General tab, below the prices).

= Which price is shown during a promotion that I make deeper over time? =

With the default "Days before the promotion started" mode the reference price is fixed when the promotion starts and stays the same until the promotion ends, also if you lower the sale price again. This follows Article 6a(5) of Directive 98/6/EC for progressively increasing reductions.

= Does it work with variable products? =

Yes. Each variation has its own history. The message appears when the customer selects a variation. If all discounted variations have the same reference price, it is also shown under the main price.

= Will it slow down my store or bloat the database? =

Pricetrail writes one small row only when a price actually changes, in its own indexed table. It does not create posts or post meta for the history. Old rows are removed daily after the retention period (400 days by default).

= My prices are updated by an import or an ERP. Are those changes recorded? =

Imports through WooCommerce, the REST API and tools that update post meta are recorded immediately. Changes made directly in the database are found by the hourly background check, which goes through your catalogue in batches.

= Can I show the message somewhere else? =

Yes. Use the "Omnibus lowest price" block or the shortcode `[pricetrail_lowest_price]` (inside a product) or `[pricetrail_lowest_price id="123"]`. Add `show="always"` to show it also when the product is not on sale.

= Can I change the text? =

Yes, in WooCommerce › Omnibus prices › Settings. Use `{price}` for the price and `{days}` for the number of days. The default text is translatable.

= What happens to the data when I delete the plugin? =

By default the history is kept, because you may need it as evidence of your past prices. Turn on "Delete the price history and settings when the plugin is deleted" in Settings to remove everything on uninstall.

= Does Pricetrail send data anywhere? =

No. Pricetrail does not connect to any external service.

== Screenshots ==

1. The lowest price from the 30 days before the discount, shown under the product price.
2. Compliance overview: every discounted product with its reference price, the real reduction and problems to fix.
3. Price history box with a chart in the product editor.
4. Settings: period, reference mode, where to show the message and the text.
5. Tools: record current prices, CSV export and clean-up.

== Changelog ==

= 1.0.1 =
* Shorter plugin name so the plugin slug matches the text domain "pricetrail".
* Tested up to WordPress 7.2.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.1 =
Name and compatibility update, no changes to your data.

= 1.0.0 =
First release.
