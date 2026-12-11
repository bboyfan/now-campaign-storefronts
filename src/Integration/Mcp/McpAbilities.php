<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Service as CampaignProductService;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Service as CampaignSectionService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Campaign abilities on the WordPress Abilities API.
 *
 * The plugin still supports WordPress versions without the Abilities API; in
 * that case registration is skipped and no MCP surface is exposed.
 */
final class McpAbilities {
	public function __construct(
		private CampaignSectionRepository $sections,
		private CampaignProductRepository $products,
		private CampaignProductService $productService,
		private CampaignSectionService $sectionService,
	) {}

	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', [ $this, 'registerCategory' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'registerAbilities' ] );
	}

	public function registerCategory(): void {
		wp_register_ability_category(
			'nowcampaign',
			[
				'label'       => 'NOW Campaign Storefronts',
				'description' => 'Read and update NOW Campaign Storefronts campaigns, campaign products, and campaign sections.',
			]
		);
	}

	public function registerAbilities(): void {
		if ( ! function_exists( 'wp_has_ability_category' ) || ! wp_has_ability_category( 'nowcampaign' ) ) {
			return;
		}

		( new ListCampaignsAbility() )->register();
		( new GetCampaignAbility( $this->sections, $this->products ) )->register();
		( new SetCampaignProductsAbility( $this->productService, $this->sections ) )->register();
		( new UpdateSectionsAbility( $this->sectionService ) )->register();
	}
}
