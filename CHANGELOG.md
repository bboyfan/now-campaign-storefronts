# Changelog

All notable changes to NOW Campaign Storefronts for WooCommerce are documented here. Historical entries retain their release-time names.

## 1.4.8 — 2026-12-11

### Added

- NOW Campaign Storefronts now exposes four MCP abilities through the official WordPress MCP Adapter default server: campaign listing, campaign detail, targeted campaign product updates, and targeted section patches. Each ability enforces `manage_woocommerce` plus `edit_post` access for the exact campaign.
- The Campaign editor sidebar introduces NOW Store, a platform for building your own branded storefront.

### Changed

- MCP product updates preserve omitted products, omitted optional fields, row identities, and Campaign quota state. MCP section updates change one existing section and cannot create, delete, or bulk-replace sections.

## 1.4.7 — 2026-12-11

### Added

- Per-campaign product quantity limits, including cart quantity checks, Store API validation, and remaining quantity display.
- Immediate pause/resume controls for campaign sales while preserving historical order attribution.
- Cancelled and refunded order counts in campaign reports.

### Fixed

- Campaign order lookup now works on both legacy WooCommerce order storage and HPOS; legacy stores no longer ignore campaign meta queries.
- Campaign Editor preserves stored optional JSON when the editor payload is absent, rejects incomplete section/product saves, and rejects invalid schedule dates.
- Campaign stock releases quota for cancelled orders and partial refunds.
- Orphaned campaign products fall back to the first active section, but remain unavailable when all sections are paused.
- Paused sections and sections from another Campaign no longer render or remain purchasable.
- Paused Campaigns now block existing cart and Store API checkout.
- Bricks Campaign Products Query follows Campaign lifecycle and section visibility.
- Campaign report date and time filters consistently use the store timezone for local inputs.
- Campaign Price labels in the editor and variation picker can now be translated.
- Cancelled and failed orders restore only the active Campaign quantity hold; a late payment callback re-acquires only released evidence, so historical orders are not retroactively charged.
- Refunds on released holds consume their capacity without restoring current quota, and refunds of units accepted while unlimited write no quantity evidence.
- Rebuilt order lines are matched only by the exact WooCommerce cart identity and Campaign product; unmatched holds release their active quantity once and never transfer refund evidence.
- Saving a released order item no longer reacquires Campaign quantity, and the admin quantity preflight shares the same per-line calculation as the final save.
- Saving unrelated Campaign changes no longer overwrites remaining quantities, and removing and re-adding an item keeps its quota.

### Changed

- Campaign order reads use a stable ID cursor for stock and reports instead of offset pagination.
- Campaign list product counts are batched instead of queried per row.
- Campaign report pending orders remain an all-time Campaign count and are no longer narrowed by date filters.
- Campaign report refunded orders now include quantity-only and partial refunds.
- Campaign report summary and product performance share one paid-order traversal.
- The admin report summary now includes cancelled and refunded order counts.
- Campaign quantity now means units remaining: leave it blank for unlimited, or enter 0 to stop Campaign sales. Regular store sales still use WooCommerce inventory without consuming Campaign quota.
- Checkout reserves Campaign quantity without scanning past orders; failure, cancellation, and restocking refunds return only what the order still holds.
- Campaign checkout records each order line separately, including units accepted while the Campaign product was unlimited, and revalidates every current line on pending checkout retries and order-pay.
- Products with a legacy positive sales limit require the merchant to confirm how many units actually remain before Campaign checkout is enabled.

## 1.4.6 — 2026-08-24

### Fixed

- Fix admin and storefront styles after the NOW runtime prefix migration.
- Restore Campaign Editor section rendering.
- Add legacy DOM selector compatibility for pre-NOW storefront integrations.

## 1.4.5 — 2026-08-20

### Fixed

- Restored WooCommerce standard AJAX Add to Cart extension lifecycle compatibility for Campaign storefront purchases.
- Campaign Add to Cart responses now expose WooCommerce fragments and cart hashes so analytics and commerce integrations can react to successful cart additions.
- Added standard WooCommerce product, variation, and quantity request context for third-party Add to Cart integrations.
- Variable Campaign products now preserve the expected WooCommerce parent-product and variation identities throughout the AJAX lifecycle.
- Campaign bulk Add selected requests preserve transactional rollback behavior without emitting successful frontend lifecycle events after failed batches.

### Changed

- Campaign storefronts now apply WooCommerce fragments and emit the standard frontend `added_to_cart` event after a successful custom AJAX cart request.
- Removed the redundant `wc_fragment_refresh` call after Campaign cart mutations, avoiding an unnecessary second cart-fragment HTTP request.
- Added WooCommerce storefront jQuery dependency for standard frontend lifecycle compatibility while retaining defensive behavior if jQuery is unavailable.

### Compatibility / architecture

- Campaign Add to Cart remains a single-request custom AJAX flow; the existing fast Campaign product, variation, quantity, Mini Cart, and toast UX is unchanged.
- WooCommerce remains authoritative for cart mutations and continues to emit the native `woocommerce_add_to_cart` lifecycle; NOW Campaign Storefronts does not duplicate that action.
- No direct Meta Pixel or Facebook for WooCommerce dependency was added. Compatibility is provided through WooCommerce's standard extension lifecycle.

## 1.4.2 — 2026-08-14

### Changed

- Renamed the public distribution identity to NOW Campaign Storefronts for WooCommerce.
- Updated the WordPress.org package slug, main plugin file, metadata, and gettext domain.
- Removed bundled PO/MO files and the custom text-domain loader from the WordPress.org package.
- Updated the standalone Campaign Report package template to use WordPress asset enqueue APIs.

## 1.4.1 — 2026-08-11

Bricks integration hardening.

### Fixed

- Bricks element conditions: `campaign_current` is now evaluated by WC
  Campaign as the final authority (late filter priority), so no extension
  fallback can override the result. Campaign resolution prefers the Bricks
  page context (`preview_or_post_id`) and always validates through
  `CampaignContext`; outside a Campaign page every condition evaluates to
  false regardless of `is` / `is not`.
- Dynamic data now renders inside mixed text content (e.g.
  `開團：{wc_campaign_title}`) in Text, Heading, Rich Text, and Button
  elements. The tags are registered as a real Bricks 2.3.10 provider through
  `bricks/dynamic_data/register_providers`, using Bricks' native tag
  parsing pipeline instead of the single-tag `render_tag` path only.
- Campaign image dynamic data follows the Bricks image contract: attachment
  ID for the Image element (image context), URL string for text/link
  contexts.
- Campaign Products query loop id is scoped to the `campaign_products` query
  type only, so other Bricks queries are never rewritten.

### Changed

- Removed the no-op `bricks/query/loop_object` registration for Campaign
  Products loops.
- `bricks/active_templates` capture now accepts the full 3-argument Bricks
  contract and only flips content ownership on content-template passes
  (header/footer/archive passes can no longer affect it).
- Corrected the `template_include` comment in the native renderer: page
  ownership is captured during the Bricks `wp` lifecycle, not by running
  after Bricks on `template_include`.

## 1.4.0 — 2026-08-11

Bricks Builder integration release.

### Added

- Native Bricks Builder integration: `woo_campaign` is supported in the
  Bricks Builder and can be designed with Bricks Single Templates.
- Bricks template ownership: when a Bricks content template is assigned to a
  Campaign, the native `single-woo_campaign.php` template is not forced and
  `the_content` / `wp_footer` no longer auto-inject the product list or Mini
  Cart, so Bricks owns the page layout.
- Campaign Products Query Loop for Bricks, returning `CampaignProduct` domain
  objects so each loop item keeps campaign, section, product, and variation
  identity.
- WC Campaign dynamic data tags (Campaign and Campaign Product): ID, title,
  slug, excerpt, featured image, product name, variation, image, Woo reference
  price, Campaign price, savings, copy, stock note, and source product /
  variation IDs.
- Campaign-aware Bricks element conditions: shared elements can be shown or
  hidden per current Campaign (`is` / `is not`, multi-select).
- Shared `CampaignContext` and `CampaignProductPresentationResolver` so native
  storefront rendering and Bricks dynamic data always produce identical
  values.

### Compatibility / architecture

- Bricks remains an optional dependency: without Bricks (or without an
  assigned Campaign template) the native storefront is completely unchanged.
- `[woo_campaign_products]` can still be placed inside a Bricks template and
  loads the full native purchase UI, Campaign pricing, bulk pricing, cart, and
  attribution unchanged.
- Commerce authority is untouched: WooCommerce remains authoritative for
  products, inventory, carts, discounts, orders, and refunds; this release
  only adds presentation primitives.

## 1.3.0 — 2026-08-10

Campaign duplication release.

### Added

- Duplicate Campaign action from the Campaign list.
- Duplicated campaigns preserve Campaign configuration, sections, products,
  variation references, campaign pricing, bulk pricing and presentation while
  receiving new internal identities.

### Compatibility / architecture

- Duplicated Campaigns are created as drafts with a unique URL slug and never
  share the source external report key or hidden password record.
- WooCommerce Product / Variation remains the product authority; duplication
  never creates second products, inventory, carts, discount engines, or
  financial ledgers. A duplicated Campaign starts with zero sales, orders, and
  units, and the source Campaign is never modified.

## 1.2.0 — 2026-08-10

Campaign storefront consistency and campaign-wide bulk pricing release.

### Added

- Campaign Bulk Pricing with campaign-wide mix-and-match quantity tiers.
- Bulk tiers count eligible products and variations from the same Campaign together.
- Each tier applies a percentage reduction to each item's own Campaign Price, keeping different product price points intact.
- Storefront messaging for active Campaign Bulk Pricing tiers.
- Campaign Bulk Pricing storefront title and description can be customized per Campaign from the editor.
- Optional Campaign page-title visibility setting; the WordPress document title remains unchanged when the visible H1 is hidden.
- Section-level Campaign product copy color control.

### Changed

- Variable Campaign items include their variation attributes directly in the visible product title across Quick Order, Editorial, and Compact Grid.
- Campaign product copy is standardized at 14px.
- Section color controls use the same Set / Not set state labels as Campaign-level color controls.
- Standardized Add to cart copy, CTA sizing, colors, borders, and hover behavior across all three product layouts.
- CTA hover uses the configured CTA color with a subtle brightness increase instead of layout-specific hover styles.
- Adding Campaign products refreshes Mini Cart data without automatically expanding the Mini Cart panel.
- Mini Cart keeps Proceed to checkout as its only navigation action; View cart is no longer shown.
- Product imagery across the three Campaign product layouts uses centered `contain` behavior to preserve image proportions.
- Campaign Bulk Pricing editor spacing now follows the standard Campaign editor card padding and field layout.
- Campaign Bulk Pricing is resolved before later WooCommerce coupon / WDP processing, so WooCommerce remains the discount authority.
- Order attribution stores the effective Campaign Price after the reached bulk tier, while WooCommerce order totals remain the financial authority.

### Fixed

- Fixed variable-product headings so selected variation attributes remain visible, for example `淨味噴霧 - 冷水`.
- Fixed CTA fallback colors so leaving section CTA colors unset cannot produce an unreadable white-on-white button.
- Section product-copy color overrides now persist reliably after Campaign saves, including newly created sections.
- Campaign Bulk Pricing discount inputs now accept whole-number percentages such as `5` and `10` while still allowing decimal percentages.
- Restored the Traditional Chinese `前往結帳` label in the private zh-TW-first Mini Cart UI.
- Removed obsolete WordPress.org translation msgids from the prepared 1.2.0 localization map so strict i18n validation remains exact.
- Adjusted a build-time English canonical replacement so the generated public PHP source remains syntactically valid.

### Compatibility / architecture

- WooCommerce Product / Variation remains the product authority.
- WooCommerce inventory remains the inventory authority.
- WooCommerce Cart / Session remains the cart authority.
- WooCommerce / WDP / Coupon remains the discount authority.
- WooCommerce Order / HPOS / Refund remains the financial authority.
- WC Campaign remains responsible only for Campaign context, Campaign Price, attribution, reporting, and presentation.

## 1.1.1 — 2026-08-10

First public release candidate prepared for WordPress.org.

### Added

- Campaign pricing for WooCommerce simple products and purchasable variations.
- Quick Order, Editorial, and Compact campaign storefront layouts.
- Campaign section builder with section-level imagery, copy, product layout, and product selection.
- Campaign media gallery, rich campaign introduction content, and shortcode rendering through the standard WordPress content pipeline.
- Campaign-aware cart/session flow while keeping WooCommerce authoritative for products, inventory, cart, checkout, orders, refunds, and financial data.
- HPOS-compatible order-item campaign attribution.
- Refund-aware campaign reporting with campaign subtotal, discounts, refunds, net sales, paid orders, units, pending orders, average order value, refunded units, and product-level performance.
- Password-protected external live reports with share-link regeneration and 15-second data refresh.
- Traditional Chinese (`zh_TW`) localization for the WordPress.org package.

### Changed

- Rebuilt the Campaign editor and storefront presentation layer with clearer publish controls, campaign introduction editing, section-based presentation, and theme-aware styling.
- Moved the external report authentication layer to WordPress Core password protection using `post_password` / `wp-postpass_*` instead of a custom report session cookie.
- External report passwords now use an internal, non-public WordPress password record while preserving the existing `/campaign-report/{share-key}/` URL format and report dashboard.
- Existing recoverable report credentials are migrated lazily to the WordPress-native password authority when possible.
- Campaign report pages and data endpoints emit explicit no-cache / no-index response headers while relying on the WordPress-native password cookie for authenticated access.
- WordPress.org release builds use the public `wc-campaign` slug, `wc-campaign` text domain, English canonical strings, and bundled `zh_TW` translations while preserving private runtime identifiers needed for upgrade compatibility.

### Fixed

- Campaign introduction content now passes through the standard `the_content` filter so registered shortcodes render correctly.
- Stabilized the Campaign editor rich-text field and moved Preview / Save controls into the publish settings card without making the card sticky.
- Hardened Campaign quantity and Add to Cart controls against broad theme / builder CSS overrides.
- Fixed the WordPress.org build pipeline so `wc-campaign.php` always preserves the required `<?php` opening tag.
- Added a hard release guard so a missing PHP opening tag fails the build before packaging.
- Added PHP syntax validation to the WordPress.org release builder.
- Removed the custom external-report authentication class after the migration to WordPress-native password protection.

### Compatibility / architecture

- WooCommerce Product / Variation remains the product authority.
- WooCommerce inventory remains the inventory authority.
- WooCommerce Cart / Session remains the cart authority.
- WooCommerce / WDP / Coupon remains the discount authority.
- WooCommerce Order / HPOS / Refund remains the financial authority.
- WC Campaign remains responsible only for Campaign context, Campaign Price, attribution, reporting, and presentation.
