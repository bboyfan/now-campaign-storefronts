<?php
/**
 * Isolated quota race worker for campaign-quota-race.php.
 *
 * Runs in its own PHP process (and therefore its own MySQL connection), waits
 * on a barrier file, then tries to reserve one Campaign order. The result is
 * written as JSON so the parent process can assert the winner and loser.
 *
 * Usage (called by the parent test, not by hand):
 * php campaign-quota-race-worker.php <wp-root> <order-id> <barrier> <ready> <result> [mode] [product-row-id] [go-file]
 *
 * mode=reserve waits on the barrier and reserves the order. mode=merchant
 * waits for the go file, then updates the Campaign product row from its own
 * connection; the UPDATE blocks while the checkout transaction holds the row
 * lock and completes after that transaction commits.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$root    = (string) ( $argv[1] ?? '' );
$orderId = (int) ( $argv[2] ?? 0 );
$barrier = (string) ( $argv[3] ?? '' );
$ready   = (string) ( $argv[4] ?? '' );
$result  = (string) ( $argv[5] ?? '' );
$mode        = (string) ( $argv[6] ?? 'reserve' );
$productRowId = (int) ( $argv[7] ?? 0 );
$go          = (string) ( $argv[8] ?? '' );

if ( '' === $root || $orderId <= 0 || '' === $barrier || '' === $result ) {
	fwrite( STDERR, "Usage: campaign-quota-race-worker.php <wp-root> <order-id> <barrier> <ready> <result>\n" );
	exit( 2 );
}

define( 'WP_USE_THEMES', false );
require $root . 'wp-load.php';

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Quota;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\QuotaUnavailable;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Table as CampaignProductTable;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\Pricing\CampaignPriceResolver;

$payload = [ 'ok' => false, 'error' => 'The worker did not reach the quota operation.' ];

try {
	global $wpdb;

	$connection = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	if ( '' !== $ready ) {
		file_put_contents( $ready, $connection );
	}

	if ( 'merchant' === $mode ) {
		if ( $productRowId <= 0 || '' === $go ) {
			throw new RuntimeException( 'The merchant worker requires a product row and go file.' );
		}
		$deadline = microtime( true ) + 20;
		while ( ! file_exists( $go ) ) {
			if ( microtime( true ) > $deadline ) {
				throw new RuntimeException( 'The merchant go file timed out.' );
			}
			usleep( 5000 );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'The merchant transaction could not start.' );
		}
		file_put_contents( $result . '.started', '1' );
		$started = microtime( true );
		$updated = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET remaining_quantity = 0 WHERE id = %d', CampaignProductTable::name(), $productRowId )
		);
		if ( false === $updated ) {
			throw new RuntimeException( 'The merchant update failed: ' . $wpdb->last_error );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'The merchant transaction could not commit.' );
		}
		file_put_contents(
			$result,
			wp_json_encode(
				[
					'ok'          => true,
					'connection'  => $connection,
					'blocked_ms'  => (int) round( ( microtime( true ) - $started ) * 1000 ),
				]
			)
		);
		exit( 0 );
	}

	// Wait until the parent has both processes loaded and blocked here.
	$deadline = microtime( true ) + 20;
	while ( ! file_exists( $barrier ) ) {
		if ( microtime( true ) > $deadline ) {
			throw new RuntimeException( 'The race barrier timed out.' );
		}
		usleep( 5000 );
	}

	$order = wc_get_order( $orderId );
	if ( ! $order instanceof \WC_Order ) {
		throw new RuntimeException( 'The race order fixture is missing.' );
	}

	$quota = new Quota(
		new CampaignPriceResolver(
			new CampaignRepository(),
			new CampaignProductRepository(),
			new CampaignSectionRepository()
		)
	);
	$quota->reserve( $order );

	$payload = [
		'ok'         => true,
		'connection' => $connection,
	];
} catch ( QuotaUnavailable $error ) {
	$payload = [
		'ok'          => false,
		'unavailable' => true,
		'connection'  => isset( $connection ) ? $connection : '',
		'message'     => $error->getMessage(),
	];
} catch ( \Throwable $error ) {
	$payload = [
		'ok'         => false,
		'error'      => get_class( $error ) . ': ' . $error->getMessage(),
		'connection' => isset( $connection ) ? $connection : '',
	];
}

file_put_contents( $result, wp_json_encode( $payload ) );
