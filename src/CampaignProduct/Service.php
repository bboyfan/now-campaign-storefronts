<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Service {
	private const MAX_PATCH_BATCH = 100;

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

	/**
	 * Updates or inserts only the supplied saleable products.
	 *
	 * Existing rows are matched by saleable identity and keep their row IDs.
	 * Rows outside the batch are never removed, and omitted optional fields on
	 * an existing row keep their current values.
	 */
	public function patch( int $campaignId, array $inputRows, bool $notify = true ): array {
		$inputRows = array_values( $inputRows );
		if ( ! $inputRows ) {
			throw new \InvalidArgumentException( 'At least one campaign product is required.' );
		}
		if ( count( $inputRows ) > self::MAX_PATCH_BATCH ) {
			throw new \InvalidArgumentException( 'Too many campaign products in one request.' );
		}
		if ( ! $this->campaigns->find( $campaignId ) ) {
			throw new \InvalidArgumentException( 'Campaign does not exist.' );
		}

		$started = false;
		try {
			$this->startTransaction();
			$started = true;

			$existingBySaleable = [];
			foreach ( $this->repository->lockForCampaign( $campaignId ) as $item ) {
				$existingBySaleable[ $item->productId . ':' . $item->variationId ] = $item;
			}

			$rows = [];
			$seen = [];
			foreach ( $inputRows as $position => $input ) {
				if ( ! is_array( $input ) ) {
					throw new \InvalidArgumentException( 'Campaign products must be objects.' );
				}

				$saleableId = absint( $input['saleable_id'] ?? 0 );
				$normalized = $this->products->normalizeSaleable( $saleableId );
				if ( ! $normalized ) {
					throw new \InvalidArgumentException( 'Campaign products require an existing simple product or variation.' );
				}

				$key = $normalized['product_id'] . ':' . $normalized['variation_id'];
				if ( isset( $seen[ $key ] ) ) {
					throw new \InvalidArgumentException( 'Duplicate saleable product in the same request.' );
				}
				$seen[ $key ] = true;

				if ( ! array_key_exists( 'campaign_price', $input ) ) {
					throw new \InvalidArgumentException( 'Campaign price is required for every campaign product.' );
				}
				$price = self::normalizeCampaignPrice( (string) $input['campaign_price'] );
				if ( null === $price ) {
					throw new \InvalidArgumentException( 'Campaign price must be a positive decimal string with at most 8 decimal places.' );
				}

				$existing  = $existingBySaleable[ $key ] ?? null;
				$sectionId = array_key_exists( 'section_id', $input ) ? absint( $input['section_id'] ) : ( $existing?->sectionId ?? 0 );
				$copy      = array_key_exists( 'campaign_copy', $input ) ? wp_kses_post( (string) $input['campaign_copy'] ) : ( $existing?->campaignCopy ?? '' );
				$status    = array_key_exists( 'status', $input ) ? (string) $input['status'] : ( $existing && 'removed' !== $existing->status ? $existing->status : 'active' );
				$display   = array_key_exists( 'display_order', $input ) ? absint( $input['display_order'] ) : ( $existing?->displayOrder ?? $position );

				if ( ! in_array( $status, [ 'active', 'paused' ], true ) ) {
					throw new \InvalidArgumentException( 'Campaign product status must be active or paused.' );
				}

				$rows[] = [
					'id'                      => $existing?->id ?? 0,
					'saleable_id'             => $normalized['variation_id'] > 0 ? $normalized['variation_id'] : $normalized['product_id'],
					'product_id'              => $normalized['product_id'],
					'variation_id'            => $normalized['variation_id'],
					'section_id'             => $sectionId,
					'campaign_price'          => $price,
					'campaign_copy'           => $copy,
					'status'                  => $status,
					'display_order'           => $display,
					'remaining_quantity'      => $existing?->remainingQuantity ?? null,
					'quota_review_required'   => $existing?->quotaReviewRequired ?? false,
				];
			}

			$rows = $this->repository->upsertForCampaign( $campaignId, $rows );
			$this->commitTransaction();
			$started = false;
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

	/**
	 * Normalizes a positive decimal price without using floating point math.
	 *
	 * The Campaign product column is DECIMAL(26,8), so more than 8 fractional
	 * digits or 18 integer digits cannot be represented exactly and is rejected
	 * instead of rounded.
	 */
	public static function normalizeCampaignPrice( string $value ): ?string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^[0-9]+(?:\.[0-9]+)?$/', $value ) ) {
			return null;
		}

		$parts     = explode( '.', $value, 2 );
		$integer   = ltrim( $parts[0], '0' );
		$integer   = '' === $integer ? '0' : $integer;
		$fraction  = $parts[1] ?? '';
		if ( strlen( $integer ) > 18 || strlen( $fraction ) > 8 ) {
			return null;
		}

		$fraction = rtrim( $fraction, '0' );
		if ( '0' === $integer && '' === $fraction ) {
			return null;
		}

		return '' === $fraction ? $integer : $integer . '.' . $fraction;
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
