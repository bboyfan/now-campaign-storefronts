<?php
/**
 * Verify NOW Campaign Storefronts abilities through the MCP Adapter default server.
 *
 * Run after WordPress, WooCommerce, NOW Campaign Storefronts, and the official
 * MCP Adapter are active:
 *
 *   wp eval-file .dev/scripts/test-campaign-mcp-abilities.php
 *
 * The script creates and removes its own users, campaigns, sections, and
 * products. It does not use existing users, campaigns, or shop content.
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run this fixture with: wp eval-file .dev/scripts/test-campaign-mcp-abilities.php\n" );
	exit( 1 );
}

if ( ! class_exists( 'WooCommerce' ) ) {
	throw new RuntimeException( 'WooCommerce must be active for the Campaign MCP fixture.' );
}

if ( ! function_exists( 'wp_get_ability' ) || ! function_exists( 'wp_register_ability' ) ) {
	throw new RuntimeException( 'The WordPress Abilities API must be available for the Campaign MCP fixture.' );
}

/**
 * Compact assertion used by this fixture.
 */
function nowcastf_mcp_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Returns a positive fixture ID or fails before any cleanup depends on it.
 */
function nowcastf_mcp_id( mixed $value, string $message ): int {
	if ( is_wp_error( $value ) || (int) $value <= 0 ) {
		throw new RuntimeException( $message );
	}
	return (int) $value;
}

/**
 * Compares exact decimal strings without floating point or scale padding.
 */
function nowcastf_mcp_decimal_equals( string $expected, string $actual ): bool {
	$normalize = static function ( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^[0-9]+(?:\.[0-9]+)?$/', $value ) ) {
			return $value;
		}
		$parts    = explode( '.', $value, 2 );
		$integer  = ltrim( $parts[0], '0' );
		$integer  = '' === $integer ? '0' : $integer;
		$fraction = rtrim( $parts[1] ?? '', '0' );
		return '' === $fraction ? $integer : $integer . '.' . $fraction;
	};

	return $normalize( $expected ) === $normalize( $actual );
}

/**
 * Asserts the adapter rejected the call before execution with a WP_Error.
 *
 * @param array<int, string> $allowedCodes Expected WP_Error codes.
 */
function nowcastf_mcp_assert_permission_denied( array $result, string $context, array $allowedCodes = [ 'ability_invalid_permissions' ] ): void {
	$code = (string) ( $result['error_code'] ?? '' );
	if ( false === ( $result['success'] ?? null ) && true === ( $result['wp_error'] ?? false ) && in_array( $code, $allowedCodes, true ) ) {
		return;
	}
	throw new RuntimeException( $context . ' Actual result: ' . wp_json_encode( $result ) );
}

/**
 * Asserts execution-phase validation returned the adapter success:false envelope.
 */
function nowcastf_mcp_assert_execution_denied( array $result, string $context ): void {
	$error = $result['error'] ?? null;
	if ( false === ( $result['success'] ?? null ) && empty( $result['wp_error'] ) && is_string( $error ) && '' !== $error ) {
		return;
	}
	throw new RuntimeException( $context . ' Actual result: ' . wp_json_encode( $result ) );
}

$fixtureSuffix = strtolower( wp_generate_password( 8, false, false ) );
$adminId      = 0;
$limitedId    = 0;
$subscriberId = 0;
$campaignId   = 0;
$otherId      = 0;
$trashId      = 0;
$sectionId    = 0;
$otherSection = 0;
$productIds   = [];
$productRepo  = new \Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository();
$sectionRepo  = new \Bboyfan\NowCampaignStorefronts\CampaignSection\Repository();

try {
	$adminId = nowcastf_mcp_id(
		wp_create_user( 'nowcastf_mcp_admin_' . $fixtureSuffix, wp_generate_password( 24 ), 'mcp-admin-' . $fixtureSuffix . '@example.test' ),
		'Could not create the fixture administrator.'
	);
	$admin = new WP_User( $adminId );
	$admin->set_role( 'administrator' );
	foreach ( [ 'manage_woocommerce', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read' ] as $capability ) {
		$admin->add_cap( $capability );
	}

	$limitedId = nowcastf_mcp_id(
		wp_create_user( 'nowcastf_mcp_limited_' . $fixtureSuffix, wp_generate_password( 24 ), 'mcp-limited-' . $fixtureSuffix . '@example.test' ),
		'Could not create the limited fixture user.'
	);
	$limited = new WP_User( $limitedId );
	$limited->set_role( 'subscriber' );
	$limited->add_cap( 'manage_woocommerce' );

	$subscriberId = nowcastf_mcp_id(
		wp_create_user( 'nowcastf_mcp_subscriber_' . $fixtureSuffix, wp_generate_password( 24 ), 'mcp-subscriber-' . $fixtureSuffix . '@example.test' ),
		'Could not create the subscriber fixture user.'
	);
	( new WP_User( $subscriberId ) )->set_role( 'subscriber' );

	wp_set_current_user( $adminId );

	$campaignId = nowcastf_mcp_id(
		wp_insert_post(
			[
				'post_type'   => \Bboyfan\NowCampaignStorefronts\Campaign\PostType::TYPE,
				'post_title'  => 'MCP Campaign ' . $fixtureSuffix,
				'post_status' => 'publish',
				'post_author' => $adminId,
			],
			true
		),
		'Could not create the fixture campaign.'
	);

	$otherId = nowcastf_mcp_id(
		wp_insert_post(
			[
				'post_type'   => \Bboyfan\NowCampaignStorefronts\Campaign\PostType::TYPE,
				'post_title'  => 'MCP Other Campaign ' . $fixtureSuffix,
				'post_status' => 'draft',
				'post_author' => $adminId,
			],
			true
		),
		'Could not create the second fixture campaign.'
	);

	$trashId = nowcastf_mcp_id(
		wp_insert_post(
			[
				'post_type'   => \Bboyfan\NowCampaignStorefronts\Campaign\PostType::TYPE,
				'post_title'  => 'MCP Trash Campaign ' . $fixtureSuffix,
				'post_status' => 'draft',
				'post_author' => $adminId,
			],
			true
		),
		'Could not create the trashed fixture campaign.'
	);
	nowcastf_mcp_assert( false !== wp_trash_post( $trashId ), 'Could not trash the fixture campaign.' );

	$sectionId    = nowcastf_mcp_id( $sectionRepo->createDefault( $campaignId ), 'Could not create the fixture campaign section.' );
	$otherSection = nowcastf_mcp_id( $sectionRepo->createDefault( $otherId ), 'Could not create the second fixture campaign section.' );

	$simpleA = new WC_Product_Simple();
	$simpleA->set_name( 'MCP Simple A ' . $fixtureSuffix );
	$simpleA->set_regular_price( '55' );
	$simpleA->set_status( 'publish' );
	$productIds[] = nowcastf_mcp_id( $simpleA->save(), 'Could not create the first simple fixture product.' );

	$simpleB = new WC_Product_Simple();
	$simpleB->set_name( 'MCP Simple B ' . $fixtureSuffix );
	$simpleB->set_regular_price( '65' );
	$simpleB->set_status( 'publish' );
	$productIds[] = nowcastf_mcp_id( $simpleB->save(), 'Could not create the second simple fixture product.' );

	$variable = new WC_Product_Variable();
	$variable->set_name( 'MCP Variable ' . $fixtureSuffix );
	$variable->set_status( 'publish' );
	$variable->set_catalog_visibility( 'hidden' );
	$attribute = new WC_Product_Attribute();
	$attribute->set_id( 0 );
	$attribute->set_name( 'MCP Size' );
	$attribute->set_options( [ 'One size' ] );
	$attribute->set_position( 0 );
	$attribute->set_visible( false );
	$attribute->set_variation( true );
	$variable->set_attributes( [ $attribute ] );
	$variableId   = nowcastf_mcp_id( $variable->save(), 'Could not create the variable fixture product.' );
	$productIds[] = $variableId;

	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $variableId );
	$variation->set_regular_price( '75' );
	$variation->set_status( 'publish' );
	$variation->set_stock_status( 'instock' );
	$variation->set_attributes( [ 'mcp-size' => 'One size' ] );
	$variationId  = nowcastf_mcp_id( $variation->save(), 'Could not create the variation fixture product.' );
	$productIds[] = $variationId;

	nowcastf_mcp_assert( $simpleA->get_id() > 0 && $simpleB->get_id() > 0 && $variationId > 0, 'Could not create fixture products.' );

	$discover = wp_get_ability( 'mcp-adapter/discover-abilities' );
	$execute  = wp_get_ability( 'mcp-adapter/execute-ability' );
	nowcastf_mcp_assert( $discover instanceof WP_Ability, 'The MCP Adapter discover-abilities meta-ability is not registered.' );
	nowcastf_mcp_assert( $execute instanceof WP_Ability, 'The MCP Adapter execute-ability meta-ability is not registered.' );

	$discovered = $discover->execute();
	nowcastf_mcp_assert( is_array( $discovered ) && isset( $discovered['abilities'] ) && is_array( $discovered['abilities'] ), 'Discover-abilities did not return an ability list.' );
	$discoveredNames = array_column( $discovered['abilities'], 'name' );
	foreach ( [ 'nowcampaign/list-campaigns', 'nowcampaign/get-campaign', 'nowcampaign/set-campaign-products', 'nowcampaign/update-sections' ] as $abilityName ) {
		nowcastf_mcp_assert( in_array( $abilityName, $discoveredNames, true ), 'Discover-abilities omitted ' . $abilityName . '.' );
		$ability = wp_get_ability( $abilityName );
		nowcastf_mcp_assert( $ability instanceof WP_Ability, 'Ability is not registered: ' . $abilityName );
		$meta = $ability->get_meta();
		nowcastf_mcp_assert( true === ( $meta['mcp']['public'] ?? null ), $abilityName . ' is not MCP public.' );
		nowcastf_mcp_assert( 'tool' === ( $meta['mcp']['type'] ?? null ), $abilityName . ' is not an MCP tool.' );
		nowcastf_mcp_assert( false === ( $meta['show_in_rest'] ?? null ), $abilityName . ' must not use generic REST exposure.' );
		nowcastf_mcp_assert( isset( $meta['annotations']['readonly'] ), $abilityName . ' is missing readonly annotations.' );
	}

	$call = static function ( string $abilityName, array $parameters ) use ( $execute ): array {
		$result = $execute->execute(
			[
				'ability_name' => $abilityName,
				'parameters'   => $parameters,
			]
		);
		if ( is_wp_error( $result ) ) {
			return [
				'success'    => false,
				'wp_error'   => true,
				'error_code' => $result->get_error_code(),
				'error'      => $result->get_error_message(),
			];
		}
		nowcastf_mcp_assert( is_array( $result ) && array_key_exists( 'success', $result ), 'Execute-ability returned an invalid envelope for ' . $abilityName . ' (actual: ' . wp_json_encode( $result ) . ').' );
		return $result;
	};

	$list = $call( 'nowcampaign/list-campaigns', [ 'search' => 'MCP Campaign ' . $fixtureSuffix, 'limit' => 5 ] );
	nowcastf_mcp_assert( true === $list['success'], 'Authorized list-campaigns failed: ' . ( $list['error'] ?? 'unknown error' ) );
	nowcastf_mcp_assert( isset( $list['data']['campaigns'] ) && is_array( $list['data']['campaigns'] ), 'list-campaigns did not return campaigns.' );
	$listedIds = array_column( $list['data']['campaigns'], 'id' );
	nowcastf_mcp_assert( in_array( $campaignId, $listedIds, true ), 'list-campaigns omitted the editable fixture campaign.' );
	nowcastf_mcp_assert( 5 === $list['data']['limit'], 'list-campaigns did not honor the requested limit.' );
	foreach ( $listedIds as $listedId ) {
		nowcastf_mcp_assert( current_user_can( 'edit_post', $listedId ), 'list-campaigns returned a campaign the caller cannot edit.' );
	}

	$read = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => $campaignId ] );
	nowcastf_mcp_assert( true === $read['success'], 'Authorized get-campaign failed: ' . ( $read['error'] ?? 'unknown error' ) );
	nowcastf_mcp_assert( $campaignId === $read['data']['campaign']['id'], 'get-campaign returned the wrong campaign.' );
	nowcastf_mcp_assert( is_string( $read['data']['currency'] ), 'get-campaign did not return a currency string.' );
	nowcastf_mcp_assert( $sectionId === $read['data']['sections'][0]['id'], 'get-campaign did not return the campaign section.' );

	$set = $call(
		'nowcampaign/set-campaign-products',
		[
			'campaign_id' => $campaignId,
			'products'    => [
				[
					'saleable_id'    => $simpleA->get_id(),
					'campaign_price' => '19.99',
					'section_id'     => $sectionId,
					'campaign_copy'  => 'Launch copy',
					'status'         => 'active',
					'display_order'  => 0,
				],
				[
					'saleable_id'    => $variationId,
					'campaign_price' => '29.5',
					'status'         => 'paused',
					'display_order'  => 1,
				],
				[
					'saleable_id'    => $simpleB->get_id(),
					'campaign_price' => '12.50',
					'campaign_copy'  => 'Keep me',
					'status'         => 'active',
					'display_order'  => 2,
				],
			],
		]
	);
	nowcastf_mcp_assert( true === $set['success'], 'Authorized set-campaign-products failed: ' . ( $set['error'] ?? 'unknown error' ) );
	nowcastf_mcp_assert( 3 === $set['data']['count'], 'set-campaign-products did not return all rows.' );

	$rowsBySaleable = [];
	foreach ( $productRepo->forCampaign( $campaignId ) as $row ) {
		$rowsBySaleable[ $row->saleableId() ] = $row;
	}
	nowcastf_mcp_assert( isset( $rowsBySaleable[ $simpleA->get_id() ], $rowsBySaleable[ $variationId ], $rowsBySaleable[ $simpleB->get_id() ] ), 'set-campaign-products did not persist the batch.' );
	$simpleARowId = $rowsBySaleable[ $simpleA->get_id() ]->id;
	$simpleBRowId = $rowsBySaleable[ $simpleB->get_id() ]->id;
	$variationRowId = $rowsBySaleable[ $variationId ]->id;
	nowcastf_mcp_assert( $variationId === $rowsBySaleable[ $variationId ]->variationId && $variableId === $rowsBySaleable[ $variationId ]->productId, 'set-campaign-products did not normalize the variation identity.' );
	nowcastf_mcp_assert( $sectionId === $rowsBySaleable[ $simpleA->get_id() ]->sectionId, 'set-campaign-products did not persist the section assignment.' );
	nowcastf_mcp_assert( (float) wc_get_product( $simpleA->get_id() )->get_regular_price() === 55.0, 'set-campaign-products changed the WooCommerce catalog price.' );

	$readBack = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => $campaignId ] );
	nowcastf_mcp_assert( true === $readBack['success'], 'get-campaign failed after the product write.' );
	$readProducts = [];
	foreach ( $readBack['data']['products'] as $product ) {
		$readProducts[ $product['saleable_id'] ] = $product;
	}
	nowcastf_mcp_assert( '19.99' === $readProducts[ $simpleA->get_id() ]['campaign_price'], 'get-campaign did not read back the canonical campaign price.' );
	nowcastf_mcp_assert( 'Launch copy' === $readProducts[ $simpleA->get_id() ]['campaign_copy'], 'get-campaign did not read back the campaign copy.' );
	nowcastf_mcp_assert( null === $readProducts[ $simpleA->get_id() ]['remaining_quantity'] && false === $readProducts[ $simpleA->get_id() ]['quota_review_required'], 'get-campaign did not expose untouched quota state.' );

	global $wpdb;
	$seeded = $wpdb->update(
		\Bboyfan\NowCampaignStorefronts\CampaignProduct\Table::name(),
		[ 'remaining_quantity' => 7, 'quota_review_required' => 1 ],
		[ 'id' => $simpleARowId ],
		[ '%d', '%d' ],
		[ '%d' ]
	);
	nowcastf_mcp_assert( 1 === $seeded, 'Could not seed fixture quota state.' );

	$quotaRead = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => $campaignId ] );
	nowcastf_mcp_assert( true === $quotaRead['success'], 'get-campaign failed after seeding quota state.' );
	$quotaProducts = [];
	foreach ( $quotaRead['data']['products'] as $product ) {
		$quotaProducts[ $product['saleable_id'] ] = $product;
	}
	nowcastf_mcp_assert( 7 === $quotaProducts[ $simpleA->get_id() ]['remaining_quantity'], 'get-campaign did not expose remaining_quantity.' );
	nowcastf_mcp_assert( true === $quotaProducts[ $simpleA->get_id() ]['quota_review_required'], 'get-campaign did not expose quota_review_required.' );

	$patch = $call(
		'nowcampaign/set-campaign-products',
		[
			'campaign_id' => $campaignId,
			'products'    => [ [ 'saleable_id' => $simpleA->get_id(), 'campaign_price' => '21.00' ] ],
		]
	);
	nowcastf_mcp_assert( true === $patch['success'], 'Targeted product patch failed: ' . ( $patch['error'] ?? 'unknown error' ) );
	$rowsBySaleable = [];
	foreach ( $productRepo->forCampaign( $campaignId ) as $row ) {
		$rowsBySaleable[ $row->saleableId() ] = $row;
	}
	nowcastf_mcp_assert( 3 === count( $rowsBySaleable ), 'Targeted product patch removed omitted rows.' );
	$patchedA = $rowsBySaleable[ $simpleA->get_id() ];
	nowcastf_mcp_assert( $simpleARowId === $patchedA->id, 'Targeted product patch replaced an existing row ID.' );
	nowcastf_mcp_assert( nowcastf_mcp_decimal_equals( '21', $patchedA->campaignPrice ) && 'Launch copy' === $patchedA->campaignCopy && $sectionId === $patchedA->sectionId && 'active' === $patchedA->status, 'Targeted product patch did not preserve omitted fields.' );
	nowcastf_mcp_assert( 7 === $patchedA->remainingQuantity && true === $patchedA->quotaReviewRequired, 'Targeted product patch changed quota state.' );
	nowcastf_mcp_assert( $simpleBRowId === $rowsBySaleable[ $simpleB->get_id() ]->id && nowcastf_mcp_decimal_equals( '12.5', $rowsBySaleable[ $simpleB->get_id() ]->campaignPrice ), 'Targeted product patch changed an omitted row.' );
	nowcastf_mcp_assert( $variationRowId === $rowsBySaleable[ $variationId ]->id && 'paused' === $rowsBySaleable[ $variationId ]->status, 'Targeted product patch changed the omitted variation.' );
	nowcastf_mcp_assert( (float) wc_get_product( $simpleA->get_id() )->get_regular_price() === 55.0, 'Targeted product patch changed the WooCommerce catalog price.' );

	$badPrice = $call(
		'nowcampaign/set-campaign-products',
		[
			'campaign_id' => $campaignId,
			'products'    => [
				[ 'saleable_id' => $simpleB->get_id(), 'campaign_price' => '33.00' ],
				[ 'saleable_id' => $simpleA->get_id(), 'campaign_price' => '0.00' ],
			],
		]
	);
	nowcastf_mcp_assert_execution_denied( $badPrice, 'Nonpositive campaign price was accepted.' );
	nowcastf_mcp_assert( 3 === count( $productRepo->forCampaign( $campaignId ) ), 'Rejected price batch created rows.' );
	nowcastf_mcp_assert( nowcastf_mcp_decimal_equals( '21', $productRepo->find( $simpleARowId )->campaignPrice ) && nowcastf_mcp_decimal_equals( '12.5', $productRepo->find( $simpleBRowId )->campaignPrice ), 'Rejected price batch partially mutated rows.' );

	$crossSection = $call(
		'nowcampaign/set-campaign-products',
		[
			'campaign_id' => $campaignId,
			'products'    => [ [ 'saleable_id' => $simpleA->get_id(), 'campaign_price' => '22.00', 'section_id' => $otherSection ] ],
		]
	);
	nowcastf_mcp_assert_execution_denied( $crossSection, 'Cross-campaign section was accepted for a product.' );
	nowcastf_mcp_assert( nowcastf_mcp_decimal_equals( '21', $productRepo->find( $simpleARowId )->campaignPrice ), 'Rejected cross-campaign section mutated the product.' );
	nowcastf_mcp_assert( 3 === count( $productRepo->forCampaign( $campaignId ) ), 'Rejected cross-campaign section created rows.' );

	$sectionPatch = $call(
		'nowcampaign/update-sections',
		[
			'campaign_id'   => $campaignId,
			'section_id'    => $sectionId,
			'description'   => 'Section description',
			'layout'        => 'editorial',
			'title_color'   => '#112233',
			'cta_bg_color'  => '#445566',
			'status'        => 'paused',
			'display_order' => 4,
		]
	);
	nowcastf_mcp_assert( true === $sectionPatch['success'], 'Authorized update-sections failed: ' . ( $sectionPatch['error'] ?? 'unknown error' ) );

	$titlePatch = $call( 'nowcampaign/update-sections', [ 'campaign_id' => $campaignId, 'section_id' => $sectionId, 'title' => 'Patched title' ] );
	nowcastf_mcp_assert( true === $titlePatch['success'], 'Targeted section title patch failed: ' . ( $titlePatch['error'] ?? 'unknown error' ) );
	$patchedSection = $sectionRepo->find( $sectionId );
	nowcastf_mcp_assert( $patchedSection instanceof \Bboyfan\NowCampaignStorefronts\CampaignSection\CampaignSection, 'Patched section disappeared.' );
	nowcastf_mcp_assert( 'Patched title' === $patchedSection->title && 'Section description' === $patchedSection->description, 'Section title patch did not preserve the description.' );
	nowcastf_mcp_assert( 'editorial' === $patchedSection->layout && '#112233' === $patchedSection->titleColor && '#445566' === $patchedSection->ctaBgColor, 'Section title patch did not preserve layout or design.' );
	nowcastf_mcp_assert( 'paused' === $patchedSection->status && 4 === $patchedSection->displayOrder, 'Section title patch did not preserve status or order.' );
	nowcastf_mcp_assert( $sectionId === $productRepo->find( $simpleARowId )->sectionId, 'Section patch changed the product assignment.' );

	$crossSectionPatch = $call( 'nowcampaign/update-sections', [ 'campaign_id' => $campaignId, 'section_id' => $otherSection, 'title' => 'Wrong campaign' ] );
	nowcastf_mcp_assert_execution_denied( $crossSectionPatch, 'Cross-campaign section patch was accepted.' );
	nowcastf_mcp_assert( '' === $sectionRepo->find( $otherSection )->title, 'Rejected cross-campaign section patch mutated the other section.' );

	$emptyPatch = $call( 'nowcampaign/update-sections', [ 'campaign_id' => $campaignId, 'section_id' => $sectionId ] );
	nowcastf_mcp_assert_execution_denied( $emptyPatch, 'Empty section patch was accepted.' );
	nowcastf_mcp_assert( 'Patched title' === $sectionRepo->find( $sectionId )->title, 'Rejected empty section patch mutated the section.' );

	$zeroId = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => 0 ] );
	nowcastf_mcp_assert_permission_denied( $zeroId, 'Nonpositive campaign ID was accepted.', [ 'ability_invalid_permissions', 'ability_invalid_input' ] );

	$nonCampaign = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => $simpleB->get_id() ] );
	nowcastf_mcp_assert_permission_denied( $nonCampaign, 'A non-campaign post was accepted by get-campaign.' );

	$trashed = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => $trashId ] );
	nowcastf_mcp_assert_permission_denied( $trashed, 'A trashed campaign was accepted by get-campaign.' );

	wp_set_current_user( $limitedId );
	$limitedList = $call( 'nowcampaign/list-campaigns', [ 'search' => 'MCP Campaign ' . $fixtureSuffix ] );
	nowcastf_mcp_assert( true === $limitedList['success'], 'Limited user list-campaigns failed unexpectedly.' );
	nowcastf_mcp_assert( ! in_array( $campaignId, array_column( $limitedList['data']['campaigns'], 'id' ), true ), 'list-campaigns exposed a campaign without edit access.' );
	$limitedRead = $call( 'nowcampaign/get-campaign', [ 'campaign_id' => $campaignId ] );
	nowcastf_mcp_assert_permission_denied( $limitedRead, 'manage_woocommerce without edit access was allowed to read a campaign.' );
	$limitedWrite = $call( 'nowcampaign/set-campaign-products', [ 'campaign_id' => $campaignId, 'products' => [ [ 'saleable_id' => $simpleA->get_id(), 'campaign_price' => '23.00' ] ] ] );
	nowcastf_mcp_assert_permission_denied( $limitedWrite, 'manage_woocommerce without edit access was allowed to write products.' );
	nowcastf_mcp_assert( nowcastf_mcp_decimal_equals( '21', $productRepo->find( $simpleARowId )->campaignPrice ), 'Rejected limited-user write mutated the product.' );

	wp_set_current_user( $subscriberId );
	$subscriberList = $call( 'nowcampaign/list-campaigns', [ 'search' => 'MCP Campaign ' . $fixtureSuffix ] );
	nowcastf_mcp_assert_permission_denied( $subscriberList, 'A subscriber without manage_woocommerce was allowed to list campaigns.' );
	$subscriberWrite = $call( 'nowcampaign/update-sections', [ 'campaign_id' => $campaignId, 'section_id' => $sectionId, 'title' => 'Subscriber write' ] );
	nowcastf_mcp_assert_permission_denied( $subscriberWrite, 'A subscriber without manage_woocommerce was allowed to update a section.' );
	nowcastf_mcp_assert( 'Patched title' === $sectionRepo->find( $sectionId )->title, 'Rejected subscriber write mutated the section.' );

	wp_set_current_user( $adminId );
	nowcastf_mcp_assert( 3 === count( $productRepo->forCampaign( $campaignId ) ), 'Final fixture product count changed unexpectedly.' );

	echo "[PASS] Campaign MCP abilities discover, authorize, patch targeted rows, and reject invalid or unauthorized writes.\n";
} finally {
	if ( $adminId > 0 ) {
		wp_set_current_user( $adminId );
	}
	if ( $campaignId > 0 ) {
		$productRepo->deleteForCampaign( $campaignId );
	}
	if ( $otherId > 0 ) {
		$productRepo->deleteForCampaign( $otherId );
		$sectionRepo->deleteForCampaign( $otherId );
	}
	if ( $sectionId > 0 && $campaignId > 0 ) {
		$sectionRepo->deleteForCampaign( $campaignId );
	}
	foreach ( [ $campaignId, $otherId, $trashId ] as $fixtureCampaignId ) {
		if ( $fixtureCampaignId > 0 ) {
			wp_delete_post( $fixtureCampaignId, true );
		}
	}
	foreach ( $productIds as $productId ) {
		if ( $productId > 0 ) {
			wp_delete_post( $productId, true );
		}
	}
	wp_set_current_user( 0 );
	if ( ! function_exists( 'wp_delete_user' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	foreach ( [ $subscriberId, $limitedId, $adminId ] as $fixtureUserId ) {
		if ( $fixtureUserId > 0 ) {
			wp_delete_user( $fixtureUserId );
		}
	}
}
