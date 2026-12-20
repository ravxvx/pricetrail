# SmartSite Omnibus Price Ledger

WordPress plugin by SmartSite.ie for WooCommerce stores: records every product price change and shows the lowest price from the 30 days before a discount, as the EU Omnibus Directive (Article 6a of Directive 98/6/EC) requires.

- Main file: `smartsite-omnibus-price-ledger.php`, classes in `includes/class-smartsite-omnibus-*.php` (prefix `Smartsite_Omnibus_`), text domain `smartsite-omnibus-price-ledger`.
- History table: `{prefix}smartsite_omnibus_history` (only changes are stored).
- WP-CLI: `wp ssomnibus status|show <id>|snapshot|prune`.
- Release: bump `Version` in `smartsite-omnibus-price-ledger.php` and `Stable tag` in `readme.txt`, merge, then Actions → "Deploy to WordPress.org" → Run workflow (needs secrets `SVN_USERNAME`, `SVN_PASSWORD` and variable `WPORG_LIVE=true`). Deploy only after the plugin is approved on wordpress.org.
