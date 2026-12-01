<?php
/**
 * VuloMail integration class file.
 *
 * @package MooWoodle
 */

namespace MooWoodle\Integrations\VuloMail;

use MooWoodle\Util;
use VuloLabs\Integrations\VuloMailIntegration;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies MooWoodle's email defaults and sender identifier to the shared VuloMail integration.
 */
class Integration extends VuloMailIntegration {

	/**
	 * Return MooWoodle's default email templates.
	 *
	 * @return array
	 */
	protected static function templates() {
		return Templates::defaults();
	}

	/**
	 * Identify MooWoodle as the email sender.
	 *
	 * @return string
	 */
	protected static function source() {
		return 'moowoodle';
	}

	/**
	 * Build and send the enrollment email for an order.
	 *
	 * @param \WC_Order $order         Order being processed.
	 * @param array     $email_payload Enrollment details, including course names.
	 * @return bool Whether the email was sent.
	 */
	public static function send_enrollment( \WC_Order $order, array $email_payload ) {
		$recipient = $order->get_billing_email();
		$user      = get_user_by( 'email', $recipient );

		$course_list = '';
		foreach ( $email_payload['course'] ?? array() as $course_name ) {
			$course_list .= '<li>' . esc_html( $course_name ) . '</li>';
		}

		$support_email = sanitize_email( 'support@' . wp_parse_url( home_url(), PHP_URL_HOST ) );
		$reset_notice  = get_user_meta( $user ? $user->ID : 0, Util::MOOWOODLE_USER_META['password_reset'], true )
			? '<p>' . esc_html__( 'Note: Your Moodle account may require a password reset before first login. If you cannot sign in to Moodle, please use the "Forgot Password" link on the Moodle login page and follow the instructions sent to your email address.', 'moowoodle' ) . '</p>'
			: '';
		$email_heading = apply_filters(
			'moowoodle_enrollment_email_heading',
			sprintf(
				/* translators: %s: Site name. */
				__( 'Welcome to %s! Your Account and Course Access Details', 'moowoodle' ),
				get_bloginfo( 'name' )
			)
		);

		return self::send(
			Templates::ENROLLMENT,
			$recipient,
			array(
				'{first_name}'            => esc_html( $user ? $user->first_name : '' ),
				'{site_title}'            => esc_html( get_bloginfo( 'name' ) ),
				'{site_url}'              => esc_url( home_url() ),
				'{username}'              => esc_html( $user ? $user->user_login : '' ),
				'{password_reset_notice}' => $reset_notice,
				'{courses}'               => $course_list,
				'{my_courses_url}'        => esc_url( wc_get_page_permalink( 'myaccount' ) . 'my-courses/' ),
				'{support_email}'         => esc_attr( $support_email ),
				'{email_heading}'         => esc_html( $email_heading ),
			)
		);
	}
}
