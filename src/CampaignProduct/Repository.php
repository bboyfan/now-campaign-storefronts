<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Repository {
	/**
	 * Read one Campaign Product for storefront and purchase paths.
	 *
	 * Removed Campaign Products stay in the table as stable tombstones so their
	 * ledger history keeps resolving, but existing display, price, and purchase
	 * surfaces must not see them.
	 */
	public function find( int $id, bool $includeRemoved = false ): ?CampaignProduct {
		global $wpdb;
		$table = Table::name();
		$sql = 'SELECT * FROM %i WHERE id = %d';
		if ( ! $includeRemoved ) {
			$sql .= " AND status <> 'removed'";
		}
		$sql .= ' LIMIT 1';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Table name is an internal identifier; all values are prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare( $sql, $table, $id ), // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	public function forCampaign( int $campaignId, bool $activeOnly = false, bool $includeRemoved = false ): array {
		global $wpdb;
		$table = Table::name();
		$sql = "SELECT * FROM {$table} WHERE campaign_id = %d";
		$args = [ $campaignId ];
		if ( ! $includeRemoved ) {
			$sql .= " AND status <> 'removed'";
		}
		if ( $activeOnly ) {
			$sql .= ' AND status = %s';
			$args[] = 'active';
		}
		$sql .= ' ORDER BY display_order ASC, id ASC';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		return array_map( fn( array $row ): CampaignProduct => $this->hydrate( $row ), $rows ?: [] );
	}

	public function forSection( int $campaignId, int $sectionId, bool $activeOnly = false ): array {
		global $wpdb;
		$table = Table::name();
		$sql = "SELECT * FROM {$table} WHERE campaign_id = %d AND section_id = %d AND status <> 'removed'";
		$args = [ $campaignId, $sectionId ];
		if ( $activeOnly ) {
			$sql .= ' AND status = %s';
			$args[] = 'active';
		}
		$sql .= ' ORDER BY display_order ASC, id ASC';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		return array_map( fn( array $row ): CampaignProduct => $this->hydrate( $row ), $rows ?: [] );
	}

	/**
	 * Product counts for the Campaign list in one query.
	 *
	 * @param list<int> $campaignIds Campaign IDs.
	 * @return array<int, array{total: int, active: int}>
	 */
	public function countsForCampaigns( array $campaignIds ): array {
		global $wpdb;
		$campaignIds = array_values( array_unique( array_filter( array_map( 'absint', $campaignIds ) ) ) );
		if ( ! $campaignIds ) {
			return [];
		}
		$table = Table::name();
		$placeholders = implode( ',', array_fill( 0, count( $campaignIds ), '%d' ) );
		$sql = "SELECT campaign_id, COUNT(*) AS total, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS active FROM %i WHERE status <> 'removed' AND campaign_id IN ({$placeholders}) GROUP BY campaign_id";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared with the table name and bounded campaign IDs.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( [ 'active', $table ], $campaignIds ) ), ARRAY_A );
		$counts = [];
		foreach ( $rows ?: [] as $row ) {
			$counts[ (int) $row['campaign_id'] ] = [
				'total'  => (int) $row['total'],
				'active' => (int) $row['active'],
			];
		}
		return $counts;
	}

	/**
	 * Lock every Campaign Product row, including tombstones, in primary key
	 * order. Callers own the transaction and must hold the same order before
	 * touching quota rows.
	 *
	 * @return list<CampaignProduct>
	 */
	public function lockForCampaign( int $campaignId ): array {
		global $wpdb;
		$table = Table::name();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE campaign_id = %d ORDER BY id ASC FOR UPDATE", $campaignId ), // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || null === $rows ) {
			throw new \RuntimeException( 'Could not lock campaign products.' );
		}
		return array_map( fn( array $row ): CampaignProduct => $this->hydrate( $row ), $rows );
	}

	/**
	 * Replace the Campaign Product rows inside the caller's transaction.
	 *
	 * Rows are locked in primary key order before reading so concurrent saves
	 * and checkouts serialize. Missing rows become removed tombstones instead
	 * of losing their identity and quota history. A missing remaining_quantity
	 * key preserves the stored value and review state.
	 *
	 * @param list<array<string, mixed>> $rows Normalized rows from Service.
	 */
	public function replaceForCampaign( int $campaignId, array $rows ): void {
		global $wpdb;
		$table = Table::name();
		$existing = $this->lockForCampaign( $campaignId );
		$existingBySaleable = [];
		foreach ( $existing as $item ) {
			$existingBySaleable[ $item->productId . ':' . $item->variationId ] = $item;
		}
		$keptIds = [];

		$now = current_time( 'mysql', true );
		foreach ( $rows as $row ) {
			$productId = (int) $row['product_id'];
			$variationId = (int) $row['variation_id'];
			$data = [
				'section_id'     => (int) ( $row['section_id'] ?? 0 ),
				'campaign_price' => (string) $row['campaign_price'],
				'campaign_copy'  => (string) ( $row['campaign_copy'] ?? '' ),
				'status'         => (string) $row['status'],
				'display_order'  => (int) $row['display_order'],
				'updated_at'     => $now,
			];
			$formats = [ '%d', '%s', '%s', '%s', '%d', '%s' ];
			if ( array_key_exists( 'remaining_quantity', $row ) ) {
				$data['remaining_quantity'] = null === $row['remaining_quantity'] ? null : max( 0, (int) $row['remaining_quantity'] );
				$formats[] = '%d';
			}
			if ( array_key_exists( 'quota_review_required', $row ) ) {
				$data['quota_review_required'] = $row['quota_review_required'] ? 1 : 0;
				$formats[] = '%d';
			}

			$key = $productId . ':' . $variationId;
			$existingItem = $existingBySaleable[ $key ] ?? null;

			if ( $existingItem ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
				$result = $wpdb->update(
					$table,
					$data,
					[ 'id' => $existingItem->id, 'campaign_id' => $campaignId ],
					$formats,
					[ '%d', '%d' ]
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'Could not update campaign product.' );
				}
				$keptIds[ $existingItem->id ] = true;
				continue;
			}

			$data['campaign_id'] = $campaignId;
			$data['product_id'] = $productId;
			$data['variation_id'] = $variationId;
			$data['created_at'] = $now;
			$formats = array_merge( $formats, [ '%d', '%d', '%d', '%s' ] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct custom-table insert; values are prepared.
			$result = $wpdb->insert(
				$table,
				$data,
				$formats
			);
			if ( false === $result || (int) $wpdb->insert_id <= 0 ) {
				throw new \RuntimeException( 'Could not create campaign product.' );
			}
			$keptIds[ (int) $wpdb->insert_id ] = true;
		}

		foreach ( $existing as $item ) {
			if ( isset( $keptIds[ $item->id ] ) ) {
				continue;
			}
			if ( $item->isRemoved() ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
			$result = $wpdb->update(
				$table,
				[
					'status'     => 'removed',
					'updated_at' => $now,
				],
				[ 'id' => $item->id, 'campaign_id' => $campaignId ],
				[ '%s', '%s' ],
				[ '%d', '%d' ]
			);
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not remove campaign product.' );
			}
		}
	}

	/**
	 * Updates or inserts only the supplied saleable products inside the caller's transaction.
	 *
	 * Rows are locked in primary-key order before reads and writes so this
	 * shares the canonical Campaign Product lock order. Existing rows keep
	 * their IDs, quota state, and ledger identity; rows outside the batch are
	 * untouched. remaining_quantity and quota_review_required are never part
	 * of this partial update.
	 */
	public function upsertForCampaign( int $campaignId, array $rows ): array {
		global $wpdb;
		$table = Table::name();
		$now   = current_time( 'mysql', true );
		$saved = [];
		$existingById = [];
		foreach ( $this->lockForCampaign( $campaignId ) as $item ) {
			$existingById[ $item->id ] = true;
		}

		foreach ( $rows as $row ) {
			$data = [
				'section_id'     => (int) ( $row['section_id'] ?? 0 ),
				'campaign_price' => (string) $row['campaign_price'],
				'campaign_copy'  => (string) ( $row['campaign_copy'] ?? '' ),
				'status'         => (string) $row['status'],
				'display_order'  => (int) ( $row['display_order'] ?? 0 ),
				'updated_at'     => $now,
			];
			$id = (int) ( $row['id'] ?? 0 );

			if ( $id > 0 && isset( $existingById[ $id ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
				$result = $wpdb->update(
					$table,
					$data,
					[ 'id' => $id, 'campaign_id' => $campaignId ],
					[ '%d', '%s', '%s', '%s', '%d', '%s' ],
					[ '%d', '%d' ]
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'Could not update campaign product.' );
				}
			} else {
				$id = 0;
				$data['campaign_id']  = $campaignId;
				$data['product_id']   = (int) $row['product_id'];
				$data['variation_id'] = (int) $row['variation_id'];
				$data['created_at']   = $now;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct custom-table insert; values are prepared.
				$result = $wpdb->insert(
					$table,
					$data,
					[ '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%s' ]
				);
				if ( false === $result || (int) $wpdb->insert_id <= 0 ) {
					throw new \RuntimeException( 'Could not create campaign product.' );
				}
				$id = (int) $wpdb->insert_id;
			}

			$row['id'] = $id;
			$saved[]   = $row;
		}

		return $saved;
	}

	/**
	 * Permanently purge a Campaign's product rows and their quota ledger.
	 *
	 * WooCommerce order attribution is untouched, so old orders keep their
	 * historical references. Callers own the transaction.
	 */
	public function deleteForCampaign( int $campaignId ): void {
		global $wpdb;
		$table = Table::name();
		$productRowIds = [];
		foreach ( $this->lockForCampaign( $campaignId ) as $item ) {
			$productRowIds[] = $item->id;
		}
		sort( $productRowIds, SORT_NUMERIC );

		if ( $productRowIds ) {
			$quotaTable = QuotaTable::name();
			$placeholders = implode( ',', array_fill( 0, count( $productRowIds ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table name is an internal identifier; IDs are prepared.
			$result = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE product_row_id IN (' . $placeholders . ')', $quotaTable, ...$productRowIds ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			);
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not remove campaign quota records.' );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table deletion; values are prepared.
		$result = $wpdb->delete( $table, [ 'campaign_id' => $campaignId ], [ '%d' ] );
		if ( false === $result ) {
			throw new \RuntimeException( 'Could not remove campaign products.' );
		}
	}

	private function hydrate( array $row ): CampaignProduct {
		return new CampaignProduct(
			(int) $row['id'],
			(int) $row['campaign_id'],
			(int) ( $row['section_id'] ?? 0 ),
			(int) $row['product_id'],
			(int) $row['variation_id'],
			(string) $row['campaign_price'],
			null === ( $row['remaining_quantity'] ?? null ) ? null : max( 0, (int) $row['remaining_quantity'] ),
			! empty( $row['quota_review_required'] ),
			(string) ( $row['campaign_copy'] ?? '' ),
			(string) $row['status'],
			(int) $row['display_order']
		);
	}
}
