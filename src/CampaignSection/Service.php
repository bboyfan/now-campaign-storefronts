<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignSection;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Service {
	public function __construct(
		private Repository $repository,
		private CampaignRepository $campaigns,
	) {}

	public function save( int $campaignId, array $inputRows, bool $notify = true ): array {
		if ( ! $this->campaigns->find( $campaignId ) ) {
			throw new \InvalidArgumentException( 'Campaign does not exist.' );
		}

		$rows = [];
		foreach ( $inputRows as $position => $input ) {
			$row = [
				'id'            => absint( $input['id'] ?? 0 ),
				'client_key'    => sanitize_key( (string) ( $input['client_key'] ?? 'section-' . $position ) ),
				'title'         => sanitize_text_field( (string) ( $input['title'] ?? '' ) ),
				'description'   => wp_kses_post( (string) ( $input['description'] ?? '' ) ),
				'image_id'      => absint( $input['image_id'] ?? 0 ),
				'layout'        => in_array( (string) ( $input['layout'] ?? '' ), CampaignSection::layouts(), true ) ? (string) $input['layout'] : CampaignSection::LAYOUT_QUICK_ORDER,
				'status'        => 'paused' === (string) ( $input['status'] ?? 'active' ) ? 'paused' : 'active',
				'display_order' => isset( $input['display_order'] ) ? absint( $input['display_order'] ) : $position,
			];
			foreach ( [ 'title_color', 'copy_color', 'cta_bg_color', 'cta_text_color' ] as $colorKey ) {
				if ( array_key_exists( $colorKey, $input ) ) {
					$row[ $colorKey ] = sanitize_hex_color( (string) $input[ $colorKey ] ) ?: '';
				}
			}
			$rows[] = $row;
		}

		if ( ! $rows ) {
			$rows[] = [
				'id'            => 0,
				'client_key'    => 'section-default',
				'title'         => '',
				'description'   => '',
				'image_id'      => 0,
				'layout'        => CampaignSection::LAYOUT_QUICK_ORDER,
				'status'        => 'active',
				'display_order' => 0,
			];
		}

		$keyMap = $this->repository->saveForCampaign( $campaignId, $rows );
		clean_post_cache( $campaignId );
		if ( $notify ) {
			do_action( 'nowcastf_sections_updated', $campaignId );
		}
		return $keyMap;
	}

	/**
	 * Patches one existing section inside the target campaign.
	 *
	 * Omitted fields, the section identity, and product assignments are kept.
	 */
	public function patch( int $campaignId, int $sectionId, array $patch, bool $notify = true ): CampaignSection {
		if ( ! $this->campaigns->find( $campaignId ) ) {
			throw new \InvalidArgumentException( 'Campaign does not exist.' );
		}

		$section = $this->repository->find( $sectionId );
		if ( ! $section || $section->campaignId !== $campaignId ) {
			throw new \InvalidArgumentException( 'Campaign section does not exist.' );
		}

		$data = [];
		if ( array_key_exists( 'title', $patch ) ) {
			$data['title'] = sanitize_text_field( (string) $patch['title'] );
		}
		if ( array_key_exists( 'description', $patch ) ) {
			$data['description'] = wp_kses_post( (string) $patch['description'] );
		}
		if ( array_key_exists( 'image_id', $patch ) ) {
			$data['image_id'] = absint( $patch['image_id'] );
		}
		if ( array_key_exists( 'layout', $patch ) ) {
			if ( ! in_array( (string) $patch['layout'], CampaignSection::layouts(), true ) ) {
				throw new \InvalidArgumentException( 'Unsupported Campaign section layout.' );
			}
			$data['layout'] = (string) $patch['layout'];
		}
		if ( array_key_exists( 'status', $patch ) ) {
			if ( ! in_array( (string) $patch['status'], [ 'active', 'paused' ], true ) ) {
				throw new \InvalidArgumentException( 'Campaign section status must be active or paused.' );
			}
			$data['status'] = (string) $patch['status'];
		}
		if ( array_key_exists( 'display_order', $patch ) ) {
			$data['display_order'] = absint( $patch['display_order'] );
		}
		foreach ( [ 'title_color', 'copy_color', 'cta_bg_color', 'cta_text_color' ] as $colorKey ) {
			if ( array_key_exists( $colorKey, $patch ) ) {
				$data[ $colorKey ] = sanitize_hex_color( (string) $patch[ $colorKey ] ) ?: '';
			}
		}

		if ( ! $data ) {
			throw new \InvalidArgumentException( 'At least one supported Campaign section field is required.' );
		}

		$this->repository->patch( $sectionId, $campaignId, $data );
		clean_post_cache( $campaignId );
		if ( $notify ) {
			do_action( 'nowcastf_sections_updated', $campaignId );
		}

		$updated = $this->repository->find( $sectionId );
		if ( ! $updated ) {
			throw new \RuntimeException( 'Unable to reload the Campaign section.' );
		}
		return $updated;
	}

	public function ensureDefault( int $campaignId ): int {
		$sections = $this->repository->forCampaign( $campaignId );
		if ( $sections ) {
			return $sections[0]->id;
		}
		return $this->repository->createDefault( $campaignId );
	}

	public function deleteCampaignSections( int $campaignId ): void {
		$this->repository->deleteForCampaign( $campaignId );
	}
}