# GPT Sales Tax Calculation

**Disclaimer:** Provided as-is for illustrative/template purposes. Not a commercial product, not intended for production use. Use at your own risk; the author assumes no responsibility for correctness or fitness.

WordPress/WooCommerce plugin that replaces automated tax services with a GPT-powered sales tax calculator for the US, Canada, and Mexico.

## What This Plugin Does
- Overrides WooCommerce tax lookup via `woocommerce_find_rates` for US/Canada/Mexico.
- Calls OpenAI Chat Completions with a strict JSON schema; clamps `tax_rate` to 5 decimals.
- Handles combined rate, compound flag, shipping tax flag, and optional tax authority; priority settable via response.
- Graceful fallback to 0% with logging and admin notices; retry up to 2 times (3 attempts total).
- WooCommerce settings section: API key, model, temperature, and fixed test lookup for `US/CA/90001`.

## What It Does NOT Do
- No per-product/category tax logic (e.g., groceries, digital goods, exemptions).
- No nexus determination or origin-based/warehouse logic.
- No filing, reporting, or remittance workflows.
- No guarantees of jurisdictional accuracy; relies on the AI response only.

## Settings Location
Standalone admin page: WordPress Admin → GPT Sales Tax (left nav).

Fields:
- OpenAI API Token (stored via `update_option`, sanitized)
- Model Name (default `gpt-4.1-mini`)
- Temperature (0.0–2.0, default 0.0)

Testing area (separate form on the same page):
- Country, State/Province, Postcode inputs (prefill `US/CA/90001`)
- Run Test button performs a live lookup and renders the response (normalized fields + JSON) in-place

## Installation
Place the `gpt-sales-tax-calculation` folder in `wp-content/plugins/` and activate the plugin. If filesystem permissions block writing to `wp-content/plugins`, move this folder there with appropriate permissions.

## License
Released under the MIT License. See `LICENSE` for details.

## Error Handling & Logging
- Logs errors to the WooCommerce logger with source `gpt-sales-tax`.
- Persists the last error (shown to admins for up to 24 hours); uses a 5-minute throttle for logging duplicate errors.
- Fallback rate returns 0% and does not block checkout.
