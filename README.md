# Pricetrail – Omnibus lowest price history

WordPress plugin by SmartSite.ie for WooCommerce stores: records every product price change and shows the lowest price from the 30 days before a discount, as the EU Omnibus Directive (Article 6a of Directive 98/6/EC) requires.

- Main file: `pricetrail.php`, classes in `includes/class-pricetrail-*.php` (prefix `Pricetrail_`), text domain `pricetrail`.
- History table: `{prefix}pricetrail_history` (only changes are stored).
- WP-CLI: `wp pricetrail status|show <id>|snapshot|prune`.
- Release: bump `Version` in `pricetrail.php` and `Stable tag` in `readme.txt`, merge, then Actions → "Deploy to WordPress.org" → Run workflow (needs secrets `SVN_USERNAME`, `SVN_PASSWORD` and variable `WPORG_LIVE=true`). Deploy only after the plugin is approved on wordpress.org.
