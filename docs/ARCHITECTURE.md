# Architecture

NOW Campaign Storefronts adds campaign context to WooCommerce without creating a parallel commerce system.

## Authority model

```text
WooCommerce Product / Variation = Product authority
WooCommerce Inventory           = Inventory authority
WooCommerce Cart / Session      = Cart authority
WooCommerce Coupon / Pricing    = Discount authority
WooCommerce Order / Refund      = Financial authority

NOW Campaign Storefronts = campaign context + campaign price + campaign quota + attribution + reporting + presentation
```

## Campaign products

A simple WooCommerce product can be referenced as a campaign item. For variable products, each purchasable variation is represented independently so inventory, attributes, and pricing remain attached to the WooCommerce variation.

## Campaign quota

Campaign quota is the number of units that can still be sold through one Campaign product or variation. Leave it blank for no Campaign limit, or enter `0` to stop sales through that Campaign. WooCommerce still decides physical availability, including shared variation stock and backorders. An ordinary store purchase does not consume Campaign quota.

Cart and storefront reads do not reserve units. Once WooCommerce persists the order lines and validates checkout, Campaign checkout reserves the finite quantities in one database transaction before payment. A small per-order-line record prevents duplicate reservations and restores only the unreturned quantity on failure, cancellation, or an explicit restocking refund. Stock holds expiring in WooCommerce do not by themselves cancel the order or release Campaign quota. If WooCommerce does not automatically cancel unpaid orders under the store's settings, an administrator must cancel or mark them failed to release the quota.

A new attributed order records whether its checkout required Campaign quota or was exempt because every Campaign line was unlimited. Pending order-pay and checkout retries use that order evidence: a required order must acquire its full quantity, while an exempt order is never retroactively debited after a later quota edit. Legacy orders have no evidence and are left unchanged unless they are failed retries, which explicitly revalidate. The native admin item editor preflights the same active-hold calculation before its first write; WooCommerce's admin item save is still a sequence of native writes rather than one transaction, so a concurrent quota change can leave earlier rows saved. The failure notice therefore does not claim that the whole order was unchanged.

An explicit edit sets the current remaining amount; it is not a cumulative sales limit. Saves that do not edit quota leave it untouched, and removing and re-adding the same product to the same Campaign keeps its quota and order relationship. This does not change WooCommerce's order, refund, or product inventory data.

During upgrade, legacy zero is converted to unlimited. Legacy positive limits cannot establish how many units remain: affected Campaign products cannot be purchased until a merchant confirms a new remaining amount in the Campaign editor. Review unpaid orders before deploying this change; orders created before the upgrade have no Campaign reservation to restore.

## Campaign duplication

The Campaign list exposes a Duplicate action per Campaign row. Duplication copies the complete user configuration — Campaign meta, sections, product/variation references, campaign prices, bulk pricing, presentation, and external-report intent — into a new draft Campaign while regenerating every unique identity.

New identities are created for the WordPress post, the Campaign section rows, the Campaign product-relationship rows, the external report share key, and the hidden WordPress report-password record. The source Campaign is never modified, and WooCommerce products, inventory, orders, refunds, and financial data are never duplicated. A duplicated Campaign therefore starts with zero sales, orders, and units.

## Pricing

Campaign Price is applied inside the WooCommerce cart flow. NOW Campaign Storefronts does not replace WooCommerce coupons or the order totals ledger.

Campaign Bulk Pricing extends Campaign Price with campaign-wide quantity tiers. Eligible Campaign products and variations are counted together. The highest reached tier adjusts each eligible line from that line's own Campaign Price, producing an effective Campaign Price before later WooCommerce coupon or compatible dynamic-pricing processing.

```text
WooCommerce product price
        ↓
Campaign Price
        ↓
Campaign Bulk Pricing tier
        ↓
Effective Campaign Price
        ↓
WooCommerce coupon / compatible pricing rules
        ↓
WooCommerce cart / checkout / order totals
```

Bulk Pricing therefore does not create a second discount engine, fee system, coupon system, cart, or financial ledger.

## Attribution

Campaign identity and campaign snapshots are stored on WooCommerce order items so reporting remains tied to WooCommerce orders and refunds. When a Bulk Pricing tier is active, attribution stores the effective Campaign Price reached before later WooCommerce discounts.

## Reporting

Campaign reporting derives sales and refund-aware metrics from WooCommerce order/order-item data. NOW Campaign Storefronts does not maintain an independent financial ledger.

## Storefront

NOW Campaign Storefronts provides campaign layouts, sections, content, quantity controls, Add to Cart UI, Campaign Bulk Pricing messaging, and a bottom mini cart. General typography/theme presentation can inherit from the active theme while commerce controls are isolated from aggressive global theme styles.
