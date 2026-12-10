<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Service {
	public function __construct(
		private Repository $repository,
		private ProductAdapter $products,
		private CampaignRepository $campaigns,
	) {}

	/**
	 * Replace the Campaign Product configuration.
	 *
	 * remaining_quantity is optional per row: absent preserves the stored value
	 * and quota review state, null means unlimited, and 0 means sold out. Only
	 * an explicit remaining_quantity clears quota_review_required.
	 *
	 * @param list<array<string, mixed>> $inputRows     Normalized editor rows.
	 * @param bool                       $notify        Fire the Campaign update action.
	 * @param bool                       $inTransaction True when the caller already
	 *                                                  owns a transaction and will
	 *                                                  commit or roll back; false
	 *                                                  makes this call own a short
	 *                                                  transaction.
	 * @return list<array<string, mixed>>
	 */
	public function replace( int $campaignId, array $inputRows, bool $notify = true, bool $inTransaction = false ): array {
		if ( ! $this->campaigns->find( $campaignId ) ) {
			throw new \InvalidArgumentException( 'Campaign does not exist.' );
		}

		$rows = [];
		$seen = [];
		foreach ( $inputRows as $position => $input ) {
			$saleableId = absint( $input['saleable_id'] ?? 0 );
			$normalized = $this->products->normalizeSaleable( $saleableId );
			$price = wc_format_decimal( $input['campaign_price'] ?? '' );
			$status = (string) ( $input['status'] ?? 'active' );
			$status = in_array( $status, [ 'active', 'paused' ], true ) ? $status : 'active';
			if ( ! $normalized || '' === $price || (float) $price <= 0 ) {
				throw new \InvalidArgumentException( 'Campaign products require a valid saleable product and positive Campaign Price.' );
			}
			$key = $normalized['product_id'] . ':' . $normalized['variation_id'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$row = [
				'section_id'     => absint( $input['section_id'] ?? 0 ),
				'product_id'     => $normalized['product_id'],
				'variation_id'   => $normalized['variation_id'],
				'campaign_price' => $price,
				'campaign_copy'  => wp_kses_post( (string) ( $input['campaign_copy'] ?? '' ) ),
				'status'         => $status,
				'display_order'  => isset( $input['display_order'] ) ? absint( $input['display_order'] ) : (int) $position,
			];
			if ( array_key_exists( 'remaining_quantity', $input ) ) {
				$row['remaining_quantity'] = $this->normalizeRemainingQuantity( $input['remaining_quantity'] );
				$row['quota_review_required'] = false;
			}
			$rows[] = $row;
		}

		$started = false;
		try {
			if ( ! $inTransaction ) {
				$this->startTransaction();
				$started = true;
			}
			$this->repository->replaceForCampaign( $campaignId, $rows );
			if ( $started ) {
				$this->commitTransaction();
				$started = false;
			}
		} catch ( \Throwable $error ) {
			if ( $started ) {
				$this->rollbackTransaction();
			}
			throw $error;
		}

		clean_post_cache( $campaignId );
		if ( $notify ) {
			do_action( 'nowcastf_updated', $campaignId );
		}
		return $rows;
	}

	public function deleteCampaignProducts( int $campaignId ): void {
		$this->repository->deleteForCampaign( $campaignId );
	}

	/**
	 * @param mixed $value Submitted remaining quantity.
	 */
	private function normalizeRemainingQuantity( mixed $value ): ?int {
		if ( null === $value ) {
			return null;
		}
		if ( is_int( $value ) ) {
			if ( $value < 0 ) {
				throw new \InvalidArgumentException( 'Campaign remaining quantity must be a non-negative integer or null.' );
			}
			return $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]+$/', trim( $value ) ) ) {
			$digits = ltrim( trim( $value ), '0' );
			$digits = '' === $digits ? '0' : $digits;
			$maximum = (string) PHP_INT_MAX;
			if ( strlen( $digits ) > strlen( $maximum ) || ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 ) ) {
				throw new \InvalidArgumentException( 'Campaign remaining quantity must be a non-negative integer or null.' );
			}
			return (int) $digits;
		}
		throw new \InvalidArgumentException( 'Campaign remaining quantity must be a non-negative integer or null.' );
	}

	private function startTransaction(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional query; object caching does not apply.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new \RuntimeException( 'Unable to start Campaign product transaction.' );
		}
	}

	private function commitTransaction(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional query; object caching does not apply.
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw new \RuntimeException( 'Unable to commit Campaign product changes.' );
		}
	}

	private function rollbackTransaction(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional query; object caching does not apply.
		$wpdb->query( 'ROLLBACK' );
	}
}
