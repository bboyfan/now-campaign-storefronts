<?php

namespace Bboyfan\NowCampaignStorefronts\CampaignProduct;

use Bboyfan\NowCampaignStorefronts\Campaign\CampaignRepository;
use Bboyfan\NowCampaignStorefronts\Order\CampaignOrderQuery;
use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Campaign-specific availability derived from WooCommerce orders.
 *
 * WooCommerce stock stays authoritative for the product. A Campaign limit only
 * caps the quantity sold under one CampaignProduct, including pending orders,
 * and releases quantity when an order is cancelled or refunded.
 */
final class Stock {
	/** @var array<string, array<int, int>> */
	private array $soldCache = [];

	/** @var list<string> */
	private array $locks = [];

	private bool $cartNoticeAdded = false;

	private bool $campaignNoticeAdded = false;

	private bool $storeApiCheckout = false;

	public function __construct(
		private Repository $products,
		private CampaignRepository $campaigns,
	) {}

	public function register(): void {
		add_action( 'woocommerce_checkout_process', [ $this, 'validateClassicCheckout' ] );
		add_action( 'woocommerce_checkout_order_created', [ $this, 'releaseClassicLocks' ], 20 );
		add_action( 'woocommerce_checkout_order_exception', [ $this, 'releaseLocks' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'validateStoreApiOrder' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'releaseStoreApiLocks' ], 20 );
		add_action( 'shutdown', [ $this, 'releaseLocks' ] );
	}

	/**
	 * Quantities sold for each CampaignProduct in a Campaign.
	 *
	 * Pending and on-hold orders hold quota. Cancelled and failed orders do not.
	 * Refunded quantities are subtracted so a partial refund releases quota.
	 *
	 * @return array<int, int>
	 */
	public function soldByCampaign( int $campaignId, int $excludeOrderId = 0 ): array {
		$cacheKey = $campaignId . ':' . $excludeOrderId;
		if ( isset( $this->soldCache[ $cacheKey ] ) ) {
			return $this->soldCache[ $cacheKey ];
		}
		if ( $campaignId <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}

		$sold = [];
		CampaignOrderQuery::each(
			$campaignId,
			$this->countedStatuses(),
			static function ( \WC_Order $order ) use ( &$sold, $excludeOrderId ): void {
				if ( $excludeOrderId > 0 && $order->get_id() === $excludeOrderId ) {
					return;
				}
				foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
					$campaignProductId = absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) );
					if ( $campaignProductId <= 0 ) {
						continue;
					}
					$quantity = max( 0, (int) $item->get_quantity() );
					$refunded = abs( (int) $order->get_qty_refunded_for_item( $itemId ) );
					$net = max( 0, $quantity - $refunded );
					$sold[ $campaignProductId ] = ( $sold[ $campaignProductId ] ?? 0 ) + $net;
				}
			}
		);

		$this->soldCache[ $cacheKey ] = $sold;
		return $sold;
	}

	public function clear_cache(): void {
		$this->soldCache = [];
	}

	public function remaining( CampaignProduct $product, int $excludeOrderId = 0 ): ?int {
		if ( $product->campaignLimit <= 0 ) {
			return null;
		}
		$sold = $this->soldByCampaign( $product->campaignId, $excludeOrderId );
		return max( 0, $product->campaignLimit - (int) ( $sold[ $product->id ] ?? 0 ) );
	}

	public function quantityInCart( int $campaignProductId ): int {
		if ( $campaignProductId <= 0 || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}
		$quantity = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( absint( $item[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ?? 0 ) === $campaignProductId ) {
				$quantity += max( 0, (int) ( $item['quantity'] ?? 0 ) );
			}
		}
		return $quantity;
	}

	/**
	 * Validate the current WooCommerce cart before checkout.
	 */
	public function validateCart(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return true;
		}

		$quantities = [];
		foreach ( WC()->cart->get_cart() as $item ) {
			$campaignProductId = absint( $item[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ?? 0 );
			if ( $campaignProductId > 0 ) {
				$quantities[ $campaignProductId ] = ( $quantities[ $campaignProductId ] ?? 0 ) + max( 0, (int) ( $item['quantity'] ?? 0 ) );
			}
		}

		$valid = true;
		foreach ( $quantities as $campaignProductId => $quantity ) {
			$product = $this->products->find( $campaignProductId );
			if ( $product && ! $this->campaigns->isActive( $product->campaignId ) ) {
				$valid = false;
				if ( ! $this->campaignNoticeAdded ) {
					wc_add_notice(
						__( 'A campaign in your cart is paused or no longer available. Please remove its items before checkout.', 'now-campaign-storefronts' ),
						'error'
					);
					$this->campaignNoticeAdded = true;
				}
				continue;
			}
			if ( ! $product || $product->campaignLimit <= 0 ) {
				continue;
			}
			$sold = $this->soldByCampaign( $product->campaignId );
			if ( (int) ( $sold[ $campaignProductId ] ?? 0 ) + $quantity > $product->campaignLimit ) {
				$valid = false;
				if ( ! $this->cartNoticeAdded ) {
					wc_add_notice(
						__( 'A campaign item in your cart has reached its campaign limit. Please reduce the quantity before checkout.', 'now-campaign-storefronts' ),
						'error'
					);
					$this->cartNoticeAdded = true;
				}
			}
		}
		return $valid;
	}

	/**
	 * Serialize classic checkout for each Campaign, then validate the cart.
	 *
	 * The lock is held until the order is created or the request ends. This
	 * closes the gap between validation and order creation without adding a
	 * second stock ledger.
	 */
	public function validateClassicCheckout(): void {
		$campaignIds = $this->campaignIdsInCart();
		if ( ! $campaignIds ) {
			return;
		}
		if ( ! $this->acquireLocks( $campaignIds ) ) {
			return;
		}
		$this->clear_cache();
		if ( ! $this->validateCart() ) {
			$this->releaseLocks();
		}
	}

	/**
	 * Store API checkout already has a draft order. Validate it against orders
	 * that exist now and keep the lock until the order is processed.
	 *
	 * @param \WC_Order $order Draft order.
	 * @param mixed     $request Store API request.
	 */
	public function validateStoreApiOrder( $order, $request = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$quantities = [];
		$campaignIds = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$campaignProductId = absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) );
			$campaignId = absint( $item->get_meta( OrderAttribution::CAMPAIGN_ID, true ) );
			if ( $campaignProductId <= 0 || $campaignId <= 0 ) {
				continue;
			}
			$campaignIds[ $campaignId ] = true;
			$quantities[ $campaignProductId ] = ( $quantities[ $campaignProductId ] ?? 0 ) + max( 0, (int) $item->get_quantity() );
		}
		if ( ! $campaignIds ) {
			return;
		}
		$this->storeApiCheckout = true;
		if ( ! $this->acquireLocks( array_keys( $campaignIds ) ) ) {
			$this->throwLimitError();
		}
		foreach ( array_keys( $campaignIds ) as $campaignId ) {
			if ( ! $this->campaigns->isActive( $campaignId ) ) {
				$this->releaseLocks();
				$this->throwCampaignUnavailableError();
			}
		}
		$this->clear_cache();

		foreach ( $quantities as $campaignProductId => $quantity ) {
			$product = $this->products->find( $campaignProductId );
			if ( ! $product || $product->campaignLimit <= 0 ) {
				continue;
			}
			$sold = $this->soldByCampaign( $product->campaignId, $order->get_id() );
			if ( (int) ( $sold[ $campaignProductId ] ?? 0 ) + $quantity > $product->campaignLimit ) {
				$this->releaseLocks();
				$this->throwLimitError();
			}
		}
	}

	public function releaseClassicLocks(): void {
		if ( $this->storeApiCheckout ) {
			return;
		}
		$this->releaseLocks();
	}

	public function releaseStoreApiLocks(): void {
		$this->releaseLocks();
	}

	public function releaseLocks(): void {
		global $wpdb;
		foreach ( $this->locks as $lock ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		$this->locks = [];
		$this->storeApiCheckout = false;
	}

	/**
	 * @param list<int> $campaignIds Campaign IDs.
	 */
	private function acquireLocks( array $campaignIds ): bool {
		global $wpdb;
		$campaignIds = array_values( array_unique( array_filter( array_map( 'absint', $campaignIds ) ) ) );
		sort( $campaignIds );

		foreach ( $campaignIds as $campaignId ) {
			$lock = 'nowcastf_stock_' . md5( get_current_blog_id() . ':' . $campaignId );
			if ( in_array( $lock, $this->locks, true ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 ) );
			if ( '1' !== (string) $acquired ) {
				$this->releaseLocks();
				wc_add_notice( __( 'Campaign availability is being updated. Please try checkout again.', 'now-campaign-storefronts' ), 'error' );
				return false;
			}
			$this->locks[] = $lock;
		}
		return true;
	}

	/**
	 * @return array<int, int>
	 */
	private function campaignIdsInCart(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return [];
		}
		$ids = [];
		foreach ( WC()->cart->get_cart() as $item ) {
			$campaignId = absint( $item[ OrderAttribution::CAMPAIGN_ID ] ?? 0 );
			if ( $campaignId > 0 ) {
				$ids[ $campaignId ] = $campaignId;
			}
		}
		return array_values( $ids );
	}

	/**
	 * @return list<string>
	 */
	private function countedStatuses(): array {
		return array_values( array_unique( array_merge( wc_get_is_paid_statuses(), [ 'pending', 'on-hold', 'refunded' ] ) ) );
	}

	private function throwLimitError(): void {
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'nowcastf_campaign_limit',
				esc_html__( 'A campaign item has reached its campaign limit. Please reduce the quantity and try again.', 'now-campaign-storefronts' ),
				409
			);
		}
		throw new \RuntimeException( esc_html__( 'A campaign item has reached its campaign limit. Please reduce the quantity and try again.', 'now-campaign-storefronts' ) );
	}

	private function throwCampaignUnavailableError(): void {
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'nowcastf_campaign_unavailable',
				esc_html__( 'A campaign in your cart is paused or no longer available. Please remove its items before checkout.', 'now-campaign-storefronts' ),
				409
			);
		}
		throw new \RuntimeException( esc_html__( 'A campaign in your cart is paused or no longer available. Please remove its items before checkout.', 'now-campaign-storefronts' ) );
	}
}
