<?php

namespace Bboyfan\NowCampaignStorefronts\Pricing;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as SectionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CampaignPriceResolver {
	public function __construct(
		private CampaignRepository $campaigns,
		private Repository $campaignProducts,
		private SectionRepository $sections,
	) {}

	public function resolve( int $campaignId, int $campaignProductId, int $productId, int $variationId ): ?CampaignProduct {
		if ( ! $this->campaigns->isActive( $campaignId ) ) {
			return null;
		}
		$item = $this->campaignProducts->find( $campaignProductId );
		if ( ! $item || ! $item->isActive() || $item->campaignId !== $campaignId ) {
			return null;
		}
		if ( $item->productId !== $productId || $item->variationId !== $variationId ) {
			return null;
		}
		if ( $item->sectionId > 0 ) {
			$section = $this->sections->find( $item->sectionId );
			if ( $section && ! $section->isAvailableForCampaign( $item->campaignId ) ) {
				return null;
			}
		}
		return $item;
	}

	public function resolveFromCartItem( array $cartItem ): ?CampaignProduct {
		return $this->resolve(
			absint( $cartItem['_woo_campaign_id'] ?? 0 ),
			absint( $cartItem['_woo_campaign_product_id'] ?? 0 ),
			absint( $cartItem['product_id'] ?? 0 ),
			absint( $cartItem['variation_id'] ?? 0 )
		);
	}
}
