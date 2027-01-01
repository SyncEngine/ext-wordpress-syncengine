<?php

namespace SyncEngine\WordPress\Module\WooCommerce;

use SyncEngine\WordPress\Module\WooCommerce\Controller\AdminController as WooCommerceAdminController;
use SyncEngine\WordPress\Module\WooCommerce\Service\PlatformService;
use SyncEngine\WordPress\Module\WooCommerce\Service\WooCommerceTriggerService;
use SyncEngine\WordPress\Service\Singleton;

class Plugin extends Singleton
{
	private $registered = false;

	public function register() {
		if ( $this->registered || ! $this->isWooCommerceActive() ) {
			return;
		}

		WooCommerceTriggerService::get_instance()->register();
		if ( is_admin() ) {
			WooCommerceAdminController::get_instance()->register();
		}

		add_action( 'update_option_syncengine', [ $this, 'action_update_option_syncengine' ], 10, 2 );
		add_action( 'syncengine_cache_refresh', [ $this, 'action_syncengine_cache_refresh' ], 10, 1 );
		add_filter( 'woocommerce_rest_is_request_to_rest_api', [ $this, 'filter_woocommerce_rest_is_request_to_rest_api' ] );

		$this->registered = true;
	}

	public function action_update_option_syncengine( $old_value, $value ) {
		PlatformService::get_instance()->clearTriggerEndpointMapCache();
	}

	public function action_syncengine_cache_refresh( $context = [] ) {
		PlatformService::get_instance()->clearTriggerEndpointMapCache();
	}

	/**
	 * Let WooCommerce consumer key/secret authenticate the refresh route (WooCommerce REST v3 connections).
	 */
	public function filter_woocommerce_rest_is_request_to_rest_api( $is_request_to_rest_api ) {
		global $wp;

		$route = isset( $wp->query_vars['rest_route'] ) ? trim( (string) $wp->query_vars['rest_route'], '/' ) : '';

		return $is_request_to_rest_api || 'syncengine/v1/refresh' === $route;
	}

	private function isWooCommerceActive() {
		return class_exists( 'WooCommerce' ) || function_exists( 'WC' );
	}
}
