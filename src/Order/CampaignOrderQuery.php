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

		$page = 1;
		do {
			$orders = self::page( $campaignId, $statuses, $page, $after, $before );
			foreach ( $orders as $order ) {
				$callback( $order );
			}
			$page++;
		} while ( count( $orders ) === self::BATCH_SIZE );
	}

	/**
	 * @param list<string> $statuses WooCommerce status slugs without the wc- prefix.
	 * @return list<\WC_Order>
	 */
	private static function page( int $campaignId, array $statuses, int $page, ?string $after, ?string $before ): array {
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $hpos ) {
			$args = [
				'status'     => $statuses,
				'limit'      => self::BATCH_SIZE,
				'page'       => $page,
				'return'     => 'objects',
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'meta_query' => self::metaQuery( $campaignId ),
			];
			if ( $after || $before ) {
				$args['date_created'] = $after && $before ? $after . '...' . $before : ( $after ? '>=' . $after : '<=' . $before );
			}
			$orders = wc_get_orders( $args );
			return is_array( $orders ) ? array_values( array_filter( $orders, static fn( $order ): bool => $order instanceof \WC_Order ) ) : [];
		}

		$postStatuses = array_map( static fn( string $status ): string => 'wc-' . $status, $statuses );
		$args = [
			'post_type'      => 'shop_order',
			'post_status'    => $postStatuses,
			'posts_per_page' => self::BATCH_SIZE,
			'paged'          => $page,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_query'     => self::metaQuery( $campaignId ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		];
		if ( $after || $before ) {
			$dateQuery = [ 'inclusive' => true ];
			if ( $after ) {
				$dateQuery['after'] = $after;
			}
			if ( $before ) {
				$dateQuery['before'] = $before;
			}
			$args['date_query'] = [ $dateQuery ];
		}

		$ids = get_posts( $args );
		$orders = [];
		foreach ( is_array( $ids ) ? $ids : [] as $id ) {
			$order = wc_get_order( (int) $id );
			if ( $order instanceof \WC_Order ) {
				$orders[] = $order;
			}
		}
		return $orders;
	}

	/**
	 * @return array<int, array{key: string, value: string, compare: string}>
	 */
	private static function metaQuery( int $campaignId ): array {
		return [
			[
				'key'     => OrderAttribution::CAMPAIGN_ID,
				'value'   => (string) $campaignId,
				'compare' => '=',
			],
		];
	}
}
