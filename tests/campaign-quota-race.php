<?php
/**
 * Local WP-CLI concurrency check for the Campaign quota ledger.
 *
 * Runs one real order per PHP process. Each process has its own WordPress
 * bootstrap and MySQL connection, both block on a barrier file, and then race
 * for the last remaining Campaign unit. Exactly one may hold it.
 *
 * Run from the WordPress root:
 * wp eval-file wp-content/plugins/now-campaign-storefronts/tests/campaign-quota-race.php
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
use Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\QuotaTable;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Service as CampaignProductService;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Table as CampaignProductTable;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Service as CampaignSectionService;
use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;
use Bboyfan\NowCampaignStorefronts\Order\OrderCampaignIndex;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;

$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

if ( ! function_exists( 'proc_open' ) ) {
	WP_CLI::error( 'The concurrency check requires proc_open.' );
}

$worker = __DIR__ . '/campaign-quota-race-worker.php';
if ( ! is_readable( $worker ) ) {
	WP_CLI::error( 'The race worker script is missing.' );
}

global $wpdb;

$suffix   = wp_generate_password( 8, false, false );
$tag      = strtolower( wp_generate_password( 12, false, false ) );
$baseDir  = trailingslashit( sys_get_temp_dir() ) . 'nowcastf-quota-race-' . $tag . '-';
$barrier  = $baseDir . 'barrier';
$readyOne = $baseDir . 'ready-1';
$readyTwo = $baseDir . 'ready-2';
$resultOne = $baseDir . 'result-1.json';
$resultTwo = $baseDir . 'result-2.json';
$logOne   = $baseDir . 'process-1.log';
$logTwo   = $baseDir . 'process-2.log';

$created = [
	'product'   => 0,
	'campaign'  => 0,
	'orders'    => [],
];

$processes = [];
$cleanupFiles = [ $barrier, $readyOne, $readyTwo, $resultOne, $resultTwo, $logOne, $logTwo ];

try {
	$product = new \WC_Product_Simple();
	$product->set_name( 'NOW Campaign Quota Race ' . $suffix );
	$product->set_regular_price( '100' );
	$product->set_status( 'publish' );
	$product->save();
	$created['product'] = (int) $product->get_id();

	$campaignId = wp_insert_post(
		[
			'post_type'   => 'nowcastf_campaign',
			'post_status' => 'publish',
			'post_title'  => 'NOW Campaign Quota Race ' . $suffix,
			'post_name'   => 'now-campaign-quota-race-' . $tag,
		],
		true
	);
	if ( is_wp_error( $campaignId ) ) {
		throw new RuntimeException( $campaignId->get_error_message() );
	}
	$created['campaign'] = (int) $campaignId;

	$campaigns      = new CampaignRepository();
	$sections       = new CampaignSectionRepository();
	$sectionService = new CampaignSectionService( $sections, $campaigns );
	$sectionId      = $sectionService->ensureDefault( $created['campaign'] );
	$products       = new CampaignProductRepository();
	$productService = new CampaignProductService( $products, new ProductAdapter(), $campaigns );
	$productService->replace(
		$created['campaign'],
		[
			[
				'saleable_id'        => $product->get_id(),
				'section_id'         => $sectionId,
				'campaign_price'     => '90',
				'remaining_quantity' => 1,
				'status'             => 'active',
				'display_order'      => 0,
			],
		],
		false
	);
	$campaignProduct = $products->forCampaign( $created['campaign'] )[0] ?? null;
	if ( ! $campaignProduct instanceof CampaignProduct ) {
		throw new RuntimeException( 'The race Campaign item fixture is missing.' );
	}
	$check( 1 === $campaignProduct->remainingQuantity, 'The race fixture starts with exactly one remaining unit.' );

	$makeOrder = static function () use ( $created, $campaignProduct, $product ): \WC_Order {
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product_id( $product->get_id() );
		$item->set_variation_id( 0 );
		$item->set_quantity( 1 );
		$item->set_name( $product->get_name() );
		$item->set_total( 90 );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_ID, $created['campaign'] );
		$item->add_meta_data( OrderAttribution::CAMPAIGN_PRODUCT_ID, $campaignProduct->id );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();
		$order->set_status( 'completed' );
		$order->save();
		( new OrderCampaignIndex() )->index( $order );
		return $order;
	};

	$orderOne = $makeOrder();
	$orderTwo = $makeOrder();
	$created['orders'][] = $orderOne->get_id();
	$created['orders'][] = $orderTwo->get_id();

	$spawn = static function ( int $orderId, string $ready, string $result, string $log ) use ( $worker, $barrier ): array {
		$command = escapeshellarg( PHP_BINARY )
			. ' ' . escapeshellarg( $worker )
			. ' ' . escapeshellarg( ABSPATH )
			. ' ' . (int) $orderId
			. ' ' . escapeshellarg( $barrier )
			. ' ' . escapeshellarg( $ready )
			. ' ' . escapeshellarg( $result );
		$descriptor = [
			1 => [ 'file', $log, 'w' ],
			2 => [ 'file', $log, 'a' ],
		];
		$handle = proc_open( $command, $descriptor, $pipes );
		if ( ! is_resource( $handle ) ) {
			throw new RuntimeException( 'The race worker process could not be started.' );
		}
		return [ $handle, $command ];
	};

	$processes[] = $spawn( $orderOne->get_id(), $readyOne, $resultOne, $logOne );
	$processes[] = $spawn( $orderTwo->get_id(), $readyTwo, $resultTwo, $logTwo );

	// Both workers load WordPress before reporting ready, then spin on the
	// barrier. Release them only after both have their own connection.
	$deadline = microtime( true ) + 30;
	while ( ( ! file_exists( $readyOne ) || ! file_exists( $readyTwo ) ) && microtime( true ) < $deadline ) {
		usleep( 10000 );
	}
	$check( file_exists( $readyOne ) && file_exists( $readyTwo ), 'Both race workers booted WordPress and reached the barrier.' );
	if ( ! file_exists( $readyOne ) || ! file_exists( $readyTwo ) ) {
		throw new RuntimeException( 'A race worker did not become ready: ' . trim( (string) @file_get_contents( $logOne ) ) . ' ' . trim( (string) @file_get_contents( $logTwo ) ) );
	}
	file_put_contents( $barrier, 'go' );

	foreach ( $processes as $index => $process ) {
		$exitCode = proc_close( $process[0] );
		$check( 0 === $exitCode, 'Race worker ' . ( $index + 1 ) . ' exited successfully.' );
		if ( 0 !== $exitCode ) {
			$log = 1 === $index ? $logOne : $logTwo;
			$failures[] = 'Race worker ' . ( $index + 1 ) . ' output: ' . trim( (string) @file_get_contents( $log ) );
		}
	}

	$resultOneData = json_decode( (string) @file_get_contents( $resultOne ), true );
	$resultTwoData = json_decode( (string) @file_get_contents( $resultTwo ), true );
	$check( is_array( $resultOneData ), 'Race worker 1 wrote a JSON result.' );
	$check( is_array( $resultTwoData ), 'Race worker 2 wrote a JSON result.' );

	$payloadOne = is_array( $resultOneData ) ? $resultOneData : [];
	$payloadTwo = is_array( $resultTwoData ) ? $resultTwoData : [];
	$winsOne    = true === ( $payloadOne['ok'] ?? false );
	$winsTwo    = true === ( $payloadTwo['ok'] ?? false );

	$check( $winsOne !== $winsTwo, 'Exactly one PHP process acquired the last Campaign unit.' );
	$check(
		( $winsOne && true === ( $payloadTwo['unavailable'] ?? false ) ) || ( $winsTwo && true === ( $payloadOne['unavailable'] ?? false ) ),
		'The losing process was refused by quota, not by an unrelated error.'
	);
	$check( empty( $payloadOne['error'] ) && empty( $payloadTwo['error'] ), 'Neither race process hit an unexpected error.' );
	$check(
		'' !== (string) ( $payloadOne['connection'] ?? '' )
			&& '' !== (string) ( $payloadTwo['connection'] ?? '' )
			&& (string) $payloadOne['connection'] !== (string) $payloadTwo['connection'],
		'The race processes used separate database connections.'
	);

	$remaining = $products->find( $campaignProduct->id, true )?->remainingQuantity;
	$check( 0 === $remaining, 'The last Campaign unit is deducted exactly once.' );

	$quotaTable = QuotaTable::name();
	$raceRows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT order_id, item_id, quantity, released FROM {$quotaTable} WHERE order_id IN (%d, %d) ORDER BY order_id ASC",
			$orderOne->get_id(),
			$orderTwo->get_id()
		),
		ARRAY_A
	);
	$raceRows = is_array( $raceRows ) ? $raceRows : [];
	$check( 1 === count( $raceRows ), 'Exactly one quota hold row exists after the race.' );
	$check( 1 === (int) ( $raceRows[0]['quantity'] ?? 0 ) && 0 === (int) ( $raceRows[0]['released'] ?? 0 ), 'The single hold row records the won unit as held.' );
	$winnerId = $winsOne ? $orderOne->get_id() : $orderTwo->get_id();
	$loserId  = $winsOne ? $orderTwo->get_id() : $orderOne->get_id();
	$check( $winnerId === (int) ( $raceRows[0]['order_id'] ?? 0 ), 'The hold row belongs to the process that won the race.' );
	$check(
		0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$quotaTable} WHERE order_id = %d", $loserId ) ),
		'The losing order left no quota row.'
	);
	$check(
		1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$quotaTable} WHERE order_id = %d", $winnerId ) ),
		'The winning order left exactly one quota row.'
	);

	// Sanity: the numeric value never went negative.
	$rawRemaining = $wpdb->get_var( $wpdb->prepare( 'SELECT remaining_quantity FROM ' . CampaignProductTable::name() . ' WHERE id = %d', $campaignProduct->id ) );
	$check( '0' === (string) $rawRemaining, 'The stored remaining quantity is exactly zero.' );
} catch ( Throwable $error ) {
	$failures[] = $error->getMessage();
} finally {
	foreach ( $processes as $process ) {
		if ( is_resource( $process[0] ) ) {
			proc_terminate( $process[0] );
			proc_close( $process[0] );
		}
	}
	foreach ( $cleanupFiles as $file ) {
		if ( file_exists( $file ) ) {
			@unlink( $file );
		}
	}
	foreach ( $created['orders'] as $orderId ) {
		$order = wc_get_order( $orderId );
		if ( $order ) {
			$order->delete( true );
		}
	}
	if ( $created['campaign'] > 0 ) {
		wp_delete_post( $created['campaign'], true );
	}
	if ( $created['product'] > 0 ) {
		$product = wc_get_product( $created['product'] );
		if ( $product ) {
			$product->delete( true );
		}
	}
}

if ( $failures ) {
	WP_CLI::error( implode( "\n", $failures ) );
}
WP_CLI::success( 'Campaign quota concurrency check passed.' );
