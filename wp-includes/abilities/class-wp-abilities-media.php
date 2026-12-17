<?php
/**
 * Abilities API: WP_Abilities_Media class.
 *
 * @package WordPress
 * @subpackage Abilities API
 * @since 7.3.0
 */

declare( strict_types = 1 );

/**
 * Core class used to register the media abilities.
 *
 * Registers the read-only `core/media-query` ability, which queries the media attachments
 * the current user can read. It requires a logged-in user and the `attachment` post type to
 * have `show_in_abilities` on.
 *
 * Only register() is public. The ability callbacks are closures that call private
 * methods, so callers go through the Abilities API, such as
 * `wp_get_ability( 'core/media-query' )->execute()`, which validates the input and
 * checks permissions before running them.
 *
 * @since 7.3.0
 *
 * @access private
 */
final class WP_Abilities_Media {

	/**
	 * The ability category used for media abilities.
	 *
	 * @since 7.3.0
	 * @var string
	 */
	private const CATEGORY = 'content';

	/**
	 * Default number of attachments returned per page, unless `where` lists them by ID or slug.
	 *
	 * @since 7.3.0
	 * @var int
	 */
	private const DEFAULT_PER_PAGE = 10;

	/**
	 * Maximum number of attachments returned per page.
	 *
	 * @since 7.3.0
	 * @var int
	 */
	private const MAX_PER_PAGE = 100;

	/**
	 * The statuses an attachment query can filter by.
	 *
	 * @since 7.3.0
	 * @var list<string>
	 */
	private const STATUSES = array( 'inherit', 'private', 'trash' );

	/**
	 * The media type groups the `media_type` filter accepts.
	 *
	 * @since 7.3.0
	 * @var list<string>
	 */
	private const MEDIA_TYPES = array( 'application', 'audio', 'image', 'text', 'video' );

	/**
	 * Default field paths returned when the caller does not request a field subset.
	 *
	 * @since 7.3.0
	 * @var list<string>
	 */
	private const DEFAULT_FIELDS = array( 'id', 'status', 'date', 'slug', 'title.rendered', 'media_type', 'mime_type', 'source_url' );

	/**
	 * Globals that rendering a post changes: the global post and the globals that
	 * setup_postdata() populates.
	 *
	 * @since 7.3.0
	 * @var list<string>
	 */
	private const LOOP_GLOBALS = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );

	/**
	 * Whether each author seen in the current call has posts the current user may read.
	 *
	 * @since 7.3.0
	 * @var array<int, bool>
	 */
	private $visible_authors = array();

	/**
	 * Registers all media abilities.
	 *
	 * Must run on the `wp_abilities_api_init` hook.
	 *
	 * @since 7.3.0
	 */
	public function register(): void {
		/*
		 * The attachment post type must have `show_in_abilities` on before the abilities are
		 * registered. Without it, no media ability is registered.
		 */
		if ( empty( get_post_type_object( 'attachment' )->show_in_abilities ) ) {
			return;
		}

		$item_schema   = $this->get_item_schema();
		$fields_schema = $this->get_fields_input_schema( $item_schema['properties'] );

		wp_register_ability(
			'core/media-query',
			array(
				'label'               => __( 'Query Media' ),
				'description'         => __( 'Retrieves a paginated list of the media attachments the current user can read, filtered by any of IDs, slugs, status, media type, MIME type, the content item they are attached to, and author. Requires an authenticated user. Filters are exact-match only; the ability does not perform full-text search.' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_query_input_schema( $fields_schema ),
				'output_schema'       => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'items', 'pagination' ),
					'properties'           => array(
						'items'      => array(
							'type'        => 'array',
							'items'       => $item_schema,
							'description' => __( 'The readable attachments on the requested page, newest first. Can be empty even when `pagination.total` is not zero, because the totals can count matching attachments the current user cannot read. Read every page up to `pagination.total_pages` instead of stopping at an empty page.' ),
						),
						'pagination' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'total', 'total_pages' ),
							'properties'           => array(
								'total'       => array(
									'type'        => 'integer',
									'description' => __( 'Total number of attachments matching the underlying query, across all pages. May exceed the number of returned attachments when row-level permission checks withhold some of them.' ),
								),
								'total_pages' => array(
									'type'        => 'integer',
									'description' => __( 'Total number of query result pages available for the underlying query. May include pages whose rows are withheld by row-level permission checks.' ),
								),
							),
							'description'          => __( 'The totals of the query, across all pages.' ),
						),
					),
				),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_media_query( rest_sanitize_object( $input ) );
				},
				'permission_callback' => function ( $input = array() ): bool {
					return $this->can_use_media() && $this->can_query_statuses( $input );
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
	 * Checks the conditions every media ability shares: a logged-in user, and the
	 * `attachment` post type with `show_in_abilities` on.
	 *
	 * @since 7.3.0
	 *
	 * @return bool Whether the media abilities may be used.
	 */
	private function can_use_media(): bool {
		$post_type_object = get_post_type_object( 'attachment' );

		// Intentionally strict: every media ability requires a logged-in user.
		return is_user_logged_in() && $post_type_object instanceof WP_Post_Type && $post_type_object->show_in_abilities;
	}

	/**
	 * Checks the capabilities that the `where.status` values of a query need.
	 *
	 * `inherit` needs none, `private` the capability to read private posts or to edit posts,
	 * and `trash` the capability to edit posts. The input is read defensively, as a direct
	 * call to WP_Ability::check_permissions() does not prepare it.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $input The ability input.
	 * @return bool True if the user may query the requested statuses, false otherwise.
	 */
	private function can_query_statuses( $input ): bool {
		$where = rest_sanitize_object( rest_sanitize_object( $input )['where'] ?? null );

		return array_all(
			(array) ( $where['status'] ?? array() ),
			fn( $status ): bool => 'inherit' === $status
				|| ( 'private' === $status && $this->current_user_can_for_attachments( 'read_private_posts' ) )
				|| $this->current_user_can_for_attachments( 'edit_posts' )
		);
	}

	/**
	 * Executes the `core/media-query` ability.
	 *
	 * The capabilities that the `status` values need are checked by the permission callback.
	 * Every attachment the query returns passes the row check of
	 * {@see self::is_readable_media()} before it is listed.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input, as prepared by WP_Ability::execute().
	 * @return array<string, mixed>|WP_Error A page of attachments, or a WP_Error on failure.
	 */
	private function execute_media_query( array $input ) {
		// The author visibility memo is per call; see get_visible_author().
		$this->visible_authors = array();

		$where = rest_sanitize_object( $input['where'] ?? null );

		if ( isset( $where['status'] ) ) {
			$statuses = $where['status'];
		} elseif ( array_key_exists( 'ids', $where ) || array_key_exists( 'slugs', $where ) ) {
			/*
			 * A query that names its attachments also covers the private ones. The `readable`
			 * permission below limits them to those the current user can read, such as their
			 * own, so `private` needs no capability here.
			 */
			$statuses = array( 'inherit', 'private' );
		} else {
			$statuses = array( 'inherit' );
		}

		/*
		 * Intentionally strict: the count leaves out the private attachments of other users
		 * unless the current user can read private posts, so the totals never count them.
		 * The totals can still count attachments that the row check below leaves out, such
		 * as the trashed attachments of other users, or attachments of a parent the current
		 * user cannot read.
		 */
		$query_args = array(
			'post_type'           => 'attachment',
			'post_status'         => $statuses,
			'perm'                => 'readable',
			'orderby'             => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'ignore_sticky_posts' => true,
		);

		if ( array_key_exists( 'ids', $where ) ) {
			$query_args['post__in'] = $where['ids'];
		}

		if ( array_key_exists( 'slugs', $where ) ) {
			$slugs = array_values( array_unique( array_filter( array_map( 'sanitize_title', $this->get_string_list( $where, 'slugs' ) ), static fn( $slug ): bool => '' !== $slug ) ) );
			if ( empty( $slugs ) ) {
				return $this->invalid_param_error( 'media_invalid_filter', 'where[slugs]', __( 'The slugs filter must list one or more attachment slugs.' ) );
			}
			$query_args['post_name__in'] = $slugs;
		}

		/*
		 * A MIME type is a full type without wildcards, so it is matched exactly. A media
		 * type, such as `image`, matches every type of that group. An attachment must match
		 * both filters, so with both only the MIME types of the given media types are kept,
		 * and when none is left, nothing matches.
		 */
		$mime_types = $this->get_string_list( $where, isset( $where['mime_type'] ) ? 'mime_type' : 'media_type' );
		if ( isset( $where['media_type'], $where['mime_type'] ) ) {
			$media_types = $this->get_string_list( $where, 'media_type' );
			$mime_types  = array_filter(
				$mime_types,
				static fn( string $mime_type ): bool => in_array( strtolower( explode( '/', $mime_type, 2 )[0] ), $media_types, true )
			);

			if ( empty( $mime_types ) ) {
				return $this->prepare_query_output( array(), 0, 0 );
			}
		}
		if ( ! empty( $mime_types ) ) {
			$query_args['post_mime_type'] = array_values( array_unique( $mime_types ) );
		}

		// The content item the attachments are attached to is never looked up.
		$attached_to = rest_sanitize_object( $where['attached_to'] ?? null );
		if ( isset( $attached_to['id'] ) ) {
			$query_args['post_parent'] = $attached_to['id'];
		}

		/*
		 * Null, int, or false: no author filter, the user ID to query, or a filter that names
		 * no user, which matches nothing. An `id` is never looked up: it matches the stored
		 * author ID.
		 */
		$author    = rest_sanitize_object( $where['author'] ?? null );
		$author_id = $author['id'] ?? null;

		/*
		 * A slug that names no user, or a user the current user may not see, or another
		 * user than `id`, matches nothing. The visibility rule is the one the `author`
		 * field follows, so the filter cannot confirm a slug the field withholds.
		 */
		if ( isset( $author['slug'] ) ) {
			$user      = get_user_by( 'slug', $this->get_string( $author, 'slug' ) );
			$user      = $user ? $this->get_visible_author( $user->ID ) : null;
			$author_id = ! $user || ( null !== $author_id && $user->ID !== $author_id ) ? false : $user->ID;
		}

		if ( false === $author_id ) {
			return $this->prepare_query_output( array(), 0, 0 );
		}
		if ( null !== $author_id ) {
			$query_args['author'] = $author_id;
		}

		// The schema already bounds `page` and `per_page`; the fallbacks below only matter when input validation is skipped.
		$pagination       = rest_sanitize_object( $input['pagination'] ?? null );
		$lists_items      = isset( $query_args['post__in'] ) || isset( $query_args['post_name__in'] );
		$default_per_page = $lists_items ? self::MAX_PER_PAGE : self::DEFAULT_PER_PAGE;
		$page             = $pagination['page'] ?? 1;
		$page             = is_int( $page ) && $page > 0 ? $page : 1;
		$per_page         = $pagination['per_page'] ?? null;
		$per_page         = is_int( $per_page ) && $per_page > 0 ? min( self::MAX_PER_PAGE, $per_page ) : $default_per_page;

		$query_args['paged']          = $page;
		$query_args['posts_per_page'] = $per_page;

		$query = new WP_Query( $query_args );
		$total = $this->get_query_total( $query, $query_args, $page );

		/*
		 * Count the pages with the page size the query ran with, since query filters such
		 * as `pre_get_posts` callbacks can change it. Without paging, the query returns
		 * every attachment on one page.
		 */
		$query_per_page = $query->get( 'posts_per_page' );
		if ( $query->get( 'nopaging' ) || ! is_int( $query_per_page ) || $query_per_page < 1 ) {
			$total_pages = $total > 0 ? 1 : 0;
		} else {
			$total_pages = (int) ceil( $total / $query_per_page );
		}

		if ( $total > 0 && $page > $total_pages ) {
			return new WP_Error(
				'media_invalid_page_number',
				__( 'The page number requested is larger than the number of pages available.' ),
				array( 'status' => 404 )
			);
		}

		$query_posts = array_filter( $query->posts ?? array(), static fn( $post ): bool => $post instanceof WP_Post );
		update_post_parent_caches( $query_posts );
		update_post_author_caches( $query_posts );

		$fields = $this->normalize_fields( $input );
		$items  = array();
		foreach ( $query_posts as $post ) {
			// Query filters can add posts of other types.
			if ( 'attachment' !== $post->post_type || ! $this->is_readable_media( $post ) ) {
				continue;
			}
			$items[] = $this->format_media( $post, $fields );
		}

		return $this->prepare_query_output( $items, $total, $total_pages );
	}

	/**
	 * Checks whether the current user can read an attachment.
	 *
	 * An attachment that inherits its status is read through its parent. Before any
	 * capability is checked, the parent chain is walked while its posts inherit their
	 * status, to find loops:
	 *
	 * - A loop of two or more posts is not readable. The status lookup of attachments
	 *   that are each other's parent never ends, so the loop must be found first.
	 * - An attachment that is its own parent counts as unattached.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The attachment.
	 * @return bool Whether the attachment can be read.
	 */
	private function is_readable_media( WP_Post $post ): bool {
		$seen    = array( $post->ID => true );
		$current = $post;
		while ( 'inherit' === $current->post_status && (int) $current->post_parent > 0 && (int) $current->post_parent !== $current->ID ) {
			if ( isset( $seen[ (int) $current->post_parent ] ) ) {
				return false;
			}

			$current = get_post( (int) $current->post_parent );
			if ( ! $current instanceof WP_Post ) {
				break;
			}

			$seen[ $current->ID ] = true;
		}

		return $this->can_read_post( $post );
	}

	/**
	 * Checks whether the current user can read an attachment or one of its parents.
	 *
	 * The parent chain must already be known to be free of loops. A post is readable when:
	 *
	 * - Its status is public, such as `publish`, or the current user can read it.
	 * - It inherits its status and has no parent, or its parent no longer exists.
	 * - It inherits its status, its parent's post type has `show_in_abilities` on, and
	 *   the parent is readable by this same check.
	 *
	 * The parent only matters when the current user cannot read the post itself.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The attachment or a parent of it.
	 * @return bool Whether the post can be read.
	 */
	private function can_read_post( WP_Post $post ): bool {
		$status_object = get_post_status_object( $post->post_status );
		if ( ( $status_object && $status_object->public ) || current_user_can( 'read_post', $post->ID ) ) {
			return true;
		}

		if ( 'inherit' !== $post->post_status ) {
			return false;
		}

		$parent_id = (int) $post->post_parent;
		$parent    = $parent_id > 0 && $parent_id !== $post->ID ? get_post( $parent_id ) : null;
		if ( ! $parent instanceof WP_Post ) {
			return true;
		}

		$parent_type = get_post_type_object( $parent->post_type );

		return $parent_type instanceof WP_Post_Type && $parent_type->show_in_abilities && $this->can_read_post( $parent );
	}

	/**
	 * Returns the query total, recovering it when WP_Query skipped the count.
	 *
	 * WP_Query leaves `found_posts` at 0 when a requested page has no rows. A minimal
	 * unpaged query recovers it, so a page past the last one can be told apart from a
	 * query that matches nothing.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Query     $query      The executed query.
	 * @param array<mixed> $query_args The arguments used for the executed query.
	 * @param int          $page       The requested page.
	 * @return int Total matching rows across all pages.
	 */
	private function get_query_total( WP_Query $query, array $query_args, int $page ): int {
		$total = (int) $query->found_posts;

		if ( $total > 0 || $page <= 1 ) {
			return $total;
		}

		$count_args                           = $query_args;
		$count_args['fields']                 = 'ids';
		$count_args['posts_per_page']         = 1;
		$count_args['update_post_meta_cache'] = false;
		$count_args['update_post_term_cache'] = false;
		unset( $count_args['paged'] );

		$count_query = new WP_Query( $count_args );

		return (int) $count_query->found_posts;
	}

	/**
	 * Returns the requested field paths, or the default set when none are given.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input.
	 * @return list<string> The requested field paths.
	 */
	private function normalize_fields( array $input ): array {
		$fields = $this->get_string_list( $input, 'fields' );

		return empty( $fields ) ? self::DEFAULT_FIELDS : $fields;
	}

	/**
	 * Reads a string member of the input, such as `where.author.slug`.
	 *
	 * WP_Ability::execute() prepares the input with its schema, so the member is a string
	 * when it is sent. Only a direct call to an execute callback can pass another type,
	 * which reads as an empty string, a value every caller rejects or matches nothing with.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $values The input, or one of its objects, such as `where.author`.
	 * @param string       $key    The member name.
	 * @return string The string, or an empty string when it is missing or not a string.
	 */
	private function get_string( array $values, string $key ): string {
		$value = $values[ $key ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reads a list of strings from the input, such as `where.slugs`.
	 *
	 * WP_Ability::execute() prepares the input with its schema, so the member is a list of
	 * strings when it is sent. Only a direct call to an execute callback can pass other
	 * values, which are left out.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $values The input, or one of its objects, such as `where`.
	 * @param string       $key    The member name.
	 * @return list<string> The strings, or an empty list when the member is missing or not a list.
	 */
	private function get_string_list( array $values, string $key ): array {
		$value = $values[ $key ] ?? array();

		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * Checks whether the current user has a capability of the attachment post type, such as `edit_posts`.
	 *
	 * @since 7.3.0
	 *
	 * @param string $capability The name of the capability in the post type's `cap` object.
	 * @return bool Whether the current user has the capability.
	 */
	private function current_user_can_for_attachments( string $capability ): bool {
		$post_type_object = get_post_type_object( 'attachment' );
		$cap              = $post_type_object ? ( $post_type_object->cap->$capability ?? null ) : null;

		return is_string( $cap ) && current_user_can( $cap );
	}

	/**
	 * Returns a user when the current user may see them as an author.
	 *
	 * The current user may see themselves, the users they can edit, every user when they can
	 * list users, and otherwise the authors of posts they can read in a publicly viewable post
	 * type exposed to abilities. A user the current user may not see is reported like a
	 * missing one. The post count is kept per author for the call, since count_user_posts()
	 * is not cached.
	 *
	 * @since 7.3.0
	 *
	 * @param int $user_id The user ID.
	 * @return WP_User|null The user, or null when they no longer exist or may not be seen.
	 */
	private function get_visible_author( int $user_id ): ?WP_User {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return null;
		}

		if ( get_current_user_id() === $user_id || current_user_can( 'list_users' ) || current_user_can( 'edit_user', $user_id ) ) {
			return $user;
		}

		if ( ! isset( $this->visible_authors[ $user_id ] ) ) {
			// Attachments are left out, as their status never counts as published.
			$post_types                        = array_diff( get_post_types( array( 'show_in_abilities' => true ) ), array( 'attachment' ) );
			$post_types                        = array_values( array_filter( $post_types, 'is_post_type_viewable' ) );
			$this->visible_authors[ $user_id ] = (int) count_user_posts( $user_id, $post_types ) > 0;
		}

		return $this->visible_authors[ $user_id ] ? $user : null;
	}

	/**
	 * Formats an attachment into the ability output shape.
	 *
	 * The attachment is set up as the global post while its fields are built, so filters
	 * that rely on loop globals see it, and the previous global post is restored afterwards.
	 * Only the requested fields are included, and `id` always is. Raw sub-fields are only
	 * included when the current user can edit the attachment. A field none of whose
	 * requested sub-fields remain is left out.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post      $post   The attachment.
	 * @param list<string> $fields The requested field paths.
	 * @return array<string, mixed> The formatted attachment.
	 */
	private function format_media( WP_Post $post, array $fields ): array {
		$previous_context = $this->get_post_context();
		$the_post_fired   = did_action( 'the_post' ) > 0;

		/*
		 * Set up inside the try block and undone in the finally block, so a throw from a
		 * `the_post` callback or mid-render cannot leave the global post pointing at this
		 * attachment for the rest of the request.
		 */
		try {
			$this->set_up_post_context( $post );

			$can_edit = current_user_can( 'edit_post', $post->ID );
			$data     = array( 'id' => $post->ID );

			if ( rest_is_field_included( 'status', $fields ) ) {
				$data['status'] = $post->post_status;
			}

			foreach ( array( 'date', 'modified' ) as $field ) {
				$dates = array();
				if ( rest_is_field_included( "{$field}.site", $fields ) ) {
					$dates['site'] = WP_Abilities_Utils::format_site_date( get_post_datetime( $post, $field ) );
				}
				if ( rest_is_field_included( "{$field}.gmt", $fields ) ) {
					// The GMT date can be missing. The local date is then used instead.
					$datetime = get_post_datetime( $post, $field, 'gmt' );
					if ( ! $datetime ) {
						$datetime = get_post_datetime( $post, $field );
					}
					$dates['gmt'] = WP_Abilities_Utils::format_gmt_date( $datetime );
				}
				if ( ! empty( $dates ) ) {
					$data[ $field ] = $dates;
				}
			}

			if ( rest_is_field_included( 'slug', $fields ) ) {
				$data['slug'] = $post->post_name;
			}
			if ( rest_is_field_included( 'link', $fields ) ) {
				$data['link'] = (string) get_permalink( $post );
			}

			$rendered_fields = array(
				'title'       => array( 'post_title', 'get_title' ),
				'caption'     => array( 'post_excerpt', 'get_rendered_excerpt' ),
				'description' => array( 'post_content', 'get_rendered_content' ),
			);
			foreach ( $rendered_fields as $field => $spec ) {
				list( $property, $render ) = $spec;

				$value = array();
				if ( $can_edit && rest_is_field_included( "{$field}.raw", $fields ) ) {
					$value['raw'] = $post->$property;
				}
				if ( rest_is_field_included( "{$field}.rendered", $fields ) ) {
					$value['rendered'] = $this->$render( $post );
				}
				if ( ! empty( $value ) ) {
					$data[ $field ] = $value;
				}
			}

			if ( rest_is_field_included( 'alt_text', $fields ) ) {
				$alt_text         = get_post_meta( $post->ID, '_wp_attachment_image_alt', true );
				$data['alt_text'] = is_string( $alt_text ) ? $alt_text : '';
			}
			/*
			 * The output `media_type` is the part of the stored MIME type before the slash, the
			 * value the `media_type` filter matches, so a returned value can be passed back to
			 * the filter. It is lowercased, as the filter matches a type stored with capitals.
			 */
			if ( rest_is_field_included( 'media_type', $fields ) ) {
				$data['media_type'] = strtolower( explode( '/', $post->post_mime_type, 2 )[0] );
			}
			if ( rest_is_field_included( 'mime_type', $fields ) ) {
				$data['mime_type'] = $post->post_mime_type;
			}

			if ( rest_is_field_included( 'source_url', $fields ) ) {
				$source_url         = wp_get_attachment_url( $post->ID );
				$data['source_url'] = $source_url ? $source_url : null;
			}

			$metadata = array();
			if ( rest_is_field_included( 'filesize', $fields ) || rest_is_field_included( 'media_details', $fields ) ) {
				$metadata = wp_get_attachment_metadata( $post->ID );
				$metadata = is_array( $metadata ) ? $metadata : array();
			}

			/*
			 * The file name and the file size describe the same file: the original upload.
			 * For a large image, the attached file is a scaled copy, and the stored size is
			 * that copy's, so the size is then read from the original file instead.
			 */
			if ( rest_is_field_included( 'filename', $fields ) || rest_is_field_included( 'filesize', $fields ) ) {
				$original_path = wp_get_original_image_path( $post->ID );
				$attached_path = get_attached_file( $post->ID );
				$file_path     = $original_path ? $original_path : $attached_path;
				if ( $file_path && rest_is_field_included( 'filename', $fields ) ) {
					$data['filename'] = wp_basename( $file_path );
				}
				if ( rest_is_field_included( 'filesize', $fields ) ) {
					if ( $file_path === $attached_path && isset( $metadata['filesize'] ) && is_numeric( $metadata['filesize'] ) && $metadata['filesize'] > 0 ) {
						$data['filesize'] = (int) $metadata['filesize'];
					} elseif ( $file_path && is_readable( $file_path ) ) {
						$data['filesize'] = wp_filesize( $file_path );
					}
				}
			}

			if ( rest_is_field_included( 'media_details', $fields ) ) {
				$details = array();
				foreach ( array( 'width', 'height', 'length' ) as $key ) {
					if ( isset( $metadata[ $key ] ) && is_numeric( $metadata[ $key ] ) && rest_is_field_included( "media_details.{$key}", $fields ) ) {
						$details[ $key ] = (int) $metadata[ $key ];
					}
				}

				/*
				 * Each size holds its width, height, MIME type and URL, and a size that lacks
				 * one of them is left out. The full size is added when the stored metadata has
				 * sub-sizes, also when none of them is kept.
				 */
				if ( ! empty( $metadata ) && rest_is_field_included( 'media_details.sizes', $fields ) ) {
					$stored_sizes = is_array( $metadata['sizes'] ?? null ) ? $metadata['sizes'] : array();

					/*
					 * The image URL lookup of a size reads the `file`, `width` and `height` of
					 * that size's stored entry, and for a file that is not an image those of the
					 * stored `full` entry, without checking them. A size whose lookup would read
					 * a missing one is left out before the lookup, so that incomplete stored
					 * metadata raises no warning.
					 */
					$is_complete  = static function ( $entry ): bool {
						return is_array( $entry ) && isset( $entry['file'], $entry['width'], $entry['height'] );
					};
					$can_look_up  = static function ( string $name ) use ( $stored_sizes, $is_complete ): bool {
						return empty( $stored_sizes[ $name ] ) || $is_complete( $stored_sizes[ $name ] );
					};
					$is_image     = wp_attachment_is_image( $post->ID );
					$full_is_safe = $is_image || $can_look_up( 'full' );

					$sizes = array();
					foreach ( $stored_sizes as $name => $size ) {
						$name = (string) $name;
						if ( ! $full_is_safe || ! $is_complete( $size ) || empty( $size['mime-type'] ) || ! is_string( $size['mime-type'] ) ) {
							continue;
						}

						$source = wp_get_attachment_image_src( $post->ID, $name );
						if ( $source ) {
							$sizes[ $name ] = array(
								'width'      => (int) $size['width'],
								'height'     => (int) $size['height'],
								'mime_type'  => $size['mime-type'],
								'source_url' => $source[0],
							);
						}
					}

					/*
					 * For a file that is not an image, such as a PDF, the full size is its
					 * preview image, so it takes the MIME type stored for that preview.
					 */
					$full = ! empty( $stored_sizes ) && $can_look_up( 'full' ) ? wp_get_attachment_image_src( $post->ID, 'full' ) : false;
					if ( $full && '' !== $post->post_mime_type ) {
						$full_mime_type = $post->post_mime_type;
						if ( ! $is_image && ! empty( $stored_sizes['full']['mime-type'] ) && is_string( $stored_sizes['full']['mime-type'] ) ) {
							$full_mime_type = $stored_sizes['full']['mime-type'];
						}

						$sizes['full'] = array(
							'width'      => (int) $full[1],
							'height'     => (int) $full[2],
							'mime_type'  => $full_mime_type,
							'source_url' => $full[0],
						);
					}

					// An empty list of sizes is a `stdClass`, so it encodes as an object for every caller.
					$details['sizes'] = empty( $sizes ) ? new stdClass() : $sizes;
				}

				// The whole field is an empty object without metadata; a sub-field left empty is left out.
				if ( ! empty( $details ) ) {
					$data['media_details'] = $details;
				} elseif ( in_array( 'media_details', $fields, true ) ) {
					$data['media_details'] = new stdClass();
				}
			}

			if ( rest_is_field_included( 'attached_to.id', $fields ) ) {
				$data['attached_to'] = array( 'id' => (int) $post->post_parent );
			}

			if ( rest_is_field_included( 'author', $fields ) ) {
				$author_id = (int) $post->post_author;
				$user      = rest_is_field_included( 'author.name', $fields ) || rest_is_field_included( 'author.slug', $fields ) ? $this->get_visible_author( $author_id ) : null;

				$author = array();
				if ( rest_is_field_included( 'author.id', $fields ) ) {
					$author['id'] = $author_id;
				}
				if ( rest_is_field_included( 'author.name', $fields ) ) {
					$author['name'] = $user ? $user->display_name : null;
				}
				if ( rest_is_field_included( 'author.slug', $fields ) ) {
					$author['slug'] = $user ? $user->user_nicename : null;
				}
				if ( ! empty( $author ) ) {
					$data['author'] = $author;
				}
			}

			return $data;
		} finally {
			$this->restore_post_context( $previous_context, $the_post_fired );
		}
	}

	/**
	 * Returns the attachment title with the protected and private prefixes stripped.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The attachment.
	 * @return string The title.
	 */
	private function get_title( WP_Post $post ): string {
		$strip = static function (): string {
			return '%s';
		};
		add_filter( 'protected_title_format', $strip );
		add_filter( 'private_title_format', $strip );

		/*
		 * The format filters are removed in a finally block so a throw from a title
		 * filter cannot leave them attached for the rest of the request.
		 */
		try {
			$title = get_the_title( $post );

			/*
			 * A title filter that returns a non-string would fail the return type, so guard
			 * it as the excerpt and content are.
			 */
			return is_string( $title ) ? $title : '';
		} finally {
			remove_filter( 'protected_title_format', $strip );
			remove_filter( 'private_title_format', $strip );
		}
	}

	/**
	 * Returns the attachment caption transformed for display.
	 *
	 * Applies the `get_the_excerpt` and `the_excerpt` filter chains, so an empty caption
	 * renders an excerpt of the description.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The attachment.
	 * @return string The rendered caption.
	 */
	private function get_rendered_excerpt( WP_Post $post ): string {
		/** This filter is documented in wp-includes/post-template.php */
		$excerpt = apply_filters( 'get_the_excerpt', $post->post_excerpt, $post );

		/** This filter is documented in wp-includes/post-template.php */
		$excerpt = apply_filters( 'the_excerpt', $excerpt );

		return is_string( $excerpt ) ? $excerpt : '';
	}

	/**
	 * Returns the attachment description transformed for display.
	 *
	 * Applies `the_content`, which adds the attachment markup in front of the text.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The attachment.
	 * @return string The rendered description.
	 */
	private function get_rendered_content( WP_Post $post ): string {
		/** This filter is documented in wp-includes/post-template.php */
		$content = apply_filters( 'the_content', $post->post_content );

		return is_string( $content ) ? $content : '';
	}

	/**
	 * Returns the global post context, so it can be restored after a post is rendered.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The loop globals, keyed by name, leaving out those that are not set.
	 */
	private function get_post_context(): array {
		/*
		 * Copy each global by value. A calling function that binds a global with `global`,
		 * as load_template() and WP_Block::render() do, makes it a reference, which
		 * array_intersect_key( $GLOBALS, ... ) would keep. The saved copy would then follow
		 * the global to the rendered post, and the restore would put that post back.
		 */
		$context = array();
		foreach ( self::LOOP_GLOBALS as $name ) {
			if ( ! array_key_exists( $name, $GLOBALS ) ) {
				continue;
			}

			$context[ $name ] = $GLOBALS[ $name ];
		}

		return $context;
	}

	/**
	 * Sets up the global post context for rendering a post.
	 *
	 * Sets the global post and calls setup_postdata(), so filters that rely on loop globals
	 * render against the requested post.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Post $post The post to render.
	 */
	private function set_up_post_context( WP_Post $post ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporarily sets the global post for rendering.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
	}

	/**
	 * Restores the global post context saved by {@see self::get_post_context()}.
	 *
	 * Each loop global gets its previous value back, or is unset again when it was not set.
	 * wp_reset_postdata() alone is not enough: it does nothing when the main query has no
	 * post, which would leave the rendered post's data in the globals. When a post was set
	 * up before, setup_postdata() first runs for it again, as wp_reset_postdata() would, so
	 * callbacks on the `the_post` action can restore their own globals too. The saved values
	 * are put back even when such a callback throws. A global post that was never set up
	 * keeps the loop globals that setup_postdata() gives it. The `the_post` count is reset
	 * only when the ability was the first thing to fire that action and no global post was
	 * set, so rendering a post before the main query does not count as starting the loop.
	 *
	 * @since 7.3.0
	 *
	 * @global array<string, positive-int> $wp_actions Stores the number of times each action was triggered.
	 *
	 * @param array<string, mixed> $previous_context The loop globals that get_post_context() returned.
	 * @param bool                 $the_post_fired   Whether the `the_post` action had fired before the ability set up the post.
	 */
	private function restore_post_context( array $previous_context, bool $the_post_fired ): void {
		global $wp_actions;

		$previous_post = $previous_context['post'] ?? null;

		/*
		 * A global post that was never set up, such as the main post before the loop
		 * starts, keeps what setup_postdata() gives it below. Do not put back the values
		 * saved before: `the_post` has fired then, so get_the_content() called without a
		 * post, as the Post Content block and the_content() outside the loop do, reads the
		 * loop globals instead of the post, and an unset `$pages` makes it throw a
		 * TypeError that breaks the page being rendered.
		 */
		$restore_saved_values = ! $previous_post instanceof WP_Post || is_array( $previous_context['pages'] ?? null );

		try {
			if ( $previous_post instanceof WP_Post ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the previous global post context.
				$GLOBALS['post'] = $previous_post;
				setup_postdata( $previous_post );
			}
		} finally {
			if ( $restore_saved_values ) {
				foreach ( self::LOOP_GLOBALS as $name ) {
					if ( array_key_exists( $name, $previous_context ) ) {
						$GLOBALS[ $name ] = $previous_context[ $name ];
					} else {
						unset( $GLOBALS[ $name ] );
					}
				}
			}

			/*
			 * Only reset the `the_post` count when the ability was the first thing to fire it
			 * and no global post was set. Setting up the rendered post counted the action, and
			 * once it has fired, get_the_content() called without a post reads the loop globals
			 * unset above instead of the post. A global post set later without being set up,
			 * as WP::register_globals() sets the main post after the ability runs on `init`,
			 * would then make it throw a TypeError. When a loop had already fired the action,
			 * or a post was set, the count is left alone.
			 */
			if ( ! $previous_post instanceof WP_Post && ! $the_post_fired ) {
				unset( $wp_actions['the_post'] );
			}
		}
	}

	/**
	 * Builds the query output for a page of formatted attachments.
	 *
	 * @since 7.3.0
	 *
	 * @param array<int, array<string, mixed>> $items       The formatted attachments on the page.
	 * @param int                              $total       Total number of attachments across all pages.
	 * @param int                              $total_pages Total number of pages.
	 * @return array<string, mixed> The ability output.
	 */
	private function prepare_query_output( array $items, int $total, int $total_pages ): array {
		return array(
			'items'      => $items,
			'pagination' => array(
				'total'       => $total,
				'total_pages' => $total_pages,
			),
		);
	}

	/**
	 * Builds the output schema of a single attachment.
	 *
	 * Only `id` is required, because it is always returned. The other fields are optional
	 * because the `fields` input lets the caller request any subset. The `fields` input
	 * lists each field, followed by the path of each of its sub-fields, such as
	 * `title.rendered`.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The attachment JSON Schema.
	 *
	 * @phpstan-return array{type: string, additionalProperties: bool, required: list<string>, properties: array<string, array<string, mixed>>}
	 */
	private function get_item_schema(): array {
		$date_schema = static function ( string $description, string $site, string $gmt ): array {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'site' => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'date-time',
						'description' => $site,
					),
					'gmt'  => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'date-time',
						'description' => $gmt,
					),
				),
				'description'          => $description,
			);
		};

		$text_schema = static function ( string $description, string $raw, string $rendered ): array {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'raw'      => array(
						'type'        => 'string',
						'description' => $raw,
					),
					'rendered' => array(
						'type'        => 'string',
						'description' => $rendered,
					),
				),
				'description'          => $description,
			);
		};

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id'            => array(
					'type'        => 'integer',
					'description' => __( 'The attachment ID.' ),
				),
				'status'        => array(
					'type'        => 'string',
					'description' => __( 'The attachment status.' ),
				),
				'date'          => $date_schema(
					__( 'The upload date.' ),
					__( "The upload date, in ISO 8601 format using the site's timezone. Null when the date cannot be resolved." ),
					__( 'The upload date, in ISO 8601 format as GMT. Null when the date cannot be resolved.' )
				),
				'modified'      => $date_schema(
					__( 'The last modified date.' ),
					__( "The last modified date, in ISO 8601 format using the site's timezone. Null when the date cannot be resolved." ),
					__( 'The last modified date, in ISO 8601 format as GMT. Null when the date cannot be resolved.' )
				),
				'slug'          => array(
					'type'        => 'string',
					'description' => __( 'The attachment slug.' ),
				),
				'link'          => array(
					'type'        => 'string',
					'format'      => 'uri',
					'description' => __( 'The URL of the attachment page.' ),
				),
				'title'         => $text_schema(
					__( 'The attachment title.' ),
					__( 'The title as stored. Present when the current user can edit the attachment.' ),
					__( 'The title as it is displayed.' )
				),
				'caption'       => $text_schema(
					__( 'The attachment caption.' ),
					__( 'The caption as stored. Present when the current user can edit the attachment.' ),
					__( 'The caption as it is displayed (HTML).' )
				),
				'description'   => $text_schema(
					__( 'The attachment description.' ),
					__( 'The description as stored. Present when the current user can edit the attachment.' ),
					__( 'The description as it is displayed (HTML), with the attachment markup in front of it.' )
				),
				'alt_text'      => array(
					'type'        => 'string',
					'description' => __( 'The alternative text, empty when there is none.' ),
				),
				'media_type'    => array(
					'type'        => 'string',
					'description' => __( 'The media type, the part of `mime_type` before the slash in lowercase: `image` for `image/jpeg`, `application` for `application/pdf`. Pass it to the `media_type` filter to find attachments of the same kind. It can be a type the filter does not list, such as `font`, and is an empty string when the attachment has no MIME type.' ),
				),
				'mime_type'     => array(
					'type'        => 'string',
					'description' => __( 'The MIME type of the file.' ),
				),
				'source_url'    => array(
					'type'        => array( 'string', 'null' ),
					'format'      => 'uri',
					'description' => __( 'The URL of the file, or null when WordPress has no URL for it.' ),
				),
				'filename'      => array(
					'type'        => 'string',
					'description' => __( 'The name of the original file. Left out when the attachment has no file.' ),
				),
				'filesize'      => array(
					'type'        => 'integer',
					'description' => __( 'The size in bytes of the original file, the file `filename` names. Left out when it is not known.' ),
				),
				'media_details' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'width'  => array(
							'type'        => 'integer',
							'description' => __( 'The width in pixels, for images and videos.' ),
						),
						'height' => array(
							'type'        => 'integer',
							'description' => __( 'The height in pixels, for images and videos.' ),
						),
						'length' => array(
							'type'        => 'integer',
							'description' => __( 'The length in seconds, for audio and video.' ),
						),
						'sizes'  => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'required'             => array( 'width', 'height', 'mime_type', 'source_url' ),
								'properties'           => array(
									'width'      => array(
										'type'        => 'integer',
										'description' => __( 'The width in pixels.' ),
									),
									'height'     => array(
										'type'        => 'integer',
										'description' => __( 'The height in pixels.' ),
									),
									'mime_type'  => array(
										'type'        => 'string',
										'description' => __( 'The MIME type of the size.' ),
									),
									'source_url' => array(
										'type'        => 'string',
										'format'      => 'uri',
										'description' => __( 'The URL of the size.' ),
									),
								),
							),
							'description'          => __( 'The image sizes, keyed by size name, with `full` for the full size when there are sub-sizes. Empty when there are none.' ),
						),
					),
					'description'          => __( 'Details of the file from its stored metadata. Empty when there is no metadata.' ),
				),
				'attached_to'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'The ID of the content item, as the `attached_to.id` filter takes it. 0 when the attachment is unattached.' ),
						),
					),
					'description'          => __( 'The content item the attachment is attached to.' ),
				),
				'author'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'id'   => array(
							'type'        => 'integer',
							'description' => __( 'The user ID of the author, as the `author.id` filter takes it.' ),
						),
						'name' => array(
							'type'        => array( 'string', 'null' ),
							'description' => __( "The author's display name. Null when the author no longer exists or the current user may not see them." ),
						),
						'slug' => array(
							'type'        => array( 'string', 'null' ),
							'description' => __( "The author's user slug (nicename), as the `author.slug` filter takes it. Null when the author no longer exists or the current user may not see them." ),
						),
					),
					'description'          => __( 'The user who uploaded the attachment.' ),
				),
			),
		);
	}

	/**
	 * Builds the schema of the `fields` input.
	 *
	 * @since 7.3.0
	 *
	 * @param array<string, array<string, mixed>> $properties The attachment field definitions.
	 * @return array<string, mixed> The `fields` JSON Schema.
	 */
	private function get_fields_input_schema( array $properties ): array {
		return array(
			'type'        => 'array',
			'uniqueItems' => true,
			'items'       => array(
				'type' => 'string',
				'enum' => WP_Abilities_Utils::get_field_paths( $properties ),
			),
			'description' => sprintf(
				/* translators: %s: Comma-separated list of field paths. */
				__( 'Limit each returned attachment to these fields. A field such as `title` returns all of its sub-fields the current user can see, while a path such as `title.rendered` returns only that sub-field. The `id` is always included. If omitted or empty, the default fields are returned: %s. Requested fields that do not apply to an attachment are left out of it: raw sub-fields, such as `title.raw`, when the current user cannot edit the attachment, `filename` and `filesize` when they are not known, and the `media_details` sub-fields its stored metadata lacks. A returned attachment may therefore hold only its `id`.' ),
				'`' . implode( '`, `', self::DEFAULT_FIELDS ) . '`'
			),
		);
	}

	/**
	 * Builds the input schema for the `core/media-query` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param array<string, mixed> $fields_schema The `fields` JSON Schema.
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_query_input_schema( array $fields_schema ): array {
		return array(
			'type'                 => 'object',
			'default'              => array(),
			'additionalProperties' => false,
			'properties'           => array(
				'where'      => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'ids'         => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Limit the query to these attachment IDs. The order of the IDs does not affect the order of the results. If `pagination.per_page` is omitted, every matching attachment is returned on the first page.' ),
						),
						'slugs'       => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'description' => __( 'Limit the query to attachments with these slugs. Each slug is sanitized as a post slug is, so `Team-Photo` matches `team-photo`. The order of the slugs does not affect the order of the results.' ),
						),
						'status'      => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'items'       => array(
								'type' => 'string',
								'enum' => self::STATUSES,
							),
							'description' => __( 'Filter by one or more statuses. Defaults to `inherit`, the status of every attachment that is neither private nor trashed, or, when `ids` or `slugs` is given, to `inherit` and the private attachments the current user can read, such as their own. Asking for `private` requires the capability to read private posts or to edit posts, and `trash` the capability to edit posts.' ),
						),
						'media_type'  => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'items'       => array(
								'type' => 'string',
								'enum' => self::MEDIA_TYPES,
							),
							'description' => __( 'Filter by one or more media types, the part of the MIME type before the slash, as the `media_type` field returns it.' ),
						),
						'mime_type'   => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'items'       => array(
								'type'    => 'string',
								'pattern' => '^[-.a-zA-Z0-9]+/[-.+a-zA-Z0-9]+$',
							),
							'description' => __( 'Filter by one or more exact MIME types, such as `image/jpeg`. Wildcards are not supported. With `media_type`, a MIME type of another media type matches nothing.' ),
						),
						'attached_to' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'id' ),
							'properties'           => array(
								'id' => array(
									'type'        => 'integer',
									'minimum'     => 0,
									'description' => __( 'The ID of the content item, as `attached_to.id` is returned. Use 0 for unattached attachments.' ),
								),
							),
							'description'          => __( 'Filter by the content item the attachments are attached to, given as the `id` the `attached_to` field returns. The ID is matched as stored and the item itself is not checked, so the attachments of an item the current user cannot read count in `pagination.total` but are not listed.' ),
						),
						'author'      => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'minProperties'        => 1,
							'properties'           => array(
								'id'   => array(
									'type'        => 'integer',
									'minimum'     => 1,
									'description' => __( 'The user ID of the author, as `author.id` is returned.' ),
								),
								'slug' => array(
									'type'        => 'string',
									'minLength'   => 1,
									'description' => __( "The author's user slug (nicename), as `author.slug` is returned." ),
								),
							),
							'description'          => __( 'Filter by the author, given as the `id` or the `slug` the `author` field returns. An `id` matches the author ID stored on the attachment, even when that user no longer exists. A `slug` that names no user or a user the current user may not see, or an `id` and a `slug` that name different users, match nothing.' ),
						),
					),
					'description'          => __( 'Selects the attachments to return. An attachment must match every given filter.' ),
				),
				'fields'     => $fields_schema,
				'pagination' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'page'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Page of results to return. Defaults to 1. Requesting a page beyond the last one is an error, unless no attachment matches the query: then any page returns empty `items` and zero totals.' ),
						),
						'per_page' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_PER_PAGE,
							'description' => sprintf(
								/* translators: 1: Default number of attachments per page, 2: Maximum number of attachments per page. */
								__( 'Maximum number of attachments to return per page. Defaults to %1$d, or to %2$d when `where.ids` or `where.slugs` is given.' ),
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
	 * Builds the error for an input value that cannot be applied.
	 *
	 * @since 7.3.0
	 *
	 * @param string $code    The error code, such as `media_invalid_filter`.
	 * @param string $param   The input path of the value, such as `where[slugs]`.
	 * @param string $message The error message.
	 * @return WP_Error The invalid parameter error.
	 */
	private function invalid_param_error( string $code, string $param, string $message ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => 400,
				'params' => array( $param => $message ),
			)
		);
	}
}
