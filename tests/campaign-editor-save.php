<?php
/**
 * Local WP-CLI integration check for the Campaign editor save contract.
 *
 * Covers the structural payload pair (product sections + Campaign items):
 * one-sided or blank halves are rejected before any write, malformed rows,
 * wrong containers, and wrong row kinds are rejected instead of being dropped
 * into a clear or partial replacement, unknown paired section references are
 * rejected instead of being remapped, paired saves and explicit paired clears
 * still apply, absent halves perform no structural writes, and separate
 * media/design payloads still apply on their own.
 *
 * Run from the WordPress root:
 * wp eval-file wp-content/plugins/now-campaign-storefronts/tests/campaign-editor-save.php
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- WP-CLI integration script that drives the real save handler.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}
if ( ! class_exists( 'WooCommerce' ) ) {
	WP_CLI::error( 'WooCommerce must be active.' );
}

use Bboyfan\NowCampaignStorefronts\Admin\CampaignEditor;
use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\Campaign\CampaignService;
use Bboyfan\NowCampaignStorefronts\Campaign\Meta;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Service as CampaignProductService;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Repository as CampaignSectionRepository;
use Bboyfan\NowCampaignStorefronts\CampaignSection\Service as CampaignSectionService;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;
use Bboyfan\NowCampaignStorefronts\Reporting\CampaignReportService;

if ( ! class_exists( 'Nowcastf_Editor_Save_Die', false ) ) {
	final class Nowcastf_Editor_Save_Die extends RuntimeException {
		public function __construct(
			public readonly string $dieMessage,
			public readonly string $dieTitle,
			public readonly array $dieArgs,
		) {
			parent::__construct( $dieMessage );
		}
	}
}

if ( ! class_exists( 'Nowcastf_Editor_Save_Redirect', false ) ) {
	final class Nowcastf_Editor_Save_Redirect extends RuntimeException {
		public function __construct( public readonly string $location ) {
			parent::__construct( 'The save handler redirected the request.' );
		}
	}
}

$failures = [];
$check    = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$suffix  = wp_generate_password( 8, false, false );
$created = [
	'products'  => [],
	'campaigns' => [],
	'user'      => 0,
];
$previousUser = get_current_user_id();
global $wpdb;

try {
	$adminId = wp_insert_user(
		[
			'user_login' => 'nowcastf-editor-save-' . strtolower( $suffix ),
			'user_pass'  => wp_generate_password( 20, true, true ),
			'user_email' => 'nowcastf-editor-save-' . strtolower( $suffix ) . '@example.test',
			'role'       => 'administrator',
		]
	);
	if ( is_wp_error( $adminId ) ) {
		throw new RuntimeException( $adminId->get_error_message() );
	}
	$created['user'] = (int) $adminId;
	wp_set_current_user( (int) $adminId );

	$productA = new \WC_Product_Simple();
	$productA->set_name( 'NOW Editor Save Product A ' . $suffix );
	$productA->set_regular_price( '100' );
	$productA->set_status( 'publish' );
	$productA->save();
	$created['products'][] = $productA->get_id();

	$productB = new \WC_Product_Simple();
	$productB->set_name( 'NOW Editor Save Product B ' . $suffix );
	$productB->set_regular_price( '60' );
	$productB->set_status( 'publish' );
	$productB->save();
	$created['products'][] = $productB->get_id();

	$createCampaign = static function ( string $label ) use ( $suffix ): int {
		$campaignId = wp_insert_post(
			[
				'post_type'   => 'nowcastf_campaign',
				'post_status' => 'publish',
				'post_title'  => 'NOW Editor Save ' . $label . ' ' . $suffix,
				'post_name'   => 'now-editor-save-' . strtolower( $label ) . '-' . strtolower( $suffix ),
			],
			true
		);
		if ( is_wp_error( $campaignId ) ) {
			throw new RuntimeException( $campaignId->get_error_message() );
		}
		return (int) $campaignId;
	};

	$campaignId    = $createCampaign( 'main' );
	$campaignSlug  = (string) get_post_field( 'post_name', $campaignId );
	$emptyCampaign = $createCampaign( 'empty' );
	$emptySlug     = (string) get_post_field( 'post_name', $emptyCampaign );
	$created['campaigns'][] = $campaignId;
	$created['campaigns'][] = $emptyCampaign;

	$campaigns      = new CampaignRepository();
	$sections       = new CampaignSectionRepository();
	$sectionService = new CampaignSectionService( $sections, $campaigns );
	$products       = new CampaignProductRepository();
	$productService = new CampaignProductService( $products, new ProductAdapter(), $campaigns );

	$keyMap        = $sectionService->save(
		$campaignId,
		[
			[
				'id'            => 0,
				'client_key'    => 'section-keep',
				'title'         => 'Keep section',
				'description'   => '',
				'image_id'      => 0,
				'layout'        => 'quick_order',
				'status'        => 'active',
				'display_order' => 0,
			],
		],
		false
	);
	$keepSectionId = (int) ( $keyMap['section-keep'] ?? 0 );
	$productService->replace(
		$campaignId,
		[
			[
				'saleable_id'        => $productA->get_id(),
				'section_id'         => $keepSectionId,
				'campaign_price'     => '90',
				'remaining_quantity' => 5,
				'status'             => 'active',
				'display_order'      => 0,
			],
		],
		false
	);
	update_post_meta( $campaignId, Meta::EDITOR_REVISION, 4 );
	update_post_meta( $emptyCampaign, Meta::EDITOR_REVISION, 2 );

	$editor = new CampaignEditor(
		$campaigns,
		new CampaignService( $campaigns ),
		$sections,
		$sectionService,
		$products,
		$productService,
		new ProductAdapter(),
		new CampaignReportService()
	);

	$sectionsSnapshot = static fn( int $id ): array => array_map(
		static fn( $section ): array => [ $section->id, $section->title ],
		$sections->forCampaign( $id )
	);
	$productsSnapshot = static fn( int $id ): array => array_map(
		static fn( $product ): array => [ $product->saleableId(), $product->sectionId, (float) $product->campaignPrice, $product->remainingQuantity, $product->quotaReviewRequired ],
		$products->forCampaign( $id )
	);

	/**
	 * Drive the real save handler and capture its terminal outcome.
	 *
	 * @param array<string, string> $fields Optional posted payload fields.
	 * @return array{type: string, revision: int, response?: int, message?: string, location?: string}
	 */
	$attempt = static function ( int $campaignIdToSave, string $slug, array $fields ) use ( $editor ): array {
		clean_post_cache( $campaignIdToSave );
		$campaign = get_post( $campaignIdToSave );
		if ( ! $campaign instanceof \WP_Post ) {
			return [ 'type' => 'error', 'revision' => 0, 'message' => 'The Campaign fixture is missing.' ];
		}

		$revision = absint( get_post_meta( $campaignIdToSave, Meta::EDITOR_REVISION, true ) );
		$base     = [
			'action'                => 'nowcastf_save_editor',
			'campaign_id'           => (string) $campaignIdToSave,
			'campaign_revision'     => (string) $revision,
			'campaign_modified_gmt' => (string) $campaign->post_modified_gmt,
			'campaign_title'        => 'NOW Editor Save ' . $campaignIdToSave,
			'campaign_slug'         => $slug,
			'campaign_description'  => '<p>Campaign editor save regression.</p>',
			'campaign_post_status'  => 'draft',
			'campaign_start_at'     => '',
			'campaign_end_at'       => '',
			'nowcastf_editor_nonce' => wp_create_nonce( 'nowcastf_save_editor' ),
		];

		$_POST    = array_merge( $base, $fields );
		$_REQUEST = $_POST;

		$dieHandler = static function ( $message, $title = '', $args = [] ): never {
			throw new Nowcastf_Editor_Save_Die( (string) $message, (string) $title, is_array( $args ) ? $args : [] );
		};
		$dieFilter      = static fn() => $dieHandler;
		$redirectFilter = static function ( string $location ): void {
			throw new Nowcastf_Editor_Save_Redirect( $location );
		};
		add_filter( 'wp_die_handler', $dieFilter );
		add_filter( 'wp_redirect', $redirectFilter, 1 );

		$result = [ 'type' => 'returned', 'revision' => $revision ];
		try {
			$editor->save();
		} catch ( Nowcastf_Editor_Save_Die $error ) {
			$result = [
				'type'     => 'die',
				'revision' => $revision,
				'response' => (int) ( $error->dieArgs['response'] ?? 0 ),
				'message'  => wp_strip_all_tags( $error->dieMessage ),
			];
		} catch ( Nowcastf_Editor_Save_Redirect $error ) {
			$result = [ 'type' => 'redirect', 'revision' => $revision, 'location' => $error->location ];
		} catch ( \Throwable $error ) {
			$result = [ 'type' => 'error', 'revision' => $revision, 'message' => $error->getMessage() ];
		} finally {
			remove_filter( 'wp_die_handler', $dieFilter );
			remove_filter( 'wp_redirect', $redirectFilter, 1 );
			$_POST    = [];
			$_REQUEST = [];
		}

		return $result;
	};

	$sectionPayload = static fn( int $id, string $key, string $title ): array => [
		'id'            => $id,
		'client_key'    => $key,
		'title'         => $title,
		'description'   => '',
		'image_id'      => 0,
		'layout'        => 'quick_order',
		'status'        => 'active',
		'display_order' => 0,
	];
	$productPayload = static fn( int $saleableId, string $sectionKey, string $price, int $order, array $extra = [] ): array => array_merge(
		[
			'saleable_id'    => $saleableId,
			'section_key'    => $sectionKey,
			'campaign_price' => $price,
			'campaign_copy'  => '',
			'status'         => 'active',
			'display_order'  => $order,
		],
		$extra
	);

	$baselineSections = $sectionsSnapshot( $campaignId );
	$baselineProducts = $productsSnapshot( $campaignId );
	$originalTitle    = (string) get_post_field( 'post_title', $campaignId );
	$check(
		1 === count( $baselineSections ) && 1 === count( $baselineProducts ) && $keepSectionId === ( $baselineProducts[0][1] ?? 0 ),
		'The Campaign fixture has one linked product section and one Campaign item.'
	);

	$assertRejected = static function ( string $label, array $result ) use ( $check, $campaignId, $sectionsSnapshot, $productsSnapshot, $baselineSections, $baselineProducts, $originalTitle ): void {
		$check( 'die' === $result['type'], $label . ': the save request is rejected.' );
		$check( 400 === (int) ( $result['response'] ?? 0 ), $label . ': the rejection uses HTTP 400.' );
		$check( '' !== (string) ( $result['message'] ?? '' ), $label . ': the rejection is a localized message.' );
		$check( $sectionsSnapshot( $campaignId ) === $baselineSections, $label . ': stored product sections are unchanged.' );
		$check( $productsSnapshot( $campaignId ) === $baselineProducts, $label . ': stored Campaign items are unchanged.' );
		$check( $result['revision'] === absint( get_post_meta( $campaignId, Meta::EDITOR_REVISION, true ) ), $label . ': the editor revision is unchanged.' );
		$check( $originalTitle === get_post_field( 'post_title', $campaignId ), $label . ': the Campaign title is unchanged.' );
	};

	// The editor asset config carries both JS Campaign Price labels from one PHP key.
	$sentinel  = 'Campaign Price ' . $suffix;
	$translate = static fn( $translation, $text, $domain ) => ( 'Campaign Price' === $text && 'now-campaign-storefronts' === $domain ) ? $sentinel : $translation;
	add_filter( 'gettext', $translate, 10, 3 );
	$previousGet = $_GET;
	$_GET['page']        = 'nowcastf-editor';
	$_GET['campaign_id'] = (string) $campaignId;
	try {
		$editor->enqueue( 'nowcastf_campaign_page_nowcastf-editor' );
		$localized = (string) wp_scripts()->get_data( 'nowcastf-editor', 'data' );
		$config    = [];
		if ( preg_match( '/^var BboyfanNowCastfEditor = (.*);$/m', trim( $localized ), $matches ) ) {
			$decoded = json_decode( $matches[1], true );
			$config  = is_array( $decoded ) ? $decoded : [];
		}
		$check( $sentinel === ( $config['i18n']['campaignPrice'] ?? null ), 'The editor asset config localizes the Campaign Price label from one PHP key.' );
	} catch ( \Throwable $error ) {
		$failures[] = 'The editor asset config could not be localized: ' . $error->getMessage();
	} finally {
		remove_filter( 'gettext', $translate, 10 );
		$_GET = $previousGet;
	}

	$sectionsJson = wp_json_encode( [ $sectionPayload( $keepSectionId, 'section-keep', 'Sections only' ) ] );
	$productsJson = wp_json_encode( [ $productPayload( $productA->get_id(), 'section-keep', '70', 0, [ 'remaining_quantity' => 9 ] ) ] );

	$assertRejected( 'A sections-only payload', $attempt( $campaignId, $campaignSlug, [ 'sections_json' => $sectionsJson ] ) );
	$assertRejected( 'A Campaign-items-only payload', $attempt( $campaignId, $campaignSlug, [ 'products_json' => $productsJson ] ) );
	$assertRejected( 'A product-sections clear without Campaign items', $attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[]' ] ) );
	$assertRejected( 'A Campaign-items clear without product sections', $attempt( $campaignId, $campaignSlug, [ 'products_json' => '[]' ] ) );
	$assertRejected( 'A blank Campaign-items half', $attempt( $campaignId, $campaignSlug, [ 'sections_json' => $sectionsJson, 'products_json' => '   ' ] ) );
	$assertRejected( 'A blank product-sections half', $attempt( $campaignId, $campaignSlug, [ 'products_json' => $productsJson, 'sections_json' => '' ] ) );
	$assertRejected(
		'A paired payload with an unknown section key',
		$attempt(
			$campaignId,
			$campaignSlug,
			[
				'sections_json' => $sectionsJson,
				'products_json' => wp_json_encode( [ $productPayload( $productA->get_id(), 'section-missing', '70', 0, [ 'remaining_quantity' => 9 ] ) ] ),
			]
		)
	);

	// A malformed structural row must reject the save, never be dropped and
	// then leave the remaining rows looking like an explicit clear or a
	// partial replacement.
	$assertRejected(
		'A product-sections payload with a null row',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[null]', 'products_json' => '[]' ] )
	);
	$assertRejected(
		'A Campaign-items payload with a null row',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[]', 'products_json' => '[null]' ] )
	);
	$assertRejected(
		'A product-sections payload with one malformed row after a valid section',
		$attempt(
			$campaignId,
			$campaignSlug,
			[
				'sections_json' => wp_json_encode( [ $sectionPayload( $keepSectionId, 'section-keep', 'Keep section' ), [] ] ),
				'products_json' => '[]',
			]
		)
	);
	$assertRejected(
		'A Campaign-items payload with one malformed row after a valid item',
		$attempt(
			$campaignId,
			$campaignSlug,
			[
				'sections_json' => $sectionsJson,
				'products_json' => wp_json_encode( [ $productPayload( $productA->get_id(), 'section-keep', '70', 0, [ 'remaining_quantity' => 9 ] ), [ 'section_key' => 'section-keep' ] ] ),
			]
		)
	);
	$assertRejected(
		'A product-sections payload in an object container',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '{}', 'products_json' => '[]' ] )
	);
	$assertRejected(
		'A Campaign-items payload in an object container',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[]', 'products_json' => '{"items":[]}' ] )
	);
	$assertRejected(
		'A product-sections payload with scalar rows',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '["section-keep"]', 'products_json' => '[]' ] )
	);
	$assertRejected(
		'A Campaign-items payload with scalar rows',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[]', 'products_json' => '["section-keep"]' ] )
	);
	$assertRejected(
		'A product-sections payload with an empty row object',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[{}]', 'products_json' => '[]' ] )
	);
	$assertRejected(
		'A product-sections row with a non-scalar identity',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[{"client_key":["section-keep"]}]', 'products_json' => '[]' ] )
	);
	$assertRejected(
		'A product-sections row with a nested field value',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[{"client_key":"section-keep","title":["Keep section"]}]', 'products_json' => '[]' ] )
	);
	$assertRejected(
		'A Campaign-items row without a saleable ID',
		$attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[]', 'products_json' => '[{"section_key":"section-keep"}]' ] )
	);

	// Both halves absent or blank is a standard save: no structural writes.
	$result = $attempt( $campaignId, $campaignSlug, [] );
	$check( 'redirect' === $result['type'], 'A standard save without structural payloads succeeds.' );
	$check( $sectionsSnapshot( $campaignId ) === $baselineSections, 'A standard save leaves product sections untouched.' );
	$check( $productsSnapshot( $campaignId ) === $baselineProducts, 'A standard save leaves Campaign items untouched.' );

	$result = $attempt( $campaignId, $campaignSlug, [ 'sections_json' => '', 'products_json' => '   ' ] );
	$check( 'redirect' === $result['type'], 'A standard save with blank structural payloads succeeds.' );
	$check( $sectionsSnapshot( $campaignId ) === $baselineSections, 'Blank structural payloads leave product sections untouched.' );
	$check( $productsSnapshot( $campaignId ) === $baselineProducts, 'Blank structural payloads leave Campaign items untouched.' );

	$result = $attempt( $emptyCampaign, $emptySlug, [] );
	$check( 'redirect' === $result['type'], 'A Campaign without structural data accepts a standard save.' );
	$check( [] === $sectionsSnapshot( $emptyCampaign ), 'A standard save does not create a fallback product section.' );
	$check( [] === $productsSnapshot( $emptyCampaign ), 'A standard save does not create a fallback Campaign item.' );

	// A legitimate paired save applies sections and items together.
	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => wp_json_encode(
				[
					$sectionPayload( $keepSectionId, 'section-keep', 'Keep section' ),
					$sectionPayload( 0, 'section-added', 'Added section' ),
				]
			),
			'products_json' => wp_json_encode(
				[
					$productPayload( $productA->get_id(), 'section-keep', '80', 0, [ 'remaining_quantity' => 3 ] ),
					$productPayload( $productB->get_id(), 'section-added', '45', 1, [ 'remaining_quantity' => 2 ] ),
				]
			),
		]
	);
	$check( 'redirect' === $result['type'], 'A paired section and Campaign item save succeeds.' );

	$savedSections = $sections->forCampaign( $campaignId );
	$addedSectionId = 0;
	foreach ( $savedSections as $savedSection ) {
		if ( 'Added section' === $savedSection->title ) {
			$addedSectionId = $savedSection->id;
		}
	}
	$check( 2 === count( $savedSections ) && $addedSectionId > 0 && $addedSectionId !== $keepSectionId, 'A paired save creates a new section and keeps the existing one.' );

	$savedProducts = [];
	foreach ( $products->forCampaign( $campaignId ) as $savedProduct ) {
		$savedProducts[ $savedProduct->saleableId() ] = $savedProduct;
	}
	$check( $keepSectionId === ( $savedProducts[ $productA->get_id() ]->sectionId ?? 0 ), 'An existing Campaign item keeps its submitted section.' );
	$check( $addedSectionId === ( $savedProducts[ $productB->get_id() ]->sectionId ?? 0 ), 'A new Campaign item lands in its submitted new section.' );
	$check( 80.0 === (float) ( $savedProducts[ $productA->get_id() ]->campaignPrice ?? 0 ), 'A paired save persists the submitted Campaign Price.' );
	$check( 3 === (int) ( $savedProducts[ $productA->get_id() ]->remainingQuantity ?? -1 ), 'A paired save persists the explicit Campaign remaining quantity.' );
	$check( 2 === (int) ( $savedProducts[ $productB->get_id() ]->remainingQuantity ?? -1 ), 'A paired save persists a new Campaign item remaining quantity.' );
	$check( ! ( $savedProducts[ $productA->get_id() ]->quotaReviewRequired ?? true ), 'An explicit save clears the quota review flag.' );
	$check( 45.0 === (float) ( $savedProducts[ $productB->get_id() ]->campaignPrice ?? 0 ), 'A paired save persists the second Campaign item price.' );

	$pairedSectionsJson = wp_json_encode(
		[
			$sectionPayload( $keepSectionId, 'section-keep', 'Keep section' ),
			$sectionPayload( $addedSectionId, 'section-added', 'Added section' ),
		]
	);

	/*
	 * A Campaign save only writes a remaining quantity the merchant explicitly
	 * submitted. An editor loaded before concurrent sales that saves price or
	 * copy without the quota field must not restore the stale number, and it
	 * must not clear a pending quota review.
	 */
	$productATable = $wpdb->prefix . 'nowcastf_products';
	$wpdb->update(
		$productATable,
		[ 'remaining_quantity' => 1 ],
		[ 'id' => $savedProducts[ $productA->get_id() ]->id ],
		[ '%d' ],
		[ '%d' ]
	);
	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => $pairedSectionsJson,
			'products_json' => wp_json_encode(
				[
					$productPayload( $productA->get_id(), 'section-keep', '75', 0 ),
					$productPayload( $productB->get_id(), 'section-added', '45', 1 ),
				]
			),
		]
	);
	$check( 'redirect' === $result['type'], 'A stale editor save without a quota field succeeds.' );
	$staleProducts = [];
	foreach ( $products->forCampaign( $campaignId ) as $staleProduct ) {
		$staleProducts[ $staleProduct->saleableId() ] = $staleProduct;
	}
	$check( 75.0 === (float) ( $staleProducts[ $productA->get_id() ]->campaignPrice ?? 0 ), 'A stale editor save still applies the price.' );
	$check( 1 === (int) ( $staleProducts[ $productA->get_id() ]->remainingQuantity ?? -1 ), 'An absent quota field preserves a concurrent deduction.' );
	$check( 2 === (int) ( $staleProducts[ $productB->get_id() ]->remainingQuantity ?? -1 ), 'An absent quota field preserves the other Campaign item.' );

	$wpdb->update(
		$productATable,
		[
			'remaining_quantity'    => 4,
			'quota_review_required' => 1,
		],
		[ 'id' => $savedProducts[ $productA->get_id() ]->id ],
		[ '%d', '%d' ],
		[ '%d' ]
	);
	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => $pairedSectionsJson,
			'products_json' => wp_json_encode(
				[
					$productPayload( $productA->get_id(), 'section-keep', '74', 0 ),
					$productPayload( $productB->get_id(), 'section-added', '45', 1 ),
				]
			),
		]
	);
	$check( 'redirect' === $result['type'], 'Saving around a review-gated item without a quota field succeeds.' );
	$reviewProduct = null;
	foreach ( $products->forCampaign( $campaignId ) as $candidate ) {
		if ( $productA->get_id() === $candidate->saleableId() ) {
			$reviewProduct = $candidate;
		}
	}
	$check( 4 === (int) ( $reviewProduct->remainingQuantity ?? -1 ), 'An absent quota field preserves the migrated remaining quantity.' );
	$check( (bool) ( $reviewProduct->quotaReviewRequired ?? false ), 'An absent quota field preserves the pending quota review.' );

	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => $pairedSectionsJson,
			'products_json' => wp_json_encode(
				[
					$productPayload( $productA->get_id(), 'section-keep', '74', 0, [ 'remaining_quantity' => 4 ] ),
					$productPayload( $productB->get_id(), 'section-added', '45', 1 ),
				]
			),
		]
	);
	$check( 'redirect' === $result['type'], 'An explicit quota confirmation succeeds.' );
	$confirmedProduct = null;
	foreach ( $products->forCampaign( $campaignId ) as $candidate ) {
		if ( $productA->get_id() === $candidate->saleableId() ) {
			$confirmedProduct = $candidate;
		}
	}
	$check( 4 === (int) ( $confirmedProduct->remainingQuantity ?? -1 ), 'An explicit quota confirmation persists the same remaining quantity.' );
	$check( ! ( $confirmedProduct->quotaReviewRequired ?? true ), 'An explicit quota confirmation clears the review flag.' );

	// NULL means unlimited and 0 means sold out; both round-trip distinctly.
	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => $pairedSectionsJson,
			'products_json' => wp_json_encode(
				[
					$productPayload( $productA->get_id(), 'section-keep', '74', 0, [ 'remaining_quantity' => null ] ),
					$productPayload( $productB->get_id(), 'section-added', '45', 1, [ 'remaining_quantity' => 0 ] ),
				]
			),
		]
	);
	$check( 'redirect' === $result['type'], 'An explicit unlimited and sold-out save succeeds.' );
	$limitProducts = [];
	foreach ( $products->forCampaign( $campaignId ) as $limitProduct ) {
		$limitProducts[ $limitProduct->saleableId() ] = $limitProduct;
	}
	$limitProductA = $limitProducts[ $productA->get_id() ] ?? null;
	$limitProductB = $limitProducts[ $productB->get_id() ] ?? null;
	$check( $limitProductA instanceof \Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct && null === $limitProductA->remainingQuantity, 'An explicit null persists as unlimited.' );
	$check( $limitProductB instanceof \Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct && 0 === $limitProductB->remainingQuantity, 'An explicit zero persists as sold out.' );
	$check( $limitProductB instanceof \Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct && null !== $limitProductB->remainingQuantity, 'Sold out is not stored as unlimited.' );

	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => $pairedSectionsJson,
			'products_json' => wp_json_encode(
				[
					$productPayload( $productA->get_id(), 'section-keep', '74', 0, [ 'remaining_quantity' => '12' ] ),
					$productPayload( $productB->get_id(), 'section-added', '45', 1 ),
				]
			),
		]
	);
	$check( 'redirect' === $result['type'], 'A numeric-string remaining quantity is accepted.' );
	$numericProduct = null;
	foreach ( $products->forCampaign( $campaignId ) as $candidate ) {
		if ( $productA->get_id() === $candidate->saleableId() ) {
			$numericProduct = $candidate;
		}
	}
	$check( 12 === (int) ( $numericProduct->remainingQuantity ?? -1 ), 'A numeric-string remaining quantity is persisted as an integer.' );

	$invalidQuantities = [
		'negative'          => -1,
		'fractional'        => 1.5,
		'scientific string' => '1e3',
		'mixed string'      => '12abc',
		'boolean'           => true,
	];
	foreach ( $invalidQuantities as $invalidLabel => $invalidQuantity ) {
		$beforeInvalid    = $productsSnapshot( $campaignId );
		$revisionBefore   = absint( get_post_meta( $campaignId, Meta::EDITOR_REVISION, true ) );
		$result           = $attempt(
			$campaignId,
			$campaignSlug,
			[
				'sections_json' => $pairedSectionsJson,
				'products_json' => wp_json_encode(
					[
						$productPayload( $productA->get_id(), 'section-keep', '71', 0, [ 'remaining_quantity' => $invalidQuantity ] ),
						$productPayload( $productB->get_id(), 'section-added', '45', 1 ),
					]
				),
			]
		);
		$check( 'die' === $result['type'], 'A ' . $invalidLabel . ' remaining quantity rejects the save.' );
		$check( 400 === (int) ( $result['response'] ?? 0 ), 'A ' . $invalidLabel . ' remaining quantity uses HTTP 400.' );
		$check( '' !== (string) ( $result['message'] ?? '' ), 'A ' . $invalidLabel . ' remaining quantity explains the rejection.' );
		$check( $productsSnapshot( $campaignId ) === $beforeInvalid, 'A ' . $invalidLabel . ' remaining quantity writes no Campaign item.' );
		$check( $revisionBefore === absint( get_post_meta( $campaignId, Meta::EDITOR_REVISION, true ) ), 'A ' . $invalidLabel . ' remaining quantity leaves the editor revision unchanged.' );
	}

	// Media and design payloads stay independent of the structural pair.
	$structuralSections = $sectionsSnapshot( $campaignId );
	$structuralProducts = $productsSnapshot( $campaignId );

	$result = $attempt( $campaignId, $campaignSlug, [ 'campaign_media_ids' => '[]' ] );
	$check( 'redirect' === $result['type'], 'A media-only save succeeds.' );
	$check( [] === get_post_meta( $campaignId, Meta::MEDIA_IDS, true ), 'A media-only save applies the explicit media clear.' );
	$check( $sectionsSnapshot( $campaignId ) === $structuralSections && $productsSnapshot( $campaignId ) === $structuralProducts, 'A media-only save leaves the structural pair untouched.' );

	$result = $attempt( $campaignId, $campaignSlug, [ 'campaign_design_json' => wp_json_encode( [ 'page_bg' => '#112233' ] ) ] );
	$check( 'redirect' === $result['type'], 'A design-only save succeeds.' );
	$check( '#112233' === ( get_post_meta( $campaignId, Meta::DESIGN, true )['page_bg'] ?? '' ), 'A design-only save applies the Campaign design.' );
	$check( $sectionsSnapshot( $campaignId ) === $structuralSections && $productsSnapshot( $campaignId ) === $structuralProducts, 'A design-only save leaves the structural pair untouched.' );

	$result = $attempt( $campaignId, $campaignSlug, [ 'section_design_json' => wp_json_encode( [ 'section-' . $keepSectionId => [ 'title_color' => '#445566' ] ] ) ] );
	$check( 'redirect' === $result['type'], 'A section-design-only save succeeds.' );
	$keepSection = $sections->find( $keepSectionId );
	$check( '#445566' === ( $keepSection->titleColor ?? '' ), 'A section-design-only save applies the section design.' );
	$check( $productsSnapshot( $campaignId ) === $structuralProducts, 'A section-design-only save leaves Campaign items untouched.' );

	// A paired save with an empty item list clears items without deleting sections.
	$result = $attempt(
		$campaignId,
		$campaignSlug,
		[
			'sections_json' => wp_json_encode(
				[
					$sectionPayload( $keepSectionId, 'section-keep', 'Keep section' ),
					$sectionPayload( $addedSectionId, 'section-added', 'Added section' ),
				]
			),
			'products_json' => '[]',
		]
	);
	$check( 'redirect' === $result['type'], 'A paired save can clear Campaign items.' );
	$check( [] === $productsSnapshot( $campaignId ), 'A paired save with an empty item list removes all Campaign items.' );
	$check( 2 === count( $sectionsSnapshot( $campaignId ) ), 'A paired save with an empty item list keeps product sections.' );

	// An explicit paired clear still resets both halves.
	$result = $attempt( $campaignId, $campaignSlug, [ 'sections_json' => '[]', 'products_json' => '[]' ] );
	$check( 'redirect' === $result['type'], 'An explicit paired clear succeeds.' );
	$check( [] === $productsSnapshot( $campaignId ), 'An explicit paired clear removes stored Campaign items.' );
	$clearedSections = $sections->forCampaign( $campaignId );
	$check( 1 === count( $clearedSections ) && '' === $clearedSections[0]->title, 'An explicit paired clear resets product sections to the editor default.' );
} catch ( Throwable $error ) {
	$failures[] = $error->getMessage();
} finally {
	$_POST    = [];
	$_REQUEST = [];
	wp_set_current_user( $previousUser );
	foreach ( $created['campaigns'] as $campaignIdToDelete ) {
		wp_delete_post( (int) $campaignIdToDelete, true );
	}
	foreach ( $created['products'] as $productId ) {
		$product = wc_get_product( $productId );
		if ( $product ) {
			$product->delete( true );
		}
	}
	if ( $created['user'] > 0 ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $created['user'] );
	}
}

if ( $failures ) {
	WP_CLI::error( implode( "\n", $failures ) );
}
WP_CLI::success( 'Campaign editor save checks passed.' );
