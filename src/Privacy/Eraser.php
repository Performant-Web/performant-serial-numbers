<?php
/**
 * The personal-data eraser for serial numbers, and the suggested privacy-policy text.
 *
 * @package Performant\SerialNumbers
 */

namespace Performant\SerialNumbers\Privacy;

use Performant\SerialNumbers\Serial\Repository;

/**
 * Erasing unlinks: each serial of the person's orders loses its order id and order item id and keeps serial,
 * key, product id and status (SPEC F7, §6.5). No row is deleted; what is left no longer points at a person.
 */
final class Eraser {

	/**
	 * Hook into WordPress's erasers and the Privacy Policy guide.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Add ours to the list.
	 *
	 * @param mixed $erasers The erasers.
	 * @return array<string,mixed>
	 */
	public static function add( $erasers ): array {
		$erasers                  = is_array( $erasers ) ? $erasers : array();
		$erasers[ Exporter::KEY ] = array(
			'eraser_friendly_name' => __( 'Serial numbers', 'performant-serial-numbers' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Unlink one page of the person's orders' serials, in one UPDATE.
	 *
	 * @param string $email The person's email.
	 * @param int    $page  1-based page.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$orders   = Exporter::order_ids( (string) $email, (int) $page );
		$unlinked = ( new Repository() )->unlink_orders( $orders['ids'] );
		$messages = array();
		if ( $unlinked > 0 ) {
			$messages[] = sprintf(
				/* translators: %d: how many serial numbers were unlinked */
				_n(
					'Unlinked %d serial number from this person\'s orders; the serial number itself was kept.',
					'Unlinked %d serial numbers from this person\'s orders; the serial numbers themselves were kept.',
					$unlinked,
					'performant-serial-numbers'
				),
				$unlinked
			);
		}
		return array(
			'items_removed'  => $unlinked > 0,
			'items_retained' => $unlinked > 0,
			'messages'       => $messages,
			'done'           => $orders['done'],
		);
	}

	/**
	 * Suggest text for the site's privacy policy (F7).
	 */
	public static function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Performant Serial Numbers',
			wp_kses_post( wpautop( self::policy_text(), false ) )
		);
	}

	/**
	 * The suggested words.
	 */
	private static function policy_text(): string {
		return implode(
			"\n\n",
			array(
				__( 'When we ship an order, we record the serial number of each unit we send and link it to that order. This lets us look up which order a unit came from, for example for a return or a warranty claim.', 'performant-serial-numbers' ),
				__( 'Serial numbers stay on this site. They are never sent to anyone else and are not shown to customers.', 'performant-serial-numbers' ),
				__( 'Erasing a customer\'s personal data keeps each serial number and its product but removes the link to their order, so the serial number no longer points to them.', 'performant-serial-numbers' ),
			)
		);
	}
}
