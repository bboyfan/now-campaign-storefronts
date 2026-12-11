<?php
/**
 * Local WP-CLI integration check for Campaign quota, pause and reporting.
 *
 * Exercises the real WooCommerce order/refund APIs, the Campaign quota ledger,
 * and the storefront, section, schedule and report regressions. SQL failures are
 * injected through the WordPress `query` filter; nothing outside the fixtures is
 * modified.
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
use Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Quota;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\QuotaTable;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\QuotaUnavailable;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Service as CampaignProductService;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Table as CampaignProductTable;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Service as CampaignSectionService;
use Bboyfan\NowCampaignStorefronts\Integration\Bricks\Query\CampaignProductsQuery;
use Bboyfan\NowCampaignStorefronts\Order\CampaignOrderQuery;
use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;
use Bboyfan\NowCampaignStorefronts\Order\OrderCampaignIndex;
use Bboyfan\NowCampaignStorefronts\Order\QuotaLifecycle;
use Bboyfan\NowCampaignStorefronts\Pricing\CampaignPriceResolver;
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
global $wpdb;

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
				'saleable_id'        => $product->get_id(),
				'section_id'         => $sectionId,
				'campaign_price'     => '90',
				'remaining_quantity' => 5,
				'status'             => 'active',
				'display_order'      => 0,
			],
		],
		false
	);
	$campaignProduct = $products->forCampaign( $campaignId )[0] ?? null;
	$check( $campaignProduct instanceof CampaignProduct, 'Campaign product was created.' );
	$check( $campaignProduct && 5 === $campaignProduct->remainingQuantity, 'Campaign remaining quantity was persisted.' );
	$check( $campaignProduct && ! $campaignProduct->quotaReviewRequired, 'A fresh Campaign item does not require quota review.' );

	$resolver = new CampaignPriceResolver( $campaigns, $products, $sections );
	$quota    = new Quota( $resolver );

	if ( ! $campaignProduct instanceof CampaignProduct ) {
		throw new RuntimeException( 'The Campaign item fixture is missing.' );
	}

	$remainingFor = static function ( int $campaignProductId ) use ( $products ): ?int {
		$row = $products->find( $campaignProductId, true );
		return $row?->remainingQuantity;
	};
	$setQuota = static function ( int $campaignProductId, ?int $remaining, int $review = 0 ) use ( $wpdb ): void {
		$result = $wpdb->update(
			CampaignProductTable::name(),
			[
				'remaining_quantity'    => $remaining,
				'quota_review_required' => $review,
			],
			[ 'id' => $campaignProductId ],
			[ '%d', '%d' ],
			[ '%d' ]
		);
		if ( false === $result ) {
			throw new RuntimeException( 'Could not set the Campaign quota fixture.' );
		}
	};
	$ledgerFor = static function ( int $orderId ) use ( $wpdb ): array {
		$table = QuotaTable::name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY item_id ASC, refund_id ASC", $orderId ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : [];
	};
	$ledgerCountFor = static function ( int $orderId ) use ( $wpdb ): int {
		$table = QuotaTable::name();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $orderId ) );
	};
	$holdsFor = static function ( int $orderId ) use ( $ledgerFor ): array {
		return array_values(
			array_filter(
				$ledgerFor( $orderId ),
				static fn( array $row ): bool => 0 === (int) $row['refund_id']
			)
		);
	};
	$holdCountFor = static fn( int $orderId ): int => count( $holdsFor( $orderId ) );
	$dropOrder    = static function ( \WC_Order $order ) use ( $wpdb ): void {
		$wpdb->delete( QuotaTable::name(), [ 'order_id' => $order->get_id() ], [ '%d' ] );
		$order->delete( true );
	};

	$makeOrderFor = static function (
		int $campaignIdForOrder,
		int $campaignProductId,
		int $saleableProductId,
		int $quantity,
		string $status = 'completed'
	): \WC_Order {
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product_id( $saleableProductId );
		$item->set_variation_id( 0 );
		$item->set_quantity( $quantity );
		$item->set_name( (string) get_the_title( $saleableProductId ) );
		$item->set_total( $quantity * 90 );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_ID, $campaignIdForOrder );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_PRODUCT_ID, $campaignProductId );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_PRICE, '90' );
		$item->add_meta_data( OrderAttribution::BASE_PRICE, '100' );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_TITLE, get_the_title( $campaignIdForOrder ) );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_SLUG, get_post_field( 'post_name', $campaignIdForOrder ) );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();
		if ( 'pending' !== $status ) {
			$order->set_status( $status );
			$order->save();
		}
		( new OrderCampaignIndex() )->index( $order );
		return $order;
	};

	$makeOrder = static function ( string $status = 'completed', int $quantity = 2, bool $attributed = true ) use ( $campaignId, $campaignProduct, $product, $makeOrderFor ): \WC_Order {
		if ( ! $attributed ) {
			$order = wc_create_order();
			$item  = new \WC_Order_Item_Product();
			$item->set_product_id( $product->get_id() );
			$item->set_variation_id( 0 );
			$item->set_quantity( $quantity );
			$item->set_name( $product->get_name() );
			$item->set_total( $quantity * 100 );
			$order->add_item( $item );
			$order->calculate_totals();
			$order->save();
			if ( 'pending' !== $status ) {
				$order->set_status( $status );
				$order->save();
			}
			return $order;
		}
		return $makeOrderFor( $campaignId, $campaignProduct->id, $product->get_id(), $quantity, $status );
	};

	// A limited Campaign item starts with exactly its remaining quantity.
	$check(
		5 === $remainingFor( $campaignProduct->id ),
		'A fresh Campaign item starts with its remaining quantity.'
	);

	// A committed order holds quota, and replaying the same persisted order is
	// idempotent (no second deduction, no second ledger row).
	$order = $makeOrder();
	$created['orders'][] = $order->get_id();
	$quota->reserve( $order );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'A committed order deducts Campaign quota.' );
	$check( 1 === $holdCountFor( $order->get_id() ), 'A committed order writes one quota hold row.' );
	$holdRows = $holdsFor( $order->get_id() );
	$check( 2 === (int) ( $holdRows[0]['quantity'] ?? 0 ) && 0 === (int) ( $holdRows[0]['released'] ?? 0 ), 'The quota hold records the unrefunded quantity.' );

	$quota->reserve( $order );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'Replaying the same order does not deduct quota twice.' );
	$check( 1 === $holdCountFor( $order->get_id() ), 'Replaying the same order keeps a single hold row.' );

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
		$quota->reserve( $storeOrder );
	} catch ( QuotaUnavailable $error ) {
		$storeRejected = true;
	}
	$check( $storeRejected, 'Quota reservation rejects a paused Campaign.' );
	$check( 0 === $ledgerCountFor( $storeOrder->get_id() ), 'A rejected paused Campaign order leaves no quota row.' );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'A rejected paused Campaign order leaves quota untouched.' );
	$storeOrder->delete( true );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false !== stripos( $rendered, 'paused' ), 'Storefront explains that the Campaign is paused.' );
	update_post_meta( $campaignId, Meta::ARCHIVED, 0 );

	$order->set_status( 'cancelled' );
	$order->save();
	$report = ( new CampaignReportService() )->report( $campaignId );
	$check( 0 === (int) $report['orders'], 'Cancelled orders are not counted as paid orders.' );
	$check( 1 === (int) $report['cancelled_orders'], 'Report counts cancelled campaign orders.' );
	$check( 5 === $remainingFor( $campaignProduct->id ), 'Cancelling an order restores Campaign quota.' );
	$cancelledRows = $holdsFor( $order->get_id() );
	$check( 1 === (int) ( $cancelledRows[0]['released'] ?? 0 ), 'Cancelling an order closes the quota hold.' );
	$quota->release( $order );
	$check( 5 === $remainingFor( $campaignProduct->id ), 'Releasing an already released order is a no-op.' );

	// A cancelled order can still be saved through the native admin item editor.
	// That save must not turn the released evidence back into a new hold.
	$cancelledItem = current( $order->get_items( 'line_item' ) );
	if ( $cancelledItem instanceof \WC_Order_Item_Product ) {
		if ( ! function_exists( 'wc_save_order_items' ) ) {
			require_once WP_PLUGIN_DIR . '/woocommerce/includes/admin/wc-admin-functions.php';
		}
		$cancelledItemId = (int) $cancelledItem->get_id();
		wc_save_order_items(
			$order->get_id(),
			[
				'order_item_id'       => [ $cancelledItemId ],
				'order_item_qty'      => [ $cancelledItemId => 2 ],
				'order_item_name'     => [ $cancelledItemId => $cancelledItem->get_name() ],
				'order_item_tax_class' => [ $cancelledItemId => '' ],
				'line_total'          => [ $cancelledItemId => $cancelledItem->get_total() ],
				'line_subtotal'       => [ $cancelledItemId => $cancelledItem->get_subtotal() ],
				'line_tax'            => [ $cancelledItemId => 0 ],
				'line_subtotal_tax'   => [ $cancelledItemId => 0 ],
			]
		);
		$check( 5 === $remainingFor( $campaignProduct->id ), 'Saving a cancelled order item does not reacquire released Campaign quota.' );
		$cancelledRows = $holdsFor( $order->get_id() );
		$check( 1 === (int) ( $cancelledRows[0]['released'] ?? 0 ), 'Saving a cancelled order item leaves its hold released.' );
	}

	$wpdb->update( $wpdb->prefix . 'nowcastf_sections', [ 'status' => 'paused' ], [ 'id' => $sectionId ], [ '%s' ], [ '%d' ] );
	$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $campaignId . '"]' );
	$check( false === strpos( $rendered, $product->get_name() ), 'A paused section does not leak its products into another section.' );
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
					'saleable_id'        => $product->get_id(),
					'section_id'         => 0,
					'campaign_price'     => '90',
					'remaining_quantity' => 5,
					'status'             => 'active',
					'display_order'      => 0,
				],
			],
			false
		);
		$legacyProduct = $products->forCampaign( (int) $legacyCampaignId )[0] ?? null;
		$check( $legacyProduct instanceof CampaignProduct, 'A product was assigned to a Campaign without Sections.' );
		if ( $legacyProduct instanceof CampaignProduct ) {
			$rendered = do_shortcode( '[nowcastf_products campaign_id="' . $legacyCampaignId . '"]' );
			$check( false !== strpos( $rendered, 'data-campaign-section="0"' ), 'A Campaign without Sections keeps the synthetic section.' );
			$check( false !== strpos( $rendered, $product->get_name() ), 'A Campaign without Sections renders its products.' );
			$check( null !== $resolver->resolve( (int) $legacyCampaignId, $legacyProduct->id, $product->get_id(), 0 ), 'A Campaign without Sections keeps its products purchasable.' );
			$legacyBricks = $bricksProducts( (int) $legacyCampaignId );
			$check( 1 === count( $legacyBricks ) && $legacyProduct->id === $legacyBricks[0]->id, 'Bricks lists products when the Campaign has no Sections.' );

			// Removing and re-adding the same saleable keeps the stable Campaign
			// Product row, its remaining quantity and its outstanding holds.
			$identityOrder = $makeOrderFor( (int) $legacyCampaignId, $legacyProduct->id, $product->get_id(), 2 );
			$created['orders'][] = $identityOrder->get_id();
			$quota->reserve( $identityOrder );
			$check( 3 === $remainingFor( $legacyProduct->id ), 'A no-Section Campaign item holds quota normally.' );

			$productService->replace( (int) $legacyCampaignId, [], false );
			$check( [] === $products->forCampaign( (int) $legacyCampaignId ), 'A removed Campaign item disappears from the storefront rows.' );
			$check( 3 === $remainingFor( $legacyProduct->id ), 'Removing a Campaign item keeps its remaining quantity on the stable row.' );

			$removedOrder = $makeOrderFor( (int) $legacyCampaignId, $legacyProduct->id, $product->get_id(), 1 );
			$created['orders'][] = $removedOrder->get_id();
			$removedRejected = false;
			try {
				$quota->reserve( $removedOrder );
			} catch ( QuotaUnavailable $error ) {
				$removedRejected = true;
			}
			$check( $removedRejected, 'A removed Campaign item cannot reacquire quota.' );
			$check( 3 === $remainingFor( $legacyProduct->id ), 'A removed Campaign item is not deducted for a new order.' );
			$removedOrder->delete( true );

			// Release works while the row is a removed tombstone.
			$quota->release( $identityOrder );
			$check( 5 === $remainingFor( $legacyProduct->id ), 'Cancelling an order restores quota even while its Campaign item is removed.' );

			$productService->replace(
				(int) $legacyCampaignId,
				[
					[
						'saleable_id'    => $product->get_id(),
						'section_id'     => 0,
						'campaign_price' => '90',
						'status'         => 'active',
						'display_order'  => 0,
					],
				],
				false
			);
			$readdedProduct = $products->forCampaign( (int) $legacyCampaignId )[0] ?? null;
			$check( $readdedProduct instanceof CampaignProduct && $legacyProduct->id === $readdedProduct->id, 'Re-adding the same product restores the same stable Campaign row.' );
			$check( 5 === $remainingFor( $legacyProduct->id ), 'Re-adding without an explicit quantity preserves the remaining quantity.' );
			$check( $readdedProduct && ! $readdedProduct->quotaReviewRequired, 'Re-adding preserves the cleared quota review state.' );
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

	/*
	 * Refund intent comes from the WooCommerce refund arguments, never from the
	 * refund status or amount. Restocking refunds restore only the unrefunded
	 * quantity that the order still held; amount-only and no-restock refunds do
	 * nothing.
	 */
	$setQuota( $campaignProduct->id, 10 );
	$refundOrder = $makeOrder( 'completed', 3 );
	$created['orders'][] = $refundOrder->get_id();
	$quota->reserve( $refundOrder );
	$check( 7 === $remainingFor( $campaignProduct->id ), 'The refund fixture holds three Campaign units.' );
	$refundItem = current( $refundOrder->get_items( 'line_item' ) );
	$check( $refundItem instanceof \WC_Order_Item_Product, 'The refund fixture has a line item.' );
	$refundId = 0;
	if ( $refundItem instanceof \WC_Order_Item_Product ) {
		$refund = wc_create_refund(
			[
				'amount'         => 90,
				'reason'         => 'NOW Campaign restock refund test',
				'order_id'       => $refundOrder->get_id(),
				'restock_items'  => true,
				'line_items'     => [
					$refundItem->get_id() => [
						'qty'          => 1,
						'refund_total' => 90,
					],
				],
			]
		);
		$check( ! is_wp_error( $refund ), 'A restocking partial refund was created.' );
		if ( ! is_wp_error( $refund ) ) {
			$refundId = (int) $refund->get_id();
			$check( 8 === $remainingFor( $campaignProduct->id ), 'A restocking partial refund releases only the refunded quantity.' );
			$check( 1 === $holdCountFor( $refundOrder->get_id() ), 'The restocking refund keeps one hold row plus its refund marker.' );
			$holdRows = $holdsFor( $refundOrder->get_id() );
			$check( 2 === (int) ( $holdRows[0]['quantity'] ?? 0 ), 'The refunded unit is removed from the held quantity.' );
			$check( 1 === (int) ( $holdRows[0]['refunded_quantity'] ?? 0 ), 'The refunded quantity is recorded on the hold.' );

			// Replaying the same refund notification, even through the ledger API
			// with the original Woo arguments, must not restore twice.
			$quota->refund(
				$refundOrder->get_id(),
				$refundId,
				[
					$refundItem->get_id() => [
						'qty'          => 1,
						'refund_total' => 90,
					],
				]
			);
			$check( 8 === $remainingFor( $campaignProduct->id ), 'Replaying a refund ID does not restore quota twice.' );

			$amountOnly = wc_create_refund(
				[
					'amount'   => 10,
					'reason'   => 'NOW Campaign amount-only refund test',
					'order_id' => $refundOrder->get_id(),
				]
			);
			$check( ! is_wp_error( $amountOnly ), 'An amount-only refund was created.' );
			$check( 8 === $remainingFor( $campaignProduct->id ), 'An amount-only refund does not restore Campaign quota.' );

			$noRestock = wc_create_refund(
				[
					'amount'        => 90,
					'reason'        => 'NOW Campaign no-restock refund test',
					'order_id'      => $refundOrder->get_id(),
					'restock_items' => false,
					'line_items'    => [
						$refundItem->get_id() => [
							'qty'          => 1,
							'refund_total' => 90,
						],
					],
				]
			);
			$check( ! is_wp_error( $noRestock ), 'A quantity refund without restock intent was created.' );
			$check( 8 === $remainingFor( $campaignProduct->id ), 'A quantity refund without restock intent does not restore Campaign quota.' );

			$report = ( new CampaignReportService() )->report( $campaignId );
			$check( 2 === (int) $report['refunded_units'], 'Report counts refunded units from the real Woo refund records.' );

			// Cancelling restores only the still-held quantity, and a later refund
			// notification cannot replay the already-refunded unit.
			$refundOrder->set_status( 'cancelled' );
			$refundOrder->save();
			$check( 10 === $remainingFor( $campaignProduct->id ), 'Cancelling after a partial refund restores only the held remainder.' );
			$quota->refund(
				$refundOrder->get_id(),
				$refundId,
				[ $refundItem->get_id() => [ 'qty' => 1, 'refund_total' => 90 ] ]
			);
			$check( 10 === $remainingFor( $campaignProduct->id ), 'A refund notification after cancellation does not restore the held remainder again.' );

			// Re-paying a released order reacquires the unrefunded quantity only.
			$quota->reserve( $refundOrder );
			$check( 8 === $remainingFor( $campaignProduct->id ), 'Re-paying a partially refunded order reacquires only the unrefunded quantity.' );
			$holdRows = $holdsFor( $refundOrder->get_id() );
			$check( 2 === (int) ( $holdRows[0]['quantity'] ?? 0 ) && 0 === (int) ( $holdRows[0]['released'] ?? 0 ), 'Re-paying reopens the hold at the unrefunded quantity.' );
			$quota->release( $refundOrder );
			$check( 10 === $remainingFor( $campaignProduct->id ), 'The reacquired hold can be released again.' );
		}
	}

	// Zero is sold out; it is not the old unlimited zero.
	$setQuota( $campaignProduct->id, 0 );
	$zeroOrder = $makeOrder( 'completed', 1 );
	$created['orders'][] = $zeroOrder->get_id();
	$zeroRejected = false;
	try {
		$quota->reserve( $zeroOrder );
	} catch ( QuotaUnavailable $error ) {
		$zeroRejected = true;
	}
	$check( $zeroRejected, 'A zero remaining quantity refuses quota.' );
	$check( 0 === $remainingFor( $campaignProduct->id ), 'A refused zero-quantity order leaves zero unchanged.' );
	$check( 0 === $ledgerCountFor( $zeroOrder->get_id() ), 'A refused zero-quantity order leaves no ledger row.' );

	// NULL is unlimited: attributed and ordinary orders hold no quota rows.
	$setQuota( $campaignProduct->id, null );
	$unlimitedOrder = $makeOrder( 'completed', 3 );
	$created['orders'][] = $unlimitedOrder->get_id();
	$quota->reserve( $unlimitedOrder );
	$check( null === $remainingFor( $campaignProduct->id ), 'An unlimited Campaign item stays unlimited after checkout.' );
	$check( 0 === $ledgerCountFor( $unlimitedOrder->get_id() ), 'An unlimited attributed order creates no quota rows.' );

	$normalOrder = $makeOrder( 'completed', 2, false );
	$created['orders'][] = $normalOrder->get_id();
	$quota->reserve( $normalOrder );
	$check( 0 === $ledgerCountFor( $normalOrder->get_id() ), 'An ordinary store order creates no Campaign quota rows.' );
	$check( null === $remainingFor( $campaignProduct->id ), 'An ordinary store order does not change Campaign quota.' );

	// Limited -> unlimited -> limited must not replay an amount released while
	// unlimited, and must not back-charge an order created while unlimited.
	$setQuota( $campaignProduct->id, 3 );
	$transitionOrder = $makeOrder( 'completed', 2 );
	$created['orders'][] = $transitionOrder->get_id();
	$quota->reserve( $transitionOrder );
	$check( 1 === $remainingFor( $campaignProduct->id ), 'A limited order holds quota before the Campaign becomes unlimited.' );
	$setQuota( $campaignProduct->id, null );
	$quota->release( $transitionOrder );
	$check( null === $remainingFor( $campaignProduct->id ), 'Releasing while unlimited leaves the unlimited value untouched.' );
	$transitionRows = $holdsFor( $transitionOrder->get_id() );
	$check( 1 === (int) ( $transitionRows[0]['released'] ?? 0 ), 'Releasing while unlimited still closes the hold.' );
	$setQuota( $campaignProduct->id, 3 );
	$quota->release( $transitionOrder );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'A closed hold is not replayed when the Campaign becomes limited again.' );

	// Failure releases the hold once; re-pay reacquires it in full.
	$setQuota( $campaignProduct->id, 5 );
	$rePayOrder = $makeOrder( 'completed', 2 );
	$created['orders'][] = $rePayOrder->get_id();
	$quota->reserve( $rePayOrder );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'The re-pay fixture holds two units.' );
	$quota->release( $rePayOrder );
	$check( 5 === $remainingFor( $campaignProduct->id ), 'A failed payment releases the held quantity once.' );
	$quota->release( $rePayOrder );
	$check( 5 === $remainingFor( $campaignProduct->id ), 'Repeating the release is a no-op.' );
	$quota->reserve( $rePayOrder );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'Re-paying reacquires the released quantity.' );
	$quota->reserve( $rePayOrder );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'Re-paying the same persisted order does not double hold.' );

	// releasedOnly applies only to an order with released evidence.
	$neverHeld = $makeOrder( 'completed', 1 );
	$created['orders'][] = $neverHeld->get_id();
	$quota->reserve( $neverHeld, true );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'releasedOnly does not hold an order that never held quota.' );
	$check( 0 === $ledgerCountFor( $neverHeld->get_id() ), 'releasedOnly leaves no ledger row for an unheld order.' );

	// Late payment reacquires only when current quota allows it.
	$quota->release( $rePayOrder );
	$setQuota( $campaignProduct->id, 1 );
	$lateRejected = false;
	try {
		$quota->reserve( $rePayOrder, true );
	} catch ( QuotaUnavailable $error ) {
		$lateRejected = true;
	}
	$check( $lateRejected, 'A late payment is refused when the released quantity no longer fits.' );
	$check( 1 === $remainingFor( $campaignProduct->id ), 'A refused late payment leaves quota unchanged.' );
	$quota->release( $rePayOrder ); // Still released; keeps the assertion below about no partial writes.
	$setQuota( $campaignProduct->id, 2 );
	$quota->reserve( $rePayOrder, true );
	$check( 0 === $remainingFor( $campaignProduct->id ), 'A late payment reacquires the released quantity when quota allows it.' );
	$quota->release( $rePayOrder );
	$check( 2 === $remainingFor( $campaignProduct->id ), 'The reacquired late-payment hold can be released.' );

	// A pending order that failed to acquire quota must not become exempt just
	// because WooCommerce resumes it. The first evaluation records requirement;
	// a later finite edit must leave an unlimited order non-retroactive.
	$testGateway = new class extends \WC_Payment_Gateway {
		public function __construct() {
			$this->id          = 'nowcastf_test_gateway';
			$this->title       = 'NOW test gateway';
			$this->enabled     = 'yes';
			$this->has_fields  = false;
		}

		public function process_payment( $order_id ) {
			return [ 'result' => 'success', 'redirect' => '' ];
		}
	};
	$gatewayFilter = static function ( array $gateways ) use ( $testGateway ): array {
		$gateways[ $testGateway->id ] = $testGateway;
		return $gateways;
	};
	add_filter( 'woocommerce_available_payment_gateways', $gatewayFilter );
	$lifecycle = new QuotaLifecycle( $quota, $products );

	$setQuota( $campaignProduct->id, 1 );
	$retryOrder = $makeOrder( 'pending', 2 );
	$created['orders'][] = $retryOrder->get_id();
	$retryOrder->set_payment_method( $testGateway->id );
	$retryOrder->save();
	$firstRejected = false;
	try {
		$lifecycle->reserveClassicOrder( $retryOrder->get_id(), [], $retryOrder );
	} catch ( QuotaUnavailable $error ) {
		$firstRejected = true;
	}
	$check( $firstRejected, 'A new finite order is refused when its full quantity cannot be held.' );
	$check( '1' === (string) $retryOrder->get_meta( QuotaLifecycle::QUOTA_REQUIRED_META, true ), 'A finite checkout records that quota is required.' );
	$check( 0 === $ledgerCountFor( $retryOrder->get_id() ), 'A refused checkout leaves the pending order without a hold.' );
	wc_clear_notices();
	$_POST['payment_method'] = $testGateway->id;
	$lifecycle->payExistingOrder( $retryOrder );
	$payErrors = wc_get_notices( 'error' );
	$check( ! empty( $payErrors ), 'Order-pay refuses a pending finite order without a hold.' );
	$check( 0 === $ledgerCountFor( $retryOrder->get_id() ), 'Order-pay refusal creates no ledger row.' );
	unset( $_POST['payment_method'] );
	wc_clear_notices();
	$lifecycle->rememberResumedOrder( $retryOrder->get_id() );
	$retryRejected = false;
	try {
		$lifecycle->reserveClassicOrder( $retryOrder->get_id(), [], $retryOrder );
	} catch ( QuotaUnavailable $error ) {
		$retryRejected = true;
	}
	$check( $retryRejected, 'A resumed pending order cannot bypass its recorded quota requirement.' );
	$check( 1 === $remainingFor( $campaignProduct->id ), 'A refused resumed checkout leaves quota unchanged.' );
	$check( 0 === $ledgerCountFor( $retryOrder->get_id() ), 'A refused resumed checkout creates no ledger row.' );
	$dropOrder( $retryOrder );

	// A legacy failed order has no marker but is an explicit retry path, so it
	// must still revalidate instead of being treated as an unlimited order.
	$setQuota( $campaignProduct->id, 1 );
	$legacyFailed = $makeOrder( 'failed', 2 );
	$created['orders'][] = $legacyFailed->get_id();
	$legacyFailed->set_payment_method( $testGateway->id );
	$legacyFailed->save();
	$lifecycle->rememberResumedOrder( $legacyFailed->get_id() );
	$legacyFailedRejected = false;
	try {
		$lifecycle->reserveClassicOrder( $legacyFailed->get_id(), [], $legacyFailed );
	} catch ( QuotaUnavailable $error ) {
		$legacyFailedRejected = true;
	}
	$check( $legacyFailedRejected, 'A legacy failed retry still revalidates its full quantity.' );
	$check( 1 === $remainingFor( $campaignProduct->id ), 'A legacy failed retry refusal leaves quota unchanged.' );
	$dropOrder( $legacyFailed );

	$setQuota( $campaignProduct->id, null );
	$unlimitedOrder = $makeOrder( 'pending', 2 );
	$created['orders'][] = $unlimitedOrder->get_id();
	$unlimitedOrder->set_payment_method( $testGateway->id );
	$unlimitedOrder->save();
	$lifecycle->reserveClassicOrder( $unlimitedOrder->get_id(), [], $unlimitedOrder );
	$check( '0' === (string) $unlimitedOrder->get_meta( QuotaLifecycle::QUOTA_REQUIRED_META, true ), 'An unlimited checkout records that no hold is required.' );
	$check( 0 === $ledgerCountFor( $unlimitedOrder->get_id() ), 'An unlimited checkout creates no ledger row.' );
	$setQuota( $campaignProduct->id, 1 );
	$lifecycle->rememberResumedOrder( $unlimitedOrder->get_id() );
	$lifecycle->reserveClassicOrder( $unlimitedOrder->get_id(), [], $unlimitedOrder );
	$check( 1 === $remainingFor( $campaignProduct->id ), 'A later finite edit does not retroactively charge an unlimited order.' );
	$check( 0 === $ledgerCountFor( $unlimitedOrder->get_id() ), 'A later finite edit leaves the unlimited order without a hold.' );
	$dropOrder( $unlimitedOrder );
	remove_filter( 'woocommerce_available_payment_gateways', $gatewayFilter );

	// Woo resumes a pending order by deleting and recreating its lines. Re-key
	// the existing hold to the new line instead of charging the same quantity
	// again; if no current line can inherit it, release it.
	$setQuota( $campaignProduct->id, 5 );
	$mappingOrder = $makeOrder( 'pending', 2 );
	$created['orders'][] = $mappingOrder->get_id();
	$quota->reserve( $mappingOrder );
	$mappingItem = current( $mappingOrder->get_items( 'line_item' ) );
	$check( $mappingItem instanceof \WC_Order_Item_Product && 3 === $remainingFor( $campaignProduct->id ), 'The remap fixture held two units.' );
	if ( $mappingItem instanceof \WC_Order_Item_Product ) {
		$wpdb->update(
			QuotaTable::name(),
			[ 'item_id' => 999999 ],
			[ 'order_id' => $mappingOrder->get_id(), 'refund_id' => 0 ],
			[ '%d' ],
			[ '%d', '%d' ]
		);
		$quota->reserve( $mappingOrder );
		$mappingRows = $holdsFor( $mappingOrder->get_id() );
		$check( 3 === $remainingFor( $campaignProduct->id ), 'Rebinding an existing hold does not deduct twice.' );
		$check( (int) $mappingItem->get_id() === (int) ( $mappingRows[0]['item_id'] ?? 0 ), 'The existing hold follows the current order item ID.' );
	}
	$dropOrder( $mappingOrder );

	$setQuota( $campaignProduct->id, 5 );
	$orphanOrder = $makeOrder( 'pending', 2 );
	$created['orders'][] = $orphanOrder->get_id();
	$quota->reserve( $orphanOrder );
	$orphanItem = current( $orphanOrder->get_items( 'line_item' ) );
	if ( $orphanItem instanceof \WC_Order_Item_Product ) {
		$wpdb->update(
			QuotaTable::name(),
			[ 'item_id' => 999998 ],
			[ 'order_id' => $orphanOrder->get_id(), 'refund_id' => 0 ],
			[ '%d' ],
			[ '%d', '%d' ]
		);
		$orphanOrder->remove_item( (int) $orphanItem->get_id() );
		$quota->reserve( $orphanOrder );
		$orphanRows = $holdsFor( $orphanOrder->get_id() );
		$check( 5 === $remainingFor( $campaignProduct->id ), 'An unmatched hold restores its still-held quantity.' );
		$check( 1 === (int) ( $orphanRows[0]['released'] ?? 0 ), 'An unmatched hold is closed instead of being stranded.' );
		$check( 0 === (int) ( $orphanRows[0]['quantity'] ?? 0 ), 'An unmatched hold no longer reserves quota.' );
	}
	$dropOrder( $orphanOrder );

	// Admin item saves share the active-hold calculation with the final sync.
	$setQuota( $campaignProduct->id, 5 );
	$previewOrder = $makeOrder( 'pending', 1 );
	$created['orders'][] = $previewOrder->get_id();
	$quota->reserve( $previewOrder );
	$previewItem = current( $previewOrder->get_items( 'line_item' ) );
	$check( $previewItem instanceof \WC_Order_Item_Product, 'The admin preview fixture has an order item.' );
	if ( $previewItem instanceof \WC_Order_Item_Product ) {
		$previewRejected = false;
		try {
			$quota->previewItemChanges( $previewOrder, [ $previewItem->get_id() => 6 ] );
		} catch ( QuotaUnavailable $error ) {
			$previewRejected = true;
		}
		$check( $previewRejected, 'Admin preflight refuses an increase above remaining quota.' );
		$check( 4 === $remainingFor( $campaignProduct->id ), 'A refused admin preflight leaves quota unchanged.' );
		$quota->previewItemChanges( $previewOrder, [ $previewItem->get_id() => 2 ] );
		$check( 4 === $remainingFor( $campaignProduct->id ), 'A fitting admin preflight does not write quota.' );

		$secondPreviewItem = new \WC_Order_Item_Product();
		$secondPreviewItem->set_product_id( $product->get_id() );
		$secondPreviewItem->set_variation_id( 0 );
		$secondPreviewItem->set_quantity( 1 );
		$secondPreviewItem->set_name( $product->get_name() );
		$secondPreviewItem->set_total( 90 );
		$secondPreviewItem->add_meta_data( OrderAttribution::CAMPAIGN_ID, $campaignId );
		$secondPreviewItem->add_meta_data( OrderAttribution::CAMPAIGN_PRODUCT_ID, $campaignProduct->id );
		$secondPreviewItem->add_meta_data( OrderAttribution::CAMPAIGN_PRICE, '90' );
		$secondPreviewItem->add_meta_data( OrderAttribution::BASE_PRICE, '100' );
		$previewOrder->add_item( $secondPreviewItem );
		$previewOrder->calculate_totals();
		$previewOrder->save();
		$quota->reserve( $previewOrder );
		$check( 3 === $remainingFor( $campaignProduct->id ), 'The multi-line preview fixture held both units.' );
		$previewItems = array_values( $previewOrder->get_items( 'line_item' ) );
		$previewChanges = [];
		foreach ( $previewItems as $previewLine ) {
			$previewChanges[ $previewLine->get_id() ] = 3;
		}
		$multiPreviewRejected = false;
		try {
			$quota->previewItemChanges( $previewOrder, $previewChanges );
		} catch ( QuotaUnavailable $error ) {
			$multiPreviewRejected = true;
		}
		$check( $multiPreviewRejected, 'Admin preflight aggregates increases across lines of the same Campaign item.' );
		$check( 3 === $remainingFor( $campaignProduct->id ), 'A refused multi-line preflight leaves quota unchanged.' );
	}
	$dropOrder( $previewOrder );

	// A migrated positive limit stays review-gated until an explicit save.
	$setQuota( $campaignProduct->id, 4, 1 );
	$reviewOrder = $makeOrder( 'completed', 1 );
	$created['orders'][] = $reviewOrder->get_id();
	$reviewRejected = false;
	try {
		$quota->reserve( $reviewOrder );
	} catch ( QuotaUnavailable $error ) {
		$reviewRejected = true;
	}
	$check( $reviewRejected, 'A quota row awaiting review refuses checkout.' );
	$check( 4 === $remainingFor( $campaignProduct->id ), 'A refused review-gated order leaves quota unchanged.' );
	$check( 0 === $ledgerCountFor( $reviewOrder->get_id() ), 'A refused review-gated order leaves no ledger row.' );
	$setQuota( $campaignProduct->id, 4, 0 );
	$quota->reserve( $reviewOrder );
	$check( 3 === $remainingFor( $campaignProduct->id ), 'The same item becomes purchasable after review is cleared.' );
	$quota->release( $reviewOrder );
	$check( 4 === $remainingFor( $campaignProduct->id ), 'The reviewed hold releases normally.' );

	// Two attributed Campaign items in one order roll back together.
	$productB = new \WC_Product_Simple();
	$productB->set_name( 'NOW Campaign Stock Test B ' . $suffix );
	$productB->set_regular_price( '60' );
	$productB->set_status( 'publish' );
	$productB->save();
	$created['products'][] = $productB->get_id();

	$setQuota( $campaignProduct->id, 10 );
	$productService->replace(
		$campaignId,
		[
			[
				'saleable_id'    => $product->get_id(),
				'section_id'     => $sectionId,
				'campaign_price' => '90',
				'status'         => 'active',
				'display_order'  => 0,
			],
			[
				'saleable_id'        => $productB->get_id(),
				'section_id'         => $sectionId,
				'campaign_price'     => '60',
				'remaining_quantity' => 1,
				'status'             => 'active',
				'display_order'      => 1,
			],
		],
		false
	);
	$productRowB = null;
	foreach ( $products->forCampaign( $campaignId ) as $row ) {
		if ( $productB->get_id() === $row->saleableId() ) {
			$productRowB = $row;
		}
	}
	$check( $productRowB instanceof CampaignProduct, 'A second Campaign item was added for the rollback check.' );
	if ( $productRowB instanceof CampaignProduct ) {
		$check( 10 === $remainingFor( $campaignProduct->id ), 'Adding a second Campaign item preserves the first remaining quantity.' );

		$makeTwoLineOrder = static function ( int $quantityA, int $quantityB ) use ( $campaignId, $campaignProduct, $productRowB, $product, $productB ): \WC_Order {
			$order = wc_create_order();
			foreach ( [ [ $campaignProduct->id, $product->get_id(), $quantityA ], [ $productRowB->id, $productB->get_id(), $quantityB ] ] as [ $rowId, $productId, $quantity ] ) {
				if ( $quantity <= 0 ) {
					continue;
				}
				$item = new \WC_Order_Item_Product();
				$item->set_product_id( $productId );
				$item->set_variation_id( 0 );
				$item->set_quantity( $quantity );
				$item->set_name( (string) get_the_title( $productId ) );
				$item->set_total( $quantity * 80 );
				$item->add_meta_data( OrderAttribution::CAMPAIGN_ID, $campaignId );
				$item->add_meta_data( OrderAttribution::CAMPAIGN_PRODUCT_ID, $rowId );
				$order->add_item( $item );
			}
			$order->calculate_totals();
			$order->save();
			$order->set_status( 'completed' );
			$order->save();
			return $order;
		};

		$insufficient = $makeTwoLineOrder( 2, 2 );
		$created['orders'][] = $insufficient->get_id();
		$insufficientRejected = false;
		try {
			$quota->reserve( $insufficient );
		} catch ( QuotaUnavailable $error ) {
			$insufficientRejected = true;
		}
		$check( $insufficientRejected, 'An order with one insufficient Campaign item is refused.' );
		$check( 10 === $remainingFor( $campaignProduct->id ), 'The sufficient Campaign item is not deducted when another item is short.' );
		$check( 1 === $remainingFor( $productRowB->id ), 'The insufficient Campaign item is not deducted.' );
		$check( 0 === $ledgerCountFor( $insufficient->get_id() ), 'A refused multi-item order leaves no partial ledger rows.' );

		$combined = $makeTwoLineOrder( 2, 1 );
		$created['orders'][] = $combined->get_id();
		$quota->reserve( $combined );
		$check( 8 === $remainingFor( $campaignProduct->id ) && 0 === $remainingFor( $productRowB->id ), 'A fitting multi-item order deducts every Campaign item.' );
		$check( 2 === $ledgerCountFor( $combined->get_id() ), 'A multi-item order writes one hold per Campaign item.' );
		$quota->release( $combined );
		$check( 10 === $remainingFor( $campaignProduct->id ) && 1 === $remainingFor( $productRowB->id ), 'Releasing a multi-item order restores every Campaign item.' );
	}

	/*
	 * SQL failures are injected by rewriting matching statements through the
	 * WordPress `query` filter. Errors are suppressed only around the injected
	 * call; the assertion is that the whole quota operation rolls back.
	 */
	$injectFailure = static function ( string $kind ) use ( $wpdb ): object {
		$state = (object) [
			'hit'      => false,
			'suppress' => $wpdb->suppress_errors( true ),
		];
		$filter = static function ( string $query ) use ( $kind, $state ): string {
			$hit = ( 'update' === $kind && str_contains( $query, 'SET remaining_quantity = remaining_quantity -' ) )
				|| ( 'insert' === $kind && str_contains( $query, 'INSERT INTO' ) && str_contains( $query, QuotaTable::name() ) )
				|| ( 'commit' === $kind && 'COMMIT' === trim( $query ) );
			if ( ! $hit ) {
				return $query;
			}
			$state->hit = true;
			return match ( $kind ) {
				'commit' => 'COMMIT NOWCASTF_INJECTED_FAILURE',
				'insert' => 'INSERT INTO `' . QuotaTable::name() . '` (order_id, no_such_column) VALUES (1, 1)',
				default  => 'UPDATE `' . CampaignProductTable::name() . '` SET no_such_column = 1',
			};
		};
		add_filter( 'query', $filter, 999999 );
		$state->filter = $filter;
		return $state;
	};
	$releaseInjection = static function ( object $state ) use ( $wpdb ): void {
		remove_filter( 'query', $state->filter, 999999 );
		$wpdb->suppress_errors( (bool) $state->suppress );
		$wpdb->last_error = '';
	};

	foreach ( [ 'update', 'insert', 'commit' ] as $failureKind ) {
		$setQuota( $campaignProduct->id, 5 );
		$failureOrder = $makeOrder( 'completed', 2 );
		$created['orders'][] = $failureOrder->get_id();
		$state  = $injectFailure( $failureKind );
		$caught = null;
		try {
			$quota->reserve( $failureOrder );
		} catch ( Throwable $error ) {
			$caught = $error;
		} finally {
			$releaseInjection( $state );
		}
		$check( $state->hit, 'The injected ' . $failureKind . ' failure actually replaced a quota statement.' );
		$check( $caught instanceof RuntimeException && ! ( $caught instanceof QuotaUnavailable ), 'An injected ' . $failureKind . ' failure aborts the quota transaction with a database error.' );
		$check( 5 === $remainingFor( $campaignProduct->id ), 'An injected ' . $failureKind . ' failure leaves the remaining quantity unchanged.' );
		$check( 0 === $ledgerCountFor( $failureOrder->get_id() ), 'An injected ' . $failureKind . ' failure leaves no ledger row.' );
	}
	$setQuota( $campaignProduct->id, 5 );

	// Report date filters, cursor paging and pending totals stay unchanged.
	$pendingForDate = $makeOrder( 'pending' );
	$created['orders'][] = $pendingForDate->get_id();
	$filteredReport = ( new CampaignReportService() )->report( $campaignId, '2099-01-01', '2099-01-02' );
	$check( 0 === (int) $filteredReport['orders'], 'Date-filtered report excludes out-of-range paid orders.' );
	$check( 1 === (int) $filteredReport['pending_orders'], 'Pending Campaign orders are not narrowed by report date filters.' );
	$pendingForDate->delete( true );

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
