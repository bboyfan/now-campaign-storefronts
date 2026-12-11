<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;
use Bboyfan\NowCampaignStorefronts\Pricing\CampaignPriceResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic Campaign remaining-quantity ledger.
 *
 * The Campaign product row owns the remaining quantity. This class adds one
 * short ledger table that records what each persisted order line currently
 * holds, so cancelling or refunding an order restores exactly what was
 * deducted without scanning order history.
 *
 * Ledger rows are keyed by (order_id, item_id, refund_id):
 * - refund_id 0 is the hold row. `quantity` is the active debit, or the released
 *   debit evidence while `released = 1`. `exempt_quantity` counts units that
 *   were accepted while the Campaign product was unlimited and therefore never
 *   debited. `refunded_quantity` is the lifetime quantity already restocked by
 *   refunds. `cart_key` is the hashed native cart item key that identifies the
 *   line across WooCommerce order-item rebuilds.
 * - refund_id > 0 is a permanent refund marker. Its primary key makes a refund
 *   notification idempotent even when the order is re-held later.
 *
 * Every write path locks Campaign product rows by ascending primary ID first
 * and the order ledger rows second. Product rows are locked before any ledger
 * write, matching the administrator/product-deletion order, and a failed
 * statement rolls back the whole operation.
 */
final class Quota {
	private const HOLD_REFUND_ID = 0;

	public function __construct( private CampaignPriceResolver $resolver ) {}

	/**
	 * Reserve the current attributed order lines before payment.
	 *
	 * Every line is evaluated against its own ledger evidence: active debit,
	 * exempt units accepted while unlimited, and units already refunded. The
	 * first decision, eligibility check, actual product debit and aggregate
	 * remaining check all run in one short transaction under ascending product
	 * row locks.
	 *
	 * @throws QuotaUnavailable When quota, eligibility or manual review blocks the amount.
	 */
	public function reserve( \WC_Order $order ): void {
		$this->apply( $order, false );
	}

	/**
	 * Re-acquire only the released debit evidence after a late payment callback.
	 *
	 * Items without released evidence are never re-debited, so historical and
	 * legacy orders that never held Campaign quota are not retroactively
	 * charged. The late path only filters and caps released positive-debit
	 * rows; it shares the before-payment transaction and planner.
	 *
	 * @throws QuotaUnavailable When eligibility, review or remaining quota blocks it.
	 */
	public function reacquire( \WC_Order $order ): void {
		$this->apply( $order, true );
	}

	/**
	 * Run the one transaction shared by reserve() and reacquire().
	 *
	 * The late flag is private intent, not a parallel lifecycle: the planner
	 * filters released positive-debit rows and caps their capacity. Eligibility,
	 * quantity math, aggregate validation, product deltas and ledger writes are
	 * the same pre-payment path.
	 */
	private function apply( \WC_Order $order, bool $late ): void {
		$orderId = (int) $order->get_id();
		if ( $orderId <= 0 ) {
			throw new \RuntimeException( 'Campaign quota requires a persisted order.' );
		}

		$items  = $this->orderItems( $order );
		$ledger = $this->readLedger( $orderId, false );
		if ( ! $ledger['holds'] && ! $this->hasCampaignAttribution( $items ) ) {
			return;
		}
		if ( $late && ! $this->ledgerHasReleasedDebit( $ledger ) ) {
			return;
		}

		$productIds = $this->reserveProductIds( $items, $ledger );
		$this->transaction(
			function () use ( $orderId, $items, $productIds, $late ): void {
				$products = $this->lockProductRows( $productIds );
				$ledger   = $this->readLedger( $orderId, true );
				$this->assertLockedProductIds( $ledger, $products );
				$this->reconcileItemIds( $orderId, $items, $ledger, $products );
				$ledger = $this->readLedger( $orderId, true );

				$plans    = [];
				$demand   = [];
				$eligible = [];
				foreach ( $items as $itemId => $item ) {
					$plan = $this->reservePlan( $item, $ledger['holds'][ $itemId ] ?? null, $products, $late );
					if ( null === $plan ) {
						continue;
					}
					$plans[] = $plan;
					$productId = (int) $plan['product_row_id'];
					$demand[ $productId ] = ( $demand[ $productId ] ?? 0 ) + (int) $plan['delta'];
					if ( $plan['needs_eligibility'] ) {
						$eligible[ $productId ] = true;
					}
				}

				foreach ( array_keys( $eligible ) as $productId ) {
					$this->assertProductEligible( (int) $productId, $products[ $productId ] );
				}

				// Net the plans per product so a same-transaction release can fund
				// a replacement line, then apply the one resulting delta each.
				foreach ( $demand as $productId => $delta ) {
					$product = $products[ $productId ] ?? null;
					if ( $delta > 0 && is_array( $product ) && null !== $product['remaining_quantity'] && $delta > (int) $product['remaining_quantity'] ) {
						throw new QuotaUnavailable(
							esc_html__( 'A campaign item no longer has enough remaining quantity.', 'now-campaign-storefronts' )
						);
					}
				}
				foreach ( $demand as $productId => $delta ) {
					$product = $products[ $productId ] ?? null;
					if ( 0 === $delta || ! is_array( $product ) || null === $product['remaining_quantity'] ) {
						continue;
					}
					if ( $delta < 0 ) {
						$this->increaseProduct( (int) $productId, -$delta );
					} else {
						$this->decreaseProduct( (int) $productId, $delta );
					}
				}

				foreach ( $plans as $plan ) {
					$this->applyPlan( $orderId, $plan );
				}
			}
		);
	}

	/**
	 * @param array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>} $ledger Ledger rows.
	 */
	private function ledgerHasReleasedDebit( array $ledger ): bool {
		foreach ( $ledger['holds'] as $hold ) {
			if ( 1 === (int) $hold['released'] && (int) $hold['quantity'] > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Restore only the active debit of a cancelled or failed order.
	 *
	 * Repeating the event is a no-op. The still-held quantity remains on the
	 * hold row as released debit evidence for a later explicit payment, but it
	 * is no longer active. Exempt units were never debited and stay exempt so
	 * an explicit re-pay does not charge them again. When the Campaign product
	 * is unlimited (NULL) no number is restored, but the active debit is still
	 * closed so a later finite setting cannot replay it.
	 */
	public function release( \WC_Order $order ): void {
		$orderId = (int) $order->get_id();
		if ( $orderId <= 0 ) {
			throw new \RuntimeException( 'Campaign quota requires a persisted order.' );
		}

		$ledger     = $this->readLedger( $orderId, false );
		if ( ! $ledger['holds'] ) {
			return;
		}
		$productIds = [];
		foreach ( $ledger['holds'] as $hold ) {
			$productIds[] = (int) $hold['product_row_id'];
		}

		$this->transaction(
			function () use ( $orderId, $productIds ): void {
				$products = $this->lockProductRows( $productIds );
				$ledger   = $this->readLedger( $orderId, true );
				$this->assertLockedProductIds( $ledger, $products );

				$restore = [];
				$updates = [];
				foreach ( $ledger['holds'] as $itemId => $hold ) {
					if ( 1 === (int) $hold['released'] ) {
						continue;
					}
					$productId = (int) $hold['product_row_id'];
					$active    = max( 0, (int) $hold['quantity'] );
					$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
					if ( $active > 0 && is_array( $product ) && null !== $product['remaining_quantity'] ) {
						$restore[ $productId ] = ( $restore[ $productId ] ?? 0 ) + $active;
					}
					$updates[] = [
						'item_id'  => (int) $itemId,
						'quantity' => $active,
						'exempt'   => max( 0, (int) $hold['exempt_quantity'] ),
						'refunded' => max( 0, (int) $hold['refunded_quantity'] ),
					];
				}

				foreach ( $restore as $productId => $quantity ) {
					$this->increaseProduct( (int) $productId, (int) $quantity );
				}
				foreach ( $updates as $update ) {
					$this->updateHold(
						$orderId,
						(int) $update['item_id'],
						(int) $update['quantity'],
						(int) $update['exempt'],
						(int) $update['refunded'],
						1
					);
				}
			}
		);
	}

	/**
	 * Restock the quantity covered by one refund notification.
	 *
	 * `$lineItems` uses the WooCommerce refund argument shape
	 * (`item_id => ['qty' => n, ...]`). Only attributed items that actually
	 * held Campaign quota are touched. The refund ID + original item ID
	 * primary key makes repeat notifications, and notifications that arrive
	 * after a release and re-hold, idempotent. Amount-only refunds carry no
	 * positive quantity and therefore change nothing.
	 *
	 * @param array<int|string, array<string, mixed>|int> $lineItems Refunded line items.
	 * @throws \RuntimeException When the refunded order or ledger cannot be read.
	 */
	public function refund( int $orderId, int $refundId, array $lineItems ): void {
		if ( $orderId <= 0 || $refundId <= 0 || ! $lineItems ) {
			return;
		}

		$requested = [];
		foreach ( $lineItems as $itemId => $line ) {
			$itemId = (int) $itemId;
			$qty    = is_array( $line ) ? (int) ( $line['qty'] ?? 0 ) : (int) $line;
			if ( $itemId <= 0 || $qty <= 0 ) {
				continue;
			}
			$requested[ $itemId ] = ( $requested[ $itemId ] ?? 0 ) + $qty;
		}
		if ( ! $requested ) {
			return;
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $orderId ) : null;
		if ( ! $order instanceof \WC_Order ) {
			throw new \RuntimeException( 'Campaign quota cannot read the refunded order.' );
		}

		$items          = $this->orderItems( $order );
		$lineQuantities = [];
		foreach ( $items as $itemId => $item ) {
			$lineQuantities[ $itemId ] = $item['quantity'];
		}

		$ledger     = $this->readLedger( $orderId, false );
		if ( ! $ledger['holds'] ) {
			return;
		}
		$productIds = [];
		foreach ( $ledger['holds'] as $hold ) {
			$productIds[] = (int) $hold['product_row_id'];
		}

		$this->transaction(
			function () use ( $orderId, $refundId, $requested, $lineQuantities, $productIds, $items ): void {
				$products = $this->lockProductRows( $productIds );
				$ledger   = $this->readLedger( $orderId, true );
				$this->assertLockedProductIds( $ledger, $products );
				$this->reconcileItemIds( $orderId, $items, $ledger, $products );
				$ledger = $this->readLedger( $orderId, true );

				$restore = [];
				$updates = [];
				foreach ( $requested as $itemId => $requestedQuantity ) {
					$hold = $ledger['holds'][ $itemId ] ?? null;
					if ( null === $hold ) {
						// Unlimited or unattributed orders never created a hold.
						continue;
					}
					if ( isset( $ledger['refunds'][ $itemId ][ $refundId ] ) ) {
						continue;
					}
					$productId = (int) $hold['product_row_id'];
					$released  = 1 === (int) $hold['released'];
					$held      = max( 0, (int) $hold['quantity'] );
					$exempt    = max( 0, (int) $hold['exempt_quantity'] );
					$refunded  = max( 0, (int) $hold['refunded_quantity'] );
					$lineQty   = $lineQuantities[ $itemId ] ?? ( $held + $exempt + $refunded );

					// A line with no actual debit is pure exempt evidence: a refund
					// must not perform quantity calculations or write a marker.
					if ( $held <= 0 ) {
						continue;
					}

					// Never restore more than the confirmed restocked lifetime
					// room, and never more than the line still holds.
					$restock = min( (int) $requestedQuantity, max( 0, $lineQty - $refunded ), $held );
					$restock = max( 0, $restock );

					// ON DUPLICATE KEY keeps a concurrent duplicate notification
					// from aborting the whole refund while remaining idempotent.
					$inserted = $this->execute(
						'INSERT INTO %i (order_id, item_id, product_row_id, refund_id, quantity, refunded_quantity, released) VALUES (%d, %d, %d, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE refund_id = refund_id',
						[ QuotaTable::name(), $orderId, $itemId, $productId, $refundId, $restock, 0, 1 ]
					);
					if ( 0 === $inserted ) {
						continue;
					}
					if ( $restock <= 0 ) {
						continue;
					}

					// A released debit was already restored by cancellation. A later
					// refund only consumes its capacity so it cannot buy units again.
					$updates[] = [
						'item_id'  => $itemId,
						'quantity' => $held - $restock,
						'exempt'   => $exempt,
						'refunded' => $refunded + $restock,
						'released' => $released ? 1 : 0,
					];
					$product = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
					if ( ! $released && is_array( $product ) && null !== $product['remaining_quantity'] ) {
						$restore[ $productId ] = ( $restore[ $productId ] ?? 0 ) + $restock;
					}
				}

				foreach ( $restore as $productId => $quantity ) {
					$this->increaseProduct( (int) $productId, (int) $quantity );
				}
				foreach ( $updates as $update ) {
					$this->updateHold(
						$orderId,
						(int) $update['item_id'],
						(int) $update['quantity'],
						(int) $update['exempt'],
						(int) $update['refunded'],
						(int) $update['released']
					);
				}
			}
		);
	}

	/**
	 * Apply an administrator line-item quantity change to an existing hold.
	 *
	 * Only an item that already held Campaign quota is affected; a newly added
	 * order line is not given Campaign attribution by this method. Increases
	 * revalidate the locked setting (including unlimited new units) and restore
	 * only backed units on decreases. Passing zero means the line was deleted.
	 *
	 * @throws QuotaUnavailable When an increase exceeds quota or eligibility.
	 */
	public function syncItem( \WC_Order $order, \WC_Order_Item_Product $item, int $quantity ): void {
		$orderId = (int) $order->get_id();
		$itemId  = (int) $item->get_id();
		if ( $orderId <= 0 || $itemId <= 0 ) {
			return;
		}
		if ( absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) ) <= 0 ) {
			return;
		}

		$items  = $this->orderItems( $order );
		$ledger = $this->readLedger( $orderId, false );
		if ( ! $ledger['holds'] ) {
			return;
		}
		$productIds = [];
		foreach ( $ledger['holds'] as $hold ) {
			$productIds[] = (int) $hold['product_row_id'];
		}

		$this->transaction(
			function () use ( $orderId, $itemId, $quantity, $productIds, $items ): void {
				$products = $this->lockProductRows( $productIds );
				$ledger   = $this->readLedger( $orderId, true );
				$this->assertLockedProductIds( $ledger, $products );
				$this->reconcileItemIds( $orderId, $items, $ledger, $products );
				$ledger = $this->readLedger( $orderId, true );

				$hold = $ledger['holds'][ $itemId ] ?? null;
				if ( null === $hold ) {
					return;
				}
				$productId = (int) $hold['product_row_id'];
				if ( $productId > 0 && ! array_key_exists( $productId, $products ) ) {
					throw new \RuntimeException( 'Campaign quota changed while the order item was being updated.' );
				}
				$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
				$unlimited = is_array( $product ) && null === $product['remaining_quantity'];

				$change = $this->itemChange( $hold, $quantity, $unlimited );
				if ( null === $change ) {
					// Released holds are evidence of a past reservation, not a
					// request to reserve again. Re-payment owns reacquisition.
					return;
				}

				$target = (int) $change['target'];
				$exempt = (int) $change['exempt'];
				$demand = (int) $change['demand'];

				if ( $change['needs_eligibility'] ) {
					if ( ! is_array( $product ) ) {
						throw new QuotaUnavailable(
							esc_html__( 'This campaign item is no longer available.', 'now-campaign-storefronts' )
						);
					}
					$this->assertProductEligible( $productId, $product );
					if ( ! $unlimited && $demand > (int) $product['remaining_quantity'] ) {
						throw new QuotaUnavailable(
							esc_html__( 'A campaign item no longer has enough remaining quantity.', 'now-campaign-storefronts' )
						);
					}
				}

				if ( $demand > 0 ) {
					$this->decreaseProduct( $productId, $demand );
				} elseif ( $demand < 0 && is_array( $product ) && null !== $product['remaining_quantity'] ) {
					$this->increaseProduct( $productId, -$demand );
				}

				$newReleased = (int) $change['released'];
				if ( (int) $hold['quantity'] !== $target
					|| (int) $hold['exempt_quantity'] !== $exempt
					|| (int) $hold['refunded_quantity'] !== (int) $change['refunded']
					|| (int) $hold['released'] !== $newReleased ) {
					$this->updateHold( $orderId, $itemId, $target, $exempt, (int) $change['refunded'], $newReleased );
				}
			}
		);
	}

	/**
	 * Check all proposed administrator line quantities before WooCommerce writes.
	 *
	 * This uses the same active-hold calculation as syncItem() but aggregates
	 * increases per Campaign product, so a multi-line save cannot consume more
	 * than one row's remaining quantity. Released holds are ignored.
	 *
	 * @param array<int|string, int|string> $quantities Item ID => new quantity.
	 * @throws QuotaUnavailable When any increase is not allowed.
	 */
	public function previewItemChanges( \WC_Order $order, array $quantities ): void {
		$orderId = (int) $order->get_id();
		if ( $orderId <= 0 || ! $quantities ) {
			return;
		}

		$ledger = $this->readLedger( $orderId, false );
		if ( ! $ledger['holds'] ) {
			return;
		}
		$productIds = [];
		foreach ( $ledger['holds'] as $hold ) {
			$productIds[] = (int) $hold['product_row_id'];
		}

		$this->transaction(
			function () use ( $orderId, $quantities, $productIds ): void {
				$products = $this->lockProductRows( $productIds );
				$ledger   = $this->readLedger( $orderId, true );
				$this->assertLockedProductIds( $ledger, $products );

				$required = [];
				$eligible = [];
				foreach ( $quantities as $itemId => $quantity ) {
					$itemId = (int) $itemId;
					if ( $itemId <= 0 ) {
						continue;
					}
					$hold = $ledger['holds'][ $itemId ] ?? null;
					if ( null === $hold ) {
						continue;
					}
					$productId = (int) $hold['product_row_id'];
					$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
					$unlimited = is_array( $product ) && null === $product['remaining_quantity'];
					$change    = $this->itemChange( $hold, (int) $quantity, $unlimited );
					if ( null === $change ) {
						continue;
					}
					if ( $change['needs_eligibility'] ) {
						if ( ! is_array( $product ) ) {
							throw new QuotaUnavailable(
								esc_html__( 'This campaign item is no longer available.', 'now-campaign-storefronts' )
							);
						}
						$eligible[ $productId ] = $product;
					}
					if ( (int) $change['demand'] <= 0 ) {
						continue;
					}
					if ( ! is_array( $product ) || null === $product['remaining_quantity'] ) {
						continue;
					}
					$required[ $productId ] = ( $required[ $productId ] ?? 0 ) + (int) $change['demand'];
				}

				foreach ( $eligible as $productId => $product ) {
					$this->assertProductEligible( (int) $productId, $product );
				}
				foreach ( $required as $productId => $demand ) {
					$product = $products[ $productId ] ?? null;
					if ( is_array( $product ) && null !== $product['remaining_quantity'] && (int) $demand > (int) $product['remaining_quantity'] ) {
						throw new QuotaUnavailable(
							esc_html__( 'A campaign item no longer has enough remaining quantity.', 'now-campaign-storefronts' )
						);
					}
				}
			}
		);
	}

	/**
	 * Build the one quantity change used by both sync and preview.
	 *
	 * A released hold is deliberately null: saving an order line is not a new
	 * payment and must never reserve the same line again. Increases while the
	 * Campaign product is unlimited are recorded as exempt units instead of a
	 * debit; decreases release backed units only and drop exempt units.
	 *
	 * @param array<string, mixed>|null $hold      Locked hold row.
	 * @param int                       $quantity  Proposed order line quantity.
	 * @param bool                      $unlimited Whether the locked product is unlimited.
	 * @return array{product_row_id:int, current:int, refunded:int, target:int, exempt:int, released:int, demand:int, needs_eligibility:bool}|null
	 */
	private function itemChange( ?array $hold, int $quantity, bool $unlimited ): ?array {
		if ( null === $hold || 1 === (int) $hold['released'] ) {
			return null;
		}
		$current  = max( 0, (int) $hold['quantity'] );
		$exempt   = max( 0, (int) $hold['exempt_quantity'] );
		$refunded = max( 0, (int) $hold['refunded_quantity'] );
		$capacity = max( 0, max( 0, $quantity ) - $refunded );
		$evidence = $current + $exempt;

		if ( $capacity >= $evidence ) {
			$new = $capacity - $evidence;
			if ( $unlimited ) {
				$target = $current;
				$targetExempt = $exempt + $new;
				$demand = 0;
			} else {
				$target = $current + $new;
				$targetExempt = $exempt;
				$demand = $new;
			}
			$needsEligibility = $new > 0;
		} else {
			$needed   = $evidence - $capacity;
			$restored = min( $needed, $current );
			$target       = $current - $restored;
			$targetExempt = $exempt - ( $needed - $restored );
			$demand       = -$restored;
			$needsEligibility = false;
		}

		return [
			'product_row_id'    => (int) $hold['product_row_id'],
			'current'           => $current,
			'refunded'          => $refunded,
			'target'            => $target,
			'exempt'            => $targetExempt,
			'released'          => ( 0 === $target && 0 === $targetExempt ) ? 1 : 0,
			'demand'            => $demand,
			'needs_eligibility' => $needsEligibility,
		];
	}

	/**
	 * Check status, manual review and Campaign identity for new demand.
	 *
	 * Retained evidence is not revalidated when the current setting changes;
	 * only units that still require a new decision pass through this check.
	 *
	 * @param array<string, mixed> $product Locked Campaign product row.
	 * @throws QuotaUnavailable When the item is no longer sellable.
	 */
	private function assertProductEligible( int $productId, array $product ): void {
		if ( 'active' !== (string) $product['status'] ) {
			throw new QuotaUnavailable(
				esc_html__( 'This campaign item is no longer available.', 'now-campaign-storefronts' )
			);
		}
		if ( 1 === (int) $product['quota_review_required'] ) {
			throw new QuotaUnavailable(
				esc_html__( 'Campaign quantities for this item are waiting for manual review.', 'now-campaign-storefronts' )
			);
		}
		if ( null === $this->resolver->resolve( (int) $product['campaign_id'], $productId, (int) $product['product_id'], (int) $product['variation_id'] ) ) {
			throw new QuotaUnavailable(
				esc_html__( 'This campaign item is no longer eligible for the requested quantity.', 'now-campaign-storefronts' )
			);
		}
	}

	/**
	 * Collect the Campaign product rows that must be locked for a reserve.
	 *
	 * @param array<int, array<string, int>> $items Item facts.
	 * @param array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>} $ledger Ledger rows.
	 * @return list<int>
	 */
	private function reserveProductIds( array $items, array $ledger ): array {
		$productIds = [];

		// Existing evidence may still be keyed by an item ID that Woo replaced.
		// Lock every product row it references before moving it.
		foreach ( $ledger['holds'] as $hold ) {
			$productIds[] = (int) $hold['product_row_id'];
		}

		foreach ( $items as $itemId => $item ) {
			$hold = $ledger['holds'][ $itemId ] ?? null;
			if ( null === $hold && (int) $item['campaign_product_id'] > 0 ) {
				$productIds[] = (int) $item['campaign_product_id'];
			}
		}
		return $productIds;
	}

	/**
	 * Re-key existing order evidence onto the current WooCommerce item IDs.
	 *
	 * WooCommerce rebuilds persisted order items during Classic resume and
	 * Blocks/Store API cart replacement, and its bulk SQL item deletion drops
	 * the old item metadata without firing individual delete hooks. A hold can
	 * therefore only be rebound to a current line with the exact same nonempty
	 * hashed cart key and the same stable Campaign product row. There is no
	 * sequence or product-only fallback: an unmatched hold restores only its
	 * actual active debit once, then detaches its key so a later purchase
	 * cannot inherit it. Refund markers stay with the old line.
	 *
	 * @param array<int, array<string, int|string>> $items Current order item facts.
	 * @param array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>} $ledger Locked ledger rows.
	 * @param array<int, array<string, mixed>|null> $products Locked product rows; restored availability is updated in place.
	 */
	private function reconcileItemIds( int $orderId, array $items, array $ledger, array &$products ): void {
		$currentIds = array_fill_keys( array_keys( $items ), true );
		$orphans    = [];
		foreach ( $ledger['holds'] as $itemId => $hold ) {
			if ( isset( $currentIds[ $itemId ] ) ) {
				continue;
			}
			$productId = (int) $hold['product_row_id'];
			if ( $productId > 0 ) {
				$orphans[ $productId ][] = $hold;
			} else {
				$this->releaseOrphanHold( $orderId, (int) $itemId, $hold, $products );
			}
		}
		if ( ! $orphans ) {
			return;
		}

		$targets = [];
		foreach ( $items as $itemId => $item ) {
			if ( isset( $ledger['holds'][ $itemId ] ) ) {
				continue;
			}
			$productId = (int) $item['campaign_product_id'];
			$cartKey   = (string) $item['cart_key'];
			if ( $productId > 0 && '' !== $cartKey ) {
				$targets[ $productId ][] = [
					'item_id'  => (int) $itemId,
					'cart_key' => $cartKey,
				];
			}
		}

		foreach ( $orphans as $productId => $productOrphans ) {
			usort( $productOrphans, static fn( array $a, array $b ): int => (int) $a['item_id'] <=> (int) $b['item_id'] );
			$productTargets = $targets[ $productId ] ?? [];
			usort( $productTargets, static fn( array $a, array $b ): int => $a['item_id'] <=> $b['item_id'] );
			foreach ( $productOrphans as $orphan ) {
				$from = (int) $orphan['item_id'];
				$key  = (string) ( $orphan['cart_key'] ?? '' );
				$to   = null;
				if ( '' !== $key ) {
					foreach ( $productTargets as $index => $target ) {
						if ( $target['cart_key'] === $key ) {
							$to = (int) $target['item_id'];
							unset( $productTargets[ $index ] );
							break;
						}
					}
				}
				if ( null === $to ) {
					$this->releaseOrphanHold( $orderId, $from, $orphan, $products );
					continue;
				}
				if ( $from !== $to ) {
					$this->moveLedgerItem( $orderId, $from, $to );
				}
			}
		}
	}

	/**
	 * Close an unmatched hold and restore only its actual active debit once.
	 *
	 * Refund markers are intentionally left with the old line. The detached
	 * cart key prevents a later new purchase from inheriting this evidence.
	 *
	 * @param array<string, mixed>                  $hold     Orphan hold row.
	 * @param array<int, array<string, mixed>|null> $products Locked product rows; availability is updated in place.
	 */
	private function releaseOrphanHold( int $orderId, int $itemId, array $hold, array &$products ): void {
		$productId = (int) $hold['product_row_id'];
		$quantity  = 1 === (int) $hold['released'] ? 0 : max( 0, (int) $hold['quantity'] );
		$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
		if ( $quantity > 0 && is_array( $product ) && null !== $product['remaining_quantity'] ) {
			$this->increaseProduct( $productId, $quantity );
			$products[ $productId ]['remaining_quantity'] = (int) $product['remaining_quantity'] + $quantity;
		}
		$this->updateHold(
			$orderId,
			$itemId,
			0,
			0,
			max( 0, (int) $hold['refunded_quantity'] ),
			1,
			''
		);
	}

	/**
	 * Move every ledger row (hold and refund markers) to a current item ID.
	 */
	private function moveLedgerItem( int $orderId, int $fromItemId, int $toItemId ): void {
		$affected = $this->execute(
			'UPDATE %i SET item_id = %d WHERE order_id = %d AND item_id = %d',
			[ QuotaTable::name(), $toItemId, $orderId, $fromItemId ]
		);
		if ( $affected < 1 ) {
			throw new \RuntimeException( 'Campaign quota evidence could not be rebound to the current order item.' );
		}
	}

	/**
	 * Build one reserve plan for an attributed item.
	 *
	 * The line capacity is the current unrefunded quantity. Active debit and
	 * exempt units are retained evidence; only the units beyond them need a
	 * new decision. Increases are debited when the locked product is finite and
	 * recorded as exempt while it is unlimited. Decreases restore backed units
	 * only; the remainder drops exempt units without a later replay.
	 *
	 * Late-payment intent filters to a released positive-debit row and caps the
	 * capacity to its exempt + released evidence; the common math below then
	 * produces the same debit/exempt/consumed-release result.
	 *
	 * @param array<string, int|string>              $item     Item facts.
	 * @param array<string, mixed>|null              $hold     Locked hold row, if any.
	 * @param array<int, array<string, mixed>|null>  $products Locked product rows.
	 * @param bool                                   $late     Cap to released debit evidence only.
	 * @return array<string, mixed>|null
	 */
	private function reservePlan( array $item, ?array $hold, array $products, bool $late ): ?array {
		$itemId    = (int) $item['item_id'];
		$quantity  = max( 0, (int) $item['quantity'] );
		$isNew     = null === $hold;
		$refunded  = $isNew ? 0 : max( 0, (int) $hold['refunded_quantity'] );
		$released  = ! $isNew && 1 === (int) $hold['released'];
		$exempt    = $isNew ? 0 : max( 0, (int) $hold['exempt_quantity'] );
		$active    = ( ! $isNew && ! $released ) ? max( 0, (int) $hold['quantity'] ) : 0;
		$productId = $isNew ? (int) $item['campaign_product_id'] : (int) $hold['product_row_id'];

		if ( $late && ( $isNew || ! $released || max( 0, (int) $hold['quantity'] ) <= 0 ) ) {
			return null;
		}

		if ( $isNew ) {
			if ( $quantity <= 0 ) {
				return null;
			}
			$campaignId        = (int) $item['campaign_id'];
			$campaignProductId = (int) $item['campaign_product_id'];
			if ( $campaignId <= 0 && $campaignProductId <= 0 ) {
				// Ordinary WooCommerce line: no Campaign quota applies.
				return null;
			}
			if ( $campaignId <= 0 || $campaignProductId <= 0 ) {
				throw new QuotaUnavailable(
					esc_html__( 'Campaign order item data is incomplete.', 'now-campaign-storefronts' )
				);
			}
		}

		$capacity  = max( 0, $quantity - $refunded );
		if ( $late ) {
			$capacity = max( $exempt, min( $capacity, $exempt + max( 0, (int) $hold['quantity'] ) ) );
		}
		$evidence  = $active + $exempt;
		$newUnits  = max( 0, $capacity - $evidence );
		$needed    = max( 0, $evidence - $capacity );
		$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
		$target    = $active;
		$targetExempt = $exempt;
		$delta     = 0;
		$needsEligibility = false;

		if ( $newUnits > 0 ) {
			if ( ! is_array( $product ) ) {
				throw new QuotaUnavailable(
					esc_html__( 'This campaign item is no longer available.', 'now-campaign-storefronts' )
				);
			}
			$this->assertItemIdentity( $item, $product, $productId );
			if ( null === $product['remaining_quantity'] ) {
				$targetExempt = $exempt + $newUnits;
			} else {
				$target = $active + $newUnits;
				$delta  = $newUnits;
			}
			$needsEligibility = true;
		} elseif ( $needed > 0 ) {
			$restored     = min( $needed, $active );
			$target       = $active - $restored;
			$targetExempt = $exempt - ( $needed - $restored );
			$delta        = -$restored;
		}

		$closed    = 0 === $target && 0 === $targetExempt;
		$newReleased = ( $late && 0 === $newUnits ) ? 1 : ( $closed ? 1 : 0 );

		if ( ! $isNew
			&& (int) $hold['quantity'] === $target
			&& (int) $hold['exempt_quantity'] === $targetExempt
			&& (int) $hold['released'] === $newReleased ) {
			// Retained evidence already matches the current line; never charge twice.
			return null;
		}

		return [
			'item_id'            => $itemId,
			'hold'               => $hold,
			'product_row_id'     => $productId,
			'quantity'           => $target,
			'exempt_quantity'    => $targetExempt,
			'refunded'           => $refunded,
			'released'           => $newReleased,
			'cart_key'           => (string) $item['cart_key'],
			'delta'              => $delta,
			'needs_eligibility'  => $needsEligibility,
		];
	}

	/**
	 * Fail when a new decision would bind a different Campaign identity.
	 *
	 * @param array<string, int|string> $item      Item facts.
	 * @param array<string, mixed>      $product   Locked product row.
	 * @param int                       $productId Locked Campaign product row ID.
	 */
	private function assertItemIdentity( array $item, array $product, int $productId ): void {
		if ( (int) $product['campaign_id'] !== (int) $item['campaign_id']
			|| (int) $product['product_id'] !== (int) $item['product_id']
			|| (int) $product['variation_id'] !== (int) $item['variation_id']
			|| ( (int) $item['campaign_product_id'] > 0 && (int) $item['campaign_product_id'] !== $productId ) ) {
			throw new QuotaUnavailable(
				esc_html__( 'Campaign order item data is incomplete.', 'now-campaign-storefronts' )
			);
		}
	}

	/**
	 * @param array<string, mixed> $plan
	 */
	private function applyPlan( int $orderId, array $plan ): void {
		$hold     = $plan['hold'];
		$quantity = (int) $plan['quantity'];
		$exempt   = (int) $plan['exempt_quantity'];
		$refunded = (int) $plan['refunded'];
		$released = (int) $plan['released'];
		$cartKey  = (string) $plan['cart_key'];

		if ( null === $hold ) {
			if ( $quantity <= 0 && $exempt <= 0 ) {
				return;
			}
			$this->execute(
				'INSERT INTO %i (order_id, item_id, product_row_id, refund_id, quantity, exempt_quantity, refunded_quantity, released, cart_key) VALUES (%d, %d, %d, %d, %d, %d, %d, %d, %s)',
				[ QuotaTable::name(), $orderId, (int) $plan['item_id'], (int) $plan['product_row_id'], self::HOLD_REFUND_ID, $quantity, $exempt, $refunded, $released, $cartKey ]
			);
			return;
		}

		$holdKey = (string) ( $hold['cart_key'] ?? '' );
		$newKey  = '' !== $cartKey ? $cartKey : $holdKey;
		if ( (int) $hold['quantity'] === $quantity
			&& (int) $hold['exempt_quantity'] === $exempt
			&& (int) $hold['refunded_quantity'] === $refunded
			&& (int) $hold['released'] === $released
			&& $holdKey === $newKey ) {
			return;
		}
		$this->updateHold( $orderId, (int) $plan['item_id'], $quantity, $exempt, $refunded, $released, $newKey );
	}

	/**
	 * @param array<int, array<string, int>> $items Item facts.
	 */
	private function hasCampaignAttribution( array $items ): bool {
		foreach ( $items as $item ) {
			if ( (int) $item['campaign_id'] > 0 || (int) $item['campaign_product_id'] > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<int, array<string, int|string>>
	 */
	private function orderItems( \WC_Order $order ): array {
		$items = [];
		foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$cartKey = (string) $item->get_meta( OrderAttribution::CART_KEY, true );
			if ( ! preg_match( '/^[a-f0-9]{64}$/', $cartKey ) ) {
				$cartKey = '';
			}
			$items[ (int) $itemId ] = [
				'item_id'             => (int) $itemId,
				'quantity'            => max( 0, (int) $item->get_quantity() ),
				'campaign_id'         => absint( $item->get_meta( OrderAttribution::CAMPAIGN_ID, true ) ),
				'campaign_product_id' => absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) ),
				'product_id'          => absint( $item->get_product_id() ),
				'variation_id'        => absint( $item->get_variation_id() ),
				'cart_key'            => $cartKey,
			];
		}
		return $items;
	}

	/**
	 * @return array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>}
	 */
	private function readLedger( int $orderId, bool $lock ): array {
		$rows = $this->rows(
			'SELECT item_id, product_row_id, refund_id, quantity, exempt_quantity, refunded_quantity, released, cart_key FROM %i WHERE order_id = %d ORDER BY item_id ASC, refund_id ASC' . ( $lock ? ' FOR UPDATE' : '' ),
			[ QuotaTable::name(), $orderId ]
		);

		$holds   = [];
		$refunds = [];
		foreach ( $rows as $row ) {
			$itemId   = (int) $row['item_id'];
			$refundId = (int) $row['refund_id'];
			if ( self::HOLD_REFUND_ID === $refundId ) {
				$holds[ $itemId ] = $row;
			} else {
				$refunds[ $itemId ][ $refundId ] = $row;
			}
		}
		return [
			'holds'   => $holds,
			'refunds' => $refunds,
		];
	}

	/**
	 * Ensure every ledger row's Campaign product row was locked in this
	 * transaction. A row appearing after the pre-read means another request
	 * is mutating the same order; fail closed instead of writing without a lock.
	 *
	 * @param array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>} $ledger Ledger rows.
	 * @param array<int, array<string, mixed>|null> $products Locked product rows.
	 */
	private function assertLockedProductIds( array $ledger, array $products ): void {
		foreach ( $ledger['holds'] as $hold ) {
			$productId = (int) $hold['product_row_id'];
			if ( $productId > 0 && ! array_key_exists( $productId, $products ) ) {
				throw new \RuntimeException( 'Campaign quota changed while the order was being updated.' );
			}
		}
	}

	/**
	 * Lock Campaign product rows in ascending primary-ID order.
	 *
	 * @param list<int> $productIds Campaign product row IDs.
	 * @return array<int, array<string, mixed>|null> Row keyed by ID; missing rows map to null.
	 */
	private function lockProductRows( array $productIds ): array {
		$productIds = array_values( array_unique( array_filter( array_map( 'intval', $productIds ), static fn( int $id ): bool => $id > 0 ) ) );
		sort( $productIds );

		$products = [];
		foreach ( $productIds as $productId ) {
			$products[ $productId ] = null;
		}
		if ( ! $productIds ) {
			return $products;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $productIds ), '%d' ) );
		$rows         = $this->rows(
			'SELECT id, campaign_id, product_id, variation_id, remaining_quantity, quota_review_required, status FROM %i WHERE id IN (' . $placeholders . ') ORDER BY id ASC FOR UPDATE',
			array_merge( [ Table::name() ], $productIds )
		);
		foreach ( $rows as $row ) {
			$products[ (int) $row['id'] ] = $row;
		}
		return $products;
	}

	private function decreaseProduct( int $productId, int $quantity ): void {
		if ( $productId <= 0 || $quantity <= 0 ) {
			return;
		}
		$affected = $this->execute(
			'UPDATE %i SET remaining_quantity = remaining_quantity - %d WHERE id = %d AND remaining_quantity IS NOT NULL AND remaining_quantity >= %d',
			[ Table::name(), $quantity, $productId, $quantity ]
		);
		if ( 1 !== $affected ) {
			throw new \RuntimeException( 'Campaign remaining quantity could not be deducted.' );
		}
	}

	private function increaseProduct( int $productId, int $quantity ): void {
		if ( $productId <= 0 || $quantity <= 0 ) {
			return;
		}
		$affected = $this->execute(
			'UPDATE %i SET remaining_quantity = remaining_quantity + %d WHERE id = %d AND remaining_quantity IS NOT NULL',
			[ Table::name(), $quantity, $productId ]
		);
		if ( 1 !== $affected ) {
			throw new \RuntimeException( 'Campaign remaining quantity could not be restored.' );
		}
	}

	private function updateHold( int $orderId, int $itemId, int $quantity, int $exempt, int $refunded, int $released, ?string $cartKey = null ): void {
		$sql  = 'UPDATE %i SET quantity = %d, exempt_quantity = %d, refunded_quantity = %d, released = %d';
		$args = [ QuotaTable::name(), $quantity, $exempt, $refunded, $released ];
		if ( null !== $cartKey ) {
			$sql   .= ', cart_key = %s';
			$args[] = $cartKey;
		}
		$sql .= ' WHERE order_id = %d AND item_id = %d AND refund_id = %d';
		array_push( $args, $orderId, $itemId, self::HOLD_REFUND_ID );

		$affected = $this->execute( $sql, $args );
		if ( 1 !== $affected ) {
			throw new \RuntimeException( 'Campaign quota record could not be updated.' );
		}
	}

	/**
	 * Run a short transaction and always check start, commit and rollback.
	 *
	 * @param callable():void $callback Work to run inside the transaction.
	 */
	private function transaction( callable $callback ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control; no cache applies.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new \RuntimeException( 'Campaign quota transaction could not be started.' );
		}

		try {
			$callback();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control; no cache applies.
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				throw new \RuntimeException( 'Campaign quota transaction could not be committed.' );
			}
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control; no cache applies.
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous throwable is chained, not output.
				throw new \RuntimeException( 'Campaign quota transaction could not be rolled back.', 0, $error );
			}
			throw $error;
		}
	}

	/**
	 * @param list<int|string> $args Prepared values.
	 * @return list<array<string, mixed>>
	 */
	private function rows( string $sql, array $args ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are trusted; values are prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		$this->assertDatabaseOk();
		if ( ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Campaign quota rows could not be read.' );
		}
		return $rows;
	}

	/**
	 * @param list<int|string> $args Prepared values.
	 */
	private function execute( string $sql, array $args ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are trusted; values are prepared.
		$result = $wpdb->query( $wpdb->prepare( $sql, ...$args ) );
		$this->assertDatabaseOk();
		if ( false === $result ) {
			throw new \RuntimeException( 'Campaign quota operation failed.' );
		}
		return (int) $result;
	}

	private function assertDatabaseOk(): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'Campaign quota database operation failed.' );
		}
	}
}
