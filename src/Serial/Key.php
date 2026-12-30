<?php
/**
 * The serial-key rule and a serial's own validation (SPEC §8 Definitions, F3).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Serial;

/**
 * Pure functions, no database access. The key rule must match Performant Warranty Registration's
 * F3 character for character (SPEC §15.3), so change it only together with that plugin.
 */
final class Key {

	public const MAX_LENGTH = 80;

	private const LEADING_AND_TRAILING_SPACE = '/^[\s\p{Z}]+|[\s\p{Z}]+$/u';

	// Every white space, the hyphen-minus, the U+2010 to U+2015 dashes and the minus sign U+2212.
	private const KEY_SEPARATORS = '/[\s\p{Z}\x{2D}\x{2010}-\x{2015}\x{2212}]+/u';

	/**
	 * The serial as stored: trimmed of any Unicode white space at both ends.
	 *
	 * Invalid UTF-8 gives an empty string here; problem() refuses it first, so it is never stored.
	 *
	 * @param string $raw The serial as typed.
	 * @return string
	 */
	public static function clean( string $raw ): string {
		return (string) preg_replace( self::LEADING_AND_TRAILING_SPACE, '', $raw );
	}

	/**
	 * The comparison key: the cleaned serial, upper-cased, with white space and dashes removed.
	 *
	 * @param string $serial The serial as typed or stored.
	 * @return string
	 */
	public static function of( string $serial ): string {
		$upper = mb_strtoupper( self::clean( $serial ) );

		return (string) preg_replace( self::KEY_SEPARATORS, '', $upper );
	}

	/**
	 * Why a typed serial is refused, or null when it is valid. Checked in this order.
	 *
	 * @param string $raw The serial as typed.
	 * @return string|null One of 'control', 'empty', 'too_long', or null.
	 */
	public static function problem( string $raw ): ?string {
		// Checked first: the other rules cannot judge bytes that are not UTF-8.
		if ( 1 !== preg_match( '//u', $raw ) ) {
			return 'control';
		}
		if ( '' === self::of( $raw ) ) {
			return 'empty';
		}
		if ( mb_strlen( self::clean( $raw ) ) > self::MAX_LENGTH ) {
			return 'too_long';
		}
		if ( 1 === preg_match( '/\p{Cc}/u', self::clean( $raw ) ) ) {
			return 'control';
		}

		return null;
	}
}
