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

Quota evidence is per order line, not an order-level flag. A hold row records `quantity` (the active debit, or released debit evidence after cancellation), `exempt_quantity` (units accepted while the Campaign product was unlimited), `refunded_quantity` (lifetime restocked units), `released`, and `cart_key` (a hash of WooCommerce's native cart item key). Exempt units need their own field because `quantity = 0` is already a valid state for a fully refunded or released limited line; reusing it would make free units indistinguishable from exhausted backed units. The cart key is needed because both Classic resume and Store API cart replacement rebuild order items and WooCommerce's bulk SQL deletes the old item metadata without firing individual item hooks. A hold is rebound only when the nonempty hash and the stable Campaign product row match exactly; there is no product-only or sequence-number fallback, and unmatched evidence restores only its actual active debit once before detaching its key. Refund markers stay on the old line.

Every before-payment entry point (Classic checkout, Store API checkout, order-pay) calls the same reserve operation for the current attributed lines. That transaction locks Campaign product rows in ascending ID order, then the order ledger, and makes the eligibility, exempt, debit and aggregate remaining-quantity decisions together. Cancellation/failure restores only the active debit and keeps released debit evidence; a late payment callback re-acquires only that released evidence, so historical orders without evidence are never retroactively debited. An explicit order-pay retry revalidates all current lines, including a pending or legacy unpaid order that has no earlier evidence. The native admin item editor preflights the same per-line calculation before its first write; WooCommerce's admin item save is still a sequence of native writes rather than one transaction, so a concurrent quota change can leave earlier rows saved. The failure notice therefore does not claim that the whole order was unchanged.

WooCommerce invokes `woocommerce_before_pay_action` before it writes billing country/state/postcode, saves the customer and re-reads available payment gateways. A gateway snapshot at that hook can therefore be stale in either direction, so the plugin does not gate reservation on it; a formally placed unpaid order may hold Campaign quota until failure/cancellation. Likewise, Classic checkout re-reads gateways after order processing.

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
