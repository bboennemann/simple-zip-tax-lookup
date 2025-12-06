# Zip-Tax Sales Tax for WooCommerce

**Disclaimer:** Provided as-is for illustrative/template purposes. Not a commercial product, not intended for production use. Use at your own risk; the author assumes no responsibility for correctness or fitness.

WordPress/WooCommerce plugin that replaces automated tax lookup with Zip-Tax for U.S. addresses. Uses Zip-Tax API to fetch a combined rate, labels it with city/county when available, and applies it at checkout without blocking orders.

## What This Plugin Does
- Overrides WooCommerce tax lookup via `woocommerce_find_rates` for U.S. addresses only.
- Calls Zip-Tax with ZIP (+ state/city when present); normalizes `taxSales` to percent (handles decimal inputs like 0.08875 by converting to 8.875); respects request timeout and retry settings.
- Applies a single combined sales tax rate to all products and shipping lines; shipping taxable follows `freightTaxable` unless forced on.
- Optional 10-minute transient cache per ZIP/state/city (enabled by default); admin test bypasses cache.
- Graceful fallback to 0% with logging and admin notices; retries with 300ms backoff.
- Standalone admin page (Admin → Zip-Tax) with separate Configuration and Testing forms.

## What It Does NOT Do
- No per-product tax classes or exemptions (e.g., groceries, medicines, digital goods).
- No origin-based rules, nexus determinations, or multi-jurisdiction logic beyond the Zip-Tax lookup.
- No filing, reporting, remittance, or compliance workflows.
- No non-U.S. support.
- No automatic caching invalidation beyond the time-based TTL.

## Settings Location
Standalone admin page: WordPress Admin → Zip-Tax (left nav).

Fields:
- API Key (stored via WordPress options; default blank)
- Max Retry Count (0–3; default 2)
- Request Timeout (seconds; default 5)
- Shipping Taxable Override (default off; when on, always tax shipping)
- Enable Short Cache (default on; 10 minutes per ZIP/state/city)

Testing (separate form on the same page):
- ZIP required; state/city optional
- Uses saved settings; bypasses cache; shows normalized + raw JSON

## Installation
Place the `ziptax-sales-tax` folder in `wp-content/plugins/` and activate the plugin. If filesystem permissions block writing to `wp-content/plugins`, copy this folder there with appropriate permissions.

## License
Released under the MIT License. See `LICENSE` for details.

## Error Handling & Logging
- Logs errors to WooCommerce logger with source `ziptax`; throttles duplicate logs to every 5 minutes.
- Persists the last error for admins (24 hours). Checkout continues with a 0% fallback when lookups fail.
