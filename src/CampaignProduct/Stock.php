<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cart quantity helper for Campaign Products.
 *
 * WooCommerce remains authoritative for physical stock and the quota ledger in
 * Quota owns Campaign availability. This class only answers how many units of
 * one Campaign Product are currently in the cart, so add/update validation and
 * the final checkout transaction agree on the requested quantity.
 */
final class Stock {
	public function quantityInCart( int $campaignProductId ): int {
		if ( $campaignProductId <= 0 || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}
		$quantity = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( absint( $item[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ?? 0 ) === $campaignProductId ) {
				$quantity += max( 0, (int) ( $item['quantity'] ?? 0 ) );
			}
		}
		return $quantity;
	}
}
