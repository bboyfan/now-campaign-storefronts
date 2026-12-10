<?php

namespace Bboyfan\NowCampaignStorefronts\Reporting;

use Bboyfan\NowCampaignStorefronts\Order\CampaignOrderQuery;
use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CampaignReportService {
	/** @var array<string, array<string, int|float>> */
	private array $memo = [];

	/** @var array<int, int> */
	private array $pendingMemo = [];

	public function report( int $campaignId, ?string $after = null, ?string $before = null ): array {
		$memoKey = $campaignId . '|' . (string) $after . '|' . (string) $before;
		if ( isset( $this->memo[ $memoKey ] ) ) {
			return $this->memo[ $memoKey ];
		}

		$summary = $this->walk( $campaignId, $after, $before, false )['summary'];
		$summary['pending_orders'] = $this->pendingOrders( $campaignId );
		$this->roundMoney( $summary );
		$this->memo[ $memoKey ] = $summary;
		return $summary;
	}

	/**
	 * Return summary and product rows from one paid-order traversal.
	 *
	 * @return array{summary: array<string, int|float>, products: list<array<string, int|float|string>>}
	 */
	public function detailed( int $campaignId ): array {
		$result = $this->walk( $campaignId, null, null, true );
		$summary = $result['summary'];
		$summary['pending_orders'] = $this->pendingOrders( $campaignId );
		$this->roundMoney( $summary );
		usort( $result['products'], static fn( array $a, array $b ): int => $b['net_sales'] <=> $a['net_sales'] );

		return [
			'summary'  => $summary,
			'products' => $result['products'],
		];
	}

	public function invalidate( ?int $campaignId = null ): void {
		if ( null === $campaignId ) {
			$this->memo = [];
			$this->pendingMemo = [];
			return;
		}
		$prefix = $campaignId . '|';
		foreach ( array_keys( $this->memo ) as $key ) {
			if ( str_starts_with( $key, $prefix ) ) {
				unset( $this->memo[ $key ] );
			}
		}
		unset( $this->pendingMemo[ $campaignId ] );
	}

	/**
	 * @return array{summary: array<string, int|float>, products: list<array<string, int|float|string>>}
	 */
	private function walk( int $campaignId, ?string $after, ?string $before, bool $withProducts ): array {
		$reportStatuses = array_values( array_unique( array_merge( wc_get_is_paid_statuses(), [ 'refunded', 'cancelled' ] ) ) );
		$summary = [
			'orders'            => 0,
			'units'             => 0,
			'refunded_units'    => 0,
			'campaign_subtotal' => 0.0,
			'discount'          => 0.0,
			'refund'            => 0.0,
			'net_sales'         => 0.0,
			'pending_orders'    => 0,
			'cancelled_orders'  => 0,
			'refunded_orders'   => 0,
		];
		$products = [];

		CampaignOrderQuery::each(
			$campaignId,
			$reportStatuses,
			function ( \WC_Order $order ) use ( &$summary, &$products, $campaignId, $withProducts ): void {
				$status = str_replace( 'wc-', '', $order->get_status() );
				$cancelled = 'cancelled' === $status;
				$pending = in_array( $status, [ 'pending', 'on-hold' ], true );
				$matched = false;
				$hasRefund = false;

				foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
					if ( absint( $item->get_meta( OrderAttribution::CAMPAIGN_ID, true ) ) !== $campaignId ) {
						continue;
					}
					$matched = true;
					if ( $cancelled || $pending ) {
						continue;
					}

					$quantity = max( 0, (int) $item->get_quantity() );
					$campaignPrice = (float) $item->get_meta( OrderAttribution::CAMPAIGN_PRICE, true );
					$campaignSubtotal = $campaignPrice * $quantity;
					$lineNet = (float) $item->get_total();
					$refund = abs( (float) $order->get_total_refunded_for_item( $itemId ) );
					$refundQty = abs( (int) $order->get_qty_refunded_for_item( $itemId ) );
					$hasRefund = $hasRefund || $refund > 0 || $refundQty > 0;

					$summary['units'] += $quantity;
					$summary['refunded_units'] += $refundQty;
					$summary['campaign_subtotal'] += $campaignSubtotal;
					$summary['discount'] += max( 0, $campaignSubtotal - $lineNet );
					$summary['refund'] += $refund;
					$summary['net_sales'] += $lineNet - $refund;

					if ( ! $withProducts ) {
						continue;
					}
					$campaignProductId = absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) );
					$key = $campaignProductId > 0 ? 'campaign-product-' . $campaignProductId : 'order-item-' . $itemId;
					if ( ! isset( $products[ $key ] ) ) {
						$products[ $key ] = [
							'campaign_product_id' => $campaignProductId,
							'name'                => $this->displayName( $item ),
							'units'               => 0,
							'refunded_units'      => 0,
							'net_units'           => 0,
							'net_sales'           => 0.0,
						];
					}
					$products[ $key ]['units'] += $quantity;
					$products[ $key ]['refunded_units'] += $refundQty;
					$products[ $key ]['net_units'] += max( 0, $quantity - $refundQty );
					$products[ $key ]['net_sales'] += $lineNet - $refund;
				}

				if ( ! $matched ) {
					return;
				}
				if ( $cancelled ) {
					$summary['cancelled_orders']++;
					return;
				}
				if ( $pending ) {
					return;
				}
				$summary['orders']++;
				if ( $hasRefund ) {
					$summary['refunded_orders']++;
				}
			},
			$after,
			$before
		);

		$products = array_values( $products );
		foreach ( $products as &$product ) {
			$product['net_sales'] = (float) wc_format_decimal( $product['net_sales'], wc_get_price_decimals() );
		}
		unset( $product );

		return [
			'summary'  => $summary,
			'products' => $products,
		];
	}

	private function pendingOrders( int $campaignId ): int {
		if ( isset( $this->pendingMemo[ $campaignId ] ) ) {
			return $this->pendingMemo[ $campaignId ];
		}
		$count = 0;
		CampaignOrderQuery::each(
			$campaignId,
			[ 'pending', 'on-hold' ],
			static function ( \WC_Order $order ) use ( &$count, $campaignId ): void {
				foreach ( $order->get_items( 'line_item' ) as $item ) {
					if ( absint( $item->get_meta( OrderAttribution::CAMPAIGN_ID, true ) ) === $campaignId ) {
						$count++;
						return;
					}
				}
			}
		);
		$this->pendingMemo[ $campaignId ] = $count;
		return $count;
	}

	/**
	 * @param array<string, int|float> $summary
	 */
	private function roundMoney( array &$summary ): void {
		foreach ( [ 'campaign_subtotal', 'discount', 'refund', 'net_sales' ] as $moneyKey ) {
			$summary[ $moneyKey ] = (float) wc_format_decimal( $summary[ $moneyKey ], wc_get_price_decimals() );
		}
	}

	private function displayName( \WC_Order_Item_Product $item ): string {
		$name = sanitize_text_field( $item->get_name() );
		$product = $item->get_product();
		$variation = $product instanceof \WC_Product_Variation
			? trim( wp_strip_all_tags( wc_get_formatted_variation( $product, true, false, false ) ) )
			: $this->snapshotVariationLabel( $item );
		$variation = preg_replace( '/\s+/', ' ', $variation );
		if ( $variation !== '' && false === stripos( $name, $variation ) ) {
			$name .= ' · ' . $variation;
		}
		return $name;
	}

	private function snapshotVariationLabel( \WC_Order_Item_Product $item ): string {
		$parent = wc_get_product( $item->get_product_id() );
		$attributeKeys = $parent instanceof \WC_Product ? array_keys( $parent->get_attributes() ) : [];
		$parts = [];
		foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
			$key = (string) ( $meta->key ?? '' );
			$value = trim( wp_strip_all_tags( (string) ( $meta->display_value ?? '' ) ) );
			$isAttribute = in_array( $key, $attributeKeys, true ) || str_starts_with( $key, 'attribute_' ) || str_starts_with( $key, 'pa_' );
			if ( ! $isAttribute || '' === $value ) {
				continue;
			}
			$label = trim( wp_strip_all_tags( (string) ( $meta->display_key ?? $key ) ) );
			$parts[] = '' !== $label ? $label . ': ' . $value : $value;
		}
		return implode( ', ', array_unique( $parts ) );
	}
}
