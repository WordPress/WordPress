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
 * `show_in_abilities`.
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
		$where = $this->get_raw_member( $input, 'where' );

		return null !== $where && null !== $this->get_exposed_taxonomy( $where['taxonomy'] ?? null );
	}

	/**
	 * Reads an object member of the raw input, such as `where` or `pagination`.
	 *
	 * Accepts what schema validation reads as an object, such as an array or a `stdClass`.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed  $input The raw ability input.
	 * @param string $key   The member name.
	 * @return array<mixed>|null The member as an array, or null when it is missing or not an object.
	 */
	private function get_raw_member( $input, string $key ): ?array {
		$input = rest_sanitize_object( $input );

		return isset( $input[ $key ] ) && rest_is_object( $input[ $key ] ) ? rest_sanitize_object( $input[ $key ] ) : null;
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
	 * Executes the `core/terms-query` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input, as prepared by WP_Ability::execute().
	 * @return array<string, mixed>|WP_Error A page of terms, or a WP_Error on failure.
	 */
	private function execute_terms_query( array $input ) {
		$where           = $this->get_raw_member( $input, 'where' ) ?? array();
		$taxonomy_object = $this->get_exposed_taxonomy( $where['taxonomy'] ?? null );
		if ( ! $taxonomy_object ) {
			return $this->taxonomy_not_found_error();
		}

		$taxonomy = $taxonomy_object->name;

		// A flat taxonomy has no parents, so a parent filter on it is an error instead of being ignored.
		if ( array_key_exists( 'parent', $where ) && ! $taxonomy_object->hierarchical ) {
			return $this->invalid_filter_error(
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
			return $this->invalid_filter_error(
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
				return $this->invalid_filter_error( 'where[content]', __( 'Invalid content item ID.' ) );
			}
		}

		$pagination = $this->get_raw_member( $input, 'pagination' ) ?? array();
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
				return $this->invalid_filter_error(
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
	 * The `id` is always included, whether or not it was requested, and the other fields
	 * follow in a fixed order. `parent` is only returned for hierarchical taxonomies.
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
	 * Builds the schema of the `fields` input.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The `fields` JSON Schema.
	 */
	private function get_fields_input_schema(): array {
		return array(
			'type'        => 'array',
			'uniqueItems' => true,
			'items'       => array(
				'type' => 'string',
				'enum' => WP_Abilities_Utils::get_field_paths( $this->get_term_properties() ),
			),
			'description' => sprintf(
				/* translators: %s: Comma-separated list of field names. */
				__( 'Limit each returned term to these fields. The `id` is always included. If omitted or empty, the default fields are returned: %s. `parent` is left out for terms of a taxonomy that is not hierarchical.' ),
				'`' . implode( '`, `', self::DEFAULT_FIELDS ) . '`'
			),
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
	 * Builds the output schema of a single term.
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
	 * Builds the error for a taxonomy that is not exposed to abilities.
	 *
	 * @since 7.3.0
	 *
	 * @return WP_Error The taxonomy not found error.
	 */
	private function taxonomy_not_found_error(): WP_Error {
		return new WP_Error(
			'terms_taxonomy_not_found',
			__( 'The requested taxonomy was not found.' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Builds the error for a filter that cannot be honored.
	 *
	 * The error data maps the filter's input path to the message under `params`, so callers
	 * can tell which filter failed without parsing the translated message.
	 *
	 * @since 7.3.0
	 *
	 * @param string $param   The filter's input path, such as `where[parent]`.
	 * @param string $message The error message.
	 * @return WP_Error The invalid filter error.
	 */
	private function invalid_filter_error( string $param, string $message ): WP_Error {
		return new WP_Error(
			'terms_invalid_filter',
			$message,
			array(
				'status' => 400,
				'params' => array( $param => $message ),
			)
		);
	}
}
