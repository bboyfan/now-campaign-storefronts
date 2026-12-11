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
 * - refund_id 0 is the hold row. `quantity` is the amount currently held and
 *   `refunded_quantity` is the lifetime quantity already restocked by refunds.
 *   `released = 1` is the tombstone left after a cancellation/failure release.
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
	 * Hold the current limited quantity for a persisted order.
	 *
	 * Normal checkout and explicit re-pay pass `false`: every attributed item
	 * either keeps an existing hold (idempotent), re-acquires a released hold,
	 * or creates a new hold when the Campaign product is currently limited.
	 * Late/payment callbacks pass `true`, which creates no new hold without
	 * released evidence; existing legacy holds are still reconciled and orphaned
	 * holds are returned to availability.
	 *
	 * @throws QuotaUnavailable When quota, eligibility or manual review blocks the amount.
	 */
	public function reserve( \WC_Order $order, bool $releasedOnly = false ): void {
		$orderId = (int) $order->get_id();
		if ( $orderId <= 0 ) {
			throw new \RuntimeException( 'Campaign quota requires a persisted order.' );
		}

		$items = $this->orderItems( $order );

		// Read before starting the transaction so the first consistent read
		// inside it happens after the product row locks and therefore sees the
		// latest Campaign settings.
		$ledger = $this->readLedger( $orderId, false );
		if ( $releasedOnly && ! $ledger['holds'] ) {
			return;
		}

		if ( ! $ledger['holds'] && ! $this->hasCampaignAttribution( $items ) ) {
			// Ordinary WooCommerce order: nothing to reserve and no evidence.
			return;
		}

		$productIds = $this->reserveProductIds( $items, $ledger );

		$this->transaction(
			function () use ( $orderId, $items, $releasedOnly, $productIds ): void {
				$products = $this->lockProductRows( $productIds );
				$ledger   = $this->readLedger( $orderId, true );
				$this->assertLockedProductIds( $ledger, $products );

				// Woo resumes a pending order by deleting and re-adding its items
				// (Classic) or by replacing lines from the cart (Store API). Move
				// existing evidence to the current item IDs before deciding what
				// still needs to be held, so a resumed order is not charged twice.
				$this->reconcileItemIds( $orderId, $items, $ledger, $products );
				$ledger = $this->readLedger( $orderId, true );

				if ( $releasedOnly && ! $this->ledgerHasReleasedHold( $ledger ) ) {
					return;
				}

				$plans     = [];
				$decreases = [];
				$increases = [];
				foreach ( $items as $itemId => $item ) {
					$hold = $ledger['holds'][ $itemId ] ?? null;
					if ( $releasedOnly ) {
						if ( null === $hold || 1 !== (int) $hold['released'] ) {
							continue;
						}
					}

					$plan = $this->reservePlan( $item, $hold, $products );
					if ( null === $plan ) {
						continue;
					}
					$plans[] = $plan;
					$productId = (int) $plan['product_row_id'];
					if ( $plan['delta'] > 0 ) {
						$decreases[ $productId ] = ( $decreases[ $productId ] ?? 0 ) + (int) $plan['delta'];
					} elseif ( $plan['delta'] < 0 ) {
						$increases[ $productId ] = ( $increases[ $productId ] ?? 0 ) + abs( (int) $plan['delta'] );
					}
				}

				foreach ( $decreases as $productId => $quantity ) {
					$product = $products[ $productId ] ?? null;
					if ( ! is_array( $product ) || null === $product['remaining_quantity'] ) {
						continue;
					}
					if ( (int) $quantity > (int) $product['remaining_quantity'] ) {
						throw new QuotaUnavailable(
							esc_html__( 'A campaign item no longer has enough remaining quantity.', 'now-campaign-storefronts' )
						);
					}
				}

				foreach ( $decreases as $productId => $quantity ) {
					$this->decreaseProduct( (int) $productId, (int) $quantity );
				}
				foreach ( $increases as $productId => $quantity ) {
					$this->increaseProduct( (int) $productId, (int) $quantity );
				}

				foreach ( $plans as $plan ) {
					$this->applyReservePlan( $orderId, $plan );
				}
			}
		);
	}

	/**
	 * Restore the quantity still held by a cancelled or failed order.
	 *
	 * Repeating the event is a no-op. When the Campaign product is currently
	 * unlimited (NULL) the numeric value is left untouched, but the hold is
	 * still closed so a later limited setting cannot replay the old amount.
	 * Product rows are located by their stable primary ID; a removed or purged
	 * row is never replaced with a different Campaign product row.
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
					$quantity  = max( 0, (int) $hold['quantity'] );
					$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
					if ( $quantity > 0 && is_array( $product ) && null !== $product['remaining_quantity'] ) {
						$restore[ $productId ] = ( $restore[ $productId ] ?? 0 ) + $quantity;
					}
					$updates[] = [
						'item_id'  => (int) $itemId,
						'refunded' => max( 0, (int) $hold['refunded_quantity'] ),
					];
				}

				foreach ( $restore as $productId => $quantity ) {
					$this->increaseProduct( (int) $productId, (int) $quantity );
				}
				foreach ( $updates as $update ) {
					$this->updateHold( $orderId, (int) $update['item_id'], 0, (int) $update['refunded'], 1 );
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
					$refunded  = max( 0, (int) $hold['refunded_quantity'] );
					$lineQty   = $lineQuantities[ $itemId ] ?? ( $held + $refunded );

					// Never restore more than the confirmed restocked lifetime
					// room, and never restore more than the line still holds.
					$restock = min( (int) $requestedQuantity, max( 0, $lineQty - $refunded ) );
					if ( ! $released ) {
						$restock = min( $restock, $held );
					}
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

					$updates[] = [
						'item_id'  => $itemId,
						'quantity' => $released ? 0 : $held - $restock,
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
	 * check the current remaining quantity and eligibility, decreases restore
	 * only the difference. Passing zero means the line was deleted.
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

				$change = $this->itemChange( $ledger['holds'][ $itemId ] ?? null, $quantity );
				if ( null === $change ) {
					// Released holds are evidence of a past reservation, not a
					// request to reserve again. Re-payment owns reacquisition.
					return;
				}

				$productId = (int) $change['product_row_id'];
				if ( $productId > 0 && ! array_key_exists( $productId, $products ) ) {
					throw new \RuntimeException( 'Campaign quota changed while the order item was being updated.' );
				}
				$product  = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
				$target   = (int) $change['target'];
				$demand   = (int) $change['demand'];
				$closed   = (bool) $change['closed'];

				if ( $demand > 0 ) {
					if ( ! is_array( $product ) || null === $product['remaining_quantity'] ) {
						// Unlimited or purged: there is no number to adjust. Close
						// the hold conservatively instead of restoring an amount
						// that was never deducted.
						$target = 0;
						$demand = 0;
					} else {
						$this->assertProductIncrease( $productId, $product, $demand );
						$this->decreaseProduct( $productId, $demand );
					}
				} elseif ( $demand < 0 && is_array( $product ) && null !== $product['remaining_quantity'] ) {
					$this->increaseProduct( $productId, -$demand );
				}

				$newReleased = $closed ? 1 : 0;
				if ( (int) $change['current'] !== $target || $closed ) {
					$this->updateHold( $orderId, $itemId, $target, (int) $change['refunded'], $newReleased );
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
				foreach ( $quantities as $itemId => $quantity ) {
					$itemId = (int) $itemId;
					if ( $itemId <= 0 ) {
						continue;
					}
					$change = $this->itemChange( $ledger['holds'][ $itemId ] ?? null, (int) $quantity );
					if ( null === $change || (int) $change['demand'] <= 0 ) {
						continue;
					}
					$productId = (int) $change['product_row_id'];
					$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
					if ( ! is_array( $product ) || null === $product['remaining_quantity'] ) {
						continue;
					}
					$required[ $productId ] = ( $required[ $productId ] ?? 0 ) + (int) $change['demand'];
				}

				foreach ( $required as $productId => $demand ) {
					$product = $products[ $productId ] ?? null;
					if ( is_array( $product ) && null !== $product['remaining_quantity'] ) {
						$this->assertProductIncrease( (int) $productId, $product, (int) $demand );
					}
				}
			}
		);
	}

	/**
	 * Build the one quantity change used by both sync and preview.
	 *
	 * A released hold is deliberately null: saving an order line is not a new
	 * payment and must never reserve the same line again.
	 *
	 * @param array<string, mixed>|null $hold Locked hold row.
	 * @return array{product_row_id:int, current:int, refunded:int, target:int, demand:int, closed:bool}|null
	 */
	private function itemChange( ?array $hold, int $quantity ): ?array {
		if ( null === $hold || 1 === (int) $hold['released'] ) {
			return null;
		}
		$current  = max( 0, (int) $hold['quantity'] );
		$refunded = max( 0, (int) $hold['refunded_quantity'] );
		$newQty   = max( 0, $quantity );
		$target   = $newQty > 0 ? max( 0, $newQty - $refunded ) : 0;
		return [
			'product_row_id' => (int) $hold['product_row_id'],
			'current'        => $current,
			'refunded'       => $refunded,
			'target'         => $target,
			'demand'         => $target - $current,
			'closed'         => 0 === $newQty,
		];
	}

	/**
	 * @param array<string, mixed> $product Locked finite Campaign product row.
	 * @throws QuotaUnavailable When the row cannot cover the demand.
	 */
	private function assertProductIncrease( int $productId, array $product, int $demand ): void {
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
		if ( $demand > (int) $product['remaining_quantity'] ) {
			throw new QuotaUnavailable(
				esc_html__( 'A campaign item no longer has enough remaining quantity.', 'now-campaign-storefronts' )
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
	 * Classic `woocommerce_resume_order` and Store API cart replacement delete
	 * and recreate order items. Hold rows keep the old item ID, so this method
	 * moves the hold plus its refund markers to the matching current item for
	 * the same Campaign product row. Only a one-to-one move is needed to stay
	 * idempotent: when every current item is covered, no new deduction is made;
	 * when an item remains uncovered, no orphan is left for that product.
	 *
	 * @param array<int, array<string, int>> $items Current order item facts.
	 * @param array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>} $ledger Locked ledger rows.
	 * @param array<int, array<string, mixed>|null> $products Locked product rows.
	 */
	private function reconcileItemIds( int $orderId, array $items, array $ledger, array $products ): void {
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
			if ( $productId > 0 ) {
				$targets[ $productId ][] = (int) $itemId;
			}
		}

		foreach ( $orphans as $productId => $productOrphans ) {
			usort( $productOrphans, static fn( array $a, array $b ): int => (int) $a['item_id'] <=> (int) $b['item_id'] );
			$productTargets = $targets[ $productId ] ?? [];
			sort( $productTargets );
			foreach ( $productOrphans as $index => $orphan ) {
				$from = (int) $orphan['item_id'];
				if ( ! isset( $productTargets[ $index ] ) ) {
					// The original line no longer exists and no current line can
					// inherit its hold. Return the still-held units instead of
					// permanently stranding Campaign quota.
					$this->releaseOrphanHold( $orderId, $from, $orphan, $products );
					continue;
				}
				$to = $productTargets[ $index ];
				if ( $from !== $to ) {
					$this->moveLedgerItem( $orderId, $from, $to );
				}
			}
		}
	}

	/**
	 * Close an unmatched hold and restore its still-held quantity.
	 *
	 * @param array<string, mixed>                  $hold     Orphan hold row.
	 * @param array<int, array<string, mixed>|null> $products Locked product rows.
	 */
	private function releaseOrphanHold( int $orderId, int $itemId, array $hold, array $products ): void {
		if ( 1 === (int) $hold['released'] ) {
			return;
		}
		$productId = (int) $hold['product_row_id'];
		$quantity  = max( 0, (int) $hold['quantity'] );
		$product   = $productId > 0 ? ( $products[ $productId ] ?? null ) : null;
		if ( $quantity > 0 && is_array( $product ) && null !== $product['remaining_quantity'] ) {
			$this->increaseProduct( $productId, $quantity );
		}
		$this->updateHold( $orderId, $itemId, 0, max( 0, (int) $hold['refunded_quantity'] ), 1 );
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
	 * @param array<string, int>        $item     Item facts.
	 * @param array<string, mixed>|null $hold     Locked hold row, if any.
	 * @param array<int, array<string, mixed>|null> $products Locked product rows.
	 * @return array<string, mixed>|null
	 */
	private function reservePlan( array $item, ?array $hold, array $products ): ?array {
		$itemId    = (int) $item['item_id'];
		$quantity  = max( 0, (int) $item['quantity'] );
		$isNew     = null === $hold;
		$refunded  = $isNew ? 0 : max( 0, (int) $hold['refunded_quantity'] );
		$released  = ! $isNew && 1 === (int) $hold['released'];
		$current   = ( ! $isNew && ! $released ) ? max( 0, (int) $hold['quantity'] ) : 0;
		$productId = $isNew ? (int) $item['campaign_product_id'] : (int) $hold['product_row_id'];

		if ( $isNew ) {
			if ( $quantity <= 0 ) {
				return null;
			}
			$campaignId         = (int) $item['campaign_id'];
			$campaignProductId  = (int) $item['campaign_product_id'];
			if ( $campaignId <= 0 && $campaignProductId <= 0 ) {
				// Ordinary WooCommerce line: no Campaign quota applies.
				return null;
			}
			if ( $campaignId <= 0 || $campaignProductId <= 0 ) {
				throw new QuotaUnavailable(
					esc_html__( 'Campaign order item data is incomplete.', 'now-campaign-storefronts' )
				);
			}
			$target = $quantity;
		} else {
			$target = max( 0, $quantity - $refunded );
		}

		$delta = $target - $current;
		if ( 0 === $delta && ! $released ) {
			// Retained hold already matches the current line; never charge twice.
			return null;
		}

		$product = $products[ $productId ] ?? null;

		if ( ! is_array( $product ) || null === $product['remaining_quantity'] ) {
			if ( $isNew ) {
				if ( ! is_array( $product ) ) {
					throw new QuotaUnavailable(
						esc_html__( 'This campaign item is no longer available.', 'now-campaign-storefronts' )
					);
				}
				// Unlimited checkout never creates a ledger entry.
				return null;
			}
			if ( $released ) {
				// Nothing to re-acquire while unlimited or purged; settle the
				// tombstone but do not create a numeric hold.
				$target = 0;
			} elseif ( $delta > 0 ) {
				// Cannot add an unbacked amount; keep the existing hold.
				$target = $current;
			}
			$delta = 0;
		} elseif ( $delta > 0 ) {
			// The locked row, not a non-locking resolver read, confirms the
			// state used for the final quantity decision.
			if ( $isNew
				&& ( (int) $product['campaign_id'] !== (int) $item['campaign_id']
					|| (int) $product['product_id'] !== (int) $item['product_id']
					|| (int) $product['variation_id'] !== (int) $item['variation_id'] ) ) {
				throw new QuotaUnavailable(
					esc_html__( 'Campaign order item data is incomplete.', 'now-campaign-storefronts' )
				);
			}
			$this->assertProductIncrease( $productId, $product, $delta );
		}

		return [
			'item_id'        => $itemId,
			'hold'           => $hold,
			'product_row_id' => $productId,
			'target'         => $target,
			'delta'          => $delta,
			'refunded'       => $refunded,
		];
	}

	/**
	 * @param array<string, mixed> $plan
	 */
	private function applyReservePlan( int $orderId, array $plan ): void {
		$hold     = $plan['hold'];
		$target   = (int) $plan['target'];
		$refunded = (int) $plan['refunded'];
		if ( null === $hold ) {
			if ( $target <= 0 ) {
				return;
			}
			$this->execute(
				'INSERT INTO %i (order_id, item_id, product_row_id, refund_id, quantity, refunded_quantity, released) VALUES (%d, %d, %d, %d, %d, %d, %d)',
				[ QuotaTable::name(), $orderId, (int) $plan['item_id'], (int) $plan['product_row_id'], self::HOLD_REFUND_ID, $target, 0, 0 ]
			);
			return;
		}

		if ( (int) $hold['quantity'] === $target && 0 === (int) $hold['released'] ) {
			return;
		}
		$this->updateHold( $orderId, (int) $plan['item_id'], $target, $refunded, 0 );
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
	 * @return array<int, array<string, int>>
	 */
	private function orderItems( \WC_Order $order ): array {
		$items = [];
		foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$items[ (int) $itemId ] = [
				'item_id'             => (int) $itemId,
				'quantity'            => max( 0, (int) $item->get_quantity() ),
				'campaign_id'         => absint( $item->get_meta( OrderAttribution::CAMPAIGN_ID, true ) ),
				'campaign_product_id' => absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) ),
				'product_id'          => absint( $item->get_product_id() ),
				'variation_id'        => absint( $item->get_variation_id() ),
			];
		}
		return $items;
	}

	/**
	 * @return array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>}
	 */
	private function readLedger( int $orderId, bool $lock ): array {
		$rows = $this->rows(
			'SELECT item_id, product_row_id, refund_id, quantity, refunded_quantity, released FROM %i WHERE order_id = %d ORDER BY item_id ASC, refund_id ASC' . ( $lock ? ' FOR UPDATE' : '' ),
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
	 * @param array{holds: array<int, array<string, mixed>>, refunds: array<int, array<int, array<string, mixed>>>} $ledger Ledger rows.
	 */
	private function ledgerHasReleasedHold( array $ledger ): bool {
		foreach ( $ledger['holds'] as $hold ) {
			if ( 1 === (int) $hold['released'] ) {
				return true;
			}
		}
		return false;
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

	private function updateHold( int $orderId, int $itemId, int $quantity, int $refunded, int $released ): void {
		$affected = $this->execute(
			'UPDATE %i SET quantity = %d, refunded_quantity = %d, released = %d WHERE order_id = %d AND item_id = %d AND refund_id = %d',
			[ QuotaTable::name(), $quantity, $refunded, $released, $orderId, $itemId, self::HOLD_REFUND_ID ]
		);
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
