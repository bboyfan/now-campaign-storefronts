<?php

namespace Bboyfan\NowCampaignStorefronts\Campaign;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CampaignService {
	public function __construct( private CampaignRepository $campaigns ) {}

	public function isAvailable( int $campaignId ): bool {
		return $this->campaigns->isActive( $campaignId );
	}

	public function statusLabel( int $campaignId ): string {
		return (string) $this->campaigns->state( $campaignId )['status'];
	}

	public function statusText( string $status ): string {
		$labels = [
			'active'    => __( 'Active', 'now-campaign-storefronts' ),
			'scheduled' => __( 'Scheduled', 'now-campaign-storefronts' ),
			'expired'   => __( 'Ended', 'now-campaign-storefronts' ),
			'paused'    => __( 'Paused', 'now-campaign-storefronts' ),
			'archived'  => __( 'Paused', 'now-campaign-storefronts' ),
			'invalid'   => __( 'Invalid schedule', 'now-campaign-storefronts' ),
			'draft'     => __( 'Draft', 'now-campaign-storefronts' ),
			'pending'   => __( 'Pending review', 'now-campaign-storefronts' ),
			'private'   => __( 'Private', 'now-campaign-storefronts' ),
		];
		return $labels[ $status ] ?? ucfirst( str_replace( '-', ' ', $status ) );
	}
}
