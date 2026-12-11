<?php

namespace Bboyfan\NowCampaignStorefronts\Install;

use Bboyfan\NowCampaignStorefronts\CampaignProduct\QuotaTable;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Table as CampaignProductTable;
use Bboyfan\NowCampaignStorefronts\CampaignSection\CampaignSection;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Table as CampaignSectionTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Migrator {
	public const DB_VERSION = '7';
	private const OPTION_KEY = 'nowcastf_db_version';

	/**
	 * Run the upgrade when needed and report whether the database is usable.
	 *
	 * Composition roots must stop the request when this returns false: a partial
	 * schema must never be treated as unlimited or empty quota.
	 *
	 * @param bool $force Re-run the idempotent migration even when the stored
	 *                    version already matches, so activation verifies an
	 *                    existing installation instead of trusting the option.
	 */
	public function maybeMigrate( bool $force = false ): bool {
		if ( ! $force && $this->isCurrentVersion() ) {
			return true;
		}

		try {
			$this->migrate();
		} catch ( \Throwable $error ) {
			error_log( 'NOW Campaign Storefronts migration failed: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}

		return $this->isCurrentVersion();
	}

	public function migrate(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$previousVersion = (string) get_option( self::OPTION_KEY, '' );
		$productsTable = CampaignProductTable::name();
		$sectionsTable = CampaignSectionTable::name();
		$quotaTable = QuotaTable::name();
		$charsetCollate = $wpdb->get_charset_collate();

		$productsSql = "CREATE TABLE {$productsTable} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT UNSIGNED NOT NULL,
			section_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			product_id BIGINT UNSIGNED NOT NULL,
			variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			campaign_price DECIMAL(26,8) NOT NULL,
			remaining_quantity BIGINT UNSIGNED NULL DEFAULT NULL,
			quota_review_required TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			campaign_copy TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			display_order INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY campaign_product_variation (campaign_id, product_id, variation_id),
			KEY campaign_id (campaign_id),
			KEY section_id (section_id),
			KEY product_id (product_id),
			KEY variation_id (variation_id),
			KEY status (status)
		) ENGINE=InnoDB {$charsetCollate};";

		$sectionsSql = "CREATE TABLE {$sectionsTable} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(255) NOT NULL DEFAULT '',
			description LONGTEXT NULL,
			image_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			layout VARCHAR(32) NOT NULL DEFAULT 'quick_order',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			display_order INT UNSIGNED NOT NULL DEFAULT 0,
			title_color VARCHAR(32) NULL,
			cta_bg_color VARCHAR(32) NULL,
			cta_text_color VARCHAR(32) NULL,
			copy_color VARCHAR(32) NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY campaign_id (campaign_id),
			KEY campaign_order (campaign_id, display_order),
			KEY status (status)
		) ENGINE=InnoDB {$charsetCollate};";

		$quotaSql = "CREATE TABLE {$quotaTable} (
			order_id BIGINT UNSIGNED NOT NULL,
			item_id BIGINT UNSIGNED NOT NULL,
			product_row_id BIGINT UNSIGNED NOT NULL,
			refund_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
			exempt_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
			refunded_quantity BIGINT UNSIGNED NOT NULL DEFAULT 0,
			released TINYINT UNSIGNED NOT NULL DEFAULT 0,
			cart_key CHAR(64) NOT NULL DEFAULT '',
			PRIMARY KEY (order_id, item_id, refund_id),
			KEY product_row_id (product_row_id)
		) ENGINE=InnoDB {$charsetCollate};";

		dbDelta( $productsSql );
		dbDelta( $sectionsSql );
		dbDelta( $quotaSql );

		$this->assertColumns(
			$productsTable,
			[
				'id',
				'campaign_id',
				'section_id',
				'product_id',
				'variation_id',
				'campaign_price',
				'remaining_quantity',
				'quota_review_required',
				'campaign_copy',
				'status',
				'display_order',
				'created_at',
				'updated_at',
			]
		);
		$this->assertColumns(
			$quotaTable,
			[
				'order_id',
				'item_id',
				'product_row_id',
				'refund_id',
				'quantity',
				'exempt_quantity',
				'refunded_quantity',
				'released',
				'cart_key',
			]
		);
		$this->assertInnoDb( $productsTable );
		$this->assertInnoDb( $quotaTable );

		$this->convertLegacyRemainingQuantity( $productsTable );
		if ( '' === $previousVersion || version_compare( $previousVersion, '5', '<' ) ) {
			$this->backfillDefaultSections( $productsTable, $sectionsTable );
		}

		update_option( self::OPTION_KEY, self::DB_VERSION, false );
	}

	private function isCurrentVersion(): bool {
		return (string) get_option( self::OPTION_KEY ) === self::DB_VERSION;
	}

	/**
	 * Convert the old cumulative limit into the new remaining quantity.
	 *
	 * A positive old limit cannot be trusted as the quantity still available,
	 * so it is kept only as a review-gated historical value. Checkout must deny
	 * the row until a merchant explicitly saves a new remaining quantity. Old
	 * zero meant unlimited and becomes NULL.
	 *
	 * The guard makes replay safe: an explicitly saved new value (including 0)
	 * is never overwritten, because it is either non-NULL or already reviewed.
	 */
	private function convertLegacyRemainingQuantity( string $productsTable ): void {
		global $wpdb;

		if ( ! $this->columnExists( $productsTable, 'campaign_limit' ) ) {
			return;
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is an internal identifier; no user values.
		$copied = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i
				SET remaining_quantity = campaign_limit,
					quota_review_required = 1
				WHERE campaign_limit > 0
					AND quota_review_required = 0
					AND remaining_quantity IS NULL",
				$productsTable
			)
		);
		if ( false === $copied ) {
			throw new \RuntimeException( 'Could not convert legacy Campaign limits.' );
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is an internal identifier.
		$dropped = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN campaign_limit', $productsTable ) );
		if ( false === $dropped ) {
			throw new \RuntimeException( 'Could not remove the legacy Campaign limit column.' );
		}
	}

	/**
	 * @param list<string> $required Required column names.
	 */
	private function assertColumns( string $table, array $required ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns = $wpdb->get_col(
			$wpdb->prepare( 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		$this->assertNoReadError( 'columns for ' . $table );
		if ( ! is_array( $columns ) ) {
			throw new \RuntimeException( 'Could not inspect the Campaign database schema.' );
		}
		$missing = array_values( array_diff( $required, $columns ) );
		if ( $missing ) {
			throw new \RuntimeException( 'Campaign database schema is incomplete: missing ' . esc_html( implode( ', ', $missing ) ) );
		}
	}

	private function assertInnoDb( string $table ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$engine = $wpdb->get_var(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		$this->assertNoReadError( 'engine for ' . $table );
		if ( null === $engine ) {
			throw new \RuntimeException( 'Campaign database table is missing: ' . esc_html( $table ) );
		}
		if ( 'InnoDB' === $engine ) {
			return;
		}

		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$converted = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $table ) );
		if ( false === $converted ) {
			throw new \RuntimeException( 'Could not convert Campaign table to InnoDB: ' . esc_html( $table ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$engine = $wpdb->get_var(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		$this->assertNoReadError( 'converted engine for ' . $table );
		if ( 'InnoDB' !== $engine ) {
			throw new \RuntimeException( 'Campaign table is not using InnoDB: ' . esc_html( $table ) );
		}
	}

	private function columnExists( string $table, string $column ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s', $table, $column ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		$this->assertNoReadError( 'column ' . $column . ' for ' . $table );
		if ( null === $count ) {
			throw new \RuntimeException( 'Could not inspect the Campaign database schema.' );
		}
		return (int) $count > 0;
	}

	/**
	 * Fail the migration when a critical read actually errored.
	 *
	 * wpdb returns empty result arrays for failed SELECTs, so the error text is
	 * the only reliable failure evidence.
	 */
	private function assertNoReadError( string $context ): void {
		global $wpdb;
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read Campaign database state: ' . esc_html( $context ) );
		}
	}

	private function backfillDefaultSections( string $productsTable, string $sectionsTable ): void {
		global $wpdb;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$campaignIds = $wpdb->get_col( "SELECT DISTINCT campaign_id FROM {$productsTable} WHERE section_id = 0 AND status <> 'removed'" );
		$this->assertNoReadError( 'campaigns needing default sections' );
		if ( ! $campaignIds ) {
			return;
		}

		$now = current_time( 'mysql', true );
		foreach ( $campaignIds as $rawCampaignId ) {
			$campaignId = absint( $rawCampaignId );
			if ( $campaignId <= 0 ) {
				continue;
			}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$sectionId = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$sectionsTable} WHERE campaign_id = %d ORDER BY display_order ASC, id ASC LIMIT 1", $campaignId ) // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$this->assertNoReadError( 'default section for campaign ' . $campaignId );
			if ( $sectionId <= 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct custom-table insert during migration; values are prepared.
				$inserted = $wpdb->insert(
					$sectionsTable,
					[
						'campaign_id'   => $campaignId,
						'title'         => '',
						'description'   => '',
						'image_id'      => 0,
						'layout'        => CampaignSection::LAYOUT_QUICK_ORDER,
						'status'        => 'active',
						'display_order' => 0,
						'created_at'    => $now,
						'updated_at'    => $now,
					],
					[ '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' ]
				);
				if ( false === $inserted || (int) $wpdb->insert_id <= 0 ) {
					throw new \RuntimeException( 'Could not create a default Campaign section.' );
				}
				$sectionId = (int) $wpdb->insert_id;
			}
			if ( $sectionId > 0 ) {
				// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$assigned = $wpdb->query(
					$wpdb->prepare( "UPDATE {$productsTable} SET section_id = %d WHERE campaign_id = %d AND section_id = 0 AND status <> 'removed'", $sectionId, $campaignId ) // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);
				if ( false === $assigned ) {
					throw new \RuntimeException( 'Could not assign default Campaign sections.' );
				}
			}
		}
	}
}
