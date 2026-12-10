<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Expected refusal of a Campaign quota operation.
 *
 * Thrown when the requested quantity is no longer available, the Campaign
 * item is not eligible, or a migrated quantity is still waiting for manual
 * confirmation. Callers may turn this into a checkout error or an order note;
 * database failures are reported as a plain RuntimeException instead.
 */
final class QuotaUnavailable extends \RuntimeException {}
