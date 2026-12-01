<?php
/**
 * Communications class file.
 *
 * @package CatalogX
 */

namespace CatalogX\Discovery;

use MultivendorX\Engagement\Engagement;

defined( 'ABSPATH' ) || exit;

/**
 * Promotes VuloMail to administrators who haven't installed it yet, through the shared
 * Engagement Framework - same pattern as Notifima\Discovery\Communications. CatalogX's own
 * classes/Communications.php already has a standalone VuloMail notice (its own admin_notices
 * hook/AJAX/CSS); this is a separate, framework-routed one, competing fairly for the single
 * promotional-notice slot alongside the onboarding campaign below.
 *
 * @version     1.0.0
 * @package     CatalogX
 */
class Communications {

	/**
	 * Requests the VuloMail promotion notice from the shared framework, if available.
	 */
	public function __construct() {
		if ( ! class_exists( Engagement::class ) ) {
			return;
		}

		add_action( 'init', array( $this, 'request_vulomail_notice' ) );
	}

	/**
	 * Request the VuloMail promotion notice. Manager handles whether it's actually eligible
	 * to show right now (not dismissed, within frequency/cooldown) - this just supplies
	 * content and the one real precondition (VuloMail not already active).
	 */
	public function request_vulomail_notice() {
		if ( ! is_admin() || $this->is_vulomail_active() ) {
			return;
		}

		$install_url = wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=vulomail' ), 'install-plugin_vulomail' );

		Engagement::instance()->notices()->request(
			array(
				'kind'      => 'notice',
				'id'        => 'catalogx_vulomail_promotion',
				'type'      => 'product_discovery',
				'source'    => 'catalogx',
				'priority'  => 80,
				'content'   => array(
					'title'       => __( 'Improve your email deliverability with VuloMail', 'catalogx' ),
					'description' => __( 'Track outgoing emails, monitor email delivery, and quickly identify failed notifications with VuloMail.', 'catalogx' ),
					'layout'      => 'card',
				),
				'actions'   => array(
					array(
						'id'    => 'install',
						'label' => __( 'Install VuloMail', 'catalogx' ),
						'type'  => 'url',
						'url'   => $install_url,
					),
					array(
						'id'    => 'learn_more',
						'label' => __( 'Learn more', 'catalogx' ),
						'type'  => 'url',
						'url'   => 'https://vulomail.com/',
					),
					array(
						'id'    => 'dismiss',
						'label' => __( 'Dismiss', 'catalogx' ),
						'type'  => 'dismiss',
					),
				),
				'frequency' => array(
					'max_impressions' => 1,
					'cooldown_days'   => 365,
				),
			)
		);
	}

	/**
	 * Check whether VuloMail is active on this site or network.
	 *
	 * @return bool
	 */
	private function is_vulomail_active() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( 'vulomail/vulomail.php' );
	}
}
