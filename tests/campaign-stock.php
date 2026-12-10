<?php
/**
 * Local WP-CLI integration check for Campaign quota, pause and reporting.
 *
 * Run from the WordPress root:
 * wp eval-file wp-content/plugins/now-campaign-storefronts/tests/campaign-stock.php
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WP-CLI integration script.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}
if ( ! class_exists( 'WooCommerce' ) ) {
	WP_CLI::error( 'WooCommerce must be active.' );
}

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\Campaign\Meta;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Service as CampaignProductService;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Stock;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Service as CampaignSectionService;
use Bboyfan\NowCampaignStorefronts\Integration\Bricks\Query\CampaignProductsQuery;
use Bboyfan\NowCampaignStorefronts\Order\CampaignOrderQuery;
use Bboyfan\NowCampaignStorefronts\Order\OrderCampaignIndex;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;
use Bboyfan\NowCampaignStorefronts\Reporting\CampaignReportService;

$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$suffix  = wp_generate_password( 8, false, false );
$created = [
	'products'  => [],
	'orders'    => [],
	'campaign'  => 0,
	'campaigns' => [],
];

try {
	$product = new \WC_Product_Simple();
	$product->set_name( 'NOW Campaign Stock Test ' . $suffix );
	$product->set_regular_price( '100' );
	$product->set_status( 'publish' );
	$product->save();
	$created['products'][] = $product->get_id();

	$campaignId = wp_insert_post(
		[
			'post_type'   => 'nowcastf_campaign',
			'post_status' => 'publish',
			'post_title'  => 'NOW Campaign Stock Test ' . $suffix,
			'post_name'   => 'now-campaign-stock-test-' . strtolower( $suffix ),
		],
		true
	);
	if ( is_wp_error( $campaignId ) ) {
		throw new RuntimeException( $campaignId->get_error_message() );
	}
	$created['campaign'] = (int) $campaignId;
	$created['campaigns'][] = (int) $campaignId;

	$campaigns      = new CampaignRepository();
	$sections       = new CampaignSectionRepository();
	$sectionService = new CampaignSectionService( $sections, $campaigns );
	$sectionId      = $sectionService->ensureDefault( $campaignId );
	$products       = new CampaignProductRepository();
	$productService = new CampaignProductService( $products, new ProductAdapter(), $campaigns );
	$productService->replace(
		$campaignId,
		[
			[
				'saleable_id'    => $product->get_id(),
				'section_id'     => $sectionId,
				'campaign_price' => '90',
				'campaign_limit' => 5,
				'status'         => 'active',
				'display_order'  => 0,
			],
		],
		false
	);
	$campaignProduct = $products->forCampaign( $campaignId )[0] ?? null;
	$check( $campaignProduct instanceof \Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct, 'Campaign product was created.' );
	$check( $campaignProduct && 5 === $campaignProduct->campaignLimit, 'Campaign limit was persisted.' );

	$stock = new Stock( $products, $campaigns );
	$check( 5 === $stock->remaining( $campaignProduct ), 'A fresh campaign starts with the full limit.' );

	$makeOrder = static function ( string $status = 'completed' ) use ( $campaignId, $campaignProduct, $product ): \WC_Order {
		$order = wc_create_order( [ 'status' => $status ] );
		$item  = new \WC_Order_Item_Product();
		$item->set_product_id( $product->get_id() );
		$item->set_variation_id( 0 );
		$item->set_quantity( 2 );
		$item->set_name( $product->get_name() );
		$item->set_total( 180 );
		$item->add_meta_data( '_woo_campaign_id', $campaignId );
		$item->add_meta_data( '_woo_campaign_product_id', $campaignProduct->id );
		$item->add_meta_data( '_woo_campaign_price', '90' );
		$item->add_meta_data( '_woo_campaign_base_price', '100' );
		$item->add_meta_data( '_woo_campaign_title', get_the_title( $campaignId ) );
		$item->add_meta_data( '_woo_campaign_slug', get_post_field( 'post_name', $campaignId ) );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->save();
		( new OrderCampaignIndex() )->index( $order );
		return $order;
	};

	$order = $makeOrder();
	$created['orders'][] = $order->get_id();
	$stock = new Stock( $products, $campaigns );
	$check( 3 === $stock->remaining( $campaignProduct ), 'A completed order consumes Campaign quota.' );

	$report = ( new CampaignReportService() )->report( $campaignId );
	$check( 1 === (int) $report['orders'], 'Report counts a paid campaign order.' );
	$check( 2 === (int) $report['units'], 'Report counts campaign units.' );

	$pendingOrder = $makeOrder( 'pending' );
	$created['orders'][] = $pendingOrder->get_id();
	$report = ( new CampaignReportService() )->report( $campaignId );
	$check( 1 === (int) $report['pending_orders'], 'Report counts pending campaign orders in the same pass.' );
	$pendingOrder->delete( true );

	update_post_meta( $campaignId, Meta::ARCHIVED, 1 );
	$check( ! $campaigns->isActive( $campaignId ), 'Paused Campaign stops campaign availability.' );
	$check( 'paused' === $campaigns->state( $campaignId )['status'], 'Paused Campaign has a paused lifecycle state.' );
	$storeOrder = $makeOrder( 'pending' );
	$created['orders'][] = $storeOrder->get_id();
	$storeRejected = false;
	try {
		( new Stock( $products, $campaigns ) )->validateStoreApiOrder( $storeOrder );
	} catch ( Throwable $error ) {
		$storeRejected = true;
	}
	$check( $storeRejected, 'Store API checkout rejects a paused Campaign.' );
	$storeOrder->delete( true );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false !== stripos( $rendered, 'paused' ), 'Storefront explains that the Campaign is paused.' );
	update_post_meta( $campaignId, Meta::ARCHIVED, 0 );

	$order->set_status( 'cancelled' );
	$order->save();
	$report = ( new CampaignReportService() )->report( $campaignId );
	$check( 0 === (int) $report['orders'], 'Cancelled orders are not counted as paid orders.' );
	$check( 1 === (int) $report['cancelled_orders'], 'Report counts cancelled campaign orders.' );
	$stock = new Stock( $products, $campaigns );
	$check( 0 === (int) ( $stock->soldByCampaign( $campaignId )[ $campaignProduct->id ] ?? 0 ), 'Cancelled orders release Campaign quota.' );
	$check( 5 === $stock->remaining( $campaignProduct ), 'Cancelled orders restore Campaign quota.' );

	global $wpdb;
	$wpdb->update( $wpdb->prefix . 'nowcastf_sections', [ 'status' => 'paused' ], [ 'id' => $sectionId ], [ '%s' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false === strpos( $rendered, $product->get_name() ), 'A paused section does not leak its products into another section.' );
	$resolver = new \Bboyfan\NowCampaignStorefronts\Pricing\CampaignPriceResolver( $campaigns, $products, $sections );
	$bricksQuery = new CampaignProductsQuery( $products, $sections, $campaigns );
	$bricksProducts = static function ( int $bricksCampaignId ) use ( $bricksQuery ): array {
		global $post;
		$previous = $post;
		$post     = get_post( $bricksCampaignId );
		try {
			$items = $bricksQuery->run( [], (object) [ 'object_type' => CampaignProductsQuery::TYPE ] );
			return is_array( $items ) ? $items : [];
		} finally {
			$post = $previous;
		}
	};
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'A paused section is not purchasable.' );
	$wpdb->update( $wpdb->prefix . 'nowcastf_sections', [ 'status' => 'active' ], [ 'id' => $sectionId ], [ '%s' ], [ '%d' ] );

	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => 999999 ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false !== strpos( $rendered, $product->get_name() ), 'An orphaned section still renders in the first active section.' );
	$check( null !== $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'An orphaned section remains purchasable.' );
	$bricksOrphan = $bricksProducts( $campaignId );
	$check( 1 === count( $bricksOrphan ) && $campaignProduct->id === $bricksOrphan[0]->id, 'Bricks keeps an orphaned section product in the first active section.' );
	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => $sectionId ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );

	$otherCampaignId = wp_insert_post(
		[
			'post_type'   => 'nowcastf_campaign',
			'post_status' => 'publish',
			'post_title'  => 'NOW Campaign Section Owner ' . $suffix,
			'post_name'   => 'now-campaign-section-owner-' . strtolower( $suffix ),
		],
		true
	);
	$check( ! is_wp_error( $otherCampaignId ), 'A second Campaign was created for section checks.' );
	if ( ! is_wp_error( $otherCampaignId ) ) {
		$created['campaigns'][] = (int) $otherCampaignId;
		$otherSectionId = $sectionService->ensureDefault( $otherCampaignId );
		$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => $otherSectionId ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );
		$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
		$check( false === strpos( $rendered, $product->get_name() ), 'A section belonging to another Campaign is not rendered.' );
		$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'A section belonging to another Campaign is not purchasable.' );
		$check( [] === $bricksProducts( $campaignId ), 'Bricks excludes a section belonging to another Campaign.' );
		$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => $sectionId ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );
	}

	$wpdb->update( $wpdb->prefix . 'nowcastf_sections', [ 'status' => 'paused' ], [ 'campaign_id' => $campaignId ], [ '%s' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false === strpos( $rendered, $product->get_name() ), 'All-paused Sections do not resurrect products through fallback.' );
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'A product in an all-paused Campaign is not purchasable.' );
	$check( [] === $bricksProducts( $campaignId ), 'Bricks excludes every product when all Sections are paused.' );

	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => 999999 ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false === strpos( $rendered, $product->get_name() ), 'All-paused Sections do not adopt a missing section.' );
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'A missing section in an all-paused Campaign is not purchasable.' );
	$check( [] === $bricksProducts( $campaignId ), 'Bricks excludes a missing section when all Sections are paused.' );

	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => 0 ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false === strpos( $rendered, $product->get_name() ), 'All-paused Sections do not adopt an unassigned product.' );
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'An unassigned product in an all-paused Campaign is not purchasable.' );
	$check( [] === $bricksProducts( $campaignId ), 'Bricks excludes an unassigned product when all Sections are paused.' );

	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'section_id' => $sectionId ], [ 'id' => $campaignProduct->id ], [ '%d' ], [ '%d' ] );
	$wpdb->update( $wpdb->prefix . 'nowcastf_sections', [ 'status' => 'active' ], [ 'campaign_id' => $campaignId ], [ '%s' ], [ '%d' ] );

	$legacyCampaignId = wp_insert_post(
		[
			'post_type'   => 'nowcastf_campaign',
			'post_status' => 'publish',
			'post_title'  => 'NOW Campaign Without Sections ' . $suffix,
			'post_name'   => 'now-campaign-without-sections-' . strtolower( $suffix ),
		],
		true
	);
	$check( ! is_wp_error( $legacyCampaignId ), 'A Campaign without Sections was created.' );
	if ( ! is_wp_error( $legacyCampaignId ) ) {
		$created['campaigns'][] = (int) $legacyCampaignId;
		$productService->replace(
			(int) $legacyCampaignId,
			[
				[
					'saleable_id'    => $product->get_id(),
					'section_id'     => 0,
					'campaign_price' => '90',
					'campaign_limit' => 0,
					'status'         => 'active',
					'display_order'  => 0,
				],
			],
			false
		);
		$legacyProduct = $products->forCampaign( (int) $legacyCampaignId )[0] ?? null;
		$check( $legacyProduct instanceof \Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct, 'A product was assigned to a Campaign without Sections.' );
		if ( $legacyProduct instanceof \Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct ) {
			$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $legacyCampaignId . '"]' );
			$check( false !== strpos( $rendered, 'data-campaign-section="0"' ), 'A Campaign without Sections keeps the synthetic section.' );
			$check( false !== strpos( $rendered, $product->get_name() ), 'A Campaign without Sections renders its products.' );
			$check( null !== $resolver->resolve( (int) $legacyCampaignId, $legacyProduct->id, $product->get_id(), 0 ), 'A Campaign without Sections keeps its products purchasable.' );
			$legacyBricks = $bricksProducts( (int) $legacyCampaignId );
			$check( 1 === count( $legacyBricks ) && $legacyProduct->id === $legacyBricks[0]->id, 'Bricks lists products when the Campaign has no Sections.' );
		}
	}

	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'status' => 'paused' ], [ 'id' => $campaignProduct->id ], [ '%s' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false === strpos( $rendered, $product->get_name() ), 'A paused campaign product is not rendered.' );
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'A paused campaign product is not purchasable.' );
	$wpdb->update( $wpdb->prefix . 'nowcastf_products', [ 'status' => 'active' ], [ 'id' => $campaignProduct->id ], [ '%s' ], [ '%d' ] );

	update_post_meta( $campaignId, Meta::START_AT, time() + 100 );
	update_post_meta( $campaignId, Meta::END_AT, time() + 200 );
	$check( 'scheduled' === $campaigns->state( $campaignId )['status'], 'A future schedule is reported as scheduled.' );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false !== stripos( $rendered, 'starts on' ), 'Storefront explains the scheduled start time.' );
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'A scheduled Campaign is not purchasable.' );

	update_post_meta( $campaignId, Meta::START_AT, time() - 200 );
	update_post_meta( $campaignId, Meta::END_AT, time() - 100 );
	$check( 'expired' === $campaigns->state( $campaignId )['status'], 'A past schedule is reported as expired.' );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false !== stripos( $rendered, 'ended' ), 'Storefront explains that the Campaign ended.' );
	$check( null === $resolver->resolve( $campaignId, $campaignProduct->id, $product->get_id(), 0 ), 'An expired Campaign is not purchasable.' );

	update_post_meta( $campaignId, Meta::START_AT, time() + 100 );
	update_post_meta( $campaignId, Meta::END_AT, time() + 50 );
	$check( 'invalid' === $campaigns->state( $campaignId )['status'], 'An inverted schedule is reported as invalid.' );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false !== stripos( $rendered, 'invalid' ), 'Storefront explains an invalid schedule.' );
	delete_post_meta( $campaignId, Meta::START_AT );
	delete_post_meta( $campaignId, Meta::END_AT );

	$refundOrder = $makeOrder();
	$created['orders'][] = $refundOrder->get_id();
	$refundItem = current( $refundOrder->get_items( 'line_item' ) );
	$refund = wc_create_refund(
		[
			'amount'      => 90,
			'reason'      => 'NOW Campaign stock test',
			'order_id'    => $refundOrder->get_id(),
			'line_items'  => [
				$refundItem->get_id() => [
					'qty'          => 1,
					'refund_total' => 90,
				],
			],
		]
	);
	$check( ! is_wp_error( $refund ), 'A partial refund was created for the report check.' );
	$report = ( new CampaignReportService() )->report( $campaignId );
	$check( 1 === (int) $report['orders'], 'The refunded order remains a paid order.' );
	$check( 1 === (int) $report['refunded_orders'], 'Report counts an order with a partial refund.' );
	$check( 1 === (int) $report['refunded_units'], 'Report counts a refunded campaign unit.' );
	$stock = new Stock( $products, $campaigns );
	$check( 1 === (int) ( $stock->soldByCampaign( $campaignId )[ $campaignProduct->id ] ?? 0 ), 'A partial refund releases one Campaign unit.' );

	$pendingForDate = $makeOrder( 'pending' );
	$created['orders'][] = $pendingForDate->get_id();
	$filteredReport = ( new CampaignReportService() )->report( $campaignId, '2099-01-01', '2099-01-02' );
	$check( 0 === (int) $filteredReport['orders'], 'Date-filtered report excludes out-of-range paid orders.' );
	$check( 1 === (int) $filteredReport['pending_orders'], 'Pending Campaign orders are not narrowed by report date filters.' );
	$pendingForDate->delete( true );

	$qtyRefundOrder = $makeOrder();
	$created['orders'][] = $qtyRefundOrder->get_id();
	$qtyRefundItem = current( $qtyRefundOrder->get_items( 'line_item' ) );
	$qtyRefund = wc_create_refund(
		[
			'amount'     => 0,
			'reason'     => 'NOW Campaign quantity-only refund test',
			'order_id'   => $qtyRefundOrder->get_id(),
			'line_items' => [
				$qtyRefundItem->get_id() => [
					'qty'          => 1,
					'refund_total' => 0,
				],
			],
		]
	);
	$check( ! is_wp_error( $qtyRefund ), 'A quantity-only refund was created for the report check.' );
	$report = ( new CampaignReportService() )->report( $campaignId );
	$check( 2 === (int) $report['refunded_orders'], 'Report counts quantity-only refunds without a refund amount.' );
	$check( 2 === (int) $report['refunded_units'], 'Report counts the quantity-only refunded unit.' );

	$bulkOrders = [];
	for ( $index = 0; $index < 105; $index++ ) {
		$bulkOrder = $makeOrder();
		$bulkOrders[] = $bulkOrder;
		$created['orders'][] = $bulkOrder->get_id();
	}
	$cancelId = $bulkOrders[49]->get_id();
	$laterId  = $bulkOrders[100]->get_id();
	$seenIds  = [];
	$first    = true;
	CampaignOrderQuery::each(
		$campaignId,
		[ 'completed' ],
		static function ( \WC_Order $order ) use ( &$seenIds, &$first, $cancelId ): void {
			$seenIds[] = $order->get_id();
			if ( $first ) {
				$first = false;
				$cancel = wc_get_order( $cancelId );
				if ( $cancel instanceof \WC_Order ) {
					$cancel->set_status( 'cancelled' );
					$cancel->save();
				}
			}
		}
	);
	$check( in_array( $laterId, $seenIds, true ), 'A status change in an earlier batch does not skip a later Campaign order.' );
	$check( count( $seenIds ) >= 100, 'Campaign order traversal remains bounded and continues past one batch.' );

	$siteTimezone = (string) get_option( 'timezone_string' );
	$siteOffset   = (string) get_option( 'gmt_offset' );
	update_option( 'timezone_string', 'America/Los_Angeles' );
	update_option( 'gmt_offset', '-8' );
	try {
		$datedOrder = $makeOrder();
		$created['orders'][] = $datedOrder->get_id();
		$datedOrder->set_date_created( gmmktime( 2, 0, 0, 1, 15, 2098 ) );
		$datedOrder->save();

		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-14', '2098-01-14' );
		$check( 1 === (int) $report['orders'], 'A local date-only report includes an order inside that GMT day.' );
		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-15', '2098-01-15' );
		$check( 0 === (int) $report['orders'], 'A local date-only report excludes the previous GMT day.' );

		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-14 18:00', null );
		$check( 1 === (int) $report['orders'], 'A local report time is converted before the GMT comparison.' );
		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-14 18:01', null );
		$check( 0 === (int) $report['orders'], 'A later local report time excludes the earlier GMT order.' );

		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-14T18:00:00-08:00', null );
		$check( 1 === (int) $report['orders'], 'A report time with an explicit offset is normalized to GMT.' );
		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-15T02:00:00Z', null );
		$check( 1 === (int) $report['orders'], 'A UTC report time is compared against the GMT order date.' );

		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-14 18:00', '2098-01-14 18:00' );
		$check( 1 === (int) $report['orders'], 'A local report end time is converted before the GMT comparison.' );
		$report = ( new CampaignReportService() )->report( $campaignId, '2098-01-14 18:00', '2098-01-14 17:59:59' );
		$check( 0 === (int) $report['orders'], 'An earlier local report end time excludes the GMT order.' );
	} finally {
		update_option( 'timezone_string', $siteTimezone );
		update_option( 'gmt_offset', $siteOffset );
	}
} catch ( Throwable $error ) {
	$failures[] = $error->getMessage();
} finally {
	foreach ( $created['orders'] as $orderId ) {
		$order = wc_get_order( $orderId );
		if ( $order ) {
			$order->delete( true );
		}
	}
	foreach ( $created['campaigns'] as $campaignIdToDelete ) {
		wp_delete_post( (int) $campaignIdToDelete, true );
	}
	foreach ( $created['products'] as $productId ) {
		$product = wc_get_product( $productId );
		if ( $product ) {
			$product->delete( true );
		}
	}
}

if ( $failures ) {
	WP_CLI::error( implode( "\n", $failures ) );
}
WP_CLI::success( 'Campaign stock, pause and report checks passed.' );
