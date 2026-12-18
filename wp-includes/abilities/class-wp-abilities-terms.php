<?php
/**
 * Abilities API: WP_Abilities_Terms class.
 *
 * @package WordPress
 * @subpackage Abilities API
 * @since 7.3.0
 */

declare( strict_types = 1 );

/**
 * Core class used to register term-related abilities.
 *
 * Registers `core/terms-query`, which lists the terms of a taxonomy exposed to abilities via
 * `show_in_abilities`, and `core/term-create`, `core/term-update`, and `core/term-delete`,
 * which create, update, and delete one term of such a taxonomy. Create and update return
 * the written term in the same shape as a `core/terms-query` item, and delete returns that
 * the term was deleted.
 *
 * Only register() is public. The ability callbacks are closures that call private
 * methods, so callers go through the Abilities API, such as
 * `wp_get_ability( 'core/terms-query' )->execute()`, which validates the input and
 * checks permissions before running them.
 *
 * @since 7.3.0
 *
 * @access private
 */
final class WP_Abilities_Terms {

	/**
	 * The ability category used for term abilities.
	 *
	 * @since 7.3.0
	 * @var string
	 */
	private const CATEGORY = 'content';

	/**
	 * Default number of terms returned per page, unless `where` lists terms by ID or slug.
	 *
	 * @since 7.3.0
	 * @var int
	 */
	private const DEFAULT_PER_PAGE = 10;

	/**
	 * Maximum number of terms returned per page.
	 *
	 * The `ids` and `slugs` lists in `where` each hold at most this many values.
	 *
	 * @since 7.3.0
	 * @var int
	 */
	private const MAX_PER_PAGE = 100;

	/**
	 * Default fields returned when the caller does not request a field subset.
	 *
	 * @since 7.3.0
	 * @var list<string>
	 */
	private const DEFAULT_FIELDS = array( 'id', 'taxonomy', 'name', 'slug', 'link' );

	/**
	 * Registers the term abilities.
	 *
	 * Must run on the `wp_abilities_api_init` hook.
	 *
	 * @since 7.3.0
	 */
	public function register(): void {
		/*
		 * Taxonomies must be registered with `show_in_abilities` before the abilities are
		 * registered so they are included in the input schemas. Without one, no term
		 * ability is registered.
		 */
		$taxonomies = array_values( get_taxonomies( array( 'show_in_abilities' => true ) ) );
		if ( empty( $taxonomies ) ) {
			return;
		}

		$this->register_terms_query( $taxonomies );
		$this->register_term_create( $taxonomies );
		$this->register_term_update( $taxonomies );
		$this->register_term_delete( $taxonomies );
	}

	/**
	 * Registers the read-only `core/terms-query` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 */
	private function register_terms_query( array $taxonomies ): void {
		wp_register_ability(
			'core/terms-query',
			array(
				'label'               => __( 'Query Terms' ),
				'description'         => sprintf(
					/* translators: %s: Comma-separated list of taxonomies. */
					__( 'Retrieves a paginated list of the terms of one of these taxonomies: %s. The terms can be filtered by any of term IDs, slugs, parent, content item, and whether the term is assigned to any published content item. Requires an authenticated user. Filters are exact-match only; the ability does not perform full-text search.' ),
					'`' . implode( '`, `', $taxonomies ) . '`'
				),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_terms_query_input_schema( $taxonomies ),
				'output_schema'       => $this->get_terms_query_output_schema(),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_terms_query( rest_sanitize_object( $input ) );
				},
				'permission_callback' => function ( $input = array() ): bool {
					return $this->check_query_permission( $input );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'      => true,
				),
			)
		);
	}

	/**
	 * Registers the `core/term-create` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 */
	private function register_term_create( array $taxonomies ): void {
		wp_register_ability(
			'core/term-create',
			array(
				'label'               => __( 'Create Term' ),
				'description'         => sprintf(
					/* translators: %s: Comma-separated list of taxonomies. */
					__( 'Creates a term in one of these taxonomies and returns it: %s. A name that another term under the same parent already uses is only accepted with a `slug` that no other term has. Requires an authenticated user who can create terms in that taxonomy.' ),
					'`' . implode( '`, `', $taxonomies ) . '`'
				),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_term_create_input_schema( $taxonomies ),
				'output_schema'       => $this->get_term_output_schema(),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_term_create( rest_sanitize_object( $input ) );
				},
				'permission_callback' => function ( $input = array() ): bool {
					return $this->check_create_permission( $input );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'public'      => true,
				),
			)
		);
	}

	/**
	 * Registers the `core/term-update` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 */
	private function register_term_update( array $taxonomies ): void {
		wp_register_ability(
			'core/term-update',
			array(
				'label'               => __( 'Update Term' ),
				'description'         => sprintf(
					/* translators: %s: Comma-separated list of taxonomies. */
					__( 'Updates the given attributes of a term of one of these taxonomies and returns it: %s. Attributes that are left out keep their stored values. The name may be the same as the name of another term in the taxonomy. Requires an authenticated user who can edit the term.' ),
					'`' . implode( '`, `', $taxonomies ) . '`'
				),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_term_update_input_schema( $taxonomies ),
				'output_schema'       => $this->get_term_output_schema(),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_term_update( rest_sanitize_object( $input ) );
				},
				'permission_callback' => function ( $input = array() ) {
					return $this->check_term_permission( $input, 'edit' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'      => true,
				),
			)
		);
	}

	/**
	 * Registers the `core/term-delete` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 */
	private function register_term_delete( array $taxonomies ): void {
		wp_register_ability(
			'core/term-delete',
			array(
				'label'               => __( 'Delete Term' ),
				'description'         => sprintf(
					/* translators: %s: Comma-separated list of taxonomies. */
					__( 'Permanently deletes a term of one of these taxonomies: %s. Terms cannot be trashed, so `permanent` must be true. The default term of a taxonomy cannot be deleted. The child terms of a deleted term move up to its parent, and items left with no other term of the taxonomy get its default term, when it has one. Requires an authenticated user who can delete the term.' ),
					'`' . implode( '`, `', $taxonomies ) . '`'
				),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_term_delete_input_schema( $taxonomies ),
				'output_schema'       => $this->get_term_delete_output_schema(),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_term_delete( rest_sanitize_object( $input ) );
				},
				'permission_callback' => function ( $input = array() ) {
					return $this->check_term_permission( $input, 'delete' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => true,
					),
					'public'      => true,
				),
			)
		);
	}

	/**
	 * Permission callback for the `core/terms-query` ability.
	 *
	 * Requires a logged-in user and a `where.taxonomy` that is exposed to abilities. No
	 * capability is needed to query terms.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $input Optional. The ability input, which is not prepared when
	 *                     WP_Ability::check_permissions() is called directly. Default empty array.
	 * @return bool True if the request may proceed, false otherwise.
	 */
	private function check_query_permission( $input = array() ): bool {
		// Abilities require a logged-in user, even to list the terms of a public taxonomy.
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// The input is read defensively: a direct call to WP_Ability::check_permissions() does not prepare it.
		$where = WP_Abilities_Utils::get_input_object( rest_sanitize_object( $input ), 'where' );

		return null !== $where && null !== $this->get_exposed_taxonomy( $where['taxonomy'] ?? null );
	}

	/**
	 * Permission callback for the `core/term-create` ability.
	 *
	 * Requires a logged-in user, a `data.taxonomy` that is exposed to abilities, and the
	 * capability to create terms in it. {@see self::execute_term_create()} makes every
	 * other decision.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $input Optional. The ability input, which is not prepared when
	 *                     WP_Ability::check_permissions() is called directly. Default empty array.
	 * @return bool True if the request may proceed, false otherwise.
	 */
	private function check_create_permission( $input = array() ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// The input is read defensively: a direct call to WP_Ability::check_permissions() does not prepare it.
		$data = WP_Abilities_Utils::get_input_object( rest_sanitize_object( $input ), 'data' );
		if ( null === $data ) {
			return false;
		}

		$taxonomy_object = $this->get_exposed_taxonomy( $data['taxonomy'] ?? null );

		return null !== $taxonomy_object && $this->can_create_terms( $taxonomy_object );
	}

	/**
	 * Permission callback for the `core/term-update` and `core/term-delete` abilities.
	 *
	 * Requires a logged-in user, a `where.taxonomy` that is exposed to abilities, a valid
	 * `where.id`, and the capability to edit or delete the term it names. The execute
	 * callbacks make every other decision.
	 *
	 * When `where` names no term of that taxonomy, the callback returns the not found error to
	 * callers who can edit terms of the taxonomy or, on delete, delete them. Every other caller
	 * gets false, as for a term they cannot write.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed  $input  The ability input, which is not prepared when
	 *                       WP_Ability::check_permissions() is called directly.
	 * @param string $action The operation: `edit` or `delete`.
	 * @return bool|WP_Error True if the request may proceed, false or the not found error otherwise.
	 */
	private function check_term_permission( $input, string $action ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// The input is read defensively: a direct call to WP_Ability::check_permissions() does not prepare it.
		$where = WP_Abilities_Utils::get_input_object( rest_sanitize_object( $input ), 'where' );
		if ( null === $where ) {
			return false;
		}

		$taxonomy_object = $this->get_exposed_taxonomy( $where['taxonomy'] ?? null );
		if ( ! $taxonomy_object || null === WP_Abilities_Utils::parse_filter_int( $where['id'] ?? null, 1 ) ) {
			return false;
		}

		// get_requested_term() only returns a term of the taxonomy that `where` names.
		$term = $this->get_requested_term( $where );
		if ( ! $term ) {
			$can_write_terms = $this->current_user_can_for_taxonomy( $taxonomy_object, 'edit_terms' )
				|| ( 'delete' === $action && $this->current_user_can_for_taxonomy( $taxonomy_object, 'delete_terms' ) );

			return $can_write_terms ? $this->term_not_found_error() : false;
		}

		return 'delete' === $action
			? $this->can_delete_term( $term->term_id, $taxonomy_object )
			: current_user_can( 'edit_term', $term->term_id );
	}

	/**
	 * Returns a taxonomy exposed through the Abilities API.
	 *
	 * Deliberately resolved on every call rather than cached: taxonomies can be
	 * unregistered or re-registered with different arguments between the ability
	 * being registered and the ability being used.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $taxonomy The taxonomy name.
	 * @return WP_Taxonomy|null The taxonomy object, or null when the taxonomy is not exposed.
	 */
	private function get_exposed_taxonomy( $taxonomy ): ?WP_Taxonomy {
		$taxonomy_object = is_string( $taxonomy ) ? get_taxonomy( $taxonomy ) : false;

		return $taxonomy_object instanceof WP_Taxonomy && ! empty( $taxonomy_object->show_in_abilities ) ? $taxonomy_object : null;
	}

	/**
	 * Checks whether the current user can read a post.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The post.
	 * @return bool Whether the current user can read the post.
	 */
	private function can_read_post( WP_Post $post ): bool {
		if ( is_post_publicly_viewable( $post ) ) {
			return true;
		}

		/*
		 * A post with a public status that is not publicly viewable, such as a published post of
		 * a post type that is not public, needs `edit_post`: `read_post` maps it to the plain
		 * `read` capability, which every default role has.
		 */
		$status = get_post_status( $post );
		$status = is_string( $status ) ? get_post_status_object( $status ) : null;
		if ( $status instanceof stdClass && $status->public ) {
			return current_user_can( 'edit_post', $post->ID );
		}

		return current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Returns the term of an ID, when it belongs to the given taxonomy.
	 *
	 * @since 7.3.0
	 *
	 * @param int    $term_id  The term ID.
	 * @param string $taxonomy The taxonomy name.
	 * @return WP_Term|null The term, or null when the taxonomy holds no term of that ID.
	 */
	private function get_term_in_taxonomy( int $term_id, string $taxonomy ): ?WP_Term {
		$term = get_term( $term_id, $taxonomy );

		return $term instanceof WP_Term && $taxonomy === $term->taxonomy ? $term : null;
	}

	/**
	 * Returns the term that `where` names, when it exists in the named exposed taxonomy.
	 *
	 * The permission callback and the execute callbacks each call this method, and both read
	 * the ID with {@see WP_Abilities_Utils::parse_filter_int()}, so they resolve the same
	 * term. An ID that is not a whole number of at least 1 names no term.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $where The `where` input.
	 * @return WP_Term|null The term, or null when `where` names no term of an exposed taxonomy.
	 */
	private function get_requested_term( array $where ): ?WP_Term {
		$taxonomy_object = $this->get_exposed_taxonomy( $where['taxonomy'] ?? null );
		$term_id         = WP_Abilities_Utils::parse_filter_int( $where['id'] ?? null, 1 );
		if ( ! $taxonomy_object || null === $term_id ) {
			return null;
		}

		return $this->get_term_in_taxonomy( $term_id, $taxonomy_object->name );
	}

	/**
	 * Checks whether the current user may create terms in a taxonomy.
	 *
	 * Terms of a hierarchical taxonomy need the capability to edit terms; terms of a flat
	 * taxonomy, such as tags, the capability to assign them.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Taxonomy $taxonomy_object The taxonomy object.
	 * @return bool Whether the current user may create terms in the taxonomy.
	 */
	private function can_create_terms( WP_Taxonomy $taxonomy_object ): bool {
		return $this->current_user_can_for_taxonomy( $taxonomy_object, $taxonomy_object->hierarchical ? 'edit_terms' : 'assign_terms' );
	}

	/**
	 * Checks whether the current user has a capability of a taxonomy, such as `edit_terms`.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Taxonomy $taxonomy_object The taxonomy object.
	 * @param string      $capability      The key of the capability in the taxonomy's `cap` object.
	 * @return bool Whether the current user has the capability.
	 */
	private function current_user_can_for_taxonomy( WP_Taxonomy $taxonomy_object, string $capability ): bool {
		$cap = $taxonomy_object->cap->$capability ?? null;

		return is_string( $cap ) && current_user_can( $cap );
	}

	/**
	 * Checks whether the current user may delete a term.
	 *
	 * The default term of a taxonomy can never be deleted, and the `delete_term` capability is
	 * denied for it. For a default term, the capability to delete terms of the taxonomy is
	 * checked instead, so that a user who could delete other terms learns that the term is
	 * the default one. Any other term needs the `delete_term` capability on its ID.
	 *
	 * @since 7.3.0
	 *
	 * @param int         $term_id         The term ID.
	 * @param WP_Taxonomy $taxonomy_object The taxonomy of the term.
	 * @return bool Whether the current user may delete the term.
	 */
	private function can_delete_term( int $term_id, WP_Taxonomy $taxonomy_object ): bool {
		if ( $this->is_default_term( $term_id, $taxonomy_object ) ) {
			return $this->current_user_can_for_taxonomy( $taxonomy_object, 'delete_terms' );
		}

		return current_user_can( 'delete_term', $term_id );
	}

	/**
	 * Checks whether a term is the default term of its taxonomy, which wp_delete_term() refuses to delete.
	 *
	 * The default term is the term of the `default_category` option for categories, and the term
	 * of the `default_term_{$taxonomy}` option for a taxonomy registered with a default term. No
	 * other term is a default term.
	 *
	 * @since 7.3.0
	 *
	 * @param int         $term_id         The term ID.
	 * @param WP_Taxonomy $taxonomy_object The taxonomy of the term.
	 * @return bool Whether the term is the default term.
	 */
	private function is_default_term( int $term_id, WP_Taxonomy $taxonomy_object ): bool {
		if ( 'category' === $taxonomy_object->name && WP_Abilities_Utils::parse_filter_int( get_option( 'default_category' ), 1 ) === $term_id ) {
			return true;
		}

		return ! empty( $taxonomy_object->default_term ) && WP_Abilities_Utils::parse_filter_int( get_option( 'default_term_' . $taxonomy_object->name ), 1 ) === $term_id;
	}

	/**
	 * Executes the `core/terms-query` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input, as prepared by WP_Ability::execute().
	 * @return array<string, mixed>|WP_Error A page of terms, or a WP_Error on failure.
	 */
	private function execute_terms_query( array $input ) {
		$where           = WP_Abilities_Utils::get_input_object( $input, 'where' ) ?? array();
		$taxonomy_object = $this->get_exposed_taxonomy( $where['taxonomy'] ?? null );
		if ( ! $taxonomy_object ) {
			return $this->taxonomy_not_found_error( 'terms_taxonomy_not_found' );
		}

		$taxonomy = $taxonomy_object->name;

		// A flat taxonomy has no parents, so a parent filter on it is an error instead of being ignored.
		if ( array_key_exists( 'parent', $where ) && ! $taxonomy_object->hierarchical ) {
			return WP_Abilities_Utils::get_invalid_param_error(
				'terms_invalid_filter',
				'where[parent]',
				/* translators: %s: Taxonomy name. */
				sprintf( __( 'The "%s" taxonomy is not hierarchical. Leave out `parent`.' ), $taxonomy )
			);
		}

		/*
		 * The terms of a content item are listed whether or not they are used, so hiding empty
		 * terms cannot be combined with the content filter.
		 */
		$hide_empty = true === ( $where['hide_empty'] ?? false );
		if ( $hide_empty && isset( $where['content'] ) ) {
			return WP_Abilities_Utils::get_invalid_param_error(
				'terms_invalid_filter',
				'where[hide_empty]',
				/* translators: 1: Parameter name, 2: Parameter name. */
				sprintf( __( 'The %1$s filter cannot be combined with the %2$s filter.' ), 'hide_empty', 'content' )
			);
		}

		/*
		 * A content item that is missing, does not use the taxonomy, or cannot be read gives the
		 * same error, so the filter never tells whether a content item ID exists.
		 */
		$post = null;
		if ( isset( $where['content'] ) ) {
			$post = is_int( $where['content'] ) ? get_post( $where['content'] ) : null;

			// A content item of a type that is not exposed to abilities cannot be read through them, so it gives that error too.
			$exposed = $post instanceof WP_Post && ! empty( get_post_type_object( $post->post_type )->show_in_abilities );
			if (
				! $post instanceof WP_Post
				|| ! $exposed
				|| ! is_object_in_taxonomy( $post->post_type, $taxonomy )
				|| ! $this->can_read_post( $post )
			) {
				return WP_Abilities_Utils::get_invalid_param_error( 'terms_invalid_filter', 'where[content]', __( 'Invalid content item ID.' ) );
			}
		}

		$pagination = WP_Abilities_Utils::get_input_object( $input, 'pagination' ) ?? array();
		$page       = is_int( $pagination['page'] ?? null ) ? $pagination['page'] : 1;
		$lists      = isset( $where['ids'] ) || isset( $where['slugs'] );
		$per_page   = is_int( $pagination['per_page'] ?? null ) ? $pagination['per_page'] : ( $lists ? self::MAX_PER_PAGE : self::DEFAULT_PER_PAGE );

		/*
		 * No order is set, so terms are ordered by name, ascending, unless the taxonomy is
		 * registered with another order. Terms with equal names have no defined order.
		 */
		$args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => $hide_empty,
			'object_ids' => $post ? $post->ID : null,
		);
		if ( isset( $where['ids'] ) ) {
			$args['include'] = $where['ids'];
		}
		if ( isset( $where['slugs'] ) ) {
			/*
			 * Each slug is sanitized as a term slug is when the term is saved, and one that
			 * sanitizes to an empty string, such as `!!!`, names no term and is left out. A list
			 * that keeps no slug is an error, not an empty page.
			 */
			$slugs = is_array( $where['slugs'] ) ? array_filter( $where['slugs'], 'is_string' ) : array();
			$slugs = array_diff( array_map( 'sanitize_title', $slugs ), array( '' ) );
			if ( empty( $slugs ) ) {
				return WP_Abilities_Utils::get_invalid_param_error(
					'terms_invalid_filter',
					'where[slugs]',
					/* translators: %s: Parameter name. */
					sprintf( __( 'The %s filter must list one or more valid term slugs.' ), 'slugs' )
				);
			}
			$args['slug'] = array_values( array_unique( $slugs ) );
		}
		if ( isset( $where['parent'] ) ) {
			$args['parent'] = $where['parent'];
		}

		/*
		 * The query arguments a taxonomy is registered with apply to its terms, with or
		 * without the content filter, and to the count as well as the list. Paging and the kind
		 * of result are set afterwards, so the page is always the one requested and the query
		 * always returns the terms the items are built from.
		 */
		if ( is_array( $taxonomy_object->args ) ) {
			$args = array_merge( $args, $taxonomy_object->args );
		}

		$args['fields'] = 'all';
		$args['number'] = $per_page;
		$args['offset'] = ( $page - 1 ) * $per_page;

		/*
		 * A parent query is never limited in SQL, so it is marked hierarchical to be paged after
		 * the read. Every other query is limited in SQL, except the full list read below.
		 */
		$hierarchical_pass    = ! $post && $taxonomy_object->hierarchical && ! empty( $args['hide_empty'] );
		$args['hierarchical'] = $hierarchical_pass ? ( $args['hierarchical'] ?? true ) : isset( $args['parent'] );

		// The total counts every matching term, so no paging reaches the count, even from the taxonomy.
		$unpaged = array(
			'number' => 0,
			'offset' => 0,
		) + $args;

		/*
		 * The full list is read only when hiding the empty terms of a hierarchical taxonomy. Such a
		 * list keeps an empty term that has a descendant in use, and the count of terms leaves it
		 * out. Core already reads every matching term to build such a list and pages it afterwards,
		 * so here the list is read once without paging, counted, and paged, and every listed term
		 * is on a counted page.
		 */
		if ( $hierarchical_pass ) {
			$listed = get_terms( $unpaged );
			$listed = is_array( $listed ) ? array_values( $listed ) : array();
			$total  = count( $listed );

			// A page beyond the last one has no terms, and its offset may be too large for an integer.
			$terms = $args['offset'] < $total ? array_slice( $listed, $args['offset'], $per_page ) : array();
		} else {
			$terms = get_terms( $args );
			$total = wp_count_terms( $unpaged );
			$total = is_numeric( $total ) ? (int) $total : 0;
		}

		$fields = $this->normalize_fields( $input );
		$items  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			/*
			 * The items list only terms of the requested taxonomy, so anything else, such as a term
			 * of another taxonomy that a query filter adds, is left out.
			 */
			if ( ! $term instanceof WP_Term || $taxonomy !== $term->taxonomy ) {
				continue;
			}
			$items[] = $this->format_term( $term, $fields );
		}

		$total_pages = (int) ceil( $total / $per_page );

		/*
		 * A page past the last one does not exist, so it is reported as not found instead of
		 * returning a bare empty list. A page that holds terms is always returned, and a request
		 * that matches no term returns zero totals and no error.
		 */
		if ( empty( $items ) && $total > 0 && $page > $total_pages ) {
			return new WP_Error(
				'terms_invalid_page_number',
				__( 'The page number requested is larger than the number of pages available.' ),
				array( 'status' => 404 )
			);
		}

		return array(
			'items'      => $items,
			'pagination' => array(
				'total'       => $total,
				'total_pages' => $total_pages,
			),
		);
	}

	/**
	 * Executes the `core/term-create` ability.
	 *
	 * The taxonomy is checked first, then every attribute rule, and only then is the term
	 * saved, so a rejected call writes nothing. The capability is checked by
	 * {@see self::check_create_permission()}.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input, as prepared by WP_Ability::execute().
	 * @return array<string, mixed>|WP_Error The created term, or a WP_Error on failure.
	 */
	private function execute_term_create( array $input ) {
		$data            = WP_Abilities_Utils::get_input_object( $input, 'data' ) ?? array();
		$taxonomy_object = $this->get_exposed_taxonomy( $data['taxonomy'] ?? null );
		if ( ! $taxonomy_object ) {
			return $this->taxonomy_not_found_error( 'term_taxonomy_not_found' );
		}

		$error = $this->check_attributes( $data, $taxonomy_object, null );
		if ( $error ) {
			return $error;
		}

		$args = $this->get_save_args( $data );
		$name = $args['name'] ?? '';
		unset( $args['name'] );

		$result = wp_insert_term( $name, $taxonomy_object->name, $args );

		return $this->prepare_save_result( $result, $taxonomy_object->name, $this->normalize_fields( $input ) );
	}

	/**
	 * Executes the `core/term-update` ability.
	 *
	 * The term is looked up first, then every attribute rule is checked, and only then is
	 * the term saved, so a rejected call writes nothing. The capability is checked by
	 * {@see self::check_term_permission()}.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input, as prepared by WP_Ability::execute().
	 * @return array<string, mixed>|WP_Error The updated term, or a WP_Error on failure.
	 */
	private function execute_term_update( array $input ) {
		$term            = $this->get_requested_term( WP_Abilities_Utils::get_input_object( $input, 'where' ) ?? array() );
		$taxonomy_object = $term ? get_taxonomy( $term->taxonomy ) : false;
		if ( ! $term || ! $taxonomy_object ) {
			return $this->term_not_found_error();
		}

		$term_id = $term->term_id;

		$data  = WP_Abilities_Utils::get_input_object( $input, 'data' ) ?? array();
		$error = $this->check_attributes( $data, $taxonomy_object, $term_id );
		if ( $error ) {
			return $error;
		}

		$result = wp_update_term( $term_id, $taxonomy_object->name, $this->get_save_args( $data ) );

		return $this->prepare_save_result( $result, $taxonomy_object->name, $this->normalize_fields( $input ) );
	}

	/**
	 * Executes the `core/term-delete` ability.
	 *
	 * The term is looked up first, and the outcome is confirmed against the stored term
	 * afterwards. The capability is checked by {@see self::check_term_permission()}.
	 *
	 * `permanent` has to be true, since terms have no Trash and the delete cannot be undone.
	 * False is refused.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input, as prepared by WP_Ability::execute().
	 * @return array<string, string>|WP_Error The outcome, or a WP_Error on failure.
	 */
	private function execute_term_delete( array $input ) {
		$term            = $this->get_requested_term( WP_Abilities_Utils::get_input_object( $input, 'where' ) ?? array() );
		$taxonomy_object = $term ? get_taxonomy( $term->taxonomy ) : false;
		if ( ! $term || ! $taxonomy_object || '' === $term->taxonomy ) {
			return $this->term_not_found_error();
		}

		$term_id = $term->term_id;

		// The caller states that the delete is final, as terms cannot be trashed.
		if ( empty( $input['permanent'] ) ) {
			return new WP_Error(
				'term_trash_not_supported',
				__( 'Terms do not support trashing. Set `permanent` to true to delete the term.' ),
				array( 'status' => 501 )
			);
		}

		if ( $this->is_default_term( $term_id, $taxonomy_object ) ) {
			return new WP_Error(
				'term_is_default',
				'category' === $term->taxonomy
					? __( 'The default category cannot be deleted.' )
					: __( 'The default term cannot be deleted.' ),
				array( 'status' => 400 )
			);
		}

		wp_delete_term( $term_id, $term->taxonomy );

		// The return value of the delete is not trusted: the term is looked up again.
		if ( $this->get_term_in_taxonomy( $term_id, $term->taxonomy ) ) {
			return new WP_Error(
				'term_delete_failed',
				__( 'The term could not be deleted.' ),
				array( 'status' => 500 )
			);
		}

		return array( 'outcome' => 'deleted' );
	}

	/**
	 * Checks the `data` attributes of a create or update call.
	 *
	 * The first rule that fails is returned and nothing is written.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $data            The `data` input.
	 * @param WP_Taxonomy  $taxonomy_object The taxonomy of the term being written.
	 * @param int|null     $term_id         The ID of the term on update, or null on create.
	 * @return WP_Error|null The error for the first attribute that cannot be applied, or null.
	 */
	private function check_attributes( array $data, WP_Taxonomy $taxonomy_object, ?int $term_id ): ?WP_Error {
		/*
		 * A name that is longer than 200 characters once sanitized is an error, because the save
		 * would fail on the name, and on update it would still store the other attributes.
		 */
		if ( isset( $data['name'] ) && is_string( $data['name'] ) ) {
			$name = sanitize_term_field( 'name', wp_slash( $data['name'] ), $term_id ?? 0, $taxonomy_object->name, 'db' );
			if ( is_string( $name ) && mb_strlen( stripslashes( $name ) ) > 200 ) {
				return WP_Abilities_Utils::get_invalid_param_error( 'term_invalid_attribute', 'data[name]', __( 'Term name may not be longer than 200 characters.' ) );
			}
		}

		if ( array_key_exists( 'parent', $data ) ) {
			if ( ! $taxonomy_object->hierarchical ) {
				return WP_Abilities_Utils::get_invalid_param_error( 'term_invalid_attribute', 'data[parent]', __( 'Cannot set parent term, taxonomy is not hierarchical.' ) );
			}

			// Every failure gives the same error, so it never tells whether a term ID exists.
			$parent_id = absint( $data['parent'] );
			if ( 0 !== $parent_id && ! $this->get_term_in_taxonomy( $parent_id, $taxonomy_object->name ) ) {
				return WP_Abilities_Utils::get_invalid_param_error( 'term_invalid_attribute', 'data[parent]', __( 'Parent term does not exist.' ) );
			}

			/*
			 * A parent that would make a loop is an error, because the save would store no parent
			 * instead, or change the parents of other terms to break the loop.
			 */
			if (
				null !== $term_id && $parent_id > 0
				&& ( $term_id === $parent_id || wp_find_hierarchy_loop( 'wp_get_term_taxonomy_parent_id', $term_id, $parent_id, array( $taxonomy_object->name ) ) )
			) {
				return WP_Abilities_Utils::get_invalid_param_error( 'term_invalid_attribute', 'data[parent]', __( 'The parent term cannot be the term itself or one of its descendants.' ) );
			}
		}

		/*
		 * A slug that sanitizes to nothing or to "0" is an error, because the save would read it
		 * as no slug and generate one from the name instead.
		 */
		if ( array_key_exists( 'slug', $data ) && ( ! is_string( $data['slug'] ) || empty( sanitize_title( $data['slug'] ) ) ) ) {
			return WP_Abilities_Utils::get_invalid_param_error( 'term_invalid_attribute', 'data[slug]', __( 'The slug must contain characters that are valid in a slug.' ) );
		}

		return null;
	}

	/**
	 * Builds the slashed arguments of a term save from the `data` input.
	 *
	 * Only text attributes that are strings are passed. The parent has already passed
	 * check_attributes(), so it parses as a non-negative integer.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $data The `data` input.
	 * @return array{name?: string, slug?: string, description?: string, parent?: non-negative-int} The slashed save arguments.
	 */
	private function get_save_args( array $data ): array {
		$args = array();
		foreach ( array( 'name', 'slug', 'description' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$args[ $key ] = wp_slash( $data[ $key ] );
			}
		}
		if ( array_key_exists( 'parent', $data ) ) {
			$args['parent'] = absint( $data['parent'] );
		}

		return $args;
	}

	/**
	 * Turns the result of a term save into the ability output.
	 *
	 * @since 7.3.0
	 *
	 * @param array{term_id: int, term_taxonomy_id: int|string}|WP_Error $result   The result of wp_insert_term() or wp_update_term().
	 * @param string                                                     $taxonomy The taxonomy name.
	 * @param list<string>                                               $fields   The requested fields.
	 * @return array<string, mixed>|WP_Error The saved term, or a WP_Error on failure.
	 */
	private function prepare_save_result( $result, string $taxonomy, array $fields ) {
		if ( is_wp_error( $result ) ) {
			return $this->prepare_save_error( $result );
		}

		// The save may give the term a new ID, so the term is read back with the returned one.
		$term = $this->get_term_in_taxonomy( $result['term_id'], $taxonomy );
		if ( ! $term ) {
			return $this->term_not_found_error();
		}

		return $this->format_term( $term, $fields );
	}

	/**
	 * Builds the ability error for an error returned by a term save.
	 *
	 * A save error of the sent `data`, such as an empty name or a slug that another term has,
	 * is returned as the invalid attribute error with the message of the save error. Any other
	 * error keeps its code and message. For an existing term or a database error, its data
	 * only says what the caller needs: the status, and for an existing term the `data[name]`
	 * param, as the name is in use, and the ID of the term that matched. In a hierarchical
	 * taxonomy, that can be a sibling whose slug matched the sent `slug`, under another name.
	 * Nothing else of a database error is passed on. Any other error, such as one a filter
	 * returns, is the save error itself with the status added, so its own data is kept.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Error $error The error returned by wp_insert_term() or wp_update_term().
	 * @return WP_Error The ability error.
	 */
	private function prepare_save_error( WP_Error $error ): WP_Error {
		$code    = $error->get_error_code();
		$message = $error->get_error_message( $code );
		$params  = array(
			'empty_term_name'     => 'data[name]',
			'invalid_term_name'   => 'data[name]',
			'duplicate_term_slug' => 'data[slug]',
		);

		if ( isset( $params[ $code ] ) ) {
			return WP_Abilities_Utils::get_invalid_param_error( 'term_invalid_attribute', $params[ $code ], $message );
		}

		switch ( $code ) {
			case 'term_exists':
				$data = array(
					'status'  => 400,
					'term_id' => absint( $error->get_error_data( $code ) ),
					'params'  => array( 'data[name]' => $message ),
				);
				break;
			case 'db_insert_error':
			case 'db_update_error':
				$data = array( 'status' => 500 );
				break;
			default:
				$error->add_data( array( 'status' => 400 ) );

				return $error;
		}

		return new WP_Error( $code, $message, $data );
	}

	/**
	 * Returns the requested fields, or the default fields when none are given.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input.
	 * @return list<string> The requested fields.
	 */
	private function normalize_fields( array $input ): array {
		$fields = $input['fields'] ?? array();
		$fields = is_array( $fields ) ? array_values( array_filter( $fields, 'is_string' ) ) : array();

		return empty( $fields ) ? self::DEFAULT_FIELDS : $fields;
	}

	/**
	 * Formats a term into the ability output shape.
	 *
	 * Shared by all term abilities. The `id` is always included, whether or not it was
	 * requested, and the other fields follow in a fixed order. `parent` is only returned
	 * for hierarchical taxonomies.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Term      $term   The term.
	 * @param list<string> $fields The requested fields.
	 * @return array<string, mixed> The formatted term.
	 */
	private function format_term( WP_Term $term, array $fields ): array {
		$values = array(
			'id'          => (int) $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => (int) $term->parent,
			'count'       => (int) $term->count,
		);
		if ( ! is_taxonomy_hierarchical( $term->taxonomy ) ) {
			unset( $values['parent'] );
		}

		$data = array_intersect_key( $values, array_flip( array_merge( array( 'id' ), $fields ) ) );
		if ( in_array( 'link', $fields, true ) ) {
			$link         = get_term_link( $term );
			$data['link'] = is_string( $link ) ? $link : '';
		}

		return $data;
	}

	/**
	 * Returns the term field definitions, keyed by field name in output order.
	 *
	 * The output schema uses the definitions directly, and the `fields` input lists their names.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, array<string, mixed>> Term field definitions.
	 */
	private function get_term_properties(): array {
		return array(
			'id'          => array(
				'type'        => 'integer',
				'description' => __( 'The term ID.' ),
			),
			'taxonomy'    => array(
				'type'        => 'string',
				'description' => __( 'The taxonomy of the term.' ),
			),
			'name'        => array(
				'type'        => 'string',
				'description' => __( 'The term name, as stored. A name is plain text: when a term is saved, HTML tags are removed from its name and special characters are encoded as HTML entities, so `Q&A` is returned as `Q&amp;A`.' ),
			),
			'slug'        => array(
				'type'        => 'string',
				'description' => __( 'The term slug.' ),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'The term description, as stored.' ),
			),
			'parent'      => array(
				'type'        => 'integer',
				'description' => __( 'The parent term ID, or 0 for a top-level term. Present for hierarchical taxonomies.' ),
			),
			'count'       => array(
				'type'        => 'integer',
				'description' => __( 'The number of published content items the term is assigned to, or of other objects for a taxonomy that counts its terms another way.' ),
			),
			'link'        => array(
				'type'        => 'string',
				'format'      => 'uri',
				'description' => __( 'The URL of the term archive.' ),
			),
		);
	}

	/**
	 * Builds the schema of the `fields` input, shared by all term abilities that return terms.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The `fields` JSON Schema.
	 */
	private function get_fields_input_schema(): array {
		return WP_Abilities_Utils::get_fields_input_schema(
			$this->get_term_properties(),
			self::DEFAULT_FIELDS,
			/* translators: %s: Comma-separated list of field names. */
			__( 'Limit each returned term to these fields. The `id` is always included. If omitted or empty, the default fields are returned: %s. `parent` is left out for terms of a taxonomy that is not hierarchical.' )
		);
	}

	/**
	 * Builds the input schema for the `core/terms-query` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_terms_query_input_schema( array $taxonomies ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'where' ),
			'properties'           => array(
				'where'      => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'taxonomy' ),
					'properties'           => array(
						'taxonomy'   => array(
							'type'        => 'string',
							'enum'        => $taxonomies,
							'description' => __( 'Taxonomy to query for terms.' ),
						),
						'ids'        => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Limit the query to these term IDs. The order of the IDs does not affect the order of the results. If `pagination.per_page` is omitted, every matching term is returned on the first page.' ),
						),
						'slugs'      => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'description' => __( 'Limit the query to terms with these slugs. Each slug is sanitized as a term slug is, so `Hello-World` matches `hello-world`. The order of the slugs does not affect the order of the results. If `pagination.per_page` is omitted, every matching term is returned on the first page.' ),
						),
						'parent'     => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Filter by parent term ID. Only supported for hierarchical taxonomies. Use 0 for top-level terms.' ),
						),
						'content'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Limit the query to the terms assigned to the content item with this ID. The item must be readable, and its type must be one that `core/content-query` supports and that uses the taxonomy.' ),
						),
						'hide_empty' => array(
							'type'        => 'boolean',
							'description' => __( 'Whether to leave out terms whose `count` is 0, that is, terms not assigned to any published content item. On a hierarchical taxonomy, an empty term with a descendant in use is still listed. Defaults to false. Cannot be combined with `content`.' ),
						),
					),
					'description'          => __( 'Selects the terms to return: the terms of a `taxonomy`, filtered by any of `ids`, `slugs`, `parent`, `content`, and `hide_empty`. A term must match every given filter.' ),
				),
				'fields'     => $this->get_fields_input_schema(),
				'pagination' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'page'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Page of results to return. Defaults to 1. Requesting a page beyond the last one is an error, unless no term matches the query: then any page returns empty `items` and zero totals. Check `pagination.total_pages` in the result before requesting later pages.' ),
						),
						'per_page' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_PER_PAGE,
							'description' => sprintf(
								/* translators: 1: Default number of terms per page, 2: Maximum number of terms per page. */
								__( 'Maximum number of terms to return per page. Defaults to %1$d, or to %2$d when `where.ids` or `where.slugs` is given.' ),
								self::DEFAULT_PER_PAGE,
								self::MAX_PER_PAGE
							),
						),
					),
					'description'          => __( 'Selects the page of results to return.' ),
				),
			),
		);
	}

	/**
	 * Returns the `data` attributes shared by the create and update input schemas.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The attribute schemas, keyed by attribute name.
	 */
	private function get_term_write_properties(): array {
		return array(
			'name'        => array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 200,
				'description' => __( 'The term name, as plain text. When it is saved, HTML tags are removed and special characters are encoded as HTML entities, so `Q&A <b>tips</b>` is stored and returned as `Q&amp;A tips`.' ),
			),
			'slug'        => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => __( 'The term slug. It is sanitized as a term slug is, and made unique in the taxonomy on create and when the parent changes.' ),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'The term description.' ),
			),
			'parent'      => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => __( 'The parent term ID: a term of the same taxonomy, or 0 for a top-level term. Only supported for hierarchical taxonomies.' ),
			),
		);
	}

	/**
	 * Builds the `where` schema that names one term, shared by the update and delete abilities.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies  Exposed taxonomy names.
	 * @param string       $description The description of `where`.
	 * @return array<string, mixed> The `where` JSON Schema.
	 */
	private function get_where_term_schema( array $taxonomies, string $description ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'taxonomy', 'id' ),
			'properties'           => array(
				'taxonomy' => array(
					'type'        => 'string',
					'enum'        => $taxonomies,
					'description' => __( 'The taxonomy of the term.' ),
				),
				'id'       => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'The term ID.' ),
				),
			),
			'description'          => $description,
		);
	}

	/**
	 * Builds the input schema for the `core/term-create` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_term_create_input_schema( array $taxonomies ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'data' ),
			'properties'           => array(
				'data'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'taxonomy', 'name' ),
					'properties'           => array_merge(
						array(
							'taxonomy' => array(
								'type'        => 'string',
								'enum'        => $taxonomies,
								'description' => __( 'The taxonomy of the term to create.' ),
							),
						),
						$this->get_term_write_properties()
					),
					'description'          => __( 'The term to create.' ),
				),
				'fields' => $this->get_fields_input_schema(),
			),
		);
	}

	/**
	 * Builds the input schema for the `core/term-update` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_term_update_input_schema( array $taxonomies ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'where', 'data' ),
			'properties'           => array(
				'where'  => $this->get_where_term_schema( $taxonomies, __( 'Selects the term to update, by its taxonomy and ID.' ) ),
				'data'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'minProperties'        => 1,
					'properties'           => $this->get_term_write_properties(),
					'description'          => __( 'The attributes to change. Attributes that are left out keep their stored values.' ),
				),
				'fields' => $this->get_fields_input_schema(),
			),
		);
	}

	/**
	 * Builds the input schema for the `core/term-delete` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param list<string> $taxonomies Exposed taxonomy names.
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_term_delete_input_schema( array $taxonomies ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'where', 'permanent' ),
			'properties'           => array(
				'where'     => $this->get_where_term_schema( $taxonomies, __( 'Selects the term to delete, by its taxonomy and ID.' ) ),
				'permanent' => array(
					'type'        => 'boolean',
					'description' => __( 'Whether the term is deleted permanently. Must be true, since terms have no Trash and the delete cannot be undone.' ),
				),
			),
		);
	}

	/**
	 * Builds the output schema of a single term, shared by all term abilities.
	 *
	 * Only `id` is required, because it is always returned. The other fields are optional
	 * because the `fields` input lets the caller request any subset.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The term JSON Schema.
	 */
	private function get_term_output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => $this->get_term_properties(),
		);
	}

	/**
	 * Builds the output schema for the `core/terms-query` ability.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The output JSON Schema.
	 */
	private function get_terms_query_output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'items', 'pagination' ),
			'properties'           => array(
				'items'      => array(
					'type'        => 'array',
					'description' => __( 'The terms on the requested page, ordered by name unless the taxonomy is registered with another order.' ),
					'items'       => $this->get_term_output_schema(),
				),
				'pagination' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'total', 'total_pages' ),
					'properties'           => array(
						'total'       => array(
							'type'        => 'integer',
							'description' => __( 'Total number of terms matching the query, across all pages.' ),
						),
						'total_pages' => array(
							'type'        => 'integer',
							'description' => __( 'Total number of result pages.' ),
						),
					),
					'description'          => __( 'The totals of the request, across all pages.' ),
				),
			),
		);
	}

	/**
	 * Builds the output schema for the `core/term-delete` ability.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The output JSON Schema.
	 */
	private function get_term_delete_output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'outcome' ),
			'properties'           => array(
				'outcome' => array(
					'type'        => 'string',
					'enum'        => array( 'deleted' ),
					'description' => __( 'What happened to the term: `deleted` when it was deleted permanently.' ),
				),
			),
		);
	}

	/**
	 * Builds the error for a taxonomy that is not exposed to abilities.
	 *
	 * @since 7.3.0
	 *
	 * @param string $code The error code, with the prefix of the ability: `terms_taxonomy_not_found`
	 *                     for `core/terms-query`, or `term_taxonomy_not_found` for `core/term-create`.
	 * @return WP_Error The taxonomy not found error.
	 */
	private function taxonomy_not_found_error( string $code ): WP_Error {
		return new WP_Error(
			$code,
			__( 'The requested taxonomy was not found.' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Builds the error for a term that cannot be found.
	 *
	 * Returned alike for a missing term, a term of another taxonomy, and a taxonomy that is
	 * not exposed to abilities, so it never tells which one applies.
	 *
	 * @since 7.3.0
	 *
	 * @return WP_Error The term not found error.
	 */
	private function term_not_found_error(): WP_Error {
		return new WP_Error(
			'term_not_found',
			__( 'The requested term was not found.' ),
			array( 'status' => 404 )
		);
	}
}
