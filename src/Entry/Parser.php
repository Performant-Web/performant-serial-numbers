<?php
/**
 * Splits a pasted list into serials and flags the repeats within it (SPEC §9 #4, F1, F2).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Entry;

use Performant\SerialNumbers\Serial\Key;

/**
 * Pure functions, no database access. The JavaScript copy of the split rule (CSV read, chunking) must
 * match split() exactly; change both together.
 */
final class Parser {

	// Windows, old Mac and Unix line endings: a scanner's Enter may send any of them.
	private const LINE_BREAKS = '/\r\n|\r|\n/';

	/**
	 * The serials in a paste, one per line, in order. Blank lines are dropped; each serial is trimmed.
	 *
	 * @param string $paste The text as pasted or read from the file.
	 * @return list<string>
	 */
	public static function split( string $paste ): array {
		$serials = array();

		$lines = preg_split( self::LINE_BREAKS, $paste );
		foreach ( false === $lines ? array() : $lines as $line ) {
			if ( ! self::is_blank( $line ) ) {
				$serials[] = Key::clean( $line );
			}
		}

		return $serials;
	}

	/**
	 * The first of each comparison key, and every later one as typed, in input order.
	 *
	 * A serial whose key is empty (only dashes, say) is not dropped: it is refused with its reason later.
	 * Items that are not strings are skipped; the REST schema refuses them before this runs.
	 *
	 * @param array<int|string, mixed> $serials The serials as typed.
	 * @return array{unique: list<string>, repeated: list<string>}
	 */
	public static function dedupe( array $serials ): array {
		$unique   = array();
		$repeated = array();
		$seen     = array();

		foreach ( $serials as $item ) {
			if ( ! is_string( $item ) || self::is_blank( $item ) ) {
				continue;
			}
			$key = Key::of( $item );
			if ( isset( $seen[ $key ] ) ) {
				$repeated[] = $item;
				continue;
			}
			$seen[ $key ] = true;
			$unique[]     = Key::clean( $item );
		}

		return array(
			'unique'   => $unique,
			'repeated' => $repeated,
		);
	}

	/**
	 * True when the text is only white space. Invalid UTF-8 is not blank: Key::problem() refuses it with a reason.
	 *
	 * @param string $raw The text as typed.
	 * @return bool
	 */
	private static function is_blank( string $raw ): bool {
		return 1 === preg_match( '/^[\s\p{Z}]*$/u', $raw );
	}
}
