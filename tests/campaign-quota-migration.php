<?php
/**
 * Local WP-CLI check for the legacy Campaign limit conversion.
 *
 * The migration is replayed against scratch tables under a temporary table
 * prefix (and a scratch options table), so an existing site's schema, data and
 * db-version option are not touched. The real migration code path and dbDelta
 * run, then the conversion guard is checked for old positive values, the old
 * unlimited zero and explicitly saved new values.
 *
 * Run from the WordPress root:
 * wp eval-file wp-content/plugins/now-campaign-storefronts/tests/campaign-quota-migration.php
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

use Bboyfan\NowCampaignStorefronts\Install\Migrator;

$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

global $wpdb;

$suffix        = strtolower( wp_generate_password( 8, false, false ) );
$prefix        = 'nowcastf_mig_' . $suffix . '_';
$productsTable = $prefix . 'nowcastf_products';
$sectionsTable = $prefix . 'nowcastf_sections';
$quotaTable    = $prefix . 'nowcastf_quota';
$optionsTable  = $prefix . 'options';
$allTables     = [ $productsTable, $sectionsTable, $quotaTable, $optionsTable ];

$savedPrefix  = $wpdb->prefix;
$savedOptions = $wpdb->options;

$rowFor = static function ( int $productId ) use ( $wpdb, $productsTable ): array {
	$row = $wpdb->get_row(
		$wpdb->prepare( "SELECT id, product_id, remaining_quantity, quota_review_required FROM {$productsTable} WHERE product_id = %d", $productId ),
		ARRAY_A
	);
	return is_array( $row ) ? $row : [];
};

try {
	$chrono = gmdate( 'Y-m-d H:i:s' );

	$created = $wpdb->query(
		"CREATE TABLE {$productsTable} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT UNSIGNED NOT NULL,
			section_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_id BIGINT UNSIGNED NOT NULL,
			variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			campaign_price DECIMAL(26,8) NOT NULL,
			campaign_limit BIGINT UNSIGNED NOT NULL DEFAULT 0,
			remaining_quantity BIGINT UNSIGNED NULL DEFAULT NULL,
			quota_review_required TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			campaign_copy TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			display_order INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY campaign_id (campaign_id)
		) ENGINE=InnoDB"
	);
	$check( false !== $created, 'The scratch legacy Campaign product table was created.' );

	$optionsCreated = $wpdb->query(
		"CREATE TABLE {$optionsTable} (
			option_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			option_name VARCHAR(191) NOT NULL DEFAULT '',
			option_value LONGTEXT NOT NULL,
			autoload VARCHAR(20) NOT NULL DEFAULT 'yes',
			PRIMARY KEY (option_id),
			UNIQUE KEY option_name (option_name)
		) ENGINE=InnoDB"
	);
	$check( false !== $optionsCreated, 'The scratch options table was created.' );

	$seeds = [
		// Old positive cumulative limit: kept only as a review-gated value.
		[ 'campaign_id' => 9101, 'product_id' => 101, 'campaign_limit' => 5, 'remaining_quantity' => null, 'quota_review_required' => 0 ],
		// Old zero meant unlimited.
		[ 'campaign_id' => 9102, 'product_id' => 102, 'campaign_limit' => 0, 'remaining_quantity' => null, 'quota_review_required' => 0 ],
		// Another old positive limit.
		[ 'campaign_id' => 9103, 'product_id' => 103, 'campaign_limit' => 9, 'remaining_quantity' => null, 'quota_review_required' => 0 ],
		// An explicitly saved new sold-out value must not be converted by replay.
		[ 'campaign_id' => 9104, 'product_id' => 104, 'campaign_limit' => 7, 'remaining_quantity' => 0, 'quota_review_required' => 0 ],
		// An explicitly saved new remaining value with the review already cleared.
		[ 'campaign_id' => 9105, 'product_id' => 105, 'campaign_limit' => 11, 'remaining_quantity' => 3, 'quota_review_required' => 0 ],
	];
	foreach ( $seeds as $seed ) {
		$inserted = $wpdb->insert(
			$productsTable,
			[
				'campaign_id'           => $seed['campaign_id'],
				'section_id'            => 0,
				'product_id'            => $seed['product_id'],
				'variation_id'          => 0,
				'campaign_price'        => '90.00000000',
				'campaign_limit'        => $seed['campaign_limit'],
				'remaining_quantity'    => $seed['remaining_quantity'],
				'quota_review_required' => $seed['quota_review_required'],
				'campaign_copy'         => '',
				'status'                => 'active',
				'display_order'         => 0,
				'created_at'            => $chrono,
				'updated_at'            => $chrono,
			],
			[ '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s' ]
		);
		$check( false !== $inserted, 'A legacy Campaign product seed row was inserted.' );
	}

	// Isolate the migration: all table names and the db-version option read and
	// write through the scratch prefix and scratch options table. A false old
	// version guarantees the migration update actually writes the scratch row.
	$wpdb->prefix  = $prefix;
	$wpdb->options = $optionsTable;
	wp_cache_delete( 'nowcastf_db_version', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$wpdb->insert(
		$optionsTable,
		[
			'option_name'  => 'nowcastf_db_version',
			'option_value' => '0',
			'autoload'     => 'off',
		],
		[ '%s', '%s', '%s' ]
	);

	( new Migrator() )->migrate();

	$productColumns = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$productsTable
		)
	);
	$productColumns = is_array( $productColumns ) ? $productColumns : [];
	$check( in_array( 'remaining_quantity', $productColumns, true ), 'Migration keeps the new remaining quantity column.' );
	$check( in_array( 'quota_review_required', $productColumns, true ), 'Migration keeps the quota review column.' );
	$check( ! in_array( 'campaign_limit', $productColumns, true ), 'Migration removes the legacy cumulative limit column.' );

	$positive = $rowFor( 101 );
	$check( 5 === (int) ( $positive['remaining_quantity'] ?? -1 ), 'An old positive limit becomes the review-gated remaining quantity.' );
	$check( 1 === (int) ( $positive['quota_review_required'] ?? 0 ), 'An old positive limit requires explicit merchant review.' );

	$oldZero = $rowFor( 102 );
	$check( array_key_exists( 'remaining_quantity', $oldZero ) && null === $oldZero['remaining_quantity'], 'The old zero limit becomes unlimited (NULL).' );
	$check( 0 === (int) ( $oldZero['quota_review_required'] ?? 0 ), 'The old unlimited zero does not require review.' );

	$secondPositive = $rowFor( 103 );
	$check( 9 === (int) ( $secondPositive['remaining_quantity'] ?? -1 ), 'Every old positive limit is carried over as review-gated.' );
	$check( 1 === (int) ( $secondPositive['quota_review_required'] ?? 0 ), 'Every old positive limit requires review.' );

	$explicitZero = $rowFor( 104 );
	$check( 0 === (int) ( $explicitZero['remaining_quantity'] ?? -1 ), 'An explicitly saved new zero is not treated as the old unlimited zero.' );
	$check( 0 === (int) ( $explicitZero['quota_review_required'] ?? 0 ), 'An explicitly saved new zero is not marked for review.' );

	$explicitValue = $rowFor( 105 );
	$check( 3 === (int) ( $explicitValue['remaining_quantity'] ?? -1 ), 'An explicitly saved new remaining quantity is preserved.' );
	$check( 0 === (int) ( $explicitValue['quota_review_required'] ?? 0 ), 'An explicitly saved new remaining quantity is not marked for review.' );

	$quotaColumns = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$quotaTable
		)
	);
	$quotaColumns = is_array( $quotaColumns ) ? $quotaColumns : [];
	$quotaRequired = [ 'order_id', 'item_id', 'product_row_id', 'refund_id', 'quantity', 'exempt_quantity', 'refunded_quantity', 'released', 'cart_key' ];
	$check( [] === array_values( array_diff( $quotaRequired, $quotaColumns ) ), 'Migration creates the complete quota ledger schema.' );

	$quotaEngine = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$quotaTable
		)
	);
	$check( 'InnoDB' === $quotaEngine, 'The quota ledger uses InnoDB for row locks.' );

	$primaryIndex = $wpdb->get_results( "SHOW INDEX FROM `{$quotaTable}` WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$primaryIndex = is_array( $primaryIndex ) ? $primaryIndex : [];
	usort( $primaryIndex, static fn( array $left, array $right ): int => (int) $left['Seq_in_index'] <=> (int) $right['Seq_in_index'] );
	$primaryColumns = array_map( static fn( array $row ): string => (string) $row['Column_name'], $primaryIndex );
	$check( [ 'order_id', 'item_id', 'refund_id' ] === $primaryColumns, 'The quota ledger primary key is order item plus refund identity.' );

	$dbVersion = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$optionsTable} WHERE option_name = %s", 'nowcastf_db_version' ) );
	$check( (string) Migrator::DB_VERSION === (string) $dbVersion, 'Migration records the current database version in the isolated options table.' );

	// Replaying the migration is safe: explicitly saved values are never
	// overwritten and the legacy column is not resurrected.
	$wpdb->update(
		$productsTable,
		[
			'remaining_quantity'    => 0,
			'quota_review_required' => 0,
		],
		[ 'product_id' => 101 ],
		[ '%d', '%d' ],
		[ '%d' ]
	);
	( new Migrator() )->migrate();

	$replayed = $rowFor( 101 );
	$check( 0 === (int) ( $replayed['remaining_quantity'] ?? -1 ), 'Replaying migration preserves an explicitly saved new zero.' );
	$check( 0 === (int) ( $replayed['quota_review_required'] ?? 0 ), 'Replaying migration preserves a cleared review flag.' );
	$replayedZero = $rowFor( 102 );
	$check( array_key_exists( 'remaining_quantity', $replayedZero ) && null === $replayedZero['remaining_quantity'], 'Replaying migration keeps the old unlimited zero as unlimited.' );
	$check( 3 === (int) ( $rowFor( 105 )['remaining_quantity'] ?? -1 ), 'Replaying migration preserves explicit remaining values.' );

	$columnsAfterReplay = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
			$productsTable
		)
	);
	$columnsAfterReplay = is_array( $columnsAfterReplay ) ? $columnsAfterReplay : [];
	$check( ! in_array( 'campaign_limit', $columnsAfterReplay, true ), 'Replaying migration does not reintroduce the legacy column.' );
} catch ( Throwable $error ) {
	$failures[] = $error->getMessage();
} finally {
	$wpdb->prefix  = $savedPrefix;
	$wpdb->options = $savedOptions;
	wp_cache_delete( 'nowcastf_db_version', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	foreach ( $allTables as $table ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

if ( $failures ) {
	WP_CLI::error( implode( "\n", $failures ) );
}
WP_CLI::success( 'Campaign quota migration checks passed.' );
