<?php
/**
 * Copy diagnostics: the plain-text block a site owner pastes into a support request (CORE C8, STANDARDS §3).
 *
 * @package Performant\SerialNumbers
 *
 * phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce's capabilities.
 */

namespace Performant\SerialNumbers\Status;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Performant\SerialNumbers\Lifecycle;
use Performant\SerialNumbers\Serial\Repository;
use Performant\SerialNumbers\Serial\Table;

/**
 * Builds the text on our screen and the Site Health Info section. It names versions, counts and settings only:
 * never a serial, an order, a person, a full URL or another plugin's option (CORE C8, STANDARDS §3.3).
 */
final class Diagnostics {

	public const HANDLE = 'perfserial-diagnostics';

	/**
	 * Constructor.
	 *
	 * @param Header     $header The status checks, for the detected problems.
	 * @param Repository $repo   The serials table, for the row count.
	 */
	public function __construct( private Header $header, private Repository $repo ) {}

	/**
	 * Load the copy button's script. Called only where the block is printed (our screen).
	 */
	public static function enqueue(): void {
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/diagnostics.js', PERFSERIAL_FILE ), array( 'wp-a11y', 'wp-i18n' ), PERFSERIAL_VERSION, true );
		// Without this the script's own strings ("Copied.", the keyboard hint) stay English.
		wp_set_script_translations( self::HANDLE, 'performant-serial-numbers' );
	}

	/**
	 * The whole block: one `Label: value` per line, then the plugins and the theme.
	 */
	public function text(): string {
		$lines = array();
		foreach ( $this->fields() as $field ) {
			$lines[] = $field['label'] . ': ' . $field['value'];
		}
		$lines[] = __( 'Active plugins', 'performant-serial-numbers' ) . ': ' . implode( ', ', $this->active_plugins() );
		$theme   = wp_get_theme();
		$lines[] = __( 'Theme', 'performant-serial-numbers' ) . ': ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
		return implode( "\n", $lines );
	}

	/**
	 * The fields shared by the text and Site Health's Info section, keyed for Site Health.
	 *
	 * @return array<string,array{ label:string, value:string }>
	 */
	public function fields(): array {
		$table_ok = Table::exists();
		$hpos     = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
		$fields   = array(
			'wordpress'              => array( __( 'WordPress', 'performant-serial-numbers' ), get_bloginfo( 'version' ) ),
			'php'                    => array( __( 'PHP', 'performant-serial-numbers' ), PHP_VERSION ),
			'db_server'              => array( __( 'Database server', 'performant-serial-numbers' ), $this->db_server() ),
			'web_server'             => array( __( 'Web server', 'performant-serial-numbers' ), $this->web_server() ),
			'multisite'              => array( __( 'Multisite', 'performant-serial-numbers' ), $this->yes_no( is_multisite() ) ),
			'woocommerce'            => array( __( 'WooCommerce', 'performant-serial-numbers' ), defined( 'WC_VERSION' ) ? WC_VERSION : __( 'not active', 'performant-serial-numbers' ) ),
			'hpos'                   => array( __( 'HPOS order tables', 'performant-serial-numbers' ), $this->yes_no( $hpos ) ),
			'hpos_sync'              => array( __( 'Order sync', 'performant-serial-numbers' ), $this->yes_no( 'yes' === get_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' ) ) ),
			'home_url'               => array( __( 'Home URL', 'performant-serial-numbers' ), $this->home_origin() ),
			'plugin_version'         => array( __( 'Plugin version', 'performant-serial-numbers' ), PERFSERIAL_VERSION ),
			'table_version_stored'   => array( __( 'Table version stored', 'performant-serial-numbers' ), (string) get_option( Lifecycle::VERSION_OPTION, 0 ) ),
			'table_version_expected' => array( __( 'Table version expected', 'performant-serial-numbers' ), (string) Lifecycle::DB_VERSION ),
			'table_present'          => array( __( 'Table present', 'performant-serial-numbers' ), $this->yes_no( $table_ok ) ),
			'row_count'              => array( __( 'Row count', 'performant-serial-numbers' ), $table_ok ? (string) $this->row_count() : __( 'not available', 'performant-serial-numbers' ) ),
			'row_cap'                => array( __( 'Row cap', 'performant-serial-numbers' ), (string) apply_filters( 'perfserial_row_cap', Repository::DEFAULT_ROW_CAP ) ),
			'keep_data'              => array( __( 'Keep data on uninstall', 'performant-serial-numbers' ), $this->yes_no( '1' === get_option( Lifecycle::KEEP_DATA_OPTION, '0' ) ) ),
			'scheduled_events'       => array( __( 'Scheduled events', 'performant-serial-numbers' ), $this->scheduled_events_text() ),
			'log'                    => array( __( 'Log', 'performant-serial-numbers' ), __( 'none (the plugin keeps no log)', 'performant-serial-numbers' ) ),
			'problems'               => array( __( 'Detected problems', 'performant-serial-numbers' ), $this->problems_text() ),
		);
		$out      = array();
		foreach ( $fields as $key => $field ) {
			$out[ $key ] = array(
				'label' => $field[0],
				'value' => $field[1],
			);
		}
		return $out;
	}

	/**
	 * Active plugins as `Name version`, from WordPress's own list.
	 *
	 * @return string[]
	 */
	private function active_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all   = get_plugins();
		$names = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$names[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return $names ? $names : array( __( 'none', 'performant-serial-numbers' ) );
	}

	/**
	 * The detected problems on one line: each cause, then its fix.
	 */
	private function problems_text(): string {
		$parts = array();
		foreach ( $this->header->problems() as $problem ) {
			$parts[] = $problem['cause'] . ' ' . __( 'Fix:', 'performant-serial-numbers' ) . ' ' . $problem['fix'];
		}
		return $parts ? implode( ' | ', $parts ) : __( 'none', 'performant-serial-numbers' );
	}

	/**
	 * Our own cron events, each with its next run in UTC, soonest first; "none" when there are none.
	 * Only hooks prefixed perfserial_ are listed: another plugin's events are not ours to name.
	 */
	private function scheduled_events_text(): string {
		$events = array();
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( array_keys( (array) $hooks ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'perfserial_' ) ) {
					$events[] = array(
						'time' => (int) $time,
						'hook' => (string) $hook,
					);
				}
			}
		}
		if ( ! $events ) {
			return __( 'none', 'performant-serial-numbers' );
		}
		usort( $events, static fn( array $a, array $b ) => array( $a['time'], $a['hook'] ) <=> array( $b['time'], $b['hook'] ) );
		$parts = array_map(
			static fn( array $event ) => $event['hook'] . ' (next run ' . gmdate( 'Y-m-d H:i', $event['time'] ) . ' UTC)',
			$events
		);
		return implode( ', ', $parts );
	}

	/**
	 * Only the scheme and host of the home URL, never its path or query.
	 */
	private function home_origin(): string {
		$home   = home_url();
		$scheme = (string) wp_parse_url( $home, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $home, PHP_URL_HOST );
		return $scheme . '://' . $host;
	}

	/**
	 * The database server's version string.
	 */
	private function db_server(): string {
		global $wpdb;
		return (string) $wpdb->db_server_info();
	}

	/**
	 * The web server's name and version, as it reports itself.
	 */
	private function web_server(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised on the next line.
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return '' !== $software ? $software : __( 'unknown', 'performant-serial-numbers' );
	}

	/**
	 * Rows in our table; the month argument only affects another count, so any date will do.
	 */
	private function row_count(): int {
		return $this->repo->totals( gmdate( 'Y-m-d H:i:s' ) )['total'];
	}

	/**
	 * Yes or no, in words.
	 *
	 * @param bool $value The answer.
	 */
	private function yes_no( bool $value ): string {
		return $value ? __( 'yes', 'performant-serial-numbers' ) : __( 'no', 'performant-serial-numbers' );
	}
}
