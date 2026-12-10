<?php

namespace Bboyfan\NowCampaignStorefronts\Storefront;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignContext;
use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Shortcodes {
	public function __construct(
		private CampaignRepository $campaigns,
		private CampaignSectionRenderer $sections,
		private BulkPricingNotice $bulkPricingNotice,
		private MiniCart $miniCart,
		private Assets $assets,
	) {}

	public function register(): void {
		add_shortcode( 'nowcastf_products', [ $this, 'products' ] );
		add_shortcode( 'nowcastf_mini_cart', [ $this, 'miniCart' ] );
	}

	public function products( array $atts = [] ): string {
		if ( ! doing_action( 'wp_head' ) && ! is_feed() ) {
			CampaignRenderer::markProductsRendered();
		}
		$this->assets->enqueue();
		$atts = shortcode_atts( [ 'campaign_id' => 0 ], $atts, 'nowcastf_products' );
		$campaignId = absint( $atts['campaign_id'] );
		if ( $campaignId <= 0 ) {
			// Shared context validates the candidate: inside a Bricks template
			// get_the_ID() can be the template post, so fall back to the
			// queried Campaign instead of trusting it blindly.
			$campaignId = CampaignContext::resolveId( (int) get_the_ID() );
		}
		if ( $campaignId <= 0 || ! $this->campaigns->find( $campaignId ) ) {
			return '';
		}
		$state = $this->campaigns->state( $campaignId );
		if ( empty( $state['active'] ) ) {
			return '<div class="woocommerce-info woo-campaign-unavailable">' . esc_html( $this->unavailableMessage( $state ) ) . '</div>';
		}
		return $this->bulkPricingNotice->render( $campaignId ) . $this->sections->render( $campaignId );
	}

	public function miniCart(): string {
		CampaignRenderer::markMiniCartRendered();
		return $this->miniCart->render();
	}

	/**
	 * @param array{status: string, start: int, end: int} $state Lifecycle state.
	 */
	private function unavailableMessage( array $state ): string {
		switch ( (string) $state['status'] ) {
			case 'paused':
				return __( 'This campaign is paused.', 'now-campaign-storefronts' );
			case 'scheduled':
				return (int) $state['start'] > 0
					? sprintf(
						/* translators: %s: campaign start date */
						__( 'This campaign starts on %s.', 'now-campaign-storefronts' ),
						wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['start'], wp_timezone() )
					)
					: __( 'This campaign has not started yet.', 'now-campaign-storefronts' );
			case 'expired':
				return __( 'This campaign has ended.', 'now-campaign-storefronts' );
			case 'invalid':
				return __( 'This campaign schedule is invalid.', 'now-campaign-storefronts' );
			default:
				return __( 'This campaign is not currently available.', 'now-campaign-storefronts' );
		}
	}
}
