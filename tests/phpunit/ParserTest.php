<?php
/**
 * Covers Entry\Parser: splitting a paste into serials and flagging repeats within the list (SPEC §9 #4, F1, F2).
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Tests;

use Performant\SerialNumbers\Entry\Parser;
use WP_UnitTestCase;

/**
 * Parser::split() and Parser::dedupe() are pure functions.
 */
class ParserTest extends WP_UnitTestCase {

	public function test_split_drops_blank_lines_trims_and_keeps_order() {
		$this->assertSame(
			array( 'A1', 'B2', 'C3', 'D4' ),
			Parser::split( "A1\n\n  B2  \r\nC3\rD4\n" )
		);
	}

	public function test_split_of_only_blank_lines_is_empty() {
		$this->assertSame( array(), Parser::split( "\n  \r\n\t\n" ) );
	}

	public function test_split_keeps_inner_spaces_and_dashes_for_the_key_rule_to_judge() {
		$this->assertSame( array( 'ab 1', 'ab-2' ), Parser::split( "ab 1\nab-2" ) );
	}

	public function test_dedupe_keeps_first_of_each_key_and_lists_later_ones_as_repeated() {
		$result = Parser::dedupe( array( 'ab-1', 'AB1', 'c2', 'ab 1' ) );

		$this->assertSame( array( 'ab-1', 'c2' ), $result['unique'] );
		$this->assertSame( array( 'AB1', 'ab 1' ), $result['repeated'] );
	}

	public function test_dedupe_drops_items_that_are_blank_after_cleaning() {
		$result = Parser::dedupe( array( '  ', 'A1', "\u{00A0}" ) );

		$this->assertSame( array( 'A1' ), $result['unique'] );
		$this->assertSame( array(), $result['repeated'] );
	}

	public function test_dedupe_keeps_a_serial_with_an_empty_key_so_the_caller_refuses_it() {
		$result = Parser::dedupe( array( '--', '--' ) );

		$this->assertSame( array( '--' ), $result['unique'] );
		$this->assertSame( array( '--' ), $result['repeated'] );
	}

	public function test_dedupe_skips_non_string_items() {
		$result = Parser::dedupe( array( 'A1', 7, null, array( 'x' ), 'A1' ) );

		$this->assertSame( array( 'A1' ), $result['unique'] );
		$this->assertSame( array( 'A1' ), $result['repeated'] );
	}

	public function test_two_hundred_distinct_serials_pass_through_unchanged_and_in_order() {
		$serials = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$serials[] = 'SN' . str_pad( (string) $i, 5, '0', STR_PAD_LEFT );
		}

		$this->assertSame( $serials, Parser::dedupe( $serials )['unique'] );
		$this->assertSame( $serials, Parser::split( implode( "\n", $serials ) ) );
	}

	public function test_a_five_thousand_line_paste_splits_without_warnings() {
		$paste = implode( "\n", array_map( static fn( $i ) => "S{$i}", range( 1, 5000 ) ) );

		$this->assertCount( 5000, Parser::split( $paste ) );
	}
}
