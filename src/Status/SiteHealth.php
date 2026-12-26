<?php
/**
 * Site Health → Info section and the table test (CORE C8). WordPress's own screen, so it adds nothing to ours.
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Status;

use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;

/**
 * Hooks the Info section (the same fields as Copy diagnostics) and one direct test on the table.
 */
final class SiteHealth {

	public const TEST = 'perfserial_table';

	/**
	 * Hook both filters. Called only when WooCommerce is active; without it the header covers the problem.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'add_info' ) );
		add_filter( 'site_status_tests', array( self::class, 'add_test' ) );
	}

	/**
	 * Add our section to Site Health → Info.
	 *
	 * @param array<string,mixed> $info The sections so far.
	 * @return array<string,mixed>
	 */
	public static function add_info( array $info ): array {
		$repo                              = new Repository();
		$info['performant-serial-numbers'] = array(
			'label'       => __( 'Performant Serial Numbers', 'performant-serial-numbers' ),
			'description' => __( 'The same facts as Copy diagnostics on WooCommerce → Serial Numbers.', 'performant-serial-numbers' ),
			'fields'      => array_map(
				static fn( array $field ): array => array(
					'label' => $field['label'],
					'value' => $field['value'],
				),
				( new Diagnostics( new Header( $repo ), $repo ) )->fields()
			),
		);
		return $info;
	}

	/**
	 * Add the direct test.
	 *
	 * @param array<string,mixed> $tests The tests so far.
	 * @return array<string,mixed>
	 */
	public static function add_test( array $tests ): array {
		$tests['direct'][ self::TEST ] = array(
			'label' => __( 'Serial numbers table', 'performant-serial-numbers' ),
			'test'  => array( self::class, 'table_test' ),
		);
		return $tests;
	}

	/**
	 * Good when the table is current; critical with the cause, a link to Repair and "Learn more" otherwise.
	 *
	 * @return array<string,mixed>
	 */
	public static function table_test(): array {
		$result = array(
			'test'        => self::TEST,
			'badge'       => array(
				'label' => __( 'Performant Serial Numbers', 'performant-serial-numbers' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => '',
		);
		if ( Table::is_current() ) {
			return array_merge(
				$result,
				array(
					'status' => 'good',
					'label'  => __( 'The serial numbers table is ready', 'performant-serial-numbers' ),
				)
			);
		}
		$problems = ( new Header( new Repository() ) )->problems();
		$cause    = $problems[0]['cause'];
		$screen   = admin_url( 'admin.php?page=' . Header::SLUG );
		/* translators: %s: the cause of the problem */
		$result['description'] = '<p>' . esc_html( sprintf( __( 'Cause: %s Repair is on the Serial Numbers screen.', 'performant-serial-numbers' ), $cause ) ) . '</p>';
		$result['actions']     = '<p><a href="' . esc_url( $screen ) . '">' . esc_html__( 'Open Serial Numbers', 'performant-serial-numbers' ) . '</a> <a href="' . esc_url( Header::LEARN_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-serial-numbers' ) . '</a></p>';
		return array_merge(
			$result,
			array(
				'status' => 'critical',
				'label'  => __( 'The serial numbers table is missing or out of date', 'performant-serial-numbers' ),
			)
		);
	}
}
