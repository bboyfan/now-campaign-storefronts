<?php

namespace Bboyfan\NowCampaignStorefronts\Order;

use Bboyfan\NowCampaignStorefronts\CampaignProduct\CampaignProduct;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Quota;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\QuotaUnavailable;
use Bboyfan\NowCampaignStorefronts\CampaignProduct\Repository as CampaignProductRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce lifecycle adapter for the Campaign quota ledger.
 *
 * Every entry point calls the same Quota operations. Quantity is reserved only
 * once WooCommerce has a persisted order, released when WooCommerce settles the
 * order as cancelled/failed (or returns a stock-reduced order to pending), and
 * re-acquired only when the ledger has released evidence for the order.
 *
 * When the schema upgrade failed, no ledger call is made and attributed carts
 * and orders are refused instead of being allowed through as ordinary sales.
 */
final class QuotaLifecycle {
	/** @var int Order being resumed by classic checkout; its items are re-created. */
	private int $resumingOrderId = 0;

	/** @var array<int, string> Status of each order resumed in this request. */
	private array $resumedStatuses = [];

	/** @var array<int, array{status: string, order_pay: bool}> Store API state before pending. */
	private array $storeApiRequests = [];

	/** @var array<int, bool> Orders already warned about a broken ledger. */
	private array $notedOrders = [];

	public function __construct(
		private ?Quota $quota,
		private CampaignProductRepository $campaignProducts,
	) {}

	public function register(): void {
		add_action( 'woocommerce_check_cart_items', [ $this, 'guardCart' ], 20 );
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'reserveClassicOrder' ], PHP_INT_MAX, 3 );
		add_action( 'woocommerce_resume_order', [ $this, 'rememberResumedOrder' ], 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'rememberStoreApiRequest' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'reserveStoreApiOrder' ], PHP_INT_MAX, 1 );
		add_action( 'woocommerce_before_pay_action', [ $this, 'payExistingOrder' ], 10, 1 );
		add_action( 'woocommerce_order_status_changed', [ $this, 'statusChanged' ], 20, 4 );
		add_action( 'woocommerce_refund_created', [ $this, 'refundCreated' ], 20, 2 );
		add_action( 'wp_ajax_woocommerce_save_order_items', [ $this, 'preflightAdminItems' ], 5 );
		add_action( 'wp_ajax_woocommerce_remove_order_item', [ $this, 'preflightAdminItems' ], 5 );
		add_action( 'woocommerce_before_save_order_item', [ $this, 'syncAdminOrderItem' ], 10, 1 );
		add_action( 'woocommerce_before_delete_order_item', [ $this, 'syncDeletedOrderItem' ], 10, 1 );
	}

	public function guardCart(): void {
		if ( null !== $this->quota || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ) ) {
				wc_add_notice( __( 'Campaign availability cannot be verified right now. Please remove campaign items and try again later.', 'now-campaign-storefronts' ), 'error' );
				return;
			}
		}
	}

	/**
	 * Classic checkout: the order exists and WooCommerce has already reserved
	 * native stock. Our refusal releases that native hold and coupon hold for
	 * this order because WC_Checkout only adds a notice after this action.
	 *
	 * @param int   $orderId    Order ID.
	 * @param array $postedData Posted checkout data.
	 * @param mixed $order      Order object.
	 */
	public function reserveClassicOrder( $orderId, $postedData, $order ): void {
		$orderId       = absint( $orderId );
		$resumedStatus = $this->resumedStatuses[ $orderId ] ?? null;
		$this->resumingOrderId = 0;
		unset( $this->resumedStatuses[ $orderId ] );

		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $orderId );
		}
		if ( ! $order instanceof \WC_Order || ! $this->hasAttributedItems( $order ) ) {
			return;
		}
		// WC_Checkout::process_order_payment re-reads available gateways and
		// silently returns when the selected method disappeared. Do not create a
		// hold for a payment that native code will not dispatch.
		if ( $order->needs_payment() && ! $this->chosenGatewayAvailable( $order ) ) {
			return;
		}
		$releasedOnly = null === $resumedStatus ? false : ( 'failed' !== $resumedStatus );
		try {
			$this->assertQuotaAvailable();
			$this->quota->reserve( $order, $releasedOnly );
		} catch ( QuotaUnavailable $error ) {
			$this->releaseNativeCheckoutState( $order );
			throw $error;
		} catch ( \Throwable $error ) {
			$this->releaseNativeCheckoutState( $order );
			$this->log( $error );
			throw new \RuntimeException( esc_html__( 'Campaign availability could not be reserved. Please try again later.', 'now-campaign-storefronts' ) );
		}
	}

	public function reserveStoreApiOrder( \WC_Order $order ): void {
		$orderId = (int) $order->get_id();
		$request = $this->storeApiRequests[ $orderId ] ?? null;
		unset( $this->storeApiRequests[ $orderId ] );
		if ( ! $this->hasAttributedItems( $order ) ) {
			return;
		}
		// Checkout.php sets the order to pending before this action, so the
		// pre-transition status captured from the native update hook is the only
		// reliable signal. A checkout-draft is a new placement; pending is an
		// existing placed order (Checkout retry or checkout/{id} order-pay) and
		// must not be retro-debited; failed is an explicit retry.
		$preStatus    = null === $request ? '' : $request['status'];
		$orderPay     = null !== $request && $request['order_pay'];
		$releasedOnly = $orderPay ? 'failed' !== $preStatus : 'pending' === $preStatus;
		try {
			$this->assertQuotaAvailable();
			$this->quota->reserve( $order, $releasedOnly );
		} catch ( QuotaUnavailable $error ) {
			// Store API releases native stock and coupon holds for an order that
			// did not move past payment, so only the quota decision is ours.
			throw $this->storeApiException( 'nowcastf_campaign_quota', esc_html( $error->getMessage() ), 409 );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			throw $this->storeApiException( 'nowcastf_campaign_quota_error', esc_html__( 'Campaign availability could not be reserved. Please try again later.', 'now-campaign-storefronts' ), 500 );
		}
	}

	/**
	 * Order-pay posts run after the native nonce, order key and capability
	 * checks but before terms/payment-method validation. An error notice here is
	 * still seen by WC_Form_Handler::pay_action before it calls process_payment.
	 */
	public function payExistingOrder( \WC_Order $order ): void {
		if ( ! $this->hasAttributedItems( $order ) ) {
			return;
		}
		// Native pay_action still validates terms and reselects the gateway after
		// this hook. Leave those refusals untouched instead of holding quota for
		// a request that native code will not dispatch.
		// Native pay_action verifies the order-pay nonce before this action.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce\Handlers\WC_Form_Handler::pay_action.
		if ( ! empty( $_POST['terms-field'] ) && empty( $_POST['terms'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce\Handlers\WC_Form_Handler::pay_action.
		$method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		if ( '' === $method || ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
			return;
		}
		$available = WC()->payment_gateways->get_available_payment_gateways();
		if ( ! isset( $available[ $method ] ) ) {
			return;
		}
		$releasedOnly = ! $order->has_status( 'failed' );
		try {
			$this->assertQuotaAvailable();
			$this->quota->reserve( $order, $releasedOnly );
		} catch ( QuotaUnavailable $error ) {
			wc_add_notice( esc_html( $error->getMessage() ), 'error' );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			wc_add_notice( __( 'Campaign availability could not be reserved. Please try again later.', 'now-campaign-storefronts' ), 'error' );
		}
	}

	public function rememberResumedOrder( $orderId ): void {
		$orderId = absint( $orderId );
		if ( $orderId <= 0 ) {
			return;
		}
		$order = wc_get_order( $orderId );
		$this->resumedStatuses[ $orderId ] = $order instanceof \WC_Order ? $order->get_status() : 'pending';
		$this->resumingOrderId            = $orderId;
	}

	/**
	 * Both Store API checkout routes fire this before validating/reserving and
	 * before Checkout sets pending, so it records the real incoming state.
	 *
	 * @param \WC_Order        $order   Order being processed.
	 * @param \WP_REST_Request $request Current request.
	 */
	public function rememberStoreApiRequest( \WC_Order $order, $request ): void {
		$route = $request instanceof \WP_REST_Request ? (string) $request->get_route() : '';
		$this->storeApiRequests[ (int) $order->get_id() ] = [
			'status'    => $order->get_status(),
			'order_pay' => 1 === preg_match( '#/checkout/[0-9]+$#', $route ),
		];
	}

	public function statusChanged( $orderId, $oldStatus, $newStatus, $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( absint( $orderId ) );
		}
		if ( ! $order instanceof \WC_Order || ! $this->hasAttributedItems( $order ) ) {
			return;
		}
		$oldStatus = (string) $oldStatus;
		$newStatus = (string) $newStatus;
		if ( in_array( $newStatus, [ 'cancelled', 'failed' ], true ) ) {
			$this->releaseOrder( $order );
			return;
		}
		if ( 'pending' === $newStatus && in_array( $oldStatus, [ 'processing', 'completed', 'on-hold' ], true ) ) {
			// WooCommerce restores stock when a reduced order returns to pending.
			$this->releaseOrder( $order );
			return;
		}
		if ( in_array( $newStatus, [ 'processing', 'completed', 'on-hold' ], true ) ) {
			$this->reacquireReleasedOrder( $order );
		}
	}

	public function refundCreated( $refundId, $args ): void {
		if ( empty( $args['restock_items'] ) ) {
			return;
		}
		$orderId   = absint( $args['order_id'] ?? 0 );
		$lineItems = isset( $args['line_items'] ) && is_array( $args['line_items'] ) ? $args['line_items'] : [];
		if ( $orderId <= 0 || ! $lineItems ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order instanceof \WC_Order || ! $this->hasAttributedItems( $order ) ) {
			return;
		}
		if ( null === $this->quota ) {
			$this->noteOnce( $order, __( 'Campaign quota could not be restored for this refund because the Campaign database upgrade did not complete. Manual review is required.', 'now-campaign-storefronts' ) );
			return;
		}
		try {
			$this->quota->refund( $orderId, absint( $refundId ), $lineItems );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			$this->recordFailure( $order, $error, __( 'Campaign quota could not be restored for this refund.', 'now-campaign-storefronts' ) );
		}
	}

	/**
	 * Read-only preflight for the native order-item AJAX actions. It runs before
	 * wc_save_order_items() mutates anything and replies with the native AJAX
	 * error shape, so no line is written when the increase cannot be covered.
	 */
	public function preflightAdminItems(): void {
		if ( ! $this->isAdminItemRequest() ) {
			return;
		}
		// isAdminItemRequest() verifies the native order-item nonce and capability.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Native AJAX nonce checked by isAdminItemRequest(); the serialized items are parsed and sanitized below.
		$orderId = absint( $_POST['order_id'] ?? 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Native AJAX nonce checked by isAdminItemRequest(); the serialized items are parsed and sanitized below.
		$raw     = isset( $_POST['items'] ) && is_string( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '';
		if ( $orderId <= 0 || '' === $raw ) {
			return;
		}
		parse_str( $raw, $items );
		if ( ! is_array( $items ) || empty( $items['order_item_id'] ) || ! is_array( $items['order_item_id'] ) ) {
			return;
		}
		$postedQuantities = isset( $items['order_item_qty'] ) && is_array( $items['order_item_qty'] ) ? $items['order_item_qty'] : [];
		$order = wc_get_order( $orderId );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$required = [];
		foreach ( $items['order_item_id'] as $itemId ) {
			$itemId = absint( $itemId );
			$item   = $order->get_item( $itemId );
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$campaignProductId = absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) );
			if ( $campaignProductId <= 0 ) {
				continue;
			}
			$oldQuantity = max( 0, (int) $item->get_quantity() );
			$newQuantity = array_key_exists( $itemId, $postedQuantities ) ? max( 0, (int) $postedQuantities[ $itemId ] ) : $oldQuantity;
			if ( $newQuantity <= $oldQuantity ) {
				continue;
			}
			$required[ $campaignProductId ] = ( $required[ $campaignProductId ] ?? 0 ) + ( $newQuantity - $oldQuantity );
		}
		if ( ! $required ) {
			return;
		}
		try {
			$this->assertQuotaAvailable();
			foreach ( $required as $campaignProductId => $extra ) {
				$campaignProduct = $this->campaignProducts->find( $campaignProductId );
				if ( ! $campaignProduct instanceof CampaignProduct || $campaignProduct->isRemoved() ) {
					throw new QuotaUnavailable( esc_html__( 'A campaign item in this order is no longer available.', 'now-campaign-storefronts' ) );
				}
				if ( $campaignProduct->quotaReviewRequired ) {
					throw new QuotaUnavailable( esc_html__( 'A campaign item in this order is awaiting a quota review and cannot be increased yet.', 'now-campaign-storefronts' ) );
				}
				if ( null !== $campaignProduct->remainingQuantity && $extra > $campaignProduct->remainingQuantity ) {
					throw new QuotaUnavailable( esc_html__( 'A campaign item in this order has reached its campaign limit. The quantity was not changed.', 'now-campaign-storefronts' ) );
				}
			}
		} catch ( QuotaUnavailable $error ) {
			wp_send_json_error( [ 'error' => esc_html( $error->getMessage() ) ] );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			wp_send_json_error( [ 'error' => __( 'Campaign availability could not be verified. The quantity was not changed.', 'now-campaign-storefronts' ) ] );
		}
	}

	public function syncAdminOrderItem( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || null === $this->quota ) {
			return;
		}
		$orderId = (int) $item->get_order_id();
		if ( $orderId <= 0 || $orderId === $this->resumingOrderId ) {
			return;
		}
		if ( absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) ) <= 0 ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$this->quota->syncItem( $order, $item, max( 0, (int) $item->get_quantity() ) );
		} catch ( QuotaUnavailable $error ) {
			$this->abortAdminItemEdit( $order, esc_html( $error->getMessage() ) );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			$this->abortAdminItemEdit( $order, __( 'Campaign availability could not be updated. The quantity was not changed.', 'now-campaign-storefronts' ) );
		}
	}

	public function syncDeletedOrderItem( $itemId ): void {
		if ( null === $this->quota ) {
			return;
		}
		$itemId = absint( $itemId );
		if ( $itemId <= 0 ) {
			return;
		}
		$item = \WC_Order_Factory::get_order_item( $itemId );
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		$orderId = (int) $item->get_order_id();
		if ( $orderId <= 0 || $orderId === $this->resumingOrderId ) {
			return;
		}
		if ( absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) ) <= 0 ) {
			return;
		}
		$order = wc_get_order( $orderId );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			// Native stock was already restored before this delete hook, so a
			// failure can only be recorded; blocking would not roll WooCommerce back.
			$this->quota->syncItem( $order, $item, 0 );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			$this->recordFailure( $order, $error, __( 'Campaign quota could not be released for a deleted order item.', 'now-campaign-storefronts' ) );
		}
	}

	private function releaseOrder( \WC_Order $order ): void {
		if ( null === $this->quota ) {
			$this->noteOnce( $order, __( 'Campaign quota could not be released because the Campaign database upgrade did not complete. Manual review is required.', 'now-campaign-storefronts' ) );
			return;
		}
		try {
			$this->quota->release( $order );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			$this->recordFailure( $order, $error, __( 'Campaign quota could not be released for this order.', 'now-campaign-storefronts' ) );
		}
	}

	private function reacquireReleasedOrder( \WC_Order $order ): void {
		if ( null === $this->quota ) {
			$this->noteOnce( $order, __( 'Campaign quota could not be reconciled because the Campaign database upgrade did not complete. Manual review is required.', 'now-campaign-storefronts' ) );
			return;
		}
		try {
			// releasedOnly keeps ordinary pending/paid orders that were created
			// while unlimited from being retroactively debited.
			$this->quota->reserve( $order, true );
		} catch ( QuotaUnavailable $error ) {
			$this->recordFailure( $order, $error, __( 'Campaign quota could not be re-acquired after a late payment notification.', 'now-campaign-storefronts' ) );
		} catch ( \Throwable $error ) {
			$this->log( $error );
			$this->recordFailure( $order, $error, __( 'Campaign quota could not be re-acquired after a late payment notification.', 'now-campaign-storefronts' ) );
		}
	}

	private function assertQuotaAvailable(): void {
		if ( null === $this->quota ) {
			throw new QuotaUnavailable( esc_html__( 'Campaign availability cannot be verified right now. Please try again later.', 'now-campaign-storefronts' ) );
		}
	}

	private function hasAttributedItems( \WC_Order $order ): bool {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && absint( $item->get_meta( OrderAttribution::CAMPAIGN_PRODUCT_ID, true ) ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	private function chosenGatewayAvailable( \WC_Order $order ): bool {
		$method = (string) $order->get_payment_method();
		if ( '' === $method || ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
			return false;
		}
		$available = WC()->payment_gateways->get_available_payment_gateways();
		return isset( $available[ $method ] );
	}

	private function releaseNativeCheckoutState( \WC_Order $order ): void {
		if ( function_exists( 'wc_release_stock_for_order' ) ) {
			wc_release_stock_for_order( $order );
		}
		if ( function_exists( 'wc_release_coupons_for_order' ) ) {
			wc_release_coupons_for_order( $order );
		}
	}

	private function isAdminItemRequest(): bool {
		if ( ! wp_doing_ajax() ) {
			return false;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( ! in_array( $action, [ 'woocommerce_save_order_items', 'woocommerce_remove_order_item' ], true ) ) {
			return false;
		}
		$nonce = isset( $_REQUEST['security'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['security'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'order-item' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return false;
		}
		return true;
	}

	private function abortAdminItemEdit( \WC_Order $order, string $message ): void {
		if ( wp_doing_ajax() ) {
			wp_send_json_error( [ 'error' => $message ] );
		}
		$order->add_order_note( $message, false, false );
		throw new \RuntimeException( esc_html( $message ) );
	}

	private function recordFailure( \WC_Order $order, \Throwable $error, string $prefix ): void {
		$order->add_order_note( $prefix . ' ' . esc_html( $error->getMessage() ), false, false );
	}

	private function noteOnce( \WC_Order $order, string $message ): void {
		$orderId = (int) $order->get_id();
		if ( isset( $this->notedOrders[ $orderId ] ) ) {
			return;
		}
		$this->notedOrders[ $orderId ] = true;
		$order->add_order_note( $message, false, false );
	}

	private function log( \Throwable $error ): void {
		error_log( 'NOW Campaign Storefronts quota failure: ' . esc_html( $error->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	private function storeApiException( string $code, string $message, int $status ): \Throwable {
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			return new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( $code ), esc_html( $message ), $status );
		}
		return new \RuntimeException( esc_html( $message ) );
	}
}
