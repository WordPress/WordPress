<?php
/**
 * Abilities API: WP_Abilities_Utils class.
 *
 * @package WordPress
 * @subpackage Abilities API
 * @since 7.3.0
 */

declare( strict_types = 1 );

/**
 * Core class with the helpers that the core abilities share.
 *
 * This class is for internal core usage and is not supposed to be used by extenders
 * (plugins and/or themes). Its helpers may become part of the public API later.
 *
 * @since 7.3.0
 *
 * @access private
 */
final class WP_Abilities_Utils {

	/**
	 * Returns the field paths that the `fields` input of an ability accepts, in output order.
	 *
	 * Each field is followed by the path of each sub-field its schema declares, such as
	 * `title`, `title.raw` and `title.rendered`. To check whether a path is requested, use
	 * rest_is_field_included(): a field includes all of its sub-fields, while a sub-field
	 * path includes only that sub-field.
	 *
	 * @since 7.3.0
	 *
	 * @param array<string, array<string, mixed>> $properties The schemas of the fields, keyed by field name.
	 * @return list<string> The field paths.
	 */
	public static function get_field_paths( array $properties ): array {
		$paths = array();
		foreach ( $properties as $name => $schema ) {
			$paths[] = $name;

			foreach ( array_keys( (array) ( $schema['properties'] ?? array() ) ) as $sub_field ) {
				$paths[] = "{$name}.{$sub_field}";
			}
		}

		return $paths;
	}

	/**
	 * Builds the schema of the `fields` input of an ability.
	 *
	 * @since 7.3.0
	 *
	 * @param array<string, array<string, mixed>> $properties     The schemas of the fields, keyed by field name.
	 * @param string[]                            $default_fields The field paths returned when `fields` is omitted or empty.
	 * @param string                              $description    The description of the input. Its `%s` placeholder receives
	 *                                                            the default fields.
	 * @return array<string, mixed> The `fields` JSON Schema.
	 */
	public static function get_fields_input_schema( array $properties, array $default_fields, string $description ): array {
		return array(
			'type'        => 'array',
			'uniqueItems' => true,
			'items'       => array(
				'type' => 'string',
				'enum' => self::get_field_paths( $properties ),
			),
			'default'     => $default_fields,
			'description' => sprintf( $description, '`' . implode( '`, `', $default_fields ) . '`' ),
		);
	}

	/**
	 * Reads an object member of the input, such as `where` or `pagination`.
	 *
	 * Accepts what schema validation reads as an object: an array, a `stdClass`, or an
	 * empty string. WP_Ability::prepare_input() converts input to the schema types before the
	 * permission check, but a direct call to WP_Ability::check_permissions() that skips it can
	 * pass any of them.
	 *
	 * @since 7.3.0
	 *
	 * @param array<mixed> $input The ability input.
	 * @param string       $key   The member name.
	 * @return array<mixed>|null The member as an array, an empty array when it is omitted,
	 *                           or null when it is not an object.
	 */
	public static function get_input_object( array $input, string $key ): ?array {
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
	 * WP_Ability::prepare_input() converts input to the schema types before the permission
	 * check, but a direct call to WP_Ability::check_permissions() that skips it can pass any of them.
	 * Anything else, such as a fraction, is rejected rather than coerced: a malformed ID would
	 * otherwise resolve to another item.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $value The raw input value.
	 * @param int   $min   The smallest acceptable value.
	 * @return int|null The parsed integer, or null when the value is not an integer >= $min.
	 */
	public static function parse_filter_int( $value, int $min ): ?int {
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
		 * Other whole numbers are read as floats, which tell integers apart only below 2 ** 53.
		 * From there on, the float may be a rounded neighbor of the value that was sent, such
		 * as 2 ** 53 for "+9007199254740993". Casting a float beyond the integer range, which
		 * ends below 2 ** 31 on 32-bit PHP, wraps it to an arbitrary integer, such as the ID of
		 * another item.
		 */
		$number = (float) $value;

		return $number >= $min && $number <= min( PHP_INT_MAX, 2 ** 53 - 1 ) ? (int) $number : null;
	}

	/**
	 * Builds the error for an invalid parameter of the ability input.
	 *
	 * The error has the 400 status and names the parameter in `params`, as the REST API does
	 * for an invalid parameter.
	 *
	 * @since 7.3.0
	 *
	 * @param string $code    The error code, such as `content_invalid_filter`.
	 * @param string $param   The parameter, such as `where[parent]`.
	 * @param string $message The error message.
	 * @return WP_Error The error.
	 */
	public static function get_invalid_param_error( string $code, string $param, string $message ): WP_Error {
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
	 * Formats a date in the site's timezone, for the output of an ability.
	 *
	 * @since 7.3.0
	 *
	 * @param DateTimeImmutable|string|false $date The date, such as the result of get_post_datetime(), or a date
	 *                                             stored in GMT, such as the `user_registered` column.
	 * @return string|null The ISO 8601 date, or null when there is no valid date.
	 */
	public static function format_site_date( $date ): ?string {
		return self::format_date( $date, wp_timezone() );
	}

	/**
	 * Formats a date in GMT, for the output of an ability.
	 *
	 * @since 7.3.0
	 *
	 * @param DateTimeImmutable|string|false $date The date, such as the result of get_post_datetime(), or a date
	 *                                             stored in GMT, such as the `user_registered` column.
	 * @return string|null The ISO 8601 date, or null when there is no valid date.
	 */
	public static function format_gmt_date( $date ): ?string {
		return self::format_date( $date, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Formats a date as an ISO 8601 string that the `date-time` format accepts.
	 *
	 * @since 7.3.0
	 *
	 * @param DateTimeImmutable|string|false $date     The date, or a date stored in GMT.
	 * @param DateTimeZone                   $timezone The timezone to format the date in.
	 * @return string|null The ISO 8601 date, or null when there is no valid date.
	 */
	private static function format_date( $date, DateTimeZone $timezone ): ?string {
		if ( is_string( $date ) ) {
			// The timezone is set, since the PHP default timezone may not be UTC.
			$date = date_create_immutable_from_format( 'Y-m-d H:i:s', $date, new DateTimeZone( 'UTC' ) );
		}

		if ( ! $date ) {
			return null;
		}

		/*
		 * A malformed stored date can still parse, since out-of-range parts roll over: a zero
		 * date formats with a negative year, and converting a date at either end of the range
		 * can push its year outside four digits. The `date-time` format rejects these, which
		 * would fail output validation for the whole call, so they are reported as null.
		 */
		$formatted = $date->setTimezone( $timezone )->format( 'c' );

		return false !== rest_parse_date( $formatted ) ? $formatted : null;
	}
}
