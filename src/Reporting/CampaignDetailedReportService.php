<?php

namespace Bboyfan\NowCampaignStorefronts\Reporting;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CampaignDetailedReportService {
	public function __construct( private CampaignReportService $summary ) {}

	public function report( int $campaignId ): array {
		$result = $this->summary->detailed( $campaignId );
		$summary = $result['summary'];
		$orders = max( 0, (int) ( $summary['orders'] ?? 0 ) );
		$netSales = (float) ( $summary['net_sales'] ?? 0 );

		return [
			'summary'       => array_merge(
				$summary,
				[
					'average_order' => $orders > 0 ? (float) wc_format_decimal( $netSales / $orders, wc_get_price_decimals() ) : 0.0,
				]
			),
			'products'      => $result['products'],
			'calculated_at' => time(),
		];
	}

	public function invalidate( ?int $campaignId = null ): void {
		$this->summary->invalidate( $campaignId );
	}
}
