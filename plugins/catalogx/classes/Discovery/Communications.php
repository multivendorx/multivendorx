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
					'css'         => $this->get_vulomail_notice_css(),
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
					'max_impressions' => 2,
					'cooldown_days'   => 365,
				),
			)
		);
	}

	/**
	 * Styling for this notice, scoped to its own wrapper class (Manager wraps every rendered
	 * notice in `multivendorx-engagement-notice-{id}`) - ported from the purple VuloMail
	 * branding classes/Communications.php's now-removed standalone notice used to ship inline.
	 * Targets Manager::render_notice()'s generic markup directly (its two `<p>` tags and the
	 * action `<a>` elements) rather than custom classes, since that markup is shared by every
	 * notice the framework renders.
	 *
	 * @return string
	 */
	private function get_vulomail_notice_css() {
		return '
			.multivendorx-engagement-notice-catalogx_vulomail_promotion { border-left-color: #5007aa; }
			.multivendorx-engagement-notice-catalogx_vulomail_promotion p:last-of-type a.button-secondary:first-of-type {
				border-color: #5007aa; background: #5007aa; color: #fff; font-weight: 600;
			}
			.multivendorx-engagement-notice-catalogx_vulomail_promotion p:last-of-type a.button-secondary:first-of-type:hover,
			.multivendorx-engagement-notice-catalogx_vulomail_promotion p:last-of-type a.button-secondary:first-of-type:focus {
				border-color: #3f0588; background: #3f0588; color: #fff;
			}
			.multivendorx-engagement-notice-catalogx_vulomail_promotion p:last-of-type a.button-secondary:nth-of-type(2) {
				border: none; background: none; box-shadow: none; color: #5007aa; font-weight: 600; text-decoration: none;
			}
			.multivendorx-engagement-notice-catalogx_vulomail_promotion p:last-of-type a.button-secondary:nth-of-type(2):hover {
				text-decoration: underline;
			}
		';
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
