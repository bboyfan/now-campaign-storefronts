<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns one editable Campaign with the state needed for product and section updates.
 */
final class GetCampaignAbility {
	public function __construct(
		private CampaignSectionRepository $sections,
		private CampaignProductRepository $products,
	) {}

	public function register(): void {
		wp_register_ability(
			'nowcampaign/get-campaign',
			[
				'label'               => 'Get Campaign',
				'description'         => 'Read one editable NOW Campaign Storefronts campaign, including its sections, campaign products, and read-only quota state. Requires manage_woocommerce and edit access for the exact campaign. Read-only.',
				'category'            => 'nowcampaign',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'campaign_id' => [
							'type'        => 'integer',
							'description' => 'Existing campaign post ID.',
							'minimum'     => 1,
						],
					],
					'required'   => [ 'campaign_id' ],
				],
				'output_schema'       => Schemas::campaignDetail(),
				'permission_callback' => [ $this, 'checkPermissions' ],
				'execute_callback'    => [ $this, 'execute' ],
				'meta'                => [
					'mcp'          => [ 'public' => true, 'type' => 'tool' ],
					'show_in_rest' => false,
					'annotations'  => [
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					],
				],
			]
		);
	}

	public function checkPermissions( $input = [] ): bool {
		$input = is_array( $input ) ? $input : [];
		return CampaignAccess::canEditCampaign( absint( $input['campaign_id'] ?? 0 ) );
	}

	public function execute( $input = [] ): array|\WP_Error {
		$input      = is_array( $input ) ? $input : [];
		$campaignId = absint( $input['campaign_id'] ?? 0 );
		$campaign   = CampaignAccess::editableCampaign( $campaignId );

		if ( ! $campaign ) {
			return new \WP_Error( 'nowcampaign_campaign_not_found', 'Campaign not found or not editable.' );
		}

		return CampaignPayload::detail(
			$campaign,
			$this->sections->forCampaign( $campaignId ),
			$this->products->forCampaign( $campaignId )
		);
	}
}
