<?php
/**
 * @author Jory Hogeveen
 *
 * Plugin Name: SyncEngine
 * Description: Integration Manager
 * Version: 1.0
 * Author: SyncEngine
 * Author URI: http://www.syncengine.io/
 */

if ( ! defined( 'ABSPATH' ) ) {
	die;
}

SyncEngine::get_instance();

class SyncEngine
{
	private static $dir = '';
	private static $url = '';

	private static $_instance;

	public static function get_instance()
	{
		if ( ! isset( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	public static function get_dir()
	{
		return self::$dir;
	}

	public static function get_url()
	{
		return self::$url;
	}

	protected function __construct() {
		if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
			include_once __DIR__ . '/vendor/autoload.php';
		} else {
			// No Composer install (e.g. a git checkout or GitHub zip): the plugin has no dependencies, so autoload src/ directly.
			spl_autoload_register( function ( $class ) {
				$prefix = 'SyncEngine\\WordPress\\';
				if ( 0 === strncmp( $class, $prefix, strlen( $prefix ) ) ) {
					$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
					if ( is_readable( $file ) ) {
						require $file;
					}
				}
			} );
		}

		self::$dir = plugin_dir_path( __FILE__ );
		self::$url = plugin_dir_url( __FILE__ );

		if ( class_exists( 'SyncEngine\WordPress\Plugin' ) ) {
			\SyncEngine\WordPress\Plugin::get_instance();
		}
	}
}
