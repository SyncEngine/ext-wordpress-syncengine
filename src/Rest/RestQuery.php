<?php

namespace SyncEngine\WordPress\Rest;

use SyncEngine\WordPress\Service\Singleton;

class RestQuery extends Singleton
{
	const META_PARAMS = [ 'meta_query', 'meta_key', 'meta_value', 'meta_compare' ];
	const PUBLIC_META_COMPARE = [ '=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN', 'EXISTS', 'NOT EXISTS' ];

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
			$allowed = current_user_can( 'list_users' ) || $this->queries_only_rest_meta( 'user', 'user', $request );
		} elseif ( $post_type = get_post_type_object( $name ) ) {
			// The posts controller only exposes meta when the post type supports custom fields.
			$allowed = current_user_can( $post_type->cap->edit_posts )
				|| ( post_type_supports( $name, 'custom-fields' ) && $this->queries_only_rest_meta( 'post', $name, $request ) );
		} elseif ( $taxonomy = get_taxonomy( $name ) ) {
			$allowed = current_user_can( $taxonomy->cap->manage_terms ) || $this->queries_only_rest_meta( 'term', $name, $request );
		} else {
			$allowed = false;
		}

		return (bool) apply_filters( 'syncengine_rest_query_meta_allowed', $allowed, $name, $request );
	}

	/**
	 * Without edit rights only meta keys that are registered with show_in_rest for this object type may be queried:
	 * their values are already part of the REST response. Every clause needs such a key.
	 */
	private function queries_only_rest_meta( $meta_type, $subtype, $request )
	{
		if ( isset( $request['meta_key'] ) || isset( $request['meta_value'] ) || isset( $request['meta_compare'] ) ) {
			$clause = [ 'key' => $request['meta_key'] ];
			if ( isset( $request['meta_compare'] ) ) {
				$clause['compare'] = $request['meta_compare'];
			}
			if ( ! $this->is_rest_meta_clause( $meta_type, $subtype, $clause ) ) {
				return false;
			}
		}

		if ( isset( $request['meta_query'] ) ) {
			if ( ! is_array( $request['meta_query'] ) || ! $this->is_rest_meta_query( $meta_type, $subtype, $request['meta_query'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Walks the clauses the same way WP_Meta_Query does (first-order clause = has key or value, else nested query).
	 */
	private function is_rest_meta_query( $meta_type, $subtype, array $query )
	{
		foreach ( $query as $index => $clause ) {
			if ( 'relation' === $index || ! is_array( $clause ) ) {
				continue;
			}

			if ( isset( $clause['key'] ) || isset( $clause['value'] ) ) {
				if ( ! $this->is_rest_meta_clause( $meta_type, $subtype, $clause ) ) {
					return false;
				}
			} elseif ( ! $this->is_rest_meta_query( $meta_type, $subtype, $clause ) ) {
				return false;
			}
		}

		return true;
	}

	private function is_rest_meta_clause( $meta_type, $subtype, array $clause )
	{
		$key = $clause['key'] ?? null;
		if ( ! is_string( $key ) || '' === $key ) {
			return false;
		}

		// Key operators other than "=" (LIKE, REGEXP, IN, ...) would match other keys than the one checked here.
		if ( isset( $clause['compare_key'] ) && '=' !== strtoupper( (string) $clause['compare_key'] ) ) {
			return false;
		}

		// No REGEXP/RLIKE for public requests: the value is already visible, a regular expression only adds database load.
		if ( isset( $clause['compare'] ) && ! in_array( strtoupper( (string) $clause['compare'] ), self::PUBLIC_META_COMPARE, true ) ) {
			return false;
		}

		$registered = array_merge( get_registered_meta_keys( $meta_type ), get_registered_meta_keys( $meta_type, $subtype ) );

		return ! empty( $registered[ $key ]['show_in_rest'] );
	}
}
