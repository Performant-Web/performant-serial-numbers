<?php
/**
 * Covers Serial\Key: the serial-key rule and a serial's own validation (SPEC §8, F3).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Serial\Key;
use WP_UnitTestCase;

/**
 * Key::of() is the comparison rule; Key::problem() is the refusal reason for a typed serial.
 */
class KeyTest extends WP_UnitTestCase {

	public function test_dashes_and_spaces_are_dropped_and_case_is_folded() {
		$this->assertSame( 'AB1234', Key::of( 'ab-123 4' ) );
		$this->assertSame( 'AB1234', Key::of( 'AB1234' ) );
	}

	public function test_unicode_dashes_are_dropped() {
		$this->assertSame( 'AB1234', Key::of( "ab\u{2010}12 34" ) );
		$this->assertSame( 'AB1234', Key::of( "AB\u{2014}1234" ) );
	}

	public function test_the_minus_sign_is_dropped_like_a_dash() {
		$this->assertSame( 'AB1234', Key::of( "ab\u{2212}12 34" ) );
		$this->assertSame( Key::of( 'AB-1234' ), Key::of( "AB\u{2212}1234" ) );
	}

	public function test_a_serial_of_only_the_minus_sign_is_empty() {
		$this->assertSame( 'empty', Key::problem( "\u{2212}" ) );
	}

	public function test_unicode_spaces_inside_are_removed_from_the_key() {
		$this->assertSame( 'AB1234', Key::of( "ab\u{00A0}1\u{2007}2\u{202F}3\u{3000}4" ) );
	}

	public function test_clean_trims_the_serial_as_stored() {
		$this->assertSame( 'x1', Key::clean( '  x1  ' ) );
		$this->assertSame( 'x1', Key::clean( "\u{00A0}x1\u{3000}" ) );
	}

	public function test_non_breaking_space_inside_is_removed_from_the_key() {
		$this->assertSame( 'AB12', Key::of( "ab\u{00A0}12" ) );
	}

	public function test_cyrillic_is_upper_cased_and_kept() {
		$this->assertSame( "\u{0410}\u{0411}\u{0412}1", Key::of( 'абв-1' ) );
	}

	public function test_right_to_left_serial_keeps_its_characters_and_drops_spaces() {
		$serial = "\u{0627}\u{0644} \u{0661}\u{0662}";
		$this->assertSame( "\u{0627}\u{0644}\u{0661}\u{0662}", Key::of( $serial ) );
		$this->assertNull( Key::problem( $serial ) );
	}

	public function test_serial_of_exactly_80_characters_is_valid() {
		$this->assertNull( Key::problem( str_repeat( 'a', 80 ) ) );
	}

	public function test_serial_of_81_characters_is_too_long() {
		$this->assertSame( 'too_long', Key::problem( str_repeat( 'a', 81 ) ) );
	}

	public function test_length_counts_characters_not_bytes() {
		$this->assertNull( Key::problem( str_repeat( "\u{00E9}", 80 ) ) );
		$this->assertSame( 'too_long', Key::problem( str_repeat( "\u{00E9}", 81 ) ) );
	}

	public function test_surrounding_spaces_do_not_count_towards_the_length() {
		$this->assertNull( Key::problem( '  ' . str_repeat( 'a', 80 ) . '  ' ) );
	}

	public function test_blank_and_separator_only_serials_are_empty() {
		$this->assertSame( 'empty', Key::problem( '' ) );
		$this->assertSame( 'empty', Key::problem( '   ' ) );
		$this->assertSame( 'empty', Key::problem( ' - - ' ) );
	}

	public function test_tab_and_nul_inside_are_control_characters() {
		$this->assertSame( 'control', Key::problem( "a\tb" ) );
		$this->assertSame( 'control', Key::problem( "a\x00b" ) );
	}

	public function test_invalid_utf8_is_a_control_problem_without_a_warning() {
		$this->assertSame( 'control', Key::problem( "ab\xff12" ) );
		$this->assertSame( 'control', Key::problem( "\xc3\x28" ) );
	}

	public function test_checks_run_in_order_empty_then_length_then_control() {
		$this->assertSame( 'empty', Key::problem( " \t " ) );
		$this->assertSame( 'too_long', Key::problem( str_repeat( "\x01", 81 ) ) );
	}

	public function test_markup_and_sql_are_valid_text_serials() {
		$this->assertNull( Key::problem( '<img src=x onerror=alert(1)>' ) );
		$this->assertNull( Key::problem( "' OR 1=1 --" ) );
	}
}
