<?php

namespace Bboyfan\NowCampaignStorefronts\Campaign;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CampaignRepository {
	public function find( int $campaignId ): ?\WP_Post {
		$post = get_post( $campaignId );
		if ( ! $post instanceof \WP_Post || PostType::TYPE !== $post->post_type ) {
			return null;
		}
		return $post;
	}

	/**
	 * Resolve the single Campaign lifecycle projection used by the storefront,
	 * cart and admin labels.
	 *
	 * @return array{status: string, active: bool, start: int, end: int, now: int}
	 */
	public function state( int $campaignId, ?int $now = null ): array {
		$now = $now ?? time();
		$state = [
			'status' => 'missing',
			'active' => false,
			'start'  => 0,
			'end'    => 0,
			'now'    => $now,
		];
		$post = $this->find( $campaignId );
		if ( ! $post ) {
			return $state;
		}

		$state['start'] = (int) get_post_meta( $campaignId, Meta::START_AT, true );
		$state['end']   = (int) get_post_meta( $campaignId, Meta::END_AT, true );
		if ( 'auto-draft' === $post->post_status ) {
			$state['status'] = 'draft';
			return $state;
		}
		if ( 'publish' !== $post->post_status ) {
			$state['status'] = $post->post_status;
			return $state;
		}
		if ( (bool) get_post_meta( $campaignId, Meta::ARCHIVED, true ) ) {
			$state['status'] = 'paused';
			return $state;
		}
		if ( $state['start'] > 0 && $state['end'] > 0 && $state['start'] > $state['end'] ) {
			$state['status'] = 'invalid';
			return $state;
		}
		if ( $state['start'] > 0 && $now < $state['start'] ) {
			$state['status'] = 'scheduled';
			return $state;
		}
		if ( $state['end'] > 0 && $now > $state['end'] ) {
			$state['status'] = 'expired';
			return $state;
		}

		$state['status'] = 'active';
		$state['active'] = true;
		return $state;
	}

	public function isActive( int $campaignId, ?int $now = null ): bool {
		return (bool) $this->state( $campaignId, $now )['active'];
	}

	public function title( int $campaignId ): string {
		$post = $this->find( $campaignId );
		return $post ? $post->post_title : '';
	}

	public function slug( int $campaignId ): string {
		$post = $this->find( $campaignId );
		return $post ? $post->post_name : '';
	}
}
