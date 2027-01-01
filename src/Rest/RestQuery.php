<?php

namespace SyncEngine\WordPress\Rest;

use SyncEngine\WordPress\Service\Singleton;

class RestQuery extends Singleton
{
	const META_PARAMS = [ 'meta_query', 'meta_key', 'meta_value', 'meta_compare' ];

	private $denied = false;

	public function register()
	{
		$post_types = get_post_types();
		foreach ( $post_types as $post_type ) {
			$name = ( is_object( $post_type ) ) ? $post_type->name : $post_type;
			add_filter( 'rest_' . $name . '_query', array( $this, 'query_fields' ), 100000, 2 );
		}

		$taxonomies = get_taxonomies();
		foreach ( $taxonomies as $taxonomy ) {
			$name = ( is_object( $taxonomy ) ) ? $taxonomy->name : $taxonomy;
			add_filter( 'rest_' . $name . '_query', array( $this, 'query_fields' ), 100000, 2 );
		}

		add_filter( 'rest_user_query', array( $this, 'query_fields' ), 100000, 2 );
		add_filter( 'rest_attachment_query', array( $this, 'query_fields' ), 100000, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'deny_response' ), 10, 3 );
	}

	public function query_fields( $args, $request )
	{
		$has_meta_params = false;
		foreach ( self::META_PARAMS as $param ) {
			$has_meta_params = $has_meta_params || isset( $request[ $param ] );
		}

		if ( ! $has_meta_params ) {
			return $args;
		}

		if ( ! $this->can_query_meta( current_filter(), $request ) ) {
			$this->denied = true;
			return $args;
		}

		if ( isset( $request['meta_query'] ) ) {
			if ( isset( $args['meta_query'] ) ) {
				$args['meta_query'][] = $request['meta_query'];
			} else {
				$args['meta_query'] = $request['meta_query'];
			}
		}

		if ( isset( $request['meta_key'] ) && ! isset( $args['meta_key'] ) ) {
			$args['meta_key'] = $request['meta_key'];
		}

		if ( isset( $request['meta_value'] ) && ! isset( $args['meta_value'] ) ) {
			$args['meta_value'] = $request['meta_value'];
		}

		if ( isset( $request['meta_compare'] ) && ! isset( $args['meta_compare'] ) ) {
			$args['meta_compare'] = $request['meta_compare'];
		}

		return $args;
	}

	/**
	 * Return an error instead of an unfiltered list when meta params were refused.
	 */
	public function deny_response( $response, $handler, $request )
	{
		if ( ! $this->denied ) {
			return $response;
		}

		$this->denied = false;

		return new \WP_Error(
			'rest_forbidden_meta_query',
			__( 'Sorry, you are not allowed to filter by meta.', 'syncengine' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	private function can_query_meta( $filter, $request )
	{
		$name = preg_replace( '/^rest_(.+)_query$/', '$1', (string) $filter );

		if ( 'user' === $name ) {
			$allowed = current_user_can( 'list_users' );
		} elseif ( $post_type = get_post_type_object( $name ) ) {
			$allowed = current_user_can( $post_type->cap->edit_posts );
		} elseif ( $taxonomy = get_taxonomy( $name ) ) {
			$allowed = current_user_can( $taxonomy->cap->manage_terms );
		} else {
			$allowed = false;
		}

		return (bool) apply_filters( 'syncengine_rest_query_meta_allowed', $allowed, $name, $request );
	}
}
