<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

use Bboyfan\NowCampaignStorefronts\CampaignSection\CampaignSection;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source of truth for Campaign Product presentation data.
 *
 * Shared by the native storefront renderer and the Bricks dynamic data tags,
 * so both always produce identical values. Reads the Campaign Product domain
 * object directly and returns the normalized array those consumers expect.
 */
final class CampaignProductPresentationResolver {
	public function __construct(
		private ProductAdapter $products,
		private CampaignSectionRepository $sections,
	) {}

	/**
	 * @return array{
	 *     product: \WC_Product,
	 *     campaign_product_id: int,
	 *     campaign_id: int,
	 *     product_id: int,
	 *     variation_id: int,
	 *     title: string,
	 *     display_title: string,
	 *     variation: string,
	 *     copy: string,
	 *     image_id: int,
	 *     base: float,
	 *     campaign: float,
	 *     available: bool,
	 *     stock_note: string,
	 *     remaining_quantity: int|null,
	 * }|null
	 */
	public function resolve( CampaignProduct $row, ?CampaignSection $section = null ): ?array {
		if ( ! $row->isActive() ) {
			return null;
		}
		if ( $row->sectionId > 0 ) {
			if ( null === $section || $section->id !== $row->sectionId ) {
				$section = $this->sections->find( $row->sectionId );
			}
			if ( $section && ! $section->isAvailableForCampaign( $row->campaignId ) ) {
				return null;
			}
		}
		$product = $this->products->get( $row->saleableId() );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$parent = $row->variationId > 0 ? $this->products->get( $row->productId ) : $product;
		$displayProduct = $parent instanceof \WC_Product ? $parent : $product;
		$imageId = $product->get_image_id() ?: $displayProduct->get_image_id();
		$remaining = $row->remainingQuantity;
		$available = ! $row->quotaReviewRequired
			&& $product->is_purchasable()
			&& $product->is_in_stock()
			&& ( null === $remaining || $remaining > 0 );
		$title = $this->normalizeName( $displayProduct->get_name() );
		$variation = $product instanceof \WC_Product_Variation ? $this->variationLabel( $product ) : '';
		$displayTitle = '' !== $variation ? $title . ' - ' . $variation : $title;

		return [
			'product'             => $product,
			'campaign_product_id' => $row->id,
			'campaign_id'         => $row->campaignId,
			'product_id'          => $row->productId,
			'variation_id'        => $row->variationId,
			'title'               => $title,
			'display_title'       => $displayTitle,
			'variation'           => $variation,
			'copy'                => trim( wp_strip_all_tags( (string) $row->campaignCopy ) ),
			'image_id'            => (int) $imageId,
			'base'                => (float) $product->get_price( 'edit' ),
			'campaign'            => (float) $row->campaignPrice,
			'available'           => $available,
			'stock_note'          => $this->stockNote( $product, $remaining, $row->quotaReviewRequired ),
			'remaining_quantity'  => $remaining,
		];
	}

	private function stockNote( \WC_Product $product, ?int $remaining = null, bool $quotaReviewRequired = false ): string {
		if ( $quotaReviewRequired ) {
			return __( 'Availability pending confirmation', 'now-campaign-storefronts' );
		}
		if ( null !== $remaining && $remaining <= 0 ) {
			return __( 'Campaign limit reached', 'now-campaign-storefronts' );
		}
		if ( null !== $remaining && $remaining <= 10 ) {
			return sprintf( /* translators: %d: remaining campaign quantity */ __( 'Only %d left', 'now-campaign-storefronts' ), $remaining );
		}
		if ( ! $product->managing_stock() ) {
			return '';
		}
		$quantity = $product->get_stock_quantity();
		if ( null === $quantity || $quantity <= 0 ) {
			return '';
		}
		$threshold = function_exists( 'wc_get_low_stock_amount' ) ? (int) wc_get_low_stock_amount( $product ) : 2;
		if ( $threshold > 0 && $quantity <= $threshold ) {
			return sprintf( /* translators: %d: remaining stock quantity */ __( 'Only %d left', 'now-campaign-storefronts' ), $quantity );
		}
		return '';
	}

	private function variationLabel( \WC_Product_Variation $variation ): string {
		$label = wc_get_formatted_variation( $variation, true, false, false );
		return $this->normalizeName( is_string( $label ) ? $label : '' );
	}

	private function normalizeName( string $value ): string {
		$value = wp_strip_all_tags( $value );
		$value = preg_replace( '/\s+/u', ' ', $value );
		return trim( is_string( $value ) ? $value : '' );
	}
}
