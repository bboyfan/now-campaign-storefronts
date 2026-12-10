<?php

namespace Bboyfan\NowCampaignStorefronts\Admin;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignService;
use Bboyfan\NowCampaignStorefronts\Campaign\Meta;
use Bboyfan\NowCampaignStorefronts\Campaign\PostType;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CampaignList {
	/** @var array<int, array{total: int, active: int}>|null */
	private ?array $productCounts = null;

	public function __construct(
		private CampaignService $campaigns,
		private Repository $products,
	) {}

	public function register(): void {
		add_filter( 'manage_' . PostType::TYPE . '_posts_columns', [ $this, 'columns' ] );
		add_action( 'manage_' . PostType::TYPE . '_posts_custom_column', [ $this, 'renderColumn' ], 10, 2 );
	}

	public function columns( array $columns ): array {
		$result = [];
		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;
			if ( 'title' === $key ) {
				$result['nowcastf_status'] = __( 'Status', 'now-campaign-storefronts' );
				$result['nowcastf_schedule'] = __( 'Schedule', 'now-campaign-storefronts' );
				$result['nowcastf_products'] = __( 'Products', 'now-campaign-storefronts' );
			}
		}
		return $result;
	}

	public function renderColumn( string $column, int $postId ): void {
		if ( 'nowcastf_status' === $column ) {
			$status = $this->campaigns->statusLabel( $postId );
			echo '<span class="nowcastf-list-status woo-campaign-list-status-' . esc_attr( sanitize_html_class( $status ) ) . '"><span aria-hidden="true"></span>' . esc_html( $this->statusText( $status ) ) . '</span>';
			return;
		}

		if ( 'nowcastf_schedule' === $column ) {
			$start = (int) get_post_meta( $postId, Meta::START_AT, true );
			$end = (int) get_post_meta( $postId, Meta::END_AT, true );
			if ( ! $start && ! $end ) {
				echo '<span class="nowcastf-list-muted">' . esc_html__( 'Always available', 'now-campaign-storefronts' ) . '</span>';
				return;
			}
			if ( $start ) {
				echo '<span class="nowcastf-list-date"><small>' . esc_html__( 'Start', 'now-campaign-storefronts' ) . '</small>' . esc_html( wp_date( 'M j, Y H:i', $start, wp_timezone() ) ) . '</span>';
			}
			if ( $end ) {
				echo '<span class="nowcastf-list-date"><small>' . esc_html__( 'End', 'now-campaign-storefronts' ) . '</small>' . esc_html( wp_date( 'M j, Y H:i', $end, wp_timezone() ) ) . '</span>';
			}
			return;
		}

		if ( 'nowcastf_products' === $column ) {
			$row = $this->productCounts()[ $postId ] ?? [ 'total' => 0, 'active' => 0 ];
			echo '<strong>' . esc_html( number_format_i18n( (int) $row['total'] ) ) . '</strong>';
			if ( (int) $row['total'] !== (int) $row['active'] ) {
				/* translators: %d: Number of active products */
				echo '<small class="nowcastf-list-product-detail">' . esc_html( sprintf( __( '%d active', 'now-campaign-storefronts' ), (int) $row['active'] ) ) . '</small>';
			}
		}
	}

	/**
	 * @return array<int, array{total: int, active: int}>
	 */
	private function productCounts(): array {
		if ( null !== $this->productCounts ) {
			return $this->productCounts;
		}
		$ids = [];
		if ( isset( $GLOBALS['wp_query']->posts ) && is_array( $GLOBALS['wp_query']->posts ) ) {
			foreach ( $GLOBALS['wp_query']->posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					$ids[] = (int) $post->ID;
				}
			}
		}
		$this->productCounts = $this->products->countsForCampaigns( $ids );
		return $this->productCounts;
	}

	private function statusText( string $status ): string {
		$labels = [
			'active'    => __( 'Active', 'now-campaign-storefronts' ),
			'scheduled' => __( 'Scheduled', 'now-campaign-storefronts' ),
			'expired'   => __( 'Ended', 'now-campaign-storefronts' ),
			'paused'    => __( 'Paused', 'now-campaign-storefronts' ),
			'invalid'   => __( 'Invalid schedule', 'now-campaign-storefronts' ),
			'draft'     => __( 'Draft', 'now-campaign-storefronts' ),
			'pending'   => __( 'Pending', 'now-campaign-storefronts' ),
			'private'   => __( 'Private', 'now-campaign-storefronts' ),
		];
		return $labels[ $status ] ?? ucfirst( str_replace( '-', ' ', $status ) );
	}
}
