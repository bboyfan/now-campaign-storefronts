<?php

namespace Bboyfan\NowCampaignStorefronts\Cart;

use Bboyfan\NowCampaignStorefronts\CampaignProduct\Stock;
use Bboyfan\NowCampaignStorefronts\Order\OrderAttribution;
use Bboyfan\NowCampaignStorefronts\Pricing\CampaignPriceResolver;
use Bboyfan\NowCampaignStorefronts\Product\ProductAdapter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cart-time Campaign checks.
 *
 * WooCommerce still validates physical stock; this class only adds Campaign
 * eligibility and the currently published remaining quota, aggregated once per
 * Campaign Product line group. Quantity changes are never reserved here: the
 * checkout transaction decides the final quota.
 */
final class CartValidator {
	public function __construct(
		private CampaignPriceResolver $resolver,
		private ProductAdapter $products,
		private Stock $stock,
	) {}

	public function register(): void {
		add_action( 'woocommerce_check_cart_items', [ $this, 'validate' ] );
		add_filter( 'woocommerce_update_cart_validation', [ $this, 'validateQuantityChange' ], 10, 4 );
		add_action( 'woocommerce_store_api_validate_cart_item', [ $this, 'validateStoreApiItem' ], 10, 2 );
	}

	public function validate(): void {
		if ( ! WC()->cart ) {
			return;
		}
		$campaignProducts = [];
		$unavailable      = false;
		$notPurchasable   = false;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( empty( $item[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ) ) {
				continue;
			}
			$campaignProduct = $this->resolver->resolveFromCartItem( $item );
			if ( ! $campaignProduct ) {
				$unavailable = true;
				continue;
			}
			$product = $this->products->get( $campaignProduct->saleableId() );
			if ( ! $product || ! $this->products->isPurchasable( $product ) ) {
				$notPurchasable = true;
				continue;
			}
			$campaignProducts[ $campaignProduct->id ] = $campaignProduct;
		}
		if ( $unavailable ) {
			wc_add_notice( __( 'A campaign item in your cart is no longer available at its campaign terms. Please remove it before checkout.', 'now-campaign-storefronts' ), 'error' );
		}
		if ( $notPurchasable ) {
			wc_add_notice( __( 'A campaign item in your cart is currently unavailable. Please update your cart before checkout.', 'now-campaign-storefronts' ), 'error' );
		}
		foreach ( $campaignProducts as $campaignProduct ) {
			if ( $campaignProduct->quotaReviewRequired ) {
				wc_add_notice( __( 'A campaign item in your cart is awaiting a quota review. Please remove it before checkout.', 'now-campaign-storefronts' ), 'error' );
				continue;
			}
			$remaining = $campaignProduct->remainingQuantity;
			if ( null === $remaining ) {
				continue;
			}
			if ( $this->stock->quantityInCart( $campaignProduct->id ) > $remaining ) {
				wc_add_notice( __( 'A campaign item in your cart has reached its campaign limit. Please reduce the quantity before checkout.', 'now-campaign-storefronts' ), 'error' );
			}
		}
	}

	/**
	 * Block an increase above the published remaining quota.
	 *
	 * Decreases and removals always pass so a stale cart can be reduced back
	 * into range even when a concurrent checkout consumed the quota.
	 *
	 * @param bool  $passed       Whether native validation passed.
	 * @param mixed $cartItemKey  Cart item key.
	 * @param array $values       Cart item values.
	 * @param mixed $quantity     Requested quantity.
	 */
	public function validateQuantityChange( $passed, $cartItemKey, $values, $quantity ): bool {
		if ( ! $passed || ! is_array( $values ) || empty( $values[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ) ) {
			return (bool) $passed;
		}
		$newQuantity = max( 0, (int) $quantity );
		$oldQuantity = max( 0, (int) ( $values['quantity'] ?? 0 ) );
		if ( $newQuantity <= $oldQuantity ) {
			return true;
		}
		$campaignProduct = $this->resolver->resolveFromCartItem( $values );
		if ( ! $campaignProduct ) {
			wc_add_notice( __( 'A campaign item in your cart is no longer available at its campaign terms. Please remove it before checkout.', 'now-campaign-storefronts' ), 'error' );
			return false;
		}
		if ( $campaignProduct->quotaReviewRequired ) {
			wc_add_notice( __( 'A campaign item in your cart is awaiting a quota review. Please remove it before checkout.', 'now-campaign-storefronts' ), 'error' );
			return false;
		}
		if ( null === $campaignProduct->remainingQuantity ) {
			return true;
		}
		$otherQuantity = 0;
		if ( WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $lineKey => $line ) {
				if ( $lineKey === $cartItemKey ) {
					continue;
				}
				if ( absint( $line[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ?? 0 ) === $campaignProduct->id ) {
					$otherQuantity += max( 0, (int) ( $line['quantity'] ?? 0 ) );
				}
			}
		}
		if ( $otherQuantity + $newQuantity > $campaignProduct->remainingQuantity ) {
			wc_add_notice( __( 'A campaign item in your cart has reached its campaign limit. Please reduce the quantity before checkout.', 'now-campaign-storefronts' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Store API cart validation runs after the cart item exists, so it can only
	 * refuse an over-quota state. Removing the line stays available in the cart
	 * UI and through the remove route.
	 *
	 * @param \WC_Product $product  Cart product.
	 * @param array       $cartItem Cart item values.
	 */
	public function validateStoreApiItem( $product, $cartItem ): void {
		if ( ! is_array( $cartItem ) || empty( $cartItem[ OrderAttribution::CAMPAIGN_PRODUCT_ID ] ) ) {
			return;
		}
		$campaignProduct = $this->resolver->resolveFromCartItem( $cartItem );
		if ( ! $campaignProduct ) {
			$this->throwStoreApiError(
				'nowcastf_campaign_unavailable',
				__( 'A campaign item in your cart is no longer available at its campaign terms. Please remove it before checkout.', 'now-campaign-storefronts' )
			);
		}
		if ( $campaignProduct->quotaReviewRequired ) {
			$this->throwStoreApiError(
				'nowcastf_campaign_quota_review',
				__( 'A campaign item in your cart is awaiting a quota review. Please remove it before checkout.', 'now-campaign-storefronts' )
			);
		}
		$remaining = $campaignProduct->remainingQuantity;
		if ( null !== $remaining && $this->stock->quantityInCart( $campaignProduct->id ) > $remaining ) {
			$this->throwStoreApiError(
				'nowcastf_campaign_limit',
				__( 'A campaign item in your cart has reached its campaign limit. Please reduce the quantity before checkout.', 'now-campaign-storefronts' )
			);
		}
	}

	private function throwStoreApiError( string $code, string $message ): void {
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( $code ), esc_html( $message ), 409 );
		}
		throw new \RuntimeException( esc_html( $message ) );
	}
}
