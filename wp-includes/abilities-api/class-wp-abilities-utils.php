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
