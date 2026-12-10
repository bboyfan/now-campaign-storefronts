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

	public function report( int $campaignId, ?string $after = null, ?string $before = null ): array {
		$memoKey = $campaignId . '|' . (string) $after . '|' . (string) $before;
		if ( isset( $this->memo[ $memoKey ] ) ) {
			return $this->memo[ $memoKey ];
		}

		$reportStatuses = array_values( array_unique( array_merge( wc_get_is_paid_statuses(), [ 'refunded', 'cancelled' ] ) ) );
		$summary = [
			'orders'            => 0,
			'units'             => 0,
			'refunded_units'    => 0,
			'campaign_subtotal' => 0.0,
			'discount'          => 0.0,
			'refund'            => 0.0,
			'net_sales'         => 0.0,
			'pending_orders'    => $this->pendingCount( $campaignId ),
			'cancelled_orders'  => 0,
			'refunded_orders'   => 0,
		];

		foreach ( CampaignOrderQuery::forCampaign( $campaignId, $reportStatuses, $after, $before ) as $order ) {
			$matched = false;
			$hasRefund = false;
			$cancelled = 'cancelled' === $order->get_status();
			foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
				if ( absint( $item->get_meta( OrderAttribution::CAMPAIGN_ID, true ) ) !== $campaignId ) {
					continue;
				}
				$matched = true;
				if ( $cancelled ) {
					continue;
				}
				$quantity = (int) $item->get_quantity();
				$campaignPrice = (float) $item->get_meta( OrderAttribution::CAMPAIGN_PRICE, true );
				$campaignSubtotal = $campaignPrice * $quantity;
				$lineNet = (float) $item->get_total();
				$refund = abs( (float) $order->get_total_refunded_for_item( $itemId ) );
				$refundQty = abs( (int) $order->get_qty_refunded_for_item( $itemId ) );
				$hasRefund = $hasRefund || $refund > 0;

				$summary['units'] += $quantity;
				$summary['refunded_units'] += $refundQty;
				$summary['campaign_subtotal'] += $campaignSubtotal;
				$summary['discount'] += max( 0, $campaignSubtotal - $lineNet );
				$summary['refund'] += $refund;
				$summary['net_sales'] += $lineNet - $refund;
			}
			if ( $matched ) {
				if ( $cancelled ) {
					$summary['cancelled_orders']++;
				} else {
					$summary['orders']++;
					if ( $hasRefund ) {
						$summary['refunded_orders']++;
					}
				}
			}
		}

		foreach ( [ 'campaign_subtotal', 'discount', 'refund', 'net_sales' ] as $moneyKey ) {
			$summary[ $moneyKey ] = (float) wc_format_decimal( $summary[ $moneyKey ], wc_get_price_decimals() );
		}
		$this->memo[ $memoKey ] = $summary;
		return $summary;
	}

	private function pendingCount( int $campaignId ): int {
		return count( CampaignOrderQuery::forCampaign( $campaignId, [ 'pending', 'on-hold' ] ) );
	}
}
