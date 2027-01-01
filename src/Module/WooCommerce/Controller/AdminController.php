<?php

namespace SyncEngine\WordPress\Module\WooCommerce\Controller;

use SyncEngine\WordPress\Module\WooCommerce\Service\PlatformService;
use SyncEngine\WordPress\Controller\AdminController as MainAdminController;
use SyncEngine\WordPress\Service\ErrorNoticeService;
use SyncEngine\WordPress\Service\Singleton;

class AdminController extends Singleton
{
	public function register() {
		add_action( 'syncengine_admin_process_actions', [ $this, 'action_syncengine_admin_process_actions' ] );
		add_action( 'syncengine_admin_render_trigger_debug_sections', [ $this, 'action_syncengine_admin_render_trigger_debug_sections' ] );
	}

	public function action_syncengine_admin_process_actions( $context ) {
		if ( ! is_object( $context ) ) {
			return;
		}

		if ( ! empty( $_GET['refresh_trigger_map'] ) ) {
			if ( MainAdminController::get_instance()->is_valid_action_request() ) {
				PlatformService::get_instance()->getTriggerEndpointMap( true );
			}
			$context->url = remove_query_arg( 'refresh_trigger_map', (string) ( $context->url ?? '' ) );
		}
	}

	public function action_syncengine_admin_render_trigger_debug_sections( $context ) {
		if ( ! is_object( $context ) ) {
			return;
		}

		$wcMap = PlatformService::get_instance()->getTriggerEndpointMap();
		$url = (string) ( $context->url ?? '' );

		if ( is_wp_error( $wcMap ) ) {
			ErrorNoticeService::get_instance()->addError( 'getTriggerEndpointMap', $wcMap );
			$wcMap = [];
		}
		?>
		<div class="code" style="background: #fff; padding: 1em; margin-bottom: 1em;">
			<h3 style="margin-top: 0;"><?= __( 'WooCommerce Trigger Endpoint Map', 'syncengine' ) ?></h3>
			<p>
				<a class="button" href="<?= esc_url( MainAdminController::get_instance()->get_action_url( 'refresh_trigger_map', 1, $url ) ) ?>"><?= __( 'Refresh trigger endpoint map', 'syncengine' ) ?></a>
			</p>
			<pre style="margin: 0"><?= esc_html( (string) wp_json_encode( $wcMap, JSON_PRETTY_PRINT ) ) ?></pre>
		</div>
		<?php
	}
}
