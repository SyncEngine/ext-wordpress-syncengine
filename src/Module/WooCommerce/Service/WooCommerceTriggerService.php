<?php

namespace SyncEngine\WordPress\Module\WooCommerce\Service;

use SyncEngine\WordPress\Service\Singleton;

class WooCommerceTriggerService extends Singleton
{
	/**
	 * Buffered trigger queue for this request.
	 *
	 * Key format: "{trigger}:{id}". Last write wins per key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $pendingTriggers = [];

	public function register() {
		add_action( 'woocommerce_created_customer', [ $this, 'action_woocommerce_created_customer' ], 20, 3 );
		add_action( 'woocommerce_update_customer', [ $this, 'action_woocommerce_update_customer' ], 20, 1 );
		add_action( 'delete_user', [ $this, 'action_delete_user' ], 20, 1 );

		add_action( 'woocommerce_new_order', [ $this, 'action_woocommerce_new_order' ], 20, 2 );
		add_action( 'woocommerce_update_order', [ $this, 'action_woocommerce_update_order' ], 20, 2 );
		add_action( 'woocommerce_before_delete_order', [ $this, 'action_woocommerce_before_delete_order' ], 20, 1 );

		add_action( 'woocommerce_new_product', [ $this, 'action_woocommerce_new_product' ], 20, 1 );
		add_action( 'woocommerce_update_product', [ $this, 'action_woocommerce_update_product' ], 20, 1 );
		add_action( 'woocommerce_before_delete_product', [ $this, 'action_woocommerce_before_delete_product' ], 20, 1 );

		add_action( 'woocommerce_new_coupon', [ $this, 'action_woocommerce_new_coupon' ], 20, 1 );
		add_action( 'woocommerce_update_coupon', [ $this, 'action_woocommerce_update_coupon' ], 20, 1 );
		add_action( 'woocommerce_before_delete_coupon', [ $this, 'action_woocommerce_before_delete_coupon' ], 20, 1 );

		add_action( 'woocommerce_new_product_variation', [ $this, 'action_woocommerce_new_product_variation' ], 20, 1 );
		add_action( 'woocommerce_update_product_variation', [ $this, 'action_woocommerce_update_product_variation' ], 20, 1 );
		add_action( 'woocommerce_before_delete_product_variation', [ $this, 'action_woocommerce_before_delete_product_variation' ], 20, 1 );

		// Attribute terms are terms of the pa_* taxonomies; delete data is collected before the term is gone.
		add_action( 'created_term', [ $this, 'action_created_term' ], 20, 3 );
		add_action( 'edited_term', [ $this, 'action_edited_term' ], 20, 3 );
		add_action( 'pre_delete_term', [ $this, 'action_pre_delete_term' ], 20, 2 );

		// Fallback for stores where WC-specific before_delete hooks are absent (e.g. legacy
		// order storage) or skipped by third-party plugins. Runs at priority 5 so WC-specific
		// hooks at priority 20 still win; the shared queue deduplicates if both fire.
		add_action( 'before_delete_post', [ $this, 'action_before_delete_post_fallback' ], 5, 1 );

		add_action( 'shutdown', [ $this, 'action_shutdown_dispatch_queued_triggers' ], 999 );
	}

	public function action_before_delete_post_fallback( $post_id ) {
		// Skip revisions and autosaves — they share the same hook but are never Woo objects.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		switch ( get_post_type( $post_id ) ) {
			case 'product':
				// Fires only when woocommerce_before_delete_product has NOT already queued
				// this id (non-HPOS stores without the WC hook). Dedup happens in queueTrigger.
				$this->action_woocommerce_before_delete_product( $post_id );
				break;
			case 'product_variation':
				$this->action_woocommerce_before_delete_product_variation( $post_id );
				break;
			case 'shop_coupon':
				$this->action_woocommerce_before_delete_coupon( $post_id );
				break;
			case 'shop_order':
				// Legacy (non-HPOS) order storage: woocommerce_before_delete_order does not
				// fire, so this is the only hook we get. HPOS orders never reach here.
				$this->action_woocommerce_before_delete_order( $post_id );
				break;
		}
	}

	public function action_woocommerce_created_customer( $customer_id, $new_customer_data = [], $password_generated = false ) {
		// Holds the plaintext password.
		if ( is_array( $new_customer_data ) ) {
			unset( $new_customer_data['user_pass'] );
		}

		$this->queueTrigger(
			PlatformService::TRIGGER_NEW_CUSTOMER,
			(int) $customer_id,
			'woocommerce_created_customer',
			[
				'id'                 => (int) $customer_id,
				'new_customer_data'  => $new_customer_data,
				'password_generated' => (bool) $password_generated,
			]
		);
	}

	public function action_woocommerce_update_customer( $customer_id ) {
		$customer_id = (int) $customer_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_UPDATED_CUSTOMER,
			$customer_id,
			'woocommerce_update_customer',
			[ 'id' => $customer_id ]
		);
	}

	public function action_delete_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! in_array( 'customer', (array) $user->roles, true ) ) {
			return;
		}

		$this->queueTrigger(
			PlatformService::TRIGGER_DELETED_CUSTOMER,
			$user_id,
			'delete_user',
			[ 'id' => $user_id ]
		);
	}

	public function action_woocommerce_new_order( $order_id, $order = null ) {
		$order_id = (int) $order_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_NEW_ORDER,
			$order_id,
			'woocommerce_new_order',
			[ 'id' => $order_id ]
		);
	}

	public function action_woocommerce_update_order( $order_id, $order = null ) {
		$order_id = (int) $order_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_UPDATED_ORDER,
			$order_id,
			'woocommerce_update_order',
			[ 'id' => $order_id ]
		);
	}

	public function action_woocommerce_before_delete_order( $order_id ) {
		$order_id = (int) $order_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_DELETED_ORDER,
			$order_id,
			'woocommerce_before_delete_order',
			[ 'id' => $order_id ]
		);
	}

	public function action_woocommerce_new_product( $product_id ) {
		$product_id = (int) $product_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_NEW_PRODUCT,
			$product_id,
			'woocommerce_new_product',
			[ 'id' => $product_id ]
		);
	}

	public function action_woocommerce_update_product( $product_id ) {
		$product_id = (int) $product_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_UPDATED_PRODUCT,
			$product_id,
			'woocommerce_update_product',
			[ 'id' => $product_id ]
		);
	}

	public function action_woocommerce_before_delete_product( $product_id ) {
		$product_id = (int) $product_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_DELETED_PRODUCT,
			$product_id,
			'woocommerce_before_delete_product',
			[ 'id' => $product_id ]
		);
	}

	public function action_woocommerce_new_coupon( $coupon_id ) {
		$coupon_id = (int) $coupon_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_NEW_COUPON,
			$coupon_id,
			'woocommerce_new_coupon',
			[ 'id' => $coupon_id ]
		);
	}

	public function action_woocommerce_update_coupon( $coupon_id ) {
		$coupon_id = (int) $coupon_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_UPDATED_COUPON,
			$coupon_id,
			'woocommerce_update_coupon',
			[ 'id' => $coupon_id ]
		);
	}

	public function action_woocommerce_before_delete_coupon( $coupon_id ) {
		$coupon_id = (int) $coupon_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_DELETED_COUPON,
			$coupon_id,
			'woocommerce_before_delete_coupon',
			[ 'id' => $coupon_id ]
		);
	}

	public function action_woocommerce_new_product_variation( $variation_id ) {
		$variation_id = (int) $variation_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_NEW_PRODUCT_VARIATION,
			$variation_id,
			'woocommerce_new_product_variation',
			[ 'id' => $variation_id ]
		);
	}

	public function action_woocommerce_update_product_variation( $variation_id ) {
		$variation_id = (int) $variation_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_UPDATED_PRODUCT_VARIATION,
			$variation_id,
			'woocommerce_update_product_variation',
			[ 'id' => $variation_id ]
		);
	}

	public function action_woocommerce_before_delete_product_variation( $variation_id ) {
		$variation_id = (int) $variation_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_DELETED_PRODUCT_VARIATION,
			$variation_id,
			'woocommerce_before_delete_product_variation',
			[ 'id' => $variation_id ]
		);
	}

	public function action_created_term( $term_id, $tt_id, $taxonomy ) {
		$this->queueAttributeTermTrigger( PlatformService::TRIGGER_NEW_PRODUCT_ATTRIBUTE_TERM, (int) $term_id, (string) $taxonomy, 'created_term' );
	}

	public function action_edited_term( $term_id, $tt_id, $taxonomy ) {
		$this->queueAttributeTermTrigger( PlatformService::TRIGGER_UPDATED_PRODUCT_ATTRIBUTE_TERM, (int) $term_id, (string) $taxonomy, 'edited_term' );
	}

	public function action_pre_delete_term( $term_id, $taxonomy ) {
		$attribute_id = $this->getAttributeId( (string) $taxonomy );
		if ( $attribute_id <= 0 ) {
			return;
		}

		$term_id = (int) $term_id;
		$this->queueTrigger(
			PlatformService::TRIGGER_DELETED_PRODUCT_ATTRIBUTE_TERM,
			$term_id,
			'pre_delete_term',
			[ 'attribute_id' => $attribute_id, 'taxonomy' => (string) $taxonomy ],
			WooCommerceRestPayloadService::get_instance()->getProductAttributeTermData( $attribute_id, $term_id, (string) $taxonomy )
		);
	}

	private function queueAttributeTermTrigger( string $trigger, int $term_id, string $taxonomy, string $event ): void
	{
		$attribute_id = $this->getAttributeId( $taxonomy );
		if ( $attribute_id <= 0 ) {
			return;
		}

		$this->queueTrigger( $trigger, $term_id, $event, [ 'attribute_id' => $attribute_id, 'taxonomy' => $taxonomy ] );
	}

	/**
	 * Global attribute ID of a pa_* taxonomy, 0 for other taxonomies.
	 */
	private function getAttributeId( string $taxonomy ): int
	{
		if ( ! function_exists( 'taxonomy_is_product_attribute' ) || ! function_exists( 'wc_attribute_taxonomy_id_by_name' ) ) {
			return 0;
		}

		if ( ! taxonomy_is_product_attribute( $taxonomy ) ) {
			return 0;
		}

		return (int) wc_attribute_taxonomy_id_by_name( $taxonomy );
	}

	public function action_shutdown_dispatch_queued_triggers() {
		if ( empty( $this->pendingTriggers ) ) {
			return;
		}

		$queued = $this->pendingTriggers;
		$this->pendingTriggers = [];

		foreach ( $queued as $item ) {
			$trigger = (string) ( $item['trigger'] ?? '' );
			$event = (string) ( $item['event'] ?? '' );
			$id = (int) ( $item['id'] ?? 0 );
			$request = (array) ( $item['request'] ?? [] );

			if ( '' === $trigger || '' === $event || $id <= 0 ) {
				continue;
			}

			$payload = [
				'id'      => $id,
				'event'   => $event,
				'data'    => $item['data'] ?? $this->getQueuedData( $trigger, $id, $request ),
				'request' => array_merge( $request, [
					'queued' => true,
					'flush_hook' => 'shutdown',
				] ),
			];

			PlatformService::get_instance()->triggerEndpoints( $trigger, $payload );
		}
	}

	private function queueTrigger( string $trigger, int $id, string $event, array $request = [], ?array $data = null ): void
	{
		if ( $id <= 0 || '' === $trigger || '' === $event ) {
			return;
		}

		$request = array_merge( [ 'id' => $id ], $request );
		$key = $trigger . ':' . $id;

		// Last write wins for this trigger+id within the current request.
		$this->pendingTriggers[ $key ] = [
			'trigger' => $trigger,
			'id'      => $id,
			'event'   => $event,
			'request' => $request,
		];
		if ( null !== $data ) {
			$this->pendingTriggers[ $key ]['data'] = $data;
		}
	}

	private function getQueuedData( string $trigger, int $id, array $request = [] ): array
	{
		$svc = WooCommerceRestPayloadService::get_instance();

		return match ( $trigger ) {
			PlatformService::TRIGGER_NEW_CUSTOMER,
			PlatformService::TRIGGER_UPDATED_CUSTOMER,
			PlatformService::TRIGGER_DELETED_CUSTOMER => $svc->getCustomerData( $id ),
			PlatformService::TRIGGER_NEW_ORDER,
			PlatformService::TRIGGER_UPDATED_ORDER,
			PlatformService::TRIGGER_DELETED_ORDER => $svc->getOrderData( $id ),
			PlatformService::TRIGGER_NEW_PRODUCT,
			PlatformService::TRIGGER_UPDATED_PRODUCT,
			PlatformService::TRIGGER_DELETED_PRODUCT => $svc->getProductData( $id ),
			PlatformService::TRIGGER_NEW_COUPON,
			PlatformService::TRIGGER_UPDATED_COUPON,
			PlatformService::TRIGGER_DELETED_COUPON => $svc->getCouponData( $id ),
			PlatformService::TRIGGER_NEW_PRODUCT_VARIATION,
			PlatformService::TRIGGER_UPDATED_PRODUCT_VARIATION,
			PlatformService::TRIGGER_DELETED_PRODUCT_VARIATION => $svc->getProductVariationData( $id ),
			PlatformService::TRIGGER_NEW_PRODUCT_ATTRIBUTE_TERM,
			PlatformService::TRIGGER_UPDATED_PRODUCT_ATTRIBUTE_TERM,
			PlatformService::TRIGGER_DELETED_PRODUCT_ATTRIBUTE_TERM => $svc->getProductAttributeTermData( (int) ( $request['attribute_id'] ?? 0 ), $id, (string) ( $request['taxonomy'] ?? '' ) ),
			default => [ 'id' => $id ],
		};
	}
}