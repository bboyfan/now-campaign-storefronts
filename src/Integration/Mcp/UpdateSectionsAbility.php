<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\CampaignSection\CampaignSection;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Service as CampaignSectionService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Patches one existing section of a Campaign. It never creates, deletes, or
 * replaces the section list.
 */
final class UpdateSectionsAbility {
	private const PATCH_FIELDS = [
		'title',
		'description',
		'image_id',
		'layout',
		'status',
		'display_order',
		'title_color',
		'copy_color',
		'cta_bg_color',
		'cta_text_color',
	];

	public function __construct( private CampaignSectionService $sections ) {}

	public function register(): void {
		wp_register_ability(
			'nowcampaign/update-sections',
			[
				'label'               => 'Update Campaign Section',
				'description'         => 'Patch one existing section in a campaign. Only supplied content, layout, status, order, or design fields change; omitted fields, the section ID, and product assignments are preserved. This ability cannot create, delete, or bulk-replace sections. Requires manage_woocommerce and edit access for the exact campaign.',
				'category'            => 'nowcampaign',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'campaign_id'    => [
							'type'        => 'integer',
							'description' => 'Existing campaign post ID.',
							'minimum'     => 1,
						],
						'section_id'     => [
							'type'        => 'integer',
							'description' => 'Existing section ID in that campaign.',
							'minimum'     => 1,
						],
						'title'          => [ 'type' => 'string' ],
						'description'    => [ 'type' => 'string' ],
						'image_id'       => [ 'type' => 'integer', 'minimum' => 0 ],
						'layout'         => [ 'type' => 'string', 'enum' => CampaignSection::layouts() ],
						'status'         => [ 'type' => 'string', 'enum' => [ 'active', 'paused' ] ],
						'display_order'  => [ 'type' => 'integer', 'minimum' => 0 ],
						'title_color'    => [ 'type' => 'string' ],
						'copy_color'     => [ 'type' => 'string' ],
						'cta_bg_color'   => [ 'type' => 'string' ],
						'cta_text_color' => [ 'type' => 'string' ],
					],
					'required'   => [ 'campaign_id', 'section_id' ],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'campaign_id' => [ 'type' => 'integer' ],
						'section'     => Schemas::section(),
					],
					'required'   => [ 'campaign_id', 'section' ],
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
		$sectionId  = absint( $input['section_id'] ?? 0 );

		if ( ! CampaignAccess::canEditCampaign( $campaignId ) ) {
			return new \WP_Error( 'nowcampaign_campaign_not_found', 'Campaign not found or not editable.' );
		}

		$patch = [];
		foreach ( self::PATCH_FIELDS as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$patch[ $field ] = $input[ $field ];
			}
		}
		if ( ! $patch ) {
			return new \WP_Error( 'nowcampaign_invalid_section', 'At least one section field is required.' );
		}

		try {
			$section = $this->sections->patch( $campaignId, $sectionId, $patch );
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'nowcampaign_invalid_section', $error->getMessage() );
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'nowcampaign_section_update_failed', 'Campaign section could not be updated.' );
		}

		return [
			'campaign_id' => $campaignId,
			'section'     => CampaignPayload::section( $section ),
		];
	}
}
