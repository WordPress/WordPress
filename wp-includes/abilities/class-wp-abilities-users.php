<?php
/**
 * Abilities API: WP_Abilities_Users class.
 *
 * @package WordPress
 * @subpackage Abilities API
 * @since 7.2.0
 */

declare( strict_types = 1 );

/**
 * Core class used to register user-related abilities.
 *
 * Registers the read-only `core/users-query` ability, which retrieves a paginated
 * list of readable WordPress users, optionally filtered by IDs, slugs, usernames,
 * roles, or published-post authorship. Field-level access is enforced per user by
 * omitting fields the current user cannot view.
 *
 * Also registers the `core/user-create`, `core/user-update`, and `core/user-delete`
 * abilities, which write a single user through Core's regular user functions and
 * return the written user in the same shape as `core/users-query`.
 *
 * Unlike the core abilities registered directly in wp_register_core_abilities() as
 * self-contained closures, the user abilities live in a dedicated class
 * because their callbacks and schemas share helpers: the callbacks read the input
 * through the same code, and the input schemas, output schemas, and field
 * normalization are built from the same field definitions.
 *
 * Only register() is public. The ability callbacks are closures that call private
 * methods, so callers go through the Abilities API, such as
 * `wp_get_ability( 'core/users-query' )->execute()`, which validates the input and
 * checks permissions before running them.
 *
 * @since 7.2.0
 * @since 7.3.0 Added the `core/user-create`, `core/user-update`, and `core/user-delete` abilities.
 *
 * @access private
 *
 * @phpstan-type User_Write_Data array{
 *     username?: string,
 *     email?: string,
 *     name?: string,
 *     first_name?: string,
 *     last_name?: string,
 *     nickname?: string,
 *     slug?: string,
 *     description?: string,
 *     url?: string,
 *     locale?: string,
 *     roles?: list<string>
 * }
 */
final class WP_Abilities_Users {

	/**
	 * The ability category used for user abilities.
	 *
	 * @since 7.2.0
	 * @var string
	 */
	private const CATEGORY = 'user';

	/**
	 * Default number of users returned per page, unless `where` lists users by ID, slug, or username.
	 *
	 * @since 7.2.0
	 * @var int
	 */
	private const DEFAULT_PER_PAGE = 10;

	/**
	 * Maximum number of users returned per page.
	 *
	 * Each identifier list in `where` holds at most this many values, so the users it
	 * lists fit on one page.
	 *
	 * @since 7.2.0
	 * @var int
	 */
	private const MAX_PER_PAGE = 100;

	/**
	 * The WP_User_Query argument that each identifier list in `where` sets.
	 *
	 * The lists filter the results but do not order them, as in the REST users controller,
	 * so results keep WP_User_Query's default order, by login.
	 *
	 * @since 7.2.0
	 * @var array<string, string>
	 */
	private const IDENTIFIER_LISTS = array(
		'ids'       => 'include',
		'slugs'     => 'nicename__in',
		'usernames' => 'login__in',
	);

	/**
	 * Default fields returned when the caller does not request a field subset.
	 *
	 * @since 7.2.0
	 * @var string[]
	 */
	private const DEFAULT_FIELDS = array(
		'id',
		'name',
		'link',
		'slug',
		'avatar_urls',
	);

	/**
	 * The user data key that wp_insert_user() and wp_update_user() take for each profile attribute.
	 *
	 * The username and the email are not listed, since they are passed separately.
	 *
	 * @since 7.3.0
	 * @var array<string, string>
	 */
	private const PROFILE_ATTRIBUTES = array(
		'name'        => 'display_name',
		'first_name'  => 'first_name',
		'last_name'   => 'last_name',
		'nickname'    => 'nickname',
		'slug'        => 'user_nicename',
		'description' => 'description',
		'url'         => 'user_url',
		'locale'      => 'locale',
	);

	/**
	 * Registers all user abilities.
	 *
	 * Must run on the `wp_abilities_api_init` hook.
	 *
	 * @since 7.2.0
	 * @since 7.3.0 Registers the `core/user-create`, `core/user-update`, and `core/user-delete` abilities.
	 */
	public function register(): void {
		$this->register_users_query();
		$this->register_user_create();
		$this->register_user_update();
		$this->register_user_delete();
	}

	/**
	 * Registers the read-only `core/users-query` ability.
	 *
	 * Unlike `core/get-user-info`, which only returns the current user's own profile,
	 * this ability is generic and reads any user the current user is allowed to see.
	 *
	 * @since 7.2.0
	 */
	private function register_users_query(): void {
		wp_register_ability(
			'core/users-query',
			array(
				'label'               => __( 'Query Users' ),
				'description'         => __( 'Retrieves a paginated list of readable WordPress users, optionally filtered by IDs, slugs, usernames, roles, or published-post authorship. Callers without permission to list users only see public authors. To read your own profile, use `core/get-user-info`. Requires an authenticated user.' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_users_query_input_schema(),
				'output_schema'       => $this->get_users_query_output_schema(),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_users_query( $input );
				},
				'permission_callback' => function ( $input = array() ): bool {
					return $this->check_permission( $input );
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
	 * Registers the `core/user-create` ability.
	 *
	 * @since 7.3.0
	 */
	private function register_user_create(): void {
		wp_register_ability(
			'core/user-create',
			array(
				'label'                 => __( 'Create User' ),
				'description'           => __( 'Creates a user and returns it. No password is set: WordPress generates one and emails the new user a link to choose their own, and the site administrator gets the usual new user notice. On multisite, the user becomes a member of the current site. Requires permission to create users and to give them the sent roles.' ),
				'category'              => self::CATEGORY,
				'input_schema'          => $this->get_user_create_input_schema(),
				'output_schema'         => $this->get_user_item_schema(),
				'execute_callback'      => function ( $input = array() ) {
					return $this->execute_user_create( is_array( $input ) ? $input : array() );
				},
				'required_capabilities' => array( 'create_users' ),
				'permission_callback'   => function ( $input = array() ): bool {
					return $this->check_create_permission( $input );
				},
				'meta'                  => array(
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
	 * Registers the `core/user-update` ability.
	 *
	 * @since 7.3.0
	 */
	private function register_user_update(): void {
		wp_register_ability(
			'core/user-update',
			array(
				'label'               => __( 'Update User' ),
				'description'         => __( 'Updates the given attributes of a user and returns the user. Attributes that are left out keep their stored values. A change of `email` sends a notice to the previous address. The username and the password cannot be changed. Changing roles requires permission to promote the user; changing any other attribute requires permission to edit the user. Requires an authenticated user.' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->get_user_update_input_schema(),
				'output_schema'       => $this->get_user_item_schema(),
				'execute_callback'    => function ( $input = array() ) {
					return $this->execute_user_update( is_array( $input ) ? $input : array() );
				},
				'permission_callback' => function ( $input = array() ): bool {
					return $this->check_update_permission( $input );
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
	 * Registers the `core/user-delete` ability.
	 *
	 * @since 7.3.0
	 */
	private function register_user_delete(): void {
		wp_register_ability(
			'core/user-delete',
			array(
				'label'                 => __( 'Delete User' ),
				'description'           => is_multisite()
					? __( 'Removes a user from the current site. The account stays in the network, so `permanent` must be false. `reassign` decides what happens to the content of the user. Users cannot remove themselves. Requires permission to remove the user.' )
					: __( 'Deletes a user permanently. Users have no Trash, so this cannot be undone, and `permanent` must be true. `reassign` decides what happens to the content of the user. Users cannot delete themselves. Requires permission to delete the user.' ),
				'category'              => self::CATEGORY,
				'input_schema'          => $this->get_user_delete_input_schema(),
				'output_schema'         => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'outcome' ),
					'properties'           => array(
						'outcome' => array(
							'type'        => 'string',
							'enum'        => array( 'deleted', 'removed' ),
							'description' => __( 'What happened to the user: `deleted`, or `removed` from the current site on multisite.' ),
						),
					),
				),
				'execute_callback'      => function ( $input = array() ) {
					return $this->execute_user_delete( is_array( $input ) ? $input : array() );
				},
				'required_capabilities' => array( is_multisite() ? 'remove_users' : 'delete_users' ),
				'permission_callback'   => function ( $input = array() ): bool {
					return $this->check_delete_permission( $input );
				},
				'meta'                  => array(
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
	 * Permission callback for the `core/users-query` ability.
	 *
	 * Performs request-level checks only, and never looks users up. Which users are
	 * returned is decided by the query arguments in {@see self::execute_users_query()}.
	 *
	 * @since 7.2.0
	 *
	 * @param mixed $input Optional. The ability input. Default empty array.
	 * @return bool True if the request may proceed, false otherwise.
	 */
	private function check_permission( $input = array() ): bool {
		$input = rest_sanitize_object( $input );

		if ( ! is_user_logged_in() ) {
			return false;
		}

		/*
		 * A `where` that is not an object is let through, so that the execute callback can
		 * report it as an invalid filter.
		 */
		$where = $this->get_input_object( $input, 'where' ) ?? array();

		// Roles and usernames are not public, so only callers who can list users may filter by them.
		return ( empty( $where['roles'] ) && empty( $where['usernames'] ) ) || current_user_can( 'list_users' );
	}

	/**
	 * Permission callback for the `core/user-create` ability.
	 *
	 * Runs after the `create_users` check of `required_capabilities`. The caller must also be
	 * able to assign every role, see {@see self::can_assign_roles()}.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $input Optional. The ability input, which is not prepared when
	 *                     WP_Ability::check_permissions() is called directly. Default empty array.
	 * @return bool True if the request may proceed, false otherwise.
	 */
	private function check_create_permission( $input = array() ): bool {
		$data = $this->get_input_object( rest_sanitize_object( $input ), 'data' ) ?? array();

		return ! array_key_exists( 'roles', $data ) || $this->can_assign_roles( $data['roles'], null );
	}

	/**
	 * Permission callback for the `core/user-update` ability.
	 *
	 * Requires a logged-in user. Changing roles requires `promote_user` on the user to update,
	 * and changing any other attribute requires `edit_user`. The caller must also be able to
	 * assign every role, see {@see self::can_assign_roles()}.
	 *
	 * When the user to update does not exist, only callers who can list or edit users pass,
	 * so that the execute callback reports the user as not found. Every other caller gets
	 * the permission error.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $input Optional. The ability input, which is not prepared when
	 *                     WP_Ability::check_permissions() is called directly. Default empty array.
	 * @return bool True if the request may proceed, false otherwise.
	 */
	private function check_update_permission( $input = array() ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$input  = rest_sanitize_object( $input );
		$where  = $this->get_input_object( $input, 'where' ) ?? array();
		$target = $this->get_target_user( $where['id'] ?? null );
		if ( ! $target ) {
			return current_user_can( 'list_users' ) || current_user_can( 'edit_users' );
		}

		// Only the keys of `data` choose the capability.
		$data = $this->get_input_object( $input, 'data' ) ?? array();
		$keys = array_keys( $data );

		if ( in_array( 'roles', $keys, true )
			&& ( ! current_user_can( 'promote_user', $target->ID ) || ! $this->can_assign_roles( $data['roles'], $target ) )
		) {
			return false;
		}

		return array( 'roles' ) === $keys || current_user_can( 'edit_user', $target->ID );
	}

	/**
	 * Permission callback for the `core/user-delete` ability.
	 *
	 * Runs after the `delete_users` check of `required_capabilities`, or `remove_users` on
	 * multisite, so a caller without that capability gets the permission error, also when
	 * the user to delete does not exist.
	 *
	 * Requires `delete_user` on the user to delete, or `remove_user` on multisite. When the
	 * user to delete does not exist, the call passes, so that the execute callback reports
	 * the user as not found.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $input Optional. The ability input, which is not prepared when
	 *                     WP_Ability::check_permissions() is called directly. Default empty array.
	 * @return bool True if the request may proceed, false otherwise.
	 */
	private function check_delete_permission( $input = array() ): bool {
		$where  = $this->get_input_object( rest_sanitize_object( $input ), 'where' ) ?? array();
		$target = $this->get_target_user( $where['id'] ?? null );

		return ! $target || current_user_can( is_multisite() ? 'remove_user' : 'delete_user', $target->ID );
	}

	/**
	 * Checks whether the current user can assign the roles to a user.
	 *
	 * Every role must be in get_editable_roles(). A user who changes their own roles must
	 * keep a role that can edit users, unless they manage the network. A role that is not
	 * registered passes, so that the execute callback reports it as invalid.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed        $roles  The `roles` input, which is not prepared yet.
	 * @param WP_User|null $target The user to update, or null on create.
	 * @return bool True if the caller can assign every role, false otherwise.
	 */
	private function can_assign_roles( $roles, ?WP_User $target ): bool {
		if ( ! is_array( $roles ) ) {
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';
		$editable_roles = get_editable_roles();

		$is_own_role_change = $target && get_current_user_id() === $target->ID && ! ( is_multisite() && current_user_can( 'manage_sites' ) );

		foreach ( $roles as $role ) {
			if ( ! is_string( $role ) ) {
				return false;
			}

			$role_object = get_role( $role );
			if ( ! $role_object ) {
				continue;
			}

			// A role with an empty entry in the editable roles is not editable, like a missing one.
			if ( empty( $editable_roles[ $role ] ) || ( $is_own_role_change && ! $role_object->has_cap( 'edit_users' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Executes the `core/users-query` ability.
	 *
	 * @since 7.2.0
	 *
	 * @param mixed $input Optional. The ability input. Default empty array.
	 * @return array<string, mixed>|WP_Error A page of user data, or a WP_Error on failure.
	 */
	private function execute_users_query( $input = array() ) {
		$input  = rest_sanitize_object( $input );
		$fields = $this->normalize_fields( $input );

		/*
		 * A `where` that is not an object cannot be honored. Reject it rather than reading it
		 * as no filter at all, which would widen the request to every readable user.
		 */
		$where = $this->get_input_object( $input, 'where' );
		if ( null === $where ) {
			return $this->invalid_filter_error( 'where', __( 'The where filter must be an object.' ) );
		}

		// Pagination that is not an object falls back to the defaults, like page values that cannot be parsed.
		$pagination = $this->get_input_object( $input, 'pagination' ) ?? array();
		$page       = $this->parse_filter_int( $pagination['page'] ?? 1, 1 ) ?? 1;

		/*
		 * On transports that skip schema validation, a filter that cannot be honored must
		 * not be dropped, which would silently widen the query. Reject it instead, so the
		 * query fails closed, as the content query does with its filters. WP_User_Query
		 * ignores an empty list, so a list with no valid value left would return every user.
		 */
		$query_args = array();
		foreach ( self::IDENTIFIER_LISTS as $key => $query_var ) {
			if ( ! isset( $where[ $key ] ) ) {
				continue;
			}

			$query_args[ $query_var ] = 'ids' === $key ? $this->normalize_id_list( $where[ $key ] ) : $this->normalize_string_list( $where[ $key ] );
			if ( empty( $query_args[ $query_var ] ) ) {
				return $this->invalid_filter_error(
					"where[{$key}]",
					/* translators: %s: The name of the filter, such as ids. */
					sprintf( __( 'The %s filter must list one or more valid values.' ), $key )
				);
			}
		}

		/*
		 * An explicit `per_page` always wins. Otherwise a request that lists users by ID, slug,
		 * or username returns every matching user on the first page, since the input schema
		 * caps each list at the maximum page size.
		 */
		$default_per_page     = empty( $query_args ) ? self::DEFAULT_PER_PAGE : self::MAX_PER_PAGE;
		$per_page             = min( self::MAX_PER_PAGE, $this->parse_filter_int( $pagination['per_page'] ?? null, 1 ) ?? $default_per_page );
		$query_args['number'] = $per_page;
		$query_args['paged']  = $page;

		if ( isset( $where['roles'] ) ) {
			$query_args['role__in'] = $this->normalize_string_list( $where['roles'] );
			if ( empty( $query_args['role__in'] ) ) {
				return $this->invalid_filter_error( 'where[roles]', __( 'The roles filter must list one or more role names.' ) );
			}
		}

		/*
		 * The permission callback already refuses the role and username filters to callers
		 * who cannot list users. Refuse them here too, rather than dropping them, which would
		 * widen the query to every public author, so a direct call fails closed.
		 */
		$can_list_users = current_user_can( 'list_users' );
		if ( isset( $where['roles'] ) && ! $can_list_users ) {
			return new WP_Error(
				'users_cannot_filter_by_role',
				__( 'Sorry, you are not allowed to filter users by role.' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( isset( $where['usernames'] ) && ! $can_list_users ) {
			return new WP_Error(
				'users_cannot_filter_by_username',
				__( 'Sorry, you are not allowed to filter users by username.' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$has_published_posts = $this->normalize_has_published_posts( $where );
		if ( array_key_exists( 'has_published_posts', $where ) && null === $has_published_posts ) {
			return $this->invalid_filter_error( 'where[has_published_posts]', __( 'The has_published_posts filter must be true or list one or more post type names.' ) );
		}

		/*
		 * Callers who cannot list users only see public authors, as in the REST users
		 * controller, so the filter is always applied for them. This intentionally excludes
		 * the caller's own account when they have no published posts, which
		 * `core/get-user-info` returns instead.
		 */
		if ( null !== $has_published_posts || ! $can_list_users ) {
			/*
			 * The post types are always resolved here rather than passed as `true`.
			 * WP_User_Query reads `true` as `get_post_types( array( 'public' => true ) )`,
			 * which is not the same as the publicly viewable set the rest of the ability
			 * uses. Resolving here also picks up post types registered or unregistered
			 * after the input schema was built.
			 */
			$public_post_types = $this->get_public_post_types();

			$has_published_posts = is_array( $has_published_posts )
				? array_values( array_intersect( $public_post_types, $has_published_posts ) )
				: $public_post_types;

			if ( empty( $has_published_posts ) ) {
				return $this->prepare_output( array(), 0, 0 );
			}

			$query_args['has_published_posts'] = $has_published_posts;
		}

		$query = new WP_User_Query( $query_args );

		/*
		 * The rows and the totals come from the same query, so they agree. As in the REST
		 * users controller, rows are not filtered by site membership afterwards: on
		 * multisite, WP_User_Query already limits the query to members of the current site.
		 */
		$total_users = $query->get_total();
		$total_pages = (int) ceil( $total_users / $per_page );

		/*
		 * A page past the last one does not exist, so report it as not found instead of
		 * returning a bare empty list. A genuinely empty result set still returns zero
		 * totals and no error.
		 */
		if ( $total_users > 0 && $page > $total_pages ) {
			return $this->invalid_page_number_error();
		}

		$users = array();
		foreach ( $query->get_results() as $user ) {
			if ( ! $user instanceof WP_User ) {
				continue;
			}

			$users[] = $this->format_user( $user, $fields );
		}

		return $this->prepare_output( $users, $total_users, $total_pages );
	}

	/**
	 * Executes the `core/user-create` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input Optional. The ability input, as prepared by WP_Ability::execute(). Default empty array.
	 * @return array<string, mixed>|WP_Error The new user, or a WP_Error on failure.
	 */
	private function execute_user_create( array $input = array() ) {
		/** @var User_Write_Data $data */
		$data  = $this->get_input_object( $input, 'data' ) ?? array();
		$roles = null;
		if ( array_key_exists( 'roles', $data ) ) {
			$roles = $this->check_roles( $data['roles'], null );
			if ( is_wp_error( $roles ) ) {
				return $roles;
			}
		}

		$error = $this->check_attributes( $data, null );
		if ( $error ) {
			return $error;
		}

		$username = $data['username'] ?? '';
		$email    = $data['email'] ?? '';
		$password = wp_generate_password( 24 );
		$profile  = $this->get_profile_userdata( $data );

		if ( is_multisite() ) {
			$signup = wpmu_validate_user_signup( $username, $email );
			if ( is_wp_error( $signup['errors'] ) && $signup['errors']->has_errors() ) {
				$params = array(
					'user_name'  => 'data[username]',
					'user_email' => 'data[email]',
				);
				foreach ( $params as $code => $param ) {
					if ( in_array( $code, $signup['errors']->get_error_codes(), true ) ) {
						return $this->invalid_attribute_error( $param, $signup['errors']->get_error_message( $code ) );
					}
				}

				return $this->invalid_attribute_error( 'data', $signup['errors']->get_error_message() );
			}

			$user_id = wpmu_create_user( $username, $password, $email );
			if ( ! $user_id ) {
				return $this->create_failed_error();
			}

			$result = empty( $profile ) ? true : wp_update_user( array( 'ID' => $user_id ) + $profile );
			if ( ! is_wp_error( $result ) ) {
				$result = add_user_to_blog( get_current_blog_id(), $user_id, '' );
			}

			if ( is_wp_error( $result ) ) {
				/*
				 * Undo the network account this call created, and only that one, so a failed
				 * call leaves the number of users unchanged. The first error is returned
				 * whatever the cleanup returns.
				 */
				require_once ABSPATH . 'wp-admin/includes/ms.php';
				wpmu_delete_user( $user_id );

				return $this->save_error( $result, array_keys( $data ) );
			}
		} else {
			$userdata = array(
				'user_login' => wp_slash( $username ),
				'user_email' => wp_slash( $email ),
				'user_pass'  => $password,
			) + $profile;

			// The roles are assigned after wp_insert_user(), so the user never holds the default role.
			if ( null !== $roles ) {
				$userdata['role'] = '';
			}

			$user_id = wp_insert_user( $userdata );
			if ( is_wp_error( $user_id ) ) {
				return $this->save_error( $user_id, array_keys( $data ) );
			}
			if ( ! $user_id ) {
				return $this->create_failed_error();
			}
		}

		if ( null !== $roles ) {
			$this->set_user_roles( $user_id, $roles );
		}

		wp_send_new_user_notifications( $user_id, 'both' );

		return $this->format_written_user( $user_id, $input );
	}

	/**
	 * Executes the `core/user-update` ability.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input Optional. The ability input, as prepared by WP_Ability::execute(). Default empty array.
	 * @return array<string, mixed>|WP_Error The updated user, or a WP_Error on failure.
	 */
	private function execute_user_update( array $input = array() ) {
		$where  = $this->get_input_object( $input, 'where' ) ?? array();
		$target = $this->get_target_user( $where['id'] ?? null );
		if ( ! $target ) {
			return $this->not_found_error();
		}

		/** @var User_Write_Data $data */
		$data = $this->get_input_object( $input, 'data' ) ?? array();

		$roles = null;
		if ( array_key_exists( 'roles', $data ) ) {
			$roles = $this->check_roles( $data['roles'], $target );
			if ( is_wp_error( $roles ) ) {
				return $roles;
			}
		}

		$error = $this->check_attributes( $data, $target );
		if ( $error ) {
			return $error;
		}

		// wp_update_user() never receives a role or a username.
		$userdata = $this->get_profile_userdata( $data );
		if ( array_key_exists( 'email', $data ) ) {
			$userdata['user_email'] = wp_slash( $data['email'] );
		}

		if ( ! empty( $userdata ) ) {
			$result = wp_update_user( array( 'ID' => $target->ID ) + $userdata );
			if ( is_wp_error( $result ) ) {
				return $this->save_error( $result, array_keys( $data ) );
			}
		}

		if ( null !== $roles ) {
			$this->set_user_roles( $target->ID, $roles );
		}

		return $this->format_written_user( $target->ID, $input );
	}

	/**
	 * Executes the `core/user-delete` ability.
	 *
	 * On multisite, the user is removed from the current site, and the network account stays.
	 *
	 * `permanent` has to name what the site does: true on a single site, where the account
	 * is deleted and cannot be restored, and false on multisite. The other value is refused.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input Optional. The ability input, as prepared by WP_Ability::execute(). Default empty array.
	 * @return array<string, string>|WP_Error The outcome, or a WP_Error on failure.
	 */
	private function execute_user_delete( array $input = array() ) {
		$where  = $this->get_input_object( $input, 'where' ) ?? array();
		$target = $this->get_target_user( $where['id'] ?? null );
		if ( ! $target ) {
			return $this->not_found_error();
		}

		// Intentionally strict: nobody deletes or removes themselves, network administrators included.
		if ( get_current_user_id() === $target->ID ) {
			return new WP_Error(
				'user_cannot_delete',
				is_multisite() ? __( 'You cannot remove the current user.' ) : __( 'You cannot delete the current user.' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// The caller states whether the delete is final, and only the value the site supports is taken.
		$permanent = ! empty( $input['permanent'] );
		if ( is_multisite() && $permanent ) {
			return new WP_Error(
				'user_delete_not_supported',
				__( 'Users cannot be deleted on multisite. Set `permanent` to false to remove the user from the current site.' ),
				array( 'status' => 501 )
			);
		}
		if ( ! is_multisite() && ! $permanent ) {
			return new WP_Error(
				'user_trash_not_supported',
				__( 'Users do not support trashing. Set `permanent` to true to delete the user.' ),
				array( 'status' => 501 )
			);
		}

		// A `reassign` of false or null reassigns no content. Every other value must be a valid user ID.
		$reassign = $input['reassign'] ?? null;
		if ( false === $reassign ) {
			$reassign = null;
		} elseif ( null !== $reassign || ! array_key_exists( 'reassign', $input ) ) {
			$reassign_user = is_int( $reassign ) && $reassign >= 1 ? get_userdata( $reassign ) : false;

			/*
			 * Intentionally strict: on multisite, the user who takes over the content must be a
			 * member of the current site, although the removal would hand it to any user.
			 */
			if ( ! $reassign_user || $reassign_user->ID === $target->ID || ! is_user_member_of_blog( $reassign_user->ID ) ) {
				return $this->invalid_attribute_error( 'reassign', __( 'Invalid user ID for reassignment.' ), 'user_invalid_reassign' );
			}

			$reassign = $reassign_user->ID;
		}

		// The outcome is read from the database, not from the return value of the deletion.
		if ( is_multisite() ) {
			remove_user_from_blog( $target->ID, get_current_blog_id(), $reassign ?? 0 );

			$outcome = 'removed';
			$done    = ! is_user_member_of_blog( $target->ID );
		} else {
			// wp_delete_user() deletes the links of the user with wp_delete_link() when nothing is reassigned.
			require_once ABSPATH . 'wp-admin/includes/bookmark.php';
			require_once ABSPATH . 'wp-admin/includes/user.php';

			wp_delete_user( $target->ID, $reassign );

			$outcome = 'deleted';
			$done    = ! get_userdata( $target->ID );
		}

		if ( ! $done ) {
			return new WP_Error(
				'user_delete_failed',
				__( 'The user cannot be deleted.' ),
				array( 'status' => 500 )
			);
		}

		return array( 'outcome' => $outcome );
	}

	/**
	 * Looks up the user to update or delete.
	 *
	 * The ID is parsed as the integer schema reads it. On multisite, a user who is not a
	 * member of the current site is not returned, for every caller, so it cannot be told
	 * apart from an ID that does not exist.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $id The `where.id` input, which is not prepared in the permission callbacks.
	 * @return WP_User|null The user, or null when the ID is invalid or the user is not a member of the current site.
	 */
	private function get_target_user( $id ): ?WP_User {
		$id   = $this->parse_filter_int( $id, 1 );
		$user = null !== $id ? get_userdata( $id ) : false;

		return $user && is_user_member_of_blog( $user->ID ) ? $user : null;
	}

	/**
	 * Checks the roles to assign.
	 *
	 * Checks each role in list order, since a role can be unregistered after the input
	 * schema was built. Whether the caller can assign the roles is checked by the permission
	 * callbacks, see {@see self::can_assign_roles()}.
	 *
	 * On update, an empty list removes every role of the user.
	 *
	 * @since 7.3.0
	 *
	 * @param string[]     $roles  The `roles` input.
	 * @param WP_User|null $target The user to update, or null on create.
	 * @return string[]|WP_Error The roles, or a WP_Error for the first role that does not exist.
	 */
	private function check_roles( array $roles, ?WP_User $target ) {
		/*
		 * Intentionally strict: nobody removes all of their own roles, network administrators
		 * included, as on the Users screen.
		 */
		if ( $target && empty( $roles ) && get_current_user_id() === $target->ID ) {
			return new WP_Error(
				'user_cannot_assign_role',
				__( 'Sorry, you cannot remove your own role.' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$checked = array();
		foreach ( $roles as $role ) {
			if ( ! get_role( $role ) ) {
				return $this->invalid_attribute_error(
					'data[roles]',
					/* translators: %s: Role key. */
					sprintf( __( 'The role %s does not exist.' ), $role )
				);
			}

			$checked[] = $role;
		}

		return $checked;
	}

	/**
	 * Checks the attributes to save, in a fixed order.
	 *
	 * Some checks need the value as wp_insert_user() or wp_update_user() would store it,
	 * so they sanitize the value the same way first. A value that becomes empty, is too
	 * long, or is already in use returns an error. Every other value is saved as sanitized.
	 *
	 * To get that value, the checks apply the `pre_user_email`, `pre_user_display_name`,
	 * `pre_user_nicename` and `pre_user_url` filters. wp_insert_user() applies them again,
	 * so each of these filters runs twice.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $data   The `data` input.
	 * @param WP_User|null $target The user to update, or null on create.
	 * @return WP_Error|null A WP_Error for the first attribute that cannot be saved, or null.
	 *
	 * @phpstan-param User_Write_Data $data
	 */
	private function check_attributes( array $data, ?WP_User $target ): ?WP_Error {
		$properties = $this->get_user_data_properties( null === $target );

		if ( ! $target ) {
			$username = $data['username'] ?? null;

			/*
			 * Intentionally strict: a username that strict sanitizing would change is refused,
			 * also when a filter of validate_username() accepts it.
			 */
			if ( ! is_string( $username ) || sanitize_user( $username, true ) !== $username || ! validate_username( $username ) ) {
				return $this->invalid_attribute_error( 'data[username]', __( 'This username is invalid because it uses illegal characters. Please enter a valid username.' ) );
			}

			/** This filter is documented in wp-includes/user.php */
			$illegal_logins = array_map(
				static fn( $login ): string => is_scalar( $login ) ? strtolower( (string) $login ) : '',
				(array) apply_filters( 'illegal_user_logins', array() )
			);
			if ( in_array( strtolower( $username ), $illegal_logins, true ) ) {
				return $this->invalid_attribute_error( 'data[username]', __( 'Sorry, that username is not allowed.' ) );
			}

			if ( username_exists( $username ) ) {
				return $this->invalid_attribute_error( 'data[username]', __( 'Sorry, that username already exists!' ), 'user_exists' );
			}
		}

		if ( array_key_exists( 'email', $data ) ) {
			/*
			 * Intentionally strict: an address that wp_insert_user() would store differently from
			 * the address sent is refused, rather than stored changed. The `pre_user_email` filter
			 * runs here and again in wp_insert_user().
			 */
			/** This filter is documented in wp-includes/user.php */
			if ( wp_unslash( apply_filters( 'pre_user_email', wp_slash( $data['email'] ) ) ) !== $data['email'] ) {
				return $this->invalid_attribute_error( 'data[email]', __( 'Invalid email address.' ) );
			}

			// The address of another user is refused, the target's own is not.
			$email_user_id = email_exists( $data['email'] );
			if ( $email_user_id && ( ! $target || $email_user_id !== $target->ID ) ) {
				return $this->invalid_attribute_error( 'data[email]', __( 'Sorry, that email address is already used!' ), 'user_exists' );
			}
		}

		if ( array_key_exists( 'name', $data ) ) {
			/*
			 * Intentionally strict: the name is counted as wp_insert_user() would store it, and
			 * refused when that is empty or past the column size, rather than saved empty or cut short.
			 */
			/** This filter is documented in wp-includes/user.php */
			$name  = wp_unslash( apply_filters( 'pre_user_display_name', wp_slash( $data['name'] ) ) );
			$error = $this->get_validation_error( 'data[name]', $name, $properties['name'] );
			if ( $error ) {
				return $error;
			}
		}

		if ( array_key_exists( 'nickname', $data ) ) {
			// Intentionally strict: a nickname with nothing left after sanitizing is refused rather than saved empty.
			$error = $this->get_validation_error( 'data[nickname]', sanitize_text_field( $data['nickname'] ), $properties['nickname'] );
			if ( $error ) {
				return $error;
			}
		}

		if ( array_key_exists( 'slug', $data ) ) {
			/*
			 * The slug is cleaned with sanitize_title() first, and wp_insert_user() receives that
			 * cleaned value, so a character such as a slash is saved as a hyphen rather than removed.
			 * The checks run on what wp_insert_user() stores from the cleaned value.
			 */
			/** This filter is documented in wp-includes/user.php */
			$slug = (string) apply_filters( 'pre_user_nicename', sanitize_title( sanitize_user( wp_slash( sanitize_title( $data['slug'] ) ), true ) ) );
			if ( '' === $slug ) {
				return $this->invalid_attribute_error( 'data[slug]', __( 'Invalid slug.' ) );
			}

			if ( mb_strlen( $slug ) > 50 ) {
				return $this->invalid_attribute_error( 'data[slug]', __( 'Nicename may not be longer than 50 characters.' ) );
			}

			// Intentionally strict: the slug of another user is refused rather than saved with a numeric suffix.
			$slug_user = get_user_by( 'slug', $slug );
			if ( $slug_user && ( ! $target || $slug_user->ID !== $target->ID ) ) {
				return $this->invalid_attribute_error( 'data[slug]', __( 'Sorry, that slug is already used by another user.' ), 'user_exists' );
			}
		}

		if ( array_key_exists( 'url', $data ) && '' !== $data['url'] ) {
			/** This filter is documented in wp-includes/user.php */
			$url = (string) apply_filters( 'pre_user_url', wp_slash( $data['url'] ) );

			// Intentionally strict: a URL with nothing left after sanitizing is refused rather than saved empty.
			if ( '' === $url ) {
				return $this->invalid_attribute_error( 'data[url]', __( 'Invalid URL.' ) );
			}

			if ( mb_strlen( $url ) > 100 ) {
				return $this->invalid_attribute_error( 'data[url]', __( 'User URL may not be longer than 100 characters.' ) );
			}
		}

		if ( array_key_exists( 'locale', $data ) ) {
			// The locales are read again here, since a language can be removed after the schema was built.
			$error = $this->get_validation_error( 'data[locale]', $data['locale'], $properties['locale'] );
			if ( $error ) {
				return $error;
			}
		}

		return null;
	}

	/**
	 * Builds the user data for wp_insert_user() or wp_update_user() from the profile attributes.
	 *
	 * Values are slashed, since both functions expect slashed data. The slug is cleaned with
	 * sanitize_title() first, the same cleaned value its checks start from.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $data The `data` input.
	 * @return array<string, mixed> The user data, keyed as wp_insert_user() expects.
	 *
	 * @phpstan-param User_Write_Data $data
	 */
	private function get_profile_userdata( array $data ): array {
		$userdata = array();
		foreach ( self::PROFILE_ATTRIBUTES as $name => $key ) {
			if ( array_key_exists( $name, $data ) ) {
				$userdata[ $key ] = wp_slash( $data[ $name ] );
			}
		}

		if ( array_key_exists( 'slug', $data ) ) {
			$userdata['user_nicename'] = wp_slash( sanitize_title( $data['slug'] ) );
		}

		return $userdata;
	}

	/**
	 * Assigns exactly the given roles to a user, in the given order.
	 *
	 * @since 7.3.0
	 *
	 * @param int      $user_id The user ID.
	 * @param string[] $roles   The roles. An empty list removes every role.
	 */
	private function set_user_roles( int $user_id, array $roles ): void {
		$user = new WP_User( $user_id );
		$user->set_role( (string) array_shift( $roles ) );
		foreach ( $roles as $role ) {
			$user->add_role( $role );
		}
	}

	/**
	 * Formats a user that was just written.
	 *
	 * @since 7.3.0
	 *
	 * @param int          $user_id The user ID.
	 * @param array<mixed> $input   The ability input.
	 * @return array<string, mixed> The formatted user data.
	 */
	private function format_written_user( int $user_id, array $input ): array {
		/*
		 * Intentionally strict: a caller who may neither edit this user nor list users gets
		 * the ID only, so a write never shows a user that the caller could not otherwise read.
		 */
		if ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) && ! current_user_can( 'list_users' ) ) {
			return array( 'id' => $user_id );
		}

		return $this->format_user( new WP_User( $user_id ), $this->normalize_fields( $input ) );
	}

	/**
	 * Builds the error to return for an error from wp_insert_user() or wp_update_user().
	 *
	 * An error about an attribute that was sent is reported for that attribute. Every
	 * other error keeps its code, message and data, carries no `params`, and gets status
	 * 500 when it has no status yet.
	 *
	 * @since 7.3.0
	 *
	 * @param WP_Error $error The error that wp_insert_user() or wp_update_user() returned.
	 * @param string[] $sent  The names of the attributes that were sent.
	 * @return WP_Error The error to return.
	 */
	private function save_error( WP_Error $error, array $sent ): WP_Error {
		$attributes = array(
			'existing_user_login'    => 'username',
			'empty_user_login'       => 'username',
			'user_login_too_long'    => 'username',
			'invalid_username'       => 'username',
			'existing_user_email'    => 'email',
			'empty_user_nicename'    => 'slug',
			'user_nicename_too_long' => 'slug',
			'user_url_too_long'      => 'url',
		);

		$code      = (string) $error->get_error_code();
		$attribute = $attributes[ $code ] ?? '';

		// Without a slug, wp_insert_user() builds the slug from the username.
		if ( 'empty_user_nicename' === $code && ! in_array( 'slug', $sent, true ) ) {
			$attribute = 'username';
		}

		if ( in_array( $attribute, $sent, true ) ) {
			return $this->invalid_attribute_error(
				"data[{$attribute}]",
				$error->get_error_message(),
				str_starts_with( $code, 'existing_' ) ? 'user_exists' : 'user_invalid_attribute'
			);
		}

		$data = $error->get_error_data();
		$error->add_data( array_merge( array( 'status' => 500 ), is_array( $data ) ? $data : array() ) );

		return $error;
	}

	/**
	 * Returns the locales that can be assigned to a user: the site default, `en_US`, and the installed languages.
	 *
	 * @since 7.3.0
	 *
	 * @return string[] The locales.
	 */
	private function get_locales(): array {
		return array_values( array_unique( array_merge( array( '', 'en_US' ), get_available_languages() ) ) );
	}

	/**
	 * Reads an object member of the input, such as `where` or `pagination`.
	 *
	 * Accepts what schema validation reads as an object: an array, a `stdClass`, or an
	 * empty string. Only the REST run controller converts input to the schema types, so
	 * callers that bypass it, such as a direct WP_Ability::execute() call, can pass any of them.
	 *
	 * @since 7.2.0
	 *
	 * @param array<mixed> $input The ability input.
	 * @param string       $key   The member name.
	 * @return array<mixed>|null The member as an array, an empty array when it is omitted,
	 *                           or null when it is not an object.
	 */
	private function get_input_object( array $input, string $key ): ?array {
		if ( ! array_key_exists( $key, $input ) ) {
			return array();
		}

		return rest_is_object( $input[ $key ] ) ? rest_sanitize_object( $input[ $key ] ) : null;
	}

	/**
	 * Parses a raw input value into an integer of at least a minimum, or null when invalid.
	 *
	 * Accepts the whole numbers that the integer schema accepts: native integers, floats such
	 * as the 2.0 that JSON encoders produce, and integer strings such as "2", "2.0", or "+2".
	 * Only the REST run controller converts input to the schema types, so other callers, such
	 * as the MCP adapter or a direct WP_Ability::execute() call, pass them on unconverted.
	 * Anything else, such as a fraction, is rejected rather than coerced: a malformed ID would
	 * otherwise resolve to another user.
	 *
	 * @since 7.2.0
	 *
	 * @param mixed $value The raw input value.
	 * @param int   $min   The smallest acceptable value.
	 * @return int|null The parsed integer, or null when the value is not an integer >= $min.
	 */
	private function parse_filter_int( $value, int $min ): ?int {
		if ( is_int( $value ) ) {
			return $value >= $min ? $value : null;
		}

		if ( is_string( $value ) && '' !== $value && ctype_digit( $value ) ) {
			$int = (int) $value;

			return $int >= $min ? $int : null;
		}

		if ( ! rest_is_integer( $value ) ) {
			return null;
		}

		/*
		 * Other whole numbers are read as floats, which hold every integer only up to 2 ** 53.
		 * Past that, the value may not be the one that was sent, and casting a float beyond the
		 * integer range wraps it to an arbitrary integer, such as the ID of another user.
		 */
		$number = (float) $value;

		return $number >= $min && $number <= 2 ** 53 ? (int) $number : null;
	}

	/**
	 * Returns publicly viewable post types.
	 *
	 * Uses {@see is_post_type_viewable()} rather than the `public` registration
	 * argument, since `public` alone does not guarantee a post type is viewable
	 * on the front end. Deliberately resolved on every call rather than cached:
	 * post types can be unregistered or re-registered with different arguments
	 * between the ability being registered and the ability being used.
	 *
	 * @since 7.2.0
	 *
	 * @return string[] Publicly viewable post type names.
	 */
	private function get_public_post_types(): array {
		return array_values( array_filter( get_post_types(), 'is_post_type_viewable' ) );
	}

	/**
	 * Returns the requested field paths, or the default fields when none are given.
	 *
	 * An empty or absent `fields` value selects the fields in {@see self::DEFAULT_FIELDS}.
	 * Otherwise the requested paths are returned. The input schema has already
	 * validated them against the paths from {@see WP_Abilities_Utils::get_field_paths()} before the
	 * ability executes, and {@see self::format_user()} ignores any other path.
	 *
	 * The `id` field is always included, matching the REST users controller
	 * where `id` is present in every context. This also guarantees the result
	 * is never empty, so it always serializes as a JSON object.
	 *
	 * @since 7.2.0
	 *
	 * @param array<mixed> $input The ability input.
	 * @return string[] List of requested field paths.
	 */
	private function normalize_fields( array $input ): array {
		$fields = isset( $input['fields'] ) ? $this->normalize_string_list( $input['fields'] ) : array();
		if ( empty( $fields ) ) {
			$fields = self::DEFAULT_FIELDS;
		}

		if ( ! in_array( 'id', $fields, true ) ) {
			array_unshift( $fields, 'id' );
		}

		return $fields;
	}

	/**
	 * Returns the user field definitions, keyed by field name in output order.
	 *
	 * This is the single source of truth for the ability's user fields: the output
	 * schema uses the definitions directly, while the input schema `fields` enum lists
	 * each field, followed by the path of each of its sub-fields, such as
	 * `registered.gmt`. The field set is deliberately unconditional:
	 * the registered schemas are a registration-time snapshot, so conditional
	 * availability (such as `avatar_urls` honoring the `show_avatars` option) is
	 * enforced per call in {@see self::format_user()} instead of here, where the
	 * option could change between registration and use.
	 *
	 * @since 7.2.0
	 *
	 * @return array<string, array<string, mixed>> User field definitions.
	 */
	private function get_user_properties(): array {
		return array(
			'id'          => array(
				'type'        => 'integer',
				'description' => __( 'The user ID.' ),
			),
			'name'        => array(
				'type'        => 'string',
				'description' => __( 'The display name for the user.' ),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'Description of the user. Present when the current user can view it.' ),
			),
			'url'         => array(
				/*
				 * Unlike the REST users controller, `url` declares no `uri` format. It is
				 * empty for users without a website, and clients that check formats,
				 * such as the abilities JS client when it re-validates the output, would
				 * reject the empty string and fail the whole call.
				 */
				'type'        => 'string',
				'description' => __( 'URL of the user. Present when the current user can view it.' ),
			),
			'link'        => array(
				'type'        => 'string',
				'format'      => 'uri',
				'description' => __( 'Author archive URL for the user.' ),
			),
			'slug'        => array(
				'type'        => 'string',
				'description' => __( 'An alphanumeric identifier for the user.' ),
			),
			'avatar_urls' => array(
				'type'                 => 'object',
				'description'          => __( 'Avatar URLs for the user, keyed by image size in pixels. A size is null when no avatar URL can be resolved for it. Present when the show_avatars option is enabled.' ),
				'additionalProperties' => array(
					'type'   => array( 'string', 'null' ),
					'format' => 'uri',
				),
			),
			'username'    => array(
				'type'        => 'string',
				'description' => __( 'Login name for the user. Present when the current user can view it.' ),
			),
			'email'       => array(
				'type'        => array( 'string', 'null' ),
				'format'      => 'email',
				'description' => __( 'The email address for the user. Null when the user has no stored address, or when the stored address is not a valid email. Present when the current user can view it.' ),
			),
			'first_name'  => array(
				'type'        => 'string',
				'description' => __( 'First name for the user. Present when the current user can view it.' ),
			),
			'last_name'   => array(
				'type'        => 'string',
				'description' => __( 'Last name for the user. Present when the current user can view it.' ),
			),
			'nickname'    => array(
				'type'        => 'string',
				'description' => __( 'The nickname for the user. Present when the current user can view it.' ),
			),
			'locale'      => array(
				'type'        => 'string',
				'description' => __( 'Locale for the user. Present when the current user can view it.' ),
			),
			'registered'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'site' => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'date-time',
						'description' => __( "The registration date, in ISO 8601 format using the site's timezone. Null when the stored date is not a valid date." ),
					),
					'gmt'  => array(
						'type'        => array( 'string', 'null' ),
						'format'      => 'date-time',
						'description' => __( 'The registration date, in ISO 8601 format as GMT. Null when the stored date is not a valid date.' ),
					),
				),
				'description'          => __( 'The registration date for the user. Present when the current user can view it.' ),
			),
			'roles'       => array(
				'type'        => 'array',
				'description' => __( 'Roles assigned to the user. Present when the current user can view them.' ),
				/*
				 * Output roles are not pinned to an enum. The schema is a
				 * registration-time snapshot, but a role can be registered after
				 * registration and still be held by a returned user; a snapshot enum
				 * would reject that legitimate value during output validation and
				 * fail the whole call. This also matches the REST users controller,
				 * whose `roles` output items are plain strings.
				 */
				'items'       => array(
					'type' => 'string',
				),
			),
		);
	}

	/**
	 * Checks whether a field path is requested.
	 *
	 * A field such as `registered` is requested when it or one of its paths, such as
	 * `registered.gmt`, is requested, and a path such as `registered.gmt` is requested
	 * when it or its whole field is.
	 *
	 * @since 7.2.0
	 *
	 * @param string   $path   The field path, such as `registered` or `registered.gmt`.
	 * @param string[] $fields The requested field paths.
	 * @return bool Whether the field path is requested.
	 */
	private function is_field_requested( string $path, array $fields ): bool {
		return rest_is_field_included( $path, $fields );
	}

	/**
	 * Normalizes a mixed value into a list of user IDs.
	 *
	 * Accepts a list, a single ID, or a comma-separated string, which it parses with
	 * wp_parse_list(), as schema validation does. Each item is read with parse_filter_int(),
	 * so an item that is not a whole number of at least 1, such as a fraction or a negative
	 * number, is dropped rather than truncated or made positive, which would read it as the
	 * ID of another user.
	 *
	 * @since 7.2.0
	 *
	 * @param mixed $value Raw value.
	 * @return int[] Unique user IDs.
	 */
	private function normalize_id_list( $value ): array {
		$items = is_array( $value ) || is_string( $value ) ? wp_parse_list( $value ) : array( $value );
		$ids   = array();
		foreach ( $items as $item ) {
			$ids[] = $this->parse_filter_int( $item, 1 );
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Normalizes a mixed value into a list of strings.
	 *
	 * Accepts arrays and CSV strings, which it parses with wp_parse_list(), as schema
	 * validation does. Schema validation accepts a CSV string for an array, and only the
	 * REST run controller converts input to the schema types, so callers that bypass it,
	 * such as a direct WP_Ability::execute() call, can pass one. Empty and whitespace-only
	 * strings name nothing, so they are dropped, and a list that holds only such strings
	 * comes back empty. Duplicate items need no handling here, because validation has
	 * already rejected them.
	 *
	 * @since 7.2.0
	 *
	 * @param mixed $value Raw value.
	 * @return string[] Normalized strings.
	 */
	private function normalize_string_list( $value ): array {
		if ( ! is_array( $value ) && ! is_string( $value ) ) {
			return array();
		}

		return array_values(
			array_filter(
				wp_parse_list( $value ),
				static fn( $item ) => is_string( $item ) && '' !== trim( $item )
			)
		);
	}

	/**
	 * Normalizes the `has_published_posts` filter.
	 *
	 * Accepts the string and integer forms of `true` alongside the native boolean.
	 * Schema validation accepts them, and only the REST run controller converts input
	 * to the schema types, so callers that bypass it, such as a direct
	 * WP_Ability::execute() call, can pass one.
	 *
	 * @since 7.2.0
	 *
	 * @param array<mixed> $where The `where` filters.
	 * @return bool|string[]|null Normalized query value, or null when omitted.
	 */
	private function normalize_has_published_posts( array $where ) {
		if ( ! array_key_exists( 'has_published_posts', $where ) ) {
			return null;
		}

		$value = $where['has_published_posts'];

		if ( rest_is_boolean( $value ) && rest_sanitize_boolean( $value ) ) {
			return true;
		}

		$post_types = $this->normalize_string_list( $value );

		return empty( $post_types ) ? null : $post_types;
	}

	/**
	 * Builds the input schema for the `core/users-query` ability.
	 *
	 * The input has three members: `where` selects the users, `fields` selects the fields
	 * returned for each user, and `pagination` selects the page of results. The `where`
	 * filters can be combined in any way, and a user must match all of them.
	 *
	 * @since 7.2.0
	 *
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_users_query_input_schema(): array {
		/*
		 * Input enums intentionally reflect roles and post types available at
		 * ability registration time. This makes the schema a stable contract that
		 * developers can filter when registering the ability.
		 */
		$role_names        = array_keys( wp_roles()->roles );
		$public_post_types = $this->get_public_post_types();

		return array(
			'type'                 => 'object',
			'default'              => array(),
			'additionalProperties' => false,
			'properties'           => array(
				'where'      => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'ids'                 => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'description' => __( 'Limit results to users with these IDs. If `pagination.per_page` is omitted, every matching user is returned on the first page.' ),
						),
						'slugs'               => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'description' => __( 'Limit results to users with these slugs. If `pagination.per_page` is omitted, every matching user is returned on the first page.' ),
						),
						'usernames'           => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'maxItems'    => self::MAX_PER_PAGE,
							'items'       => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'description' => __( 'Limit results to users with these usernames. Requires permission to list users. If `pagination.per_page` is omitted, every matching user is returned on the first page.' ),
						),
						'roles'               => array(
							'type'        => 'array',
							'uniqueItems' => true,
							'minItems'    => 1,
							'items'       => array(
								'type' => 'string',
								'enum' => $role_names,
							),
							'description' => __( 'Filter users by one or more roles. Requires permission to list users.' ),
						),
						'has_published_posts' => array(
							'anyOf'       => array(
								// True matches authors of any publicly viewable post type.
								array(
									'type' => 'boolean',
									'enum' => array( true ),
								),
								// A list matches authors of the listed post types.
								array(
									'type'        => 'array',
									'uniqueItems' => true,
									'minItems'    => 1,
									'items'       => array(
										'type' => 'string',
										'enum' => $public_post_types,
									),
								),
							),
							'description' => __( 'Limit results to users with published posts. Use true for all publicly viewable post types, or provide post type names.' ),
						),
					),
					'description'          => __( 'Selects the users to return. Every given filter must match, and a list matches users with any of its values. Results are ordered by username, and values that match no readable user are left out rather than causing an error. If omitted, every readable user is returned. Callers without permission to list users only see public authors, who have published posts in a publicly viewable post type. To read your own profile, use the `core/get-user-info` ability.' ),
				),
				'fields'     => array(
					'type'        => 'array',
					'uniqueItems' => true,
					'items'       => array(
						'type' => 'string',
						'enum' => WP_Abilities_Utils::get_field_paths( $this->get_user_properties() ),
					),
					'default'     => self::DEFAULT_FIELDS,
					'description' => sprintf(
						/* translators: %s: The names of the default fields. */
						__( 'Limit each returned user to these fields. A field such as `registered` returns all of its sub-fields, while a path such as `registered.gmt` returns only that sub-field. If omitted or empty, the default fields are returned: %s. The `id` field is always included, and fields the current user cannot view are omitted rather than causing an error.' ),
						'`' . implode( '`, `', self::DEFAULT_FIELDS ) . '`'
					),
				),
				'pagination' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'page'     => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Page of results to return. Requesting a page beyond the last one is an error. Check `pagination.total_pages` in the result before requesting later pages.' ),
						),
						'per_page' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => self::MAX_PER_PAGE,
							'description' => __( 'Maximum number of users to return per page.' ),
						),
					),
					'description'          => __( 'Selects the page of results to return.' ),
				),
			),
		);
	}

	/**
	 * Builds the output schema for the `core/users-query` ability.
	 *
	 * Every request returns the same shape: a page of users in `items`, and the totals
	 * across all pages in `pagination`.
	 *
	 * @since 7.2.0
	 *
	 * @return array<string, mixed> The output JSON Schema.
	 */
	private function get_users_query_output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'items', 'pagination' ),
			'properties'           => array(
				'items'      => array(
					'type'        => 'array',
					'description' => __( 'The readable users on the requested page.' ),
					'items'       => $this->get_user_item_schema(),
				),
				'pagination' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'total', 'total_pages' ),
					'properties'           => array(
						'total'       => array(
							'type'        => 'integer',
							'description' => __( 'Total number of users matching the request, across all pages.' ),
						),
						'total_pages' => array(
							'type'        => 'integer',
							'description' => __( 'Total number of result pages available for the request.' ),
						),
					),
					'description'          => __( 'The totals of the request, across all pages.' ),
				),
			),
		);
	}

	/**
	 * Formats a user into the ability output shape.
	 *
	 * Fields are selected with {@see self::is_field_requested()}, so `registered` returns
	 * both of its sub-fields, while `registered.site` or `registered.gmt` returns only that
	 * one. Only the requested fields the current user can see are included, except `id`,
	 * which {@see self::normalize_fields()} always requests.
	 *
	 * @since 7.2.0
	 *
	 * @param WP_User  $user   The user object.
	 * @param string[] $fields The requested field paths.
	 * @return array<string, mixed> The formatted user data.
	 */
	private function format_user( WP_User $user, array $fields ): array {
		$can_view_sensitive = get_current_user_id() === $user->ID || current_user_can( 'edit_user', $user->ID );

		$data = array();

		if ( $this->is_field_requested( 'id', $fields ) ) {
			$data['id'] = $user->ID;
		}
		if ( $this->is_field_requested( 'name', $fields ) ) {
			$data['name'] = (string) $user->display_name;
		}
		if ( $this->is_field_requested( 'description', $fields ) ) {
			$data['description'] = (string) $user->description;
		}
		if ( $this->is_field_requested( 'url', $fields ) ) {
			$data['url'] = (string) $user->user_url;
		}
		if ( $this->is_field_requested( 'link', $fields ) ) {
			$data['link'] = (string) get_author_posts_url( $user->ID, $user->user_nicename );
		}
		if ( $this->is_field_requested( 'slug', $fields ) ) {
			$data['slug'] = (string) $user->user_nicename;
		}
		/*
		 * The schemas always declare avatar_urls; availability is enforced here,
		 * since the option can change after the schemas are registered.
		 */
		if ( $this->is_field_requested( 'avatar_urls', $fields ) && get_option( 'show_avatars' ) ) {
			$data['avatar_urls'] = array_map(
				static function ( $url ) {
					return is_string( $url ) ? $url : null;
				},
				rest_get_avatar_urls( $user )
			);
		}

		if ( $can_view_sensitive ) {
			if ( $this->is_field_requested( 'username', $fields ) ) {
				$data['username'] = (string) $user->user_login;
			}
			if ( $this->is_field_requested( 'email', $fields ) ) {
				$data['email'] = is_email( $user->user_email ) ? (string) $user->user_email : null;
			}
			if ( $this->is_field_requested( 'first_name', $fields ) ) {
				$data['first_name'] = (string) $user->first_name;
			}
			if ( $this->is_field_requested( 'last_name', $fields ) ) {
				$data['last_name'] = (string) $user->last_name;
			}
			if ( $this->is_field_requested( 'nickname', $fields ) ) {
				$data['nickname'] = (string) $user->nickname;
			}
			if ( $this->is_field_requested( 'locale', $fields ) ) {
				$data['locale'] = (string) get_user_locale( $user );
			}

			$registered = array();
			if ( $this->is_field_requested( 'registered.site', $fields ) ) {
				$registered['site'] = WP_Abilities_Utils::format_site_date( $user->user_registered );
			}
			if ( $this->is_field_requested( 'registered.gmt', $fields ) ) {
				$registered['gmt'] = WP_Abilities_Utils::format_gmt_date( $user->user_registered );
			}
			if ( ! empty( $registered ) ) {
				$data['registered'] = $registered;
			}
		}

		/*
		 * Roles reveal a user's privilege level, so they are gated like the other
		 * sensitive fields: visible only for the current user or a user the caller
		 * can edit. `list_users` alone (which grants no edit rights) is not enough,
		 * matching the REST users controller, where `roles` is an edit-context
		 * field and rows the caller cannot edit are dropped from collections.
		 */
		if ( $this->is_field_requested( 'roles', $fields ) && $can_view_sensitive ) {
			$data['roles'] = array_values( $user->roles );
		}

		return $data;
	}

	/**
	 * Builds the ability output for a page of formatted users.
	 *
	 * @since 7.2.0
	 *
	 * @param array<int, array<string, mixed>> $items       The formatted users on the page.
	 * @param int                              $total       Total number of users across all pages.
	 * @param int                              $total_pages Total number of pages.
	 * @return array<string, mixed> The ability output.
	 */
	private function prepare_output( array $items, int $total, int $total_pages ): array {
		return array(
			'items'      => $items,
			'pagination' => array(
				'total'       => $total,
				'total_pages' => $total_pages,
			),
		);
	}

	/**
	 * Builds the error for a page past the last page of results.
	 *
	 * A page that does not exist is reported as not found rather than as an empty list,
	 * so callers can tell it apart from a request that matches no users.
	 *
	 * @since 7.2.0
	 *
	 * @return WP_Error The invalid page number error.
	 */
	private function invalid_page_number_error(): WP_Error {
		return new WP_Error(
			'users_invalid_page_number',
			__( 'The page number requested is larger than the number of pages available.' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Builds the error for a filter that cannot be honored.
	 *
	 * As in the REST API's `rest_invalid_param` errors, the error data maps the filter's
	 * input path to the message under `params`, so callers can tell which filter failed
	 * without parsing the translated message.
	 *
	 * @since 7.2.0
	 *
	 * @param string $param   The filter's input path, such as `where[ids]`.
	 * @param string $message The error message.
	 * @return WP_Error The invalid filter error.
	 */
	private function invalid_filter_error( string $param, string $message ): WP_Error {
		return new WP_Error(
			'users_invalid_filter',
			$message,
			array(
				'status' => 400,
				'params' => array( $param => $message ),
			)
		);
	}

	/**
	 * Builds the error for an input value that cannot be applied.
	 *
	 * The error data maps the value's input path to the message under `params`.
	 *
	 * @since 7.3.0
	 *
	 * @param string $param   The input path, such as `data[email]`.
	 * @param string $message The error message.
	 * @param string $code    Optional. The error code. Default 'user_invalid_attribute'.
	 * @return WP_Error The error.
	 */
	private function invalid_attribute_error( string $param, string $message, string $code = 'user_invalid_attribute' ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => 400,
				'params' => array( $param => $message ),
			)
		);
	}

	/**
	 * Validates a value against a schema, and builds the error for it when it fails.
	 *
	 * Used for the checks that the input schema cannot make, such as the length of a value
	 * after sanitizing, so that the error has a schema validation message.
	 *
	 * @since 7.3.0
	 *
	 * @param string               $param  The input path the error is reported for.
	 * @param mixed                $value  The value to validate.
	 * @param array<string, mixed> $schema The schema to validate the value against.
	 * @return WP_Error|null The error, or null when the value is valid.
	 */
	private function get_validation_error( string $param, $value, array $schema ): ?WP_Error {
		$result = rest_validate_value_from_schema( $value, $schema, $param );

		return is_wp_error( $result ) ? $this->invalid_attribute_error( $param, $result->get_error_message() ) : null;
	}

	/**
	 * Builds the error for a user who does not exist or is not a member of the current site.
	 *
	 * @since 7.3.0
	 *
	 * @return WP_Error The not found error.
	 */
	private function not_found_error(): WP_Error {
		return new WP_Error( 'user_not_found', __( 'Invalid user ID.' ), array( 'status' => 404 ) );
	}

	/**
	 * Builds the error for when wp_insert_user() did not create the user.
	 *
	 * @since 7.3.0
	 *
	 * @return WP_Error The error.
	 */
	private function create_failed_error(): WP_Error {
		return new WP_Error( 'user_create_failed', __( 'Error creating new user.' ), array( 'status' => 500 ) );
	}

	/**
	 * Builds the schema of the `fields` input.
	 *
	 * @since 7.3.0
	 *
	 * @param string $description The description of the input.
	 * @return array<string, mixed> The `fields` JSON Schema.
	 */
	private function get_fields_input_schema( string $description ): array {
		return array(
			'type'        => 'array',
			'uniqueItems' => true,
			'items'       => array(
				'type' => 'string',
				'enum' => WP_Abilities_Utils::get_field_paths( $this->get_user_properties() ),
			),
			'description' => $description,
		);
	}

	/**
	 * Builds the schema of the `fields` input of the create and update abilities.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The `fields` JSON Schema.
	 */
	private function get_user_fields_input_schema(): array {
		return $this->get_fields_input_schema(
			sprintf(
				/* translators: %s: The names of the default fields. */
				__( 'Limit the returned user to these fields. A field such as `registered` returns all of its sub-fields, while a path such as `registered.gmt` returns only that sub-field. If omitted or empty, the default fields are returned: %s. The `id` field is always included, and fields the current user cannot view are omitted rather than causing an error.' ),
				'`' . implode( '`, `', self::DEFAULT_FIELDS ) . '`'
			)
		);
	}

	/**
	 * Builds the schema of a user, as returned by the user abilities.
	 *
	 * Only `id` is required, because it is always returned. The other fields are optional
	 * because the `fields` input lets the caller request any subset, and restricted fields
	 * are omitted when unavailable.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The user JSON Schema.
	 */
	private function get_user_item_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => $this->get_user_properties(),
		);
	}

	/**
	 * Builds the schema of the `where` input of the update and delete abilities.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The `where` JSON Schema.
	 */
	private function get_where_id_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'Unique identifier for the user.' ),
				),
			),
			'description'          => __( 'Selects the user. On multisite, only members of the current site can be selected.' ),
		);
	}

	/**
	 * Builds the attribute schemas of the `data` input of the create and update abilities.
	 *
	 * The `roles` and `locale` enums hold the roles and languages available when the
	 * ability is registered. The callbacks check both again, since either can change later.
	 *
	 * @since 7.3.0
	 *
	 * @param bool $is_create Whether the schemas are for the create ability, which also takes a username.
	 * @return array<string, array<string, mixed>> The attribute JSON Schemas, keyed by attribute name.
	 */
	private function get_user_data_properties( bool $is_create ): array {
		$properties = array();
		if ( $is_create ) {
			$properties['username'] = array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 60,
				'description' => is_multisite()
					? __( 'Login name for the user. Only lowercase letters (a-z) and numbers are allowed, with at least 4 characters and at least one letter. It cannot be changed with `core/user-update`.' )
					: __( 'Login name for the user. Only letters (a-z, A-Z), numbers, spaces, and the characters `_`, `.`, `-` and `@` are allowed. It cannot be changed with `core/user-update`.' ),
			);
		}

		$properties += array(
			'email'       => array(
				'type'        => 'string',
				'format'      => 'email',
				'maxLength'   => 100,
				'description' => __( 'The email address for the user.' ),
			),
			'name'        => array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 250,
				'description' => __( 'Display name for the user.' ),
			),
			'first_name'  => array(
				'type'        => 'string',
				'description' => __( 'First name for the user, or an empty string for none.' ),
			),
			'last_name'   => array(
				'type'        => 'string',
				'description' => __( 'Last name for the user, or an empty string for none.' ),
			),
			'nickname'    => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => __( 'The nickname for the user.' ),
			),
			'slug'        => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => $is_create
					? __( 'The name of the user in the author archive URL. It must be unique. Without it, the slug is made from the username.' )
					: __( 'The name of the user in the author archive URL. It must be unique.' ),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'Description of the user, or an empty string for none.' ),
			),
			'url'         => array(
				'type'        => 'string',
				'description' => __( 'URL of the user, or an empty string for none.' ),
			),
			'locale'      => array(
				'type'        => 'string',
				'enum'        => $this->get_locales(),
				'description' => __( 'Locale for the user, or an empty string for the site language.' ),
			),
			'roles'       => array(
				'type'        => 'array',
				'uniqueItems' => true,
				'minItems'    => 1,
				'items'       => array(
					'type' => 'string',
					'enum' => array_keys( wp_roles()->roles ),
				),
				'description' => __( 'Roles assigned to the user.' ),
			),
		);

		// Only an update takes an empty list.
		if ( ! $is_create ) {
			unset( $properties['roles']['minItems'] );
			$properties['roles']['description'] = __( 'Roles assigned to the user. An empty list removes every role: the user stays a member of the site, with no role.' );
		}

		return $properties;
	}

	/**
	 * Builds the input schema for the `core/user-create` ability.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_user_create_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'data' ),
			'properties'           => array(
				'data'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'username', 'email' ),
					'properties'           => $this->get_user_data_properties( true ),
					'description'          => is_multisite()
						? __( 'The attributes of the new user. Without `roles`, the user becomes a member of the current site with no role.' )
						: __( 'The attributes of the new user. Without `roles`, the user gets the default role of the site.' ),
				),
				'fields' => $this->get_user_fields_input_schema(),
			),
		);
	}

	/**
	 * Builds the input schema for the `core/user-update` ability.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_user_update_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'where', 'data' ),
			'properties'           => array(
				'where'  => $this->get_where_id_schema(),
				'data'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'minProperties'        => 1,
					'properties'           => $this->get_user_data_properties( false ),
					'description'          => __( 'The attributes to change. `roles` replaces all roles of the user, and an empty list removes them all.' ),
				),
				'fields' => $this->get_user_fields_input_schema(),
			),
		);
	}

	/**
	 * Builds the input schema for the `core/user-delete` ability.
	 *
	 * @since 7.3.0
	 *
	 * @return array<string, mixed> The input JSON Schema.
	 */
	private function get_user_delete_input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'where', 'reassign', 'permanent' ),
			'properties'           => array(
				'where'     => $this->get_where_id_schema(),
				'reassign'  => array(
					/*
					 * Intentionally strict: 0, an empty string and true are refused rather than read
					 * as reassigning nothing, so the content is only left unassigned when false or null
					 * is sent. False can be sent in a query string, where null cannot.
					 */
					'type'        => array( 'integer', 'boolean', 'null' ),
					'minimum'     => 1,
					'description' => is_multisite()
						? __( 'The ID of the user who takes over the content of the removed user on the current site, or false to leave the content where it is.' )
						: __( 'The ID of the user who takes over the content of the deleted user, or false when no user takes it over. With false, the content is deleted with the account: posts and pages go to the Trash where the site has one, and other content is deleted permanently (media too, unless the site keeps a Trash for media). Posts of a type that is not deleted with its author, such as patterns, stay as they are.' ),
				),
				'permanent' => array(
					'type'        => 'boolean',
					'description' => is_multisite()
						? __( 'Whether the account is deleted permanently. Must be false: the user is removed from the current site, and the account stays in the network.' )
						: __( 'Whether the account is deleted permanently. Must be true: users have no Trash, so the delete cannot be undone.' ),
				),
			),
		);
	}
}
