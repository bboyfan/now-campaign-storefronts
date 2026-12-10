<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Repository {
	public function find( int $id ): ?CampaignProduct {
		global $wpdb;
		$table = Table::name();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	public function forCampaign( int $campaignId, bool $activeOnly = false ): array {
		global $wpdb;
		$table = Table::name();
		$sql = "SELECT * FROM {$table} WHERE campaign_id = %d";
		$args = [ $campaignId ];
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
		$sql = "SELECT * FROM {$table} WHERE campaign_id = %d AND section_id = %d";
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
		$sql = "SELECT campaign_id, COUNT(*) AS total, SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS active FROM %i WHERE campaign_id IN ({$placeholders}) GROUP BY campaign_id";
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

	public function replaceForCampaign( int $campaignId, array $rows ): void {
		global $wpdb;
		$table = Table::name();
		$existing = $this->forCampaign( $campaignId );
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
				'campaign_limit' => absint( $row['campaign_limit'] ?? 0 ),
				'campaign_copy'  => (string) ( $row['campaign_copy'] ?? '' ),
				'status'         => (string) $row['status'],
				'display_order'  => (int) $row['display_order'],
				'updated_at'     => $now,
			];
			$key = $productId . ':' . $variationId;
			$existingItem = $existingBySaleable[ $key ] ?? null;

			if ( $existingItem ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
				$result = $wpdb->update(
					$table,
					$data,
					[ 'id' => $existingItem->id, 'campaign_id' => $campaignId ],
					[ '%d', '%s', '%d', '%s', '%s', '%d', '%s' ],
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
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct custom-table insert; values are prepared.
			$result = $wpdb->insert(
				$table,
				$data,
				[ '%d', '%s', '%d', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%s' ]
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
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table deletion; values are prepared.
			$result = $wpdb->delete( $table, [ 'id' => $item->id, 'campaign_id' => $campaignId ], [ '%d', '%d' ] );
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not remove campaign product.' );
			}
		}
	}

	public function deleteForCampaign( int $campaignId ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table deletion; values are prepared.
		$result = $wpdb->delete( Table::name(), [ 'campaign_id' => $campaignId ], [ '%d' ] );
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
			absint( $row['campaign_limit'] ?? 0 ),
			(string) ( $row['campaign_copy'] ?? '' ),
			(string) $row['status'],
			(int) $row['display_order']
		);
	}
}
