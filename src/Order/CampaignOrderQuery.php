<?php

namespace Bboyfan\NowCampaignStorefronts\Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read Campaign orders through the active WooCommerce order datastore.
 *
 * Legacy CPT orders reject meta_query through wc_get_orders(), while HPOS
 * accepts it. Keeping the branch here prevents report and stock reads from
 * silently returning unfiltered orders on stores that still use post tables.
 */
final class CampaignOrderQuery {
	private const BATCH_SIZE = 100;

	/**
	 * Walk matching Campaign orders in bounded batches.
	 *
	 * IDs are read with an increasing-ID cursor instead of an offset. This
	 * keeps the traversal stable when an order changes status between batches.
	 *
	 * @param list<string> $statuses WooCommerce status slugs without the wc- prefix.
	 * @param callable     $callback Receives each WC_Order.
	 */
	public static function each( int $campaignId, array $statuses, callable $callback, ?string $after = null, ?string $before = null ): void {
		if ( $campaignId <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$statuses = array_values( array_unique( array_filter( array_map( 'sanitize_key', $statuses ) ) ) );
		if ( ! $statuses ) {
			return;
		}

		$afterDate  = self::dateBoundary( $after, false );
		$beforeDate = self::dateBoundary( $before, true );

		$lastId = 0;
		do {
			$ids = self::ids( $campaignId, $statuses, $lastId, $afterDate, $beforeDate );
			foreach ( $ids as $id ) {
				$lastId = $id;
				$order = wc_get_order( $id );
				if ( ! $order instanceof \WC_Order ) {
					continue;
				}
				if ( ! in_array( str_replace( 'wc-', '', $order->get_status() ), $statuses, true ) ) {
					continue;
				}
				$callback( $order );
			}
		} while ( count( $ids ) === self::BATCH_SIZE );
	}

	/**
	 * Read the next batch of order IDs with keyset pagination.
	 *
	 * @param list<string> $statuses Status slugs without the wc- prefix.
	 * @param string|null  $afterDate Normalized GMT lower boundary.
	 * @param string|null  $beforeDate Normalized GMT upper boundary.
	 * @return list<int>
	 */
	private static function ids( int $campaignId, array $statuses, int $lastId, ?string $afterDate, ?string $beforeDate ): array {
		global $wpdb;
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $hpos ) {
			$ordersTable = $wpdb->prefix . 'wc_orders';
			$metaTable   = $wpdb->prefix . 'wc_orders_meta';
			$idColumn    = 'id';
			$statusColumn = 'status';
			$dateColumn  = 'date_created_gmt';
			$metaFk      = 'order_id';
			$typeClause  = 'o.type = %s';
		} else {
			$ordersTable = $wpdb->posts;
			$metaTable   = $wpdb->postmeta;
			$idColumn    = 'ID';
			$statusColumn = 'post_status';
			$dateColumn  = 'post_date_gmt';
			$metaFk      = 'post_id';
			$typeClause  = 'o.post_type = %s';
		}

		$statusPlaceholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$where = [
			"o.{$idColumn} > %d",
			"o.{$statusColumn} IN ( {$statusPlaceholders} )",
			$typeClause,
		];
		$args = [ $lastId ];
		foreach ( $statuses as $status ) {
			$args[] = 'wc-' . $status;
		}
		$args[] = 'shop_order';

		if ( null !== $afterDate ) {
			$where[] = "o.{$dateColumn} >= %s";
			$args[]  = $afterDate;
		}
		if ( null !== $beforeDate ) {
			$where[] = "o.{$dateColumn} <= %s";
			$args[]  = $beforeDate;
		}

		$args[] = OrderAttribution::CAMPAIGN_ID;
		$args[] = (string) $campaignId;
		$args[] = self::BATCH_SIZE;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are fixed; values are prepared.
		$sql = "SELECT o.{$idColumn} FROM {$ordersTable} o WHERE " . implode( ' AND ', $where ) . " AND EXISTS ( SELECT 1 FROM {$metaTable} m WHERE m.{$metaFk} = o.{$idColumn} AND m.meta_key = %s AND m.meta_value = %s ) ORDER BY o.{$idColumn} ASC LIMIT %d";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared below.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) );

		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/**
	 * Convert a report boundary to the GMT value stored in order date columns.
	 *
	 * Date-only values cover the inclusive local day. Naive datetimes are site
	 * local time. Explicit offsets and Z are normalized as-is; anything else is
	 * ignored instead of being compared against a GMT column.
	 */
	private static function dateBoundary( ?string $value, bool $end ): ?string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return get_gmt_from_date( $value . ( $end ? ' 23:59:59' : ' 00:00:00' ) );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})$/i', $value ) ) {
			try {
				$date = new \DateTimeImmutable( $value );
			} catch ( \Exception ) {
				return null;
			}
			return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		$value = str_replace( 'T', ' ', $value );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
			$value .= ':00';
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return get_gmt_from_date( $value );
		}
		return null;
	}
}
