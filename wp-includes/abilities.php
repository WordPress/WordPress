<?php
/**
 * Core Abilities registration.
 *
 * @package WordPress
 * @subpackage Abilities_API
 * @since 6.9.0
 */

declare( strict_types = 1 );

require_once __DIR__ . '/abilities/class-wp-abilities-content.php';
require_once __DIR__ . '/abilities/class-wp-abilities-settings.php';
require_once __DIR__ . '/abilities/class-wp-abilities-users.php';

/**
 * Registers the core ability categories.
 *
 * @since 6.9.0
 * @since 7.2.0 Added the `content` category.
 */
function wp_register_core_ability_categories(): void {
	wp_register_ability_category(
		'site',
		array(
			'label'       => __( 'Site' ),
			'description' => __( 'Abilities that retrieve or modify site information and settings.' ),
		)
	);

	wp_register_ability_category(
		'user',
		array(
			'label'       => __( 'User' ),
			'description' => __( 'Abilities that retrieve or modify user information and settings.' ),
		)
	);

	wp_register_ability_category(
		'content',
		array(
			'label'       => __( 'Content' ),
			'description' => __( 'Abilities that retrieve or manage posts and other content.' ),
		)
	);
}

/**
 * Registers the default core abilities.
 *
 * @since 6.9.0
 * @since 7.2.0 Added the `core/content-query`, `core/settings-get`, and `core/users-query` abilities.
 * @since 7.3.0 Added the `core/content-create`, `core/content-update`, `core/content-delete`, and `core/settings-update` abilities.
 *
 * @global wpdb $wpdb WordPress database abstraction object.
 */
function wp_register_core_abilities(): void {
	$category_site = 'site';
	$category_user = 'user';

	$site_info_properties = array(
		'name'        => array(
			'type'        => 'string',
			'title'       => __( 'Site Title' ),
			'description' => __( 'The site title.' ),
		),
		'description' => array(
			'type'        => 'string',
			'title'       => __( 'Tagline' ),
			'description' => __( 'The site tagline.' ),
		),
		'url'         => array(
			'type'        => 'string',
			'title'       => __( 'Site Address (URL)' ),
			'description' => __( 'The public URL where visitors access the site. May differ from the WordPress installation URL.' ),
		),
		'wpurl'       => array(
			'type'        => 'string',
			'title'       => __( 'WordPress Address (URL)' ),
			'description' => __( 'The URL where WordPress core files are served. May differ from the public site URL.' ),
		),
		'admin_email' => array(
			'type'        => 'string',
			'title'       => __( 'Administration Email Address' ),
			'description' => __( 'The site administrator email address.' ),
		),
		'charset'     => array(
			'type'        => 'string',
			'title'       => __( 'Site Charset' ),
			'description' => __( 'The site character encoding.' ),
		),
		'language'    => array(
			'type'        => 'string',
			'title'       => __( 'Site Language' ),
			'description' => __( 'The site locale in dash form (e.g. en-US).' ),
		),
		'version'     => array(
			'type'        => 'string',
			'title'       => __( 'WordPress Version' ),
			'description' => __( 'The WordPress core version running on this site.' ),
		),
	);
	$site_info_fields     = array_keys( $site_info_properties );

	wp_register_ability(
		'core/get-site-info',
		array(
			'label'                 => __( 'Get Site Information' ),
			'description'           => __( 'Returns site information configured in WordPress. By default returns all fields, or optionally a filtered subset.' ),
			'category'              => $category_site,
			'input_schema'          => array(
				'type'                 => 'object',
				'properties'           => array(
					'fields' => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => $site_info_fields,
						),
						'description' => __( 'Optional: Limit response to specific fields. If omitted, all fields are returned.' ),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'         => array(
				'type'                 => 'object',
				'properties'           => $site_info_properties,
				'additionalProperties' => false,
			),
			'execute_callback'      => static function ( $input = array() ) use ( $site_info_fields ): array {
				$input            = rest_sanitize_object( $input );
				$requested_fields = rest_sanitize_array( $input['fields'] ?? array() );
				if ( empty( $requested_fields ) ) {
					$requested_fields = $site_info_fields;
				}

				$result = array();
				foreach ( $requested_fields as $field ) {
					if ( 'language' === $field ) {
						$result[ $field ] = str_replace( '_', '-', get_locale() );
					} else {
						$result[ $field ] = get_bloginfo( $field );
					}
				}

				return $result;
			},
			'required_capabilities' => array( 'manage_options' ),
			'meta'                  => array(
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'public'      => true,
			),
		)
	);

	$user_info_properties = array(
		'id'              => array(
			'type'        => 'integer',
			'title'       => __( 'User ID' ),
			'description' => __( 'Unique identifier for the user.' ),
		),
		'display_name'    => array(
			'type'        => 'string',
			'title'       => __( 'Display Name' ),
			'description' => __( 'Public-facing name selected by the user.' ),
		),
		'user_nicename'   => array(
			'type'        => 'string',
			'title'       => __( 'User Nicename' ),
			'description' => __( 'URL-friendly slug for the user. Defaults to the username.' ),
		),
		'user_login'      => array(
			'type'        => 'string',
			'title'       => __( 'Username' ),
			'description' => __( 'Login identifier for the user. Cannot be changed once set.' ),
		),
		'roles'           => array(
			'type'        => 'array',
			'title'       => __( 'Roles' ),
			'description' => __( 'Roles assigned to the user, such as administrator, editor, author, contributor, or subscriber.' ),
			'items'       => array(
				'type' => 'string',
			),
		),
		'locale'          => array(
			'type'        => 'string',
			'title'       => __( 'Language' ),
			'description' => __( 'Locale code for the user, such as en_US.' ),
		),
		'first_name'      => array(
			'type'        => 'string',
			'title'       => __( 'First Name' ),
			'description' => __( 'Given name.' ),
		),
		'last_name'       => array(
			'type'        => 'string',
			'title'       => __( 'Last Name' ),
			'description' => __( 'Family name.' ),
		),
		'nickname'        => array(
			'type'        => 'string',
			'title'       => __( 'Nickname' ),
			'description' => __( 'Informal name. Defaults to the username.' ),
		),
		'description'     => array(
			'type'        => 'string',
			'title'       => __( 'Biographical Info' ),
			'description' => __( 'User-authored biography. May be empty.' ),
		),
		'user_url'        => array(
			'type'        => 'string',
			'title'       => __( 'Website' ),
			'description' => __( 'Personal website URL.' ),
		),
		'user_email'      => array(
			'type'        => 'string',
			'title'       => __( 'Email' ),
			'description' => __( 'Email address of the user.' ),
		),
		'user_registered' => array(
			'type'                 => 'object',
			'title'                => __( 'Registration Date' ),
			'description'          => __( 'Date the user registered.' ),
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
		),
	);

	// Each field is followed by the paths of its sub-fields, such as `user_registered.gmt`.
	$user_info_fields = array();
	foreach ( $user_info_properties as $field => $schema ) {
		$user_info_fields[] = $field;

		foreach ( array_keys( $schema['properties'] ?? array() ) as $sub_field ) {
			$user_info_fields[] = "{$field}.{$sub_field}";
		}
	}

	// The fields that the ability has returned since WordPress 6.9. Fields added later are returned only on request.
	$user_info_default_fields = array( 'id', 'display_name', 'user_nicename', 'user_login', 'roles', 'locale' );

	wp_register_ability(
		'core/get-user-info',
		array(
			'label'               => __( 'Get User Information' ),
			'description'         => __( 'Returns profile details for the current authenticated user to support personalization, auditing, and access-aware behavior. By default returns only the basic fields. Use `fields` to request others, such as the first name or the email address.' ),
			'category'            => $category_user,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'fields' => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => $user_info_fields,
						),
						'default'     => $user_info_default_fields,
						'description' => sprintf(
							/* translators: %s: The names of the default fields. */
							__( 'Optional: The fields to return. A field such as `user_registered` returns all of its sub-fields, while a path such as `user_registered.gmt` returns only that sub-field. If omitted or empty, the default fields are returned: %s.' ),
							'`' . implode( '`, `', $user_info_default_fields ) . '`'
						),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => $user_info_properties,
				'additionalProperties' => false,
			),
			'execute_callback'    => static function ( $input = array() ) use ( $user_info_default_fields ): array {
				$input            = rest_sanitize_object( $input );
				$requested_fields = rest_sanitize_array( $input['fields'] ?? array() );
				if ( empty( $requested_fields ) ) {
					$requested_fields = $user_info_default_fields;
				}
				$current_user = wp_get_current_user();

				// The `user_registered` column holds the date in GMT. Dates that do not
				// parse, or that fall outside the `date-time` format, are returned as null.
				$registered        = date_create_immutable_from_format( 'Y-m-d H:i:s', (string) $current_user->user_registered, new DateTimeZone( 'UTC' ) );
				$format_registered = static function ( DateTimeZone $timezone ) use ( $registered ): ?string {
					if ( ! $registered ) {
						return null;
					}
					$date = $registered->setTimezone( $timezone )->format( 'c' );
					return false !== rest_parse_date( $date ) ? $date : null;
				};

				$all = array(
					'id'              => $current_user->ID,
					'display_name'    => $current_user->display_name,
					'user_nicename'   => $current_user->user_nicename,
					'user_login'      => $current_user->user_login,
					// Ensure roles are encoded as a JSON array, regardless of their array keys.
					'roles'           => array_values( $current_user->roles ),
					'locale'          => get_user_locale( $current_user ),
					'first_name'      => $current_user->first_name,
					'last_name'       => $current_user->last_name,
					'nickname'        => $current_user->nickname,
					'description'     => $current_user->description,
					'user_url'        => $current_user->user_url,
					'user_email'      => $current_user->user_email,
					'user_registered' => array(
						'site' => $format_registered( wp_timezone() ),
						'gmt'  => $format_registered( new DateTimeZone( 'UTC' ) ),
					),
				);

				// A path such as `user_registered.gmt` returns only that sub-field.
				$all['user_registered'] = array_filter(
					$all['user_registered'],
					static function ( string $key ) use ( $requested_fields ): bool {
						return rest_is_field_included( "user_registered.{$key}", $requested_fields );
					},
					ARRAY_FILTER_USE_KEY
				);

				return array_filter(
					$all,
					static function ( string $field ) use ( $requested_fields ): bool {
						return rest_is_field_included( $field, $requested_fields );
					},
					ARRAY_FILTER_USE_KEY
				);
			},
			'permission_callback' => static function (): bool {
				return is_user_logged_in();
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

	$environment_info_properties = array(
		'environment'    => array(
			'type'        => 'string',
			'title'       => __( 'Environment Type' ),
			'description' => __( 'The site\'s runtime environment classification.' ),
			'enum'        => array( 'production', 'staging', 'development', 'local' ),
		),
		'php_version'    => array(
			'type'        => 'string',
			'title'       => __( 'PHP Version' ),
			'description' => __( 'The PHP runtime version executing WordPress.' ),
		),
		'db_server_info' => array(
			'type'        => 'string',
			'title'       => __( 'Database Server Info' ),
			'description' => __( 'The database server vendor and version string reported by the driver.' ),
		),
		'wp_version'     => array(
			'type'        => 'string',
			'title'       => __( 'WordPress Version' ),
			'description' => __( 'The WordPress core version running on this site.' ),
		),
	);
	$environment_info_fields     = array_keys( $environment_info_properties );

	wp_register_ability(
		'core/get-environment-info',
		array(
			'label'                 => __( 'Get Environment Info' ),
			'description'           => __( 'Returns core details about the site\'s runtime context for diagnostics and compatibility (environment, PHP runtime, database server info, WordPress version). By default returns all fields, or optionally a filtered subset.' ),
			'category'              => $category_site,
			'input_schema'          => array(
				'type'                 => 'object',
				'properties'           => array(
					'fields' => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => $environment_info_fields,
						),
						'description' => __( 'Optional: Limit response to specific fields. If omitted, all fields are returned.' ),
					),
				),
				'additionalProperties' => false,
				'default'              => array(),
			),
			'output_schema'         => array(
				'type'                 => 'object',
				'properties'           => $environment_info_properties,
				'additionalProperties' => false,
			),
			'execute_callback'      => static function ( $input = array() ) use ( $environment_info_fields ): array {
				global $wpdb;

				$input = rest_sanitize_object( $input );
				/** @var array{ fields?: string[]|string } $input */
				$requested_fields = rest_sanitize_array( $input['fields'] ?? array() );
				if ( empty( $requested_fields ) ) {
					$requested_fields = $environment_info_fields;
				}

				$db_server_info = '';
				if ( method_exists( $wpdb, 'db_server_info' ) ) {
					$db_server_info = $wpdb->db_server_info() ?? '';
				}

				$all = array(
					'environment'    => wp_get_environment_type(),
					'php_version'    => phpversion(),
					'db_server_info' => $db_server_info,
					'wp_version'     => get_bloginfo( 'version' ),
				);

				return array_intersect_key( $all, array_flip( $requested_fields ) );
			},
			'required_capabilities' => array( 'view_site_health_checks' ),
			'meta'                  => array(
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'public'      => true,
			),
		)
	);

	// Register the settings abilities (`core/settings-get` and `core/settings-update`).
	( new WP_Abilities_Settings() )->register();

	// Register the user abilities (currently the read-only `core/users-query`).
	( new WP_Abilities_Users() )->register();

	// Register the content abilities (query, create, update, and delete).
	( new WP_Abilities_Content() )->register();
}
