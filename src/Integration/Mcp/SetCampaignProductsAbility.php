<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\CampaignProduct\Service as CampaignProductService;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Updates or inserts specific Campaign product rows without replacing the list.
 */
final class SetCampaignProductsAbility {
	public const MAX_PRODUCTS = 100;

	public function __construct(
		private CampaignProductService $products,
		private CampaignSectionRepository $sections,
	) {}

	public function register(): void {
		wp_register_ability(
			'nowcampaign/set-campaign-products',
			[
				'label'               => 'Set Campaign Products',
				'description'         => 'Update or insert the supplied campaign products in one campaign. Existing rows keep their IDs, omitted optional fields keep their values, and Campaign quota state is preserved; rows not included are never removed. Requires manage_woocommerce and edit access for the exact campaign. Does not change WooCommerce catalog prices.',
				'category'            => 'nowcampaign',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'campaign_id' => [
							'type'        => 'integer',
							'description' => 'Existing campaign post ID.',
							'minimum'     => 1,
						],
						'products'    => [
							'type'        => 'array',
							'description' => 'Saleable products or variations to update or insert.',
							'minItems'    => 1,
							'maxItems'    => self::MAX_PRODUCTS,
							'items'       => [
								'type'       => 'object',
								'properties' => [
									'saleable_id'    => [
										'type'        => 'integer',
										'description' => 'Simple product ID or variation ID.',
										'minimum'     => 1,
									],
									'campaign_price' => Schemas::decimalPrice(),
									'section_id'     => [
										'type'        => 'integer',
										'description' => 'Existing section in the same campaign, or 0 for no section.',
										'minimum'     => 0,
									],
									'campaign_copy'  => [ 'type' => 'string' ],
									'status'         => [
										'type' => 'string',
										'enum' => [ 'active', 'paused' ],
									],
									'display_order'  => [ 'type' => 'integer', 'minimum' => 0 ],
								],
								'required'   => [ 'saleable_id', 'campaign_price' ],
							],
						],
					],
					'required'   => [ 'campaign_id', 'products' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'campaign_id' => [ 'type' => 'integer' ],
						'count'       => [ 'type' => 'integer' ],
						'products'    => [ 'type' => 'array', 'items' => Schemas::product() ],
					],
					'required'   => [ 'campaign_id', 'count', 'products' ],
				],
				'permission_callback' => [ $this, 'checkPermissions' ],
				'execute_callback'    => [ $this, 'execute' ],
				'meta'                => [
					'mcp'          => [ 'public' => true, 'type' => 'tool' ],
					'show_in_rest' => false,
					'annotations'  => [
						'readonly'    => false,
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
		$rows       = $input['products'] ?? null;

		if ( ! CampaignAccess::canEditCampaign( $campaignId ) ) {
			return new \WP_Error( 'nowcampaign_campaign_not_found', 'Campaign not found or not editable.' );
		}
		if ( ! is_array( $rows ) || ! $rows ) {
			return new \WP_Error( 'nowcampaign_invalid_products', 'At least one campaign product is required.' );
		}

		// Validate every section before the first write so a bad batch changes nothing.
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 'section_id', $row ) ) {
				continue;
			}
			$sectionId = absint( $row['section_id'] );
			if ( $sectionId <= 0 ) {
				continue;
			}
			$section = $this->sections->find( $sectionId );
			if ( ! $section || $section->campaignId !== $campaignId ) {
				return new \WP_Error( 'nowcampaign_invalid_section', 'Section does not belong to this campaign.' );
			}
		}

		try {
			$saved = $this->products->patch( $campaignId, $rows );
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'nowcampaign_invalid_products', $error->getMessage() );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'nowcampaign_product_update_failed', 'Campaign products could not be saved.' );
		}

		return [
			'campaign_id' => $campaignId,
			'count'       => count( $saved ),
			'products'    => array_map( [ CampaignPayload::class, 'productRow' ], $saved ),
		];
	}
}
