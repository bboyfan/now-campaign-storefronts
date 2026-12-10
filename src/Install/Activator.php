<?php

namespace Bboyfan\NowCampaignStorefronts\Install;

use Bboyfan\NowCampaignStorefronts\Campaign\PostType;
use Bboyfan\NowCampaignStorefronts\Reporting\CampaignReportController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {
	public static function activate(): void {
		if ( ! ( new Migrator() )->maybeMigrate( true ) ) {
			wp_die(
				esc_html__( 'NOW Campaign Storefronts could not prepare its database tables. Check the database user permissions and activate the plugin again.', 'now-campaign-storefronts' ),
				esc_html__( 'Campaign database setup failed', 'now-campaign-storefronts' ),
				[ 'response' => 500, 'back_link' => true ]
			);
		}
		( new PostType() )->registerPostType();
		CampaignReportController::registerRewriteRules();
		flush_rewrite_rules();
	}
}
