<?php
/**
 * REST API run controller for Abilities API.
 *
 * @package WordPress
 * @subpackage Abilities_API
 * @since 6.9.0
 */

declare( strict_types = 1 );

/**
 * Core controller used to execute abilities via the REST API.
 *
 * @since 6.9.0
 *
 * @see WP_REST_Controller
 */
class WP_REST_Abilities_V1_Run_Controller extends WP_REST_Controller {

	/**
	 * REST API namespace.
	 *
	 * @since 6.9.0
	 * @var string
	 */
	protected $namespace = 'wp-abilities/v1';

	/**
	 * REST API base route.
	 *
	 * @since 6.9.0
	 * @var string
	 */
	protected $rest_base = 'abilities';

	/**
	 * Registers the routes for ability execution.
	 *
	 * @since 6.9.0
	 *
	 * @see register_rest_route()
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<name>[a-zA-Z0-9\-\/]+?)/run',
			array(
				'args'   => array(
					'name' => array(
						'description' => __( 'Unique identifier for the ability.' ),
						'type'        => 'string',
						'pattern'     => '^[a-zA-Z0-9\-\/]+$',
					),
				),

				// TODO: We register ALLMETHODS because at route registration time, we don't know which abilities
				// exist or their annotations (`destructive`, `idempotent`, `readonly`). This is due to WordPress
				// load order - routes are registered early, before plugins have registered their abilities.
				// This approach works but could be improved with lazy route registration or a different
				// architecture that allows type-specific routes after abilities are registered.
				// This was the same issue that we ended up seeing with the Feature API.
				array(
					'methods'             => WP_REST_Server::ALLMETHODS,
					'callback'            => array( $this, 'execute_ability' ),
					'permission_callback' => array( $this, 'check_ability_permissions' ),
					'args'                => $this->get_run_args(),

					/*
					 * Serve the ability result as returned, so it follows the ability's output
					 * schema whether it is an object, an array, or a scalar value: `_fields`,
					 * `_embed` and response links leave it unchanged.
					 */
					'data_processing'     => false,
				),
				'schema' => array( $this, 'get_run_schema' ),
			)
		);
	}

	/**
	 * Executes an ability.
	 *
	 * @since 6.9.0
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function execute_ability( $request ) {
		$ability = wp_has_ability( $request['name'] ) ? wp_get_ability( $request['name'] ) : null;
		if ( ! $ability ) {
			return new WP_Error(
				'rest_ability_not_found',
				__( 'Ability not found.' ),
				array( 'status' => 404 )
			);
		}

		$input  = $this->get_input_from_request( $request );
		$result = $ability->execute( $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/*
		 * Preserve empty objects when encoding the result as JSON. Preparation can
		 * convert empty PHP arrays to stdClass, also within object results.
		 */
		$result = wp_prepare_json_value_for_client( $result, $ability->get_output_schema() );

		return rest_ensure_response( $result );
	}

	/**
	 * Validates if the HTTP method matches the expected method for the ability based on its annotations.
	 *
	 * Read-only abilities require GET. Destructive and idempotent abilities require PUT for
	 * updates or DELETE for deletes. All other abilities require POST.
	 *
	 * @since 6.9.0
	 * @since 7.3.0 Destructive and idempotent abilities accept PUT for updates, in addition to DELETE for deletes.
	 *
	 * @param string                     $request_method The HTTP method of the request.
	 * @param array<string, (null|bool)> $annotations    The ability annotations.
	 * @return true|WP_Error True on success, or WP_Error object on failure.
	 */
	public function validate_request_method( string $request_method, array $annotations ) {
		$allowed_methods = array( 'POST' );
		if ( ! empty( $annotations['readonly'] ) ) {
			$allowed_methods = array( 'GET' );
		} elseif ( ! empty( $annotations['destructive'] ) && ! empty( $annotations['idempotent'] ) ) {
			/*
			 * Updates and deletes share these annotations. PUT is for updates and carries
			 * the input in a JSON body. DELETE is for deletes and carries the input in the
			 * query string.
			 */
			$allowed_methods = array( 'PUT', 'DELETE' );
		}

		if ( in_array( $request_method, $allowed_methods, true ) ) {
			return true;
		}

		$error_message = __( 'Abilities that perform updates require POST method.' );
		if ( in_array( 'GET', $allowed_methods, true ) ) {
			$error_message = __( 'Read-only abilities require GET method.' );
		} elseif ( in_array( 'PUT', $allowed_methods, true ) ) {
			$error_message = __( 'Idempotent destructive abilities require PUT method for updates or DELETE method for deletes.' );
		}
		return new WP_Error(
			'rest_ability_invalid_method',
			$error_message,
			array( 'status' => 405 )
		);
	}

	/**
	 * Checks if a given request has permission to execute a specific ability.
	 *
	 * @since 6.9.0
	 * @since 7.2.0 Prepares the input read from the raw request.
	 * @since 7.3.0 Rejects POST and PUT input in the query string, and DELETE input in the body.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error True if the request has execution permission, WP_Error object otherwise.
	 */
	public function check_ability_permissions( $request ) {
		$ability = wp_has_ability( $request['name'] ) ? wp_get_ability( $request['name'] ) : null;
		if ( ! $ability || ! $ability->get_meta_item( 'show_in_rest' ) ) {
			return new WP_Error(
				'rest_ability_not_found',
				__( 'Ability not found.' ),
				array( 'status' => 404 )
			);
		}

		$is_valid = $this->validate_request_method(
			$request->get_method(),
			$ability->get_meta_item( 'annotations' )
		);
		if ( is_wp_error( $is_valid ) ) {
			return $is_valid;
		}

		/*
		 * POST and PUT read the input only from the body, and DELETE only from the query string.
		 * Reject input sent in the other place, so that an ability does not silently run with
		 * its default input.
		 */
		$method = $request->get_method();
		if (
			in_array( $method, array( 'POST', 'PUT' ), true ) &&
			isset( $request->get_query_params()['input'] )
		) {
			return new WP_Error(
				'rest_ability_invalid_input_location',
				__( 'POST and PUT requests must send the input in the request body.' ),
				array( 'status' => 400 )
			);
		}
		if (
			'DELETE' === $method &&
			( isset( $request->get_json_params()['input'] ) || isset( $request->get_body_params()['input'] ) )
		) {
			return new WP_Error(
				'rest_ability_invalid_input_location',
				__( 'DELETE requests must send the input in the query string.' ),
				array( 'status' => 400 )
			);
		}

		$input = $ability->prepare_input( $this->get_input_from_request( $request ) );
		if ( is_wp_error( $input ) ) {
			return $this->ensure_error_status( $input, 400 );
		}

		$result = $ability->check_permissions( $input );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => rest_authorization_required_code() ) );
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error(
				'rest_ability_cannot_execute',
				__( 'Sorry, you are not allowed to execute this ability.' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Ensures a WP_Error object carries an HTTP status, adding a default when none is set.
	 *
	 * @since 7.1.0
	 *
	 * @param WP_Error $error  Error object to update.
	 * @param int      $status HTTP status code to add if not already present.
	 * @return WP_Error The error object, with a default status when needed.
	 */
	private function ensure_error_status( WP_Error $error, int $status ): WP_Error {
		$error_data = $error->get_error_data();
		if ( ! is_array( $error_data ) || ! isset( $error_data['status'] ) ) {
			$error->add_data( array( 'status' => $status ) );
		}

		return $error;
	}

	/**
	 * Extracts input parameters from the request.
	 *
	 * @since 6.9.0
	 * @since 7.3.0 Reads POST and PUT input from a form-encoded body when the JSON body has none.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return mixed|null The input parameters.
	 */
	private function get_input_from_request( $request ) {
		if ( in_array( $request->get_method(), array( 'GET', 'DELETE' ), true ) ) {
			// For GET and DELETE requests, look for 'input' query parameter.
			$query_params = $request->get_query_params();
			return $query_params['input'] ?? null;
		}

		// For POST and PUT requests, look for 'input' in the JSON body, then in the form body.
		$json_params = $request->get_json_params();
		$body_params = $request->get_body_params();
		return $json_params['input'] ?? $body_params['input'] ?? null;
	}

	/**
	 * Returns run input unchanged for backward compatibility.
	 *
	 * This method is no longer registered as the input argument sanitizer.
	 *
	 * @since 7.1.0
	 * @deprecated 7.2.0 Input is prepared by `check_ability_permissions()` and `WP_Ability::execute()`.
	 *
	 * @param mixed           $input   Raw input extracted from the request.
	 * @param WP_REST_Request $request Unused. The request object.
	 * @return mixed The unchanged input.
	 */
	public function sanitize_input_for_ability( $input, $request ) {
		_deprecated_function( __METHOD__, '7.2.0' );

		return $input;
	}

	/**
	 * Retrieves the arguments for ability execution endpoint.
	 *
	 * @since 6.9.0
	 *
	 * @return array<string, mixed> Arguments for the run endpoint.
	 */
	public function get_run_args(): array {
		return array(
			'input' => array(
				'description'       => __( 'Input parameters for the ability execution.' ),
				'type'              => array( 'integer', 'number', 'boolean', 'string', 'array', 'object', 'null' ),
				'default'           => null,
				// Keep the raw input for the permission check and execution. This disables default REST coercion.
				'sanitize_callback' => null,
			),
		);
	}

	/**
	 * Retrieves the schema for ability execution endpoint.
	 *
	 * @since 6.9.0
	 *
	 * @return array<string, mixed> Schema for the run endpoint.
	 */
	public function get_run_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'ability-execution',
			'type'       => 'object',
			'properties' => array(
				'result' => array(
					'description' => __( 'The result of the ability execution.' ),
					'type'        => array( 'integer', 'number', 'boolean', 'string', 'array', 'object', 'null' ),
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
				),
			),
		);
	}
}
