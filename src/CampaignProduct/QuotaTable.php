<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Per-order-item Campaign quota ledger.
 *
 * One row per order line and refund. Rows are owned by the Campaign Product row
 * they reserved against, so removing and re-adding a product keeps the same
 * ledger identity until the Campaign itself is permanently deleted.
 */
final class QuotaTable {
	public static function name(): string {
		global $wpdb;
		return $wpdb->prefix . 'nowcastf_quota';
	}
}
