<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignSection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Repository {
	public function find( int $id ): ?CampaignSection {
		global $wpdb;
		$table = Table::name();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	public function forCampaign( int $campaignId, bool $activeOnly = false ): array {
		global $wpdb;
		$table = Table::name();
		$sql = "SELECT * FROM {$table} WHERE campaign_id = %d";
		$args = [ $campaignId ];
		if ( $activeOnly ) {
			$sql .= ' AND status = %s';
			$args[] = 'active';
		}
		$sql .= ' ORDER BY display_order ASC, id ASC';
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		return array_map( fn( array $row ): CampaignSection => $this->hydrate( $row ), $rows ?: [] );
	}

	/**
	 * Resolve requested section IDs to the section allowed to display them.
	 *
	 * Explicit sections must be active and belong to the Campaign. Unassigned
	 * (0) or missing sections use the first active section; when every section
	 * is paused nothing is eligible. A Campaign without sections keeps the
	 * synthetic section 0 so legacy products still render.
	 *
	 * @param list<int>                  $sectionIds Requested section IDs; 0 means unassigned.
	 * @param list<CampaignSection>|null $sections   Preloaded Campaign sections, including paused ones, in display order.
	 * @return array<int, int> Requested ID => eligible section ID. Absent keys are ineligible.
	 */
	public function eligibleSections( int $campaignId, array $sectionIds, ?array $sections = null ): array {
		$sections ??= $this->forCampaign( $campaignId );

		$byId = [];
		$firstActive = null;
		foreach ( $sections as $section ) {
			$byId[ $section->id ] = $section;
			if ( null === $firstActive && $section->isActive() ) {
				$firstActive = $section->id;
			}
		}
		$fallback = null !== $firstActive ? $firstActive : ( $byId ? null : 0 );

		$requested = [];
		foreach ( $sectionIds as $sectionId ) {
			$requested[ (int) $sectionId ] = true;
		}

		$unknown = [];
		foreach ( array_keys( $requested ) as $sectionId ) {
			if ( $sectionId > 0 && ! isset( $byId[ $sectionId ] ) ) {
				$unknown[] = $sectionId;
			}
		}
		$existing = $unknown ? $this->existingIds( $unknown ) : [];

		$eligible = [];
		foreach ( array_keys( $requested ) as $sectionId ) {
			if ( $sectionId > 0 ) {
				$section = $byId[ $sectionId ] ?? null;
				if ( null !== $section ) {
					if ( $section->isAvailableForCampaign( $campaignId ) ) {
						$eligible[ $sectionId ] = $section->id;
					}
					continue;
				}
				if ( isset( $existing[ $sectionId ] ) ) {
					// The section exists but is not available in this Campaign.
					continue;
				}
			}
			if ( null !== $fallback ) {
				$eligible[ $sectionId ] = $fallback;
			}
		}

		return $eligible;
	}

	public function saveForCampaign( int $campaignId, array $rows ): array {
		global $wpdb;
		$table = Table::name();
		$existing = $this->forCampaign( $campaignId );
		$existingIds = array_fill_keys( array_map( fn( CampaignSection $section ): int => $section->id, $existing ), true );
		$existingById = [];
		foreach ( $existing as $section ) {
			$existingById[ $section->id ] = $section;
		}
		$keptIds = [];
		$keyMap = [];
		$now = current_time( 'mysql', true );

		foreach ( $rows as $position => $row ) {
			$clientKey = sanitize_key( (string) ( $row['client_key'] ?? 'section-' . $position ) );
			$id = absint( $row['id'] ?? 0 );
			$existingSection = $id > 0 && isset( $existingById[ $id ] ) ? $existingById[ $id ] : null;
			$titleColor = array_key_exists( 'title_color', $row )
				? ( sanitize_hex_color( (string) $row['title_color'] ) ?: '' )
				: ( $existingSection ? $existingSection->titleColor : '' );
			$copyColor = array_key_exists( 'copy_color', $row )
				? ( sanitize_hex_color( (string) $row['copy_color'] ) ?: '' )
				: ( $existingSection ? $existingSection->copyColor : '' );
			$ctaBgColor = array_key_exists( 'cta_bg_color', $row )
				? ( sanitize_hex_color( (string) $row['cta_bg_color'] ) ?: '' )
				: ( $existingSection ? $existingSection->ctaBgColor : '' );
			$ctaTextColor = array_key_exists( 'cta_text_color', $row )
				? ( sanitize_hex_color( (string) $row['cta_text_color'] ) ?: '' )
				: ( $existingSection ? $existingSection->ctaTextColor : '' );

			$data = [
				'campaign_id'    => $campaignId,
				'title'          => sanitize_text_field( (string) ( $row['title'] ?? '' ) ),
				'description'    => wp_kses_post( (string) ( $row['description'] ?? '' ) ),
				'image_id'       => absint( $row['image_id'] ?? 0 ),
				'layout'         => in_array( (string) ( $row['layout'] ?? '' ), CampaignSection::layouts(), true ) ? (string) $row['layout'] : CampaignSection::LAYOUT_QUICK_ORDER,
				'status'         => 'paused' === (string) ( $row['status'] ?? 'active' ) ? 'paused' : 'active',
				'display_order'  => isset( $row['display_order'] ) ? absint( $row['display_order'] ) : $position,
				'title_color'    => $titleColor,
				'copy_color'     => $copyColor,
				'cta_bg_color'   => $ctaBgColor,
				'cta_text_color' => $ctaTextColor,
				'updated_at'     => $now,
			];

			if ( $id > 0 && isset( $existingIds[ $id ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
				$result = $wpdb->update(
					$table,
					$data,
					[ 'id' => $id, 'campaign_id' => $campaignId ],
					[ '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ],
					[ '%d', '%d' ]
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'Unable to update a Campaign section.' );
				}
			} else {
				$data['created_at'] = $now;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct custom-table insert; values are prepared.
				$result = $wpdb->insert(
					$table,
					$data,
					[ '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
				);
				if ( false === $result ) {
					throw new \RuntimeException( 'Unable to create a Campaign section.' );
				}
				$id = (int) $wpdb->insert_id;
			}

			if ( $id > 0 ) {
				$keptIds[ $id ] = true;
				$keyMap[ $clientKey ] = $id;
			}
		}

		foreach ( array_keys( $existingIds ) as $existingId ) {
			if ( ! isset( $keptIds[ $existingId ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table deletion; values are prepared.
				$result = $wpdb->delete( $table, [ 'id' => $existingId, 'campaign_id' => $campaignId ], [ '%d', '%d' ] );
				if ( false === $result ) {
					throw new \RuntimeException( 'Unable to remove Campaign sections.' );
				}
			}
		}

		return $keyMap;
	}

	public function updateDesign( int $id, int $campaignId, array $design ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
		$result = $wpdb->update(
			Table::name(),
			[
				'title_color'    => sanitize_hex_color( (string) ( $design['title_color'] ?? '' ) ) ?: '',
				'copy_color'     => sanitize_hex_color( (string) ( $design['copy_color'] ?? '' ) ) ?: '',
				'cta_bg_color'   => sanitize_hex_color( (string) ( $design['cta_bg_color'] ?? '' ) ) ?: '',
				'cta_text_color' => sanitize_hex_color( (string) ( $design['cta_text_color'] ?? '' ) ) ?: '',
				'updated_at'     => current_time( 'mysql', true ),
			],
			[ 'id' => $id, 'campaign_id' => $campaignId ],
			[ '%s', '%s', '%s', '%s', '%s' ],
			[ '%d', '%d' ]
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Unable to update Campaign section design.' );
		}
	}

	/**
	 * Updates only the supplied fields of one section inside the campaign.
	 */
	public function patch( int $id, int $campaignId, array $data ): void {
		$allowed = [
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
		$data = array_intersect_key( $data, array_flip( $allowed ) );
		if ( ! $data ) {
			throw new \InvalidArgumentException( 'No Campaign section fields to update.' );
		}
		$data['updated_at'] = current_time( 'mysql', true );

		$formats = [];
		foreach ( array_keys( $data ) as $key ) {
			$formats[] = in_array( $key, [ 'image_id', 'display_order' ], true ) ? '%d' : '%s';
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table update; values are prepared.
		$result = $wpdb->update(
			Table::name(),
			$data,
			[ 'id' => $id, 'campaign_id' => $campaignId ],
			$formats,
			[ '%d', '%d' ]
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Unable to update the Campaign section.' );
		}
	}

	public function createDefault( int $campaignId ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct custom-table insert; values are prepared.
		$result = $wpdb->insert(
			Table::name(),
			[
				'campaign_id'    => $campaignId,
				'title'          => '',
				'description'    => '',
				'image_id'       => 0,
				'layout'         => CampaignSection::LAYOUT_QUICK_ORDER,
				'status'         => 'active',
				'display_order'  => 0,
				'title_color'    => '',
				'copy_color'     => '',
				'cta_bg_color'   => '',
				'cta_text_color' => '',
				'created_at'     => $now,
				'updated_at'     => $now,
			],
			[ '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Unable to create the default Campaign section.' );
		}
		return (int) $wpdb->insert_id;
	}

	public function deleteForCampaign( int $campaignId ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct custom-table deletion; values are prepared.
		$result = $wpdb->delete( Table::name(), [ 'campaign_id' => $campaignId ], [ '%d' ] );
		if ( false === $result ) {
			throw new \RuntimeException( 'Unable to remove Campaign sections.' );
		}
	}

	/**
	 * @param list<int> $ids Section IDs.
	 * @return array<int, true> Existing section IDs keyed by ID.
	 */
	private function existingIds( array $ids ): array {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql = 'SELECT id FROM %i WHERE id IN (' . $placeholders . ')';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sql is prepared once below; only generated %d placeholders are interpolated.
		$rows = $wpdb->get_col( $wpdb->prepare( $sql, Table::name(), ...$ids ) );
		return array_fill_keys( array_map( 'intval', $rows ?: [] ), true );
	}

	private function hydrate( array $row ): CampaignSection {
		return new CampaignSection(
			(int) $row['id'],
			(int) $row['campaign_id'],
			(string) $row['title'],
			(string) $row['description'],
			(int) $row['image_id'],
			(string) $row['layout'],
			(string) $row['status'],
			(int) $row['display_order'],
			(string) ( $row['title_color'] ?? '' ),
			(string) ( $row['cta_bg_color'] ?? '' ),
			(string) ( $row['cta_text_color'] ?? '' ),
			(string) ( $row['copy_color'] ?? '' )
		);
	}
}