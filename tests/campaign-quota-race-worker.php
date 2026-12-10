<?php
/**
 * Isolated quota race worker for campaign-quota-race.php.
 *
 * Runs in its own PHP process (and therefore its own MySQL connection), waits
 * on a barrier file, then tries to reserve one Campaign order. The result is
 * written as JSON so the parent process can assert the winner and loser.
 *
 * Usage (called by the parent test, not by hand):
 * php campaign-quota-race-worker.php <wp-root> <order-id> <barrier> <ready> <result>
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$root    = (string) ( $argv[1] ?? '' );
$orderId = (int) ( $argv[2] ?? 0 );
$barrier = (string) ( $argv[3] ?? '' );
$ready   = (string) ( $argv[4] ?? '' );
$result  = (string) ( $argv[5] ?? '' );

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
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\Pricing\CampaignPriceResolver;

$payload = [ 'ok' => false, 'error' => 'The worker did not reach the quota operation.' ];

try {
	global $wpdb;

	$connection = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	if ( '' !== $ready ) {
		file_put_contents( $ready, $connection );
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
