<?php

namespace SyncEngine\WordPress\Api;

class Client
{
	private $token;
	private $host;
	private $options;
	private $root;
	private $localhost = false;
	private const LOCAL_DEV_HOSTS = [
		'localhost',
		'host.docker.internal',
		'gateway.docker.internal',
		'127.0.0.1',
		'::1',
	];

	public function __construct( $host, $token, $options = [] ) {
		$this->host    = $host;
		$this->token   = $token;
		$this->options = $options;
		if ( empty( $this->options['version'] ) ) {
			$this->options['version'] = 1;
		}

		$parts = parse_url( $host );
		$parsedHost = strtolower( trim( (string) ( $parts['host'] ?? '' ) ) );

		if ( $this->isLocalDevHost( $parsedHost ) ) {
			$this->localhost = true;
		}

		$this->root = trailingslashit( $this->host ) . 'api/';
	}

	public function clearCache() {
		delete_transient( 'syncengine_api_status' );
		delete_transient( 'syncengine_api_endpoints' );
	}

	/**
	 * SyncEngine endpoint names are slugs; anything else could change the API path.
	 */
	public static function isValidEndpointName( $endpoint ) {
		return 1 === preg_match( '/^[A-Za-z0-9_-]+$/', (string) $endpoint );
	}

	private function getEndpointStatusCacheKey( $endpoint ) {
		return 'syncengine_api_endpoint_status_' . md5( trim( (string) $endpoint, '/' ) );
	}

	public function request( $endpoint, $method = 'GET', $options = [] ) {

		$options = array_merge( $this->options, $options );

		$options['method'] = $method;

		$headers = (array) ( $options['headers'] ?? [] );
		if ( empty( $options['auth_header'] ) ) {
			$headers['Authorization'] = 'Bearer ' . $this->token;
		} else {
			$headers[ $options['auth_header'] ] = $this->token;
		}
		$options['headers'] = $headers;
		unset( $options['auth_header'] );

		$url = $this->root;

		if ( ! empty( $options['version'] ) ) {
			$url .= 'v' . $options['version'] . '/';
		}

		$url .= ltrim( $endpoint, '/' );

		if ( $this->localhost ) {
			$options['sslverify'] = false;
		}

		$response = wp_remote_request( $url, $options );

		if ( is_wp_error( $response ) ) {
			$this->clearCache();
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code !== 200 ) {
			$this->clearCache();

			$message = wp_remote_retrieve_response_message( $response );

			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( isset( $body['message'] ) ) {
				$message .= ' "' . $body['message'] . '"';
			}

			return new \WP_Error( 'http_error', $code . ': ' . $message, [ 'url' => $url ] );
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	public function status() {
		$cache = get_transient( 'syncengine_api_status' );
		if ( $cache ) {
			return $cache;
		}

		$result = $this->request( 'status', 'GET', [ 'version' => false ] );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		if ( is_string( $result ) ) {
			return $result;
		}

		if ( ! empty( $result['status'] ) ) {
			set_transient( 'syncengine_api_status', $result['status'] );
		}

		return $result['status'] ?? '';
	}

	public function isOnline() {
		return 'online' === strtolower( (string) $this->status() );
	}

	public function isLocalhost() {
		return $this->localhost;
	}

	private function isLocalDevHost( $host ) {
		if ( '' === $host ) {
			return false;
		}

		if ( in_array( $host, self::LOCAL_DEV_HOSTS, true ) ) {
			return true;
		}

		return str_ends_with( $host, '.ddev.site' )
			|| str_ends_with( $host, '.localhost' )
			|| str_ends_with( $host, '.local' )
			|| str_ends_with( $host, '.test' );
	}

	/**
	 * @return array|\WP_Error
	 */
	public function listAutomations() {
		$result = $this->request( 'rest/v1/automation', 'GET', [ 'version' => false ] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $result ?? [];
	}

	/**
	 * @return array|\WP_Error
	 */
	public function listConnections() {
		$result = $this->request( 'rest/v1/connection', 'GET', [ 'version' => false ] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $result ?? [];
	}

	/**
	 * @return array|\WP_Error
	 */
	public function listEndpoints() {
		$cache = get_transient( 'syncengine_api_endpoints' );
		if ( is_array( $cache ) ) {
			return $cache;
		}

		$result = $this->request( 'endpoint', 'GET', [ 'version' => false ] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( is_array( $result ) && ! empty( $result ) ) {
			set_transient( 'syncengine_api_endpoints', $result );
		}

		return $result ?? [];
	}

	public function getEndpointStatus( $endpoint, $refresh = false ) {
		$endpoint = trim( (string) $endpoint, '/' );
		if ( ! self::isValidEndpointName( $endpoint ) ) {
			return [ 'success' => false, 'error' => 'Invalid endpoint.', 'status' => 'unknown' ];
		}

		$cacheKey = $this->getEndpointStatusCacheKey( $endpoint );
		if ( ! $refresh ) {
			$cache = get_transient( $cacheKey );
			if ( is_array( $cache ) ) {
				return $cache;
			}
		}

		$result = $this->request( 'endpoint/' . $endpoint . '/status', 'GET', [ 'version' => false ] );
		if ( is_wp_error( $result ) ) {
			$result = [
				'success' => false,
				'error'   => $result->get_error_message(),
				'status'  => 'unknown',
			];
		} elseif ( is_string( $result ) ) {
			$result = [
				'success' => false,
				'error'   => $result,
				'status'  => 'unknown',
			];
		} elseif ( ! is_array( $result ) ) {
			$result = [
				'success' => false,
				'error'   => 'Invalid endpoint status response.',
				'status'  => 'unknown',
			];
		}

		set_transient( $cacheKey, $result, 10 );

		return $result;
	}

	public function getEndpointStatuses( $endpoints, $refresh = false ) {
		$statuses = [];

		foreach ( (array) $endpoints as $endpoint ) {
			$slug = is_array( $endpoint ) ? (string) ( $endpoint['endpoint'] ?? '' ) : (string) $endpoint;
			$slug = trim( $slug, '/' );
			if ( '' === $slug ) {
				continue;
			}

			$statuses[ $slug ] = $this->getEndpointStatus( $slug, $refresh );
		}

		return $statuses;
	}

	public function executeEndpoint( $endpoint ) {
		return $this->triggerEndpoint( $endpoint, [], 'execute' );
	}

	public function triggerEndpoint( $endpoint, $payload = [], $action = '' ) {
		$endpoint = trim( (string) $endpoint, '/' );
		$action = trim( (string) $action, '/' );

		if ( ! self::isValidEndpointName( $endpoint ) ) {
			return [ 'success' => false, 'error' => 'Invalid endpoint.' ];
		}

        if ( $action ) {
            $endpoint .= '/' . $action;
        }

		$result = $this->request(
			'endpoint/' . $endpoint,
			'POST',
			[
				'version' => false,
				'body'    => wp_json_encode( $payload ),
				'headers' => [
					'Content-Type' => 'application/json',
				],
			]
		);

		if ( is_wp_error( $result ) ) {
			return [ 'success' => false, 'error' => $result->get_error_message() ];
		}

		if ( is_string( $result ) ) {
			return [ 'success' => false, 'error' => $result ];
		}

		return $result;
	}
}
