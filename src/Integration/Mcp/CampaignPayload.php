<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\Campaign\Meta;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct;
use Bboyfan\NowCampaignStorefronts\CampaignSection\CampaignSection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps Campaign domain objects to the stable payloads returned by abilities.
 */
final class CampaignPayload {
	public static function summary( \WP_Post $campaign ): array {
		return [
			'id'       => (int) $campaign->ID,
			'title'    => (string) $campaign->post_title,
			'status'   => (string) $campaign->post_status,
			'slug'     => (string) $campaign->post_name,
			'start_at' => (int) get_post_meta( $campaign->ID, Meta::START_AT, true ),
			'end_at'   => (int) get_post_meta( $campaign->ID, Meta::END_AT, true ),
			'archived' => (bool) get_post_meta( $campaign->ID, Meta::ARCHIVED, true ),
		];
	}

	public static function detail( \WP_Post $campaign, array $sections, array $products ): array {
		return [
			'campaign' => self::summary( $campaign ),
			'currency' => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'permalink' => (string) get_permalink( $campaign ),
			'sections'  => array_map( [ self::class, 'section' ], $sections ),
			'products'  => array_map( [ self::class, 'product' ], $products ),
		];
	}

	public static function section( CampaignSection $section ): array {
		return [
			'id'             => $section->id,
			'title'          => $section->title,
			'description'    => $section->description,
			'image_id'       => $section->imageId,
			'layout'         => $section->layout,
			'status'         => $section->status,
			'display_order'  => $section->displayOrder,
			'title_color'    => $section->titleColor,
			'copy_color'     => $section->copyColor,
			'cta_bg_color'   => $section->ctaBgColor,
			'cta_text_color' => $section->ctaTextColor,
		];
	}

	public static function product( CampaignProduct $product ): array {
		return [
			'id'                    => $product->id,
			'saleable_id'           => $product->saleableId(),
			'product_id'            => $product->productId,
			'variation_id'          => $product->variationId,
			'section_id'            => $product->sectionId,
			'campaign_price'        => self::canonicalDecimal( $product->campaignPrice ),
			'remaining_quantity'    => $product->remainingQuantity,
			'quota_review_required' => $product->quotaReviewRequired,
			'campaign_copy'         => $product->campaignCopy,
			'status'                => $product->status,
			'display_order'         => $product->displayOrder,
		];
	}

	/**
	 * Maps a CampaignProduct service row after a targeted write.
	 */
	public static function productRow( array $row ): array {
		return [
			'id'                    => (int) $row['id'],
			'saleable_id'           => (int) $row['saleable_id'],
			'product_id'            => (int) $row['product_id'],
			'variation_id'          => (int) $row['variation_id'],
			'section_id'            => (int) $row['section_id'],
			'campaign_price'        => self::canonicalDecimal( (string) $row['campaign_price'] ),
			'remaining_quantity'    => null === ( $row['remaining_quantity'] ?? null ) ? null : (int) $row['remaining_quantity'],
			'quota_review_required' => ! empty( $row['quota_review_required'] ),
			'campaign_copy'         => (string) $row['campaign_copy'],
			'status'                => (string) $row['status'],
			'display_order'         => (int) $row['display_order'],
		];
	}

	/**
	 * Returns the exact decimal value without MySQL's fixed DECIMAL padding.
	 *
	 * DECIMAL(26,8) reads back as "19.99000000"; ability callers receive the
	 * same canonical string as writes ("19.99") without any float conversion.
	 */
	private static function canonicalDecimal( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^[0-9]+(?:\.[0-9]+)?$/', $value ) ) {
			return $value;
		}

		$parts    = explode( '.', $value, 2 );
		$integer  = ltrim( $parts[0], '0' );
		$integer  = '' === $integer ? '0' : $integer;
		$fraction = rtrim( $parts[1] ?? '', '0' );
		return '' === $fraction ? $integer : $integer . '.' . $fraction;
	}
}
