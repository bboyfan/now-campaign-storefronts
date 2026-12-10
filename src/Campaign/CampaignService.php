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
}
