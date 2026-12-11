<?php

namespace Bboyfan\NowCampaignStorefronts\Integration\Mcp;

use Bboyfan\NowCampaignStorefronts\Campaign\PostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authorization for Campaign abilities exposed through the MCP adapter.
 *
 * MCP exposure only makes an ability discoverable. Every call still runs the
 * normal WordPress capability checks against the current user.
 */
final class CampaignAccess {
	public static function canManage(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Returns the Campaign when the current user may read or mutate it.
	 */
	public static function editableCampaign( int $campaignId ): ?\WP_Post {
		if ( $campaignId <= 0 || ! self::canManage() ) {
			return null;
		}

		$post = get_post( $campaignId );
		if ( ! $post instanceof \WP_Post || PostType::TYPE !== $post->post_type ) {
			return null;
		}

		if ( in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) {
			return null;
		}

		if ( ! current_user_can( 'edit_post', $campaignId ) ) {
			return null;
		}

		return $post;
	}

	public static function canEditCampaign( int $campaignId ): bool {
		return null !== self::editableCampaign( $campaignId );
	}
}
