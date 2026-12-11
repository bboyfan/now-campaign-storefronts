<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * JSON Schemas shared by the Campaign abilities.
 */
final class Schemas {
	public static function campaignSummary(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'       => [ 'type' => 'integer' ],
				'title'    => [ 'type' => 'string' ],
				'status'   => [ 'type' => 'string' ],
				'slug'     => [ 'type' => 'string' ],
				'start_at' => [ 'type' => 'integer' ],
				'end_at'   => [ 'type' => 'integer' ],
				'archived' => [ 'type' => 'boolean' ],
			],
			'required'   => [ 'id', 'title', 'status', 'slug', 'start_at', 'end_at', 'archived' ],
		];
	}

	public static function section(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'             => [ 'type' => 'integer' ],
				'title'          => [ 'type' => 'string' ],
				'description'    => [ 'type' => 'string' ],
				'image_id'       => [ 'type' => 'integer' ],
				'layout'         => [ 'type' => 'string' ],
				'status'         => [ 'type' => 'string' ],
				'display_order'  => [ 'type' => 'integer' ],
				'title_color'    => [ 'type' => 'string' ],
				'copy_color'     => [ 'type' => 'string' ],
				'cta_bg_color'   => [ 'type' => 'string' ],
				'cta_text_color' => [ 'type' => 'string' ],
			],
			'required'   => [
				'id',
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
			],
		];
	}

	public static function product(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'                    => [ 'type' => 'integer' ],
				'saleable_id'           => [ 'type' => 'integer' ],
				'product_id'            => [ 'type' => 'integer' ],
				'variation_id'          => [ 'type' => 'integer' ],
				'section_id'            => [ 'type' => 'integer' ],
				'campaign_price'        => [ 'type' => 'string' ],
				'remaining_quantity'    => [ 'type' => [ 'integer', 'null' ] ],
				'quota_review_required' => [ 'type' => 'boolean' ],
				'campaign_copy'         => [ 'type' => 'string' ],
				'status'                => [ 'type' => 'string' ],
				'display_order'         => [ 'type' => 'integer' ],
			],
			'required'   => [
				'id',
				'saleable_id',
				'product_id',
				'variation_id',
				'section_id',
				'campaign_price',
				'remaining_quantity',
				'quota_review_required',
				'campaign_copy',
				'status',
				'display_order',
			],
		];
	}

	public static function campaignDetail(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'campaign'  => self::campaignSummary(),
				'currency'  => [ 'type' => 'string' ],
				'permalink' => [ 'type' => 'string' ],
				'sections'  => [ 'type' => 'array', 'items' => self::section() ],
				'products'  => [ 'type' => 'array', 'items' => self::product() ],
			],
			'required'   => [ 'campaign', 'currency', 'permalink', 'sections', 'products' ],
		];
	}

	public static function decimalPrice(): array {
		return [
			'type'        => 'string',
			'description' => 'Positive decimal price using a dot and at most 8 decimal places.',
			'pattern'     => '^[0-9]+(?:\.[0-9]{1,8})?$',
			'minLength'   => 1,
		];
	}
}
