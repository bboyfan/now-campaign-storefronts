<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\Campaign\PostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists Campaigns the current user is allowed to edit.
 */
final class ListCampaignsAbility {
	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT     = 100;

	public function register(): void {
		wp_register_ability(
			'nowcampaign/list-campaigns',
			[
				'label'               => 'List Campaigns',
				'description'         => 'List editable NOW Campaign Storefronts campaigns with deterministic ID ordering. Requires manage_woocommerce and edit access for every returned campaign. Read-only.',
				'category'            => 'nowcampaign',
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'limit'  => [
							'type'        => 'integer',
							'description' => 'Maximum campaigns to return.',
							'minimum'     => 1,
							'maximum'     => self::MAX_LIMIT,
							'default'     => self::DEFAULT_LIMIT,
						],
						'offset' => [
							'type'        => 'integer',
							'description' => 'Number of matching campaigns to skip.',
							'minimum'     => 0,
							'default'     => 0,
						],
						'search' => [
							'type'        => 'string',
							'description' => 'Optional WordPress search phrase.',
							'maxLength'   => 200,
						],
					],
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'campaigns' => [ 'type' => 'array', 'items' => Schemas::campaignSummary() ],
						'count'     => [ 'type' => 'integer' ],
						'limit'     => [ 'type' => 'integer' ],
						'offset'    => [ 'type' => 'integer' ],
					],
					'required'   => [ 'campaigns', 'count', 'limit', 'offset' ],
				],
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

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Ability callback signature.
	public function checkPermissions( $input = [] ): bool {
		return CampaignAccess::canManage();
	}

	public function execute( $input = [] ): array {
		$input  = is_array( $input ) ? $input : [];
		$limit  = isset( $input['limit'] ) ? absint( $input['limit'] ) : self::DEFAULT_LIMIT;
		$limit  = max( 1, min( self::MAX_LIMIT, $limit ) );
		$offset = isset( $input['offset'] ) ? absint( $input['offset'] ) : 0;
		$search = isset( $input['search'] ) ? sanitize_text_field( (string) $input['search'] ) : '';

		$query = [
			'post_type'           => PostType::TYPE,
			'post_status'         => [ 'publish', 'draft', 'pending', 'private', 'future' ],
			'posts_per_page'      => $limit,
			'offset'              => $offset,
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
		];
		if ( '' !== $search ) {
			$query['s'] = $search;
		}

		$campaigns = [];
		foreach ( get_posts( $query ) as $post ) {
			if ( ! $post instanceof \WP_Post || ! CampaignAccess::canEditCampaign( (int) $post->ID ) ) {
				continue;
			}
			$campaigns[] = CampaignPayload::summary( $post );
		}

		return [
			'campaigns' => $campaigns,
			'count'     => count( $campaigns ),
			'limit'     => $limit,
			'offset'    => $offset,
		];
	}
}
