<?php
/**
 * VuloMail templates class file.
 *
 * @package MooWoodle
 */

namespace MooWoodle\Integrations\VuloMail;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the MooWoodle enrollment email as an editable VuloMail template.
 */
class Templates {

	const ENROLLMENT = 'moowoodle/new-enrollment';

	/**
	 * Register template and category filters with VuloMail.
	 */
	public function __construct() {
		add_filter( 'vulomail_email_templates', array( $this, 'add_templates' ) );
		add_filter( 'vulomail_email_template_categories', array( $this, 'add_category' ) );
	}

	/**
	 * Add MooWoodle's default email template.
	 *
	 * @param array $templates Existing VuloMail templates.
	 * @return array
	 */
	public function add_templates( $templates ) {
		return array_merge( $templates, self::defaults() );
	}

	/**
	 * Add the MooWoodle template category.
	 *
	 * @param array $categories Existing VuloMail categories.
	 * @return array
	 */
	public function add_category( $categories ) {
		$categories['moowoodle'] = __( 'MooWoodle', 'moowoodle' );

		return $categories;
	}

	/**
	 * Return default enrollment email content for registration and fallback delivery.
	 *
	 * @return array Email templates keyed by their VuloMail identifiers.
	 */
	public static function defaults() {
		$support_message = wp_kses_post(
			sprintf(
				__( 'If you have any questions or face any issues logging in, feel free to reach out to our support team at <a href="mailto:%1$s">%2$s</a>.', 'moowoodle' ),
				'{support_email}',
				'{support_email}'
			)
		);

		return array(
			self::ENROLLMENT => array(
				'title'       => __( 'New Moodle Enrollment', 'moowoodle' ),
				'description' => __( 'This is a notification email sent to the enrollees for new enrollment.', 'moowoodle' ),
				'category'    => 'moowoodle',
				'group'       => __( 'New Moodle Enrollment', 'moowoodle' ),
				'recipients'  => array( 'customer' ),
				'subject'     => apply_filters(
					'moowoodle_enrollment_email_subject',
					__( 'Your enrolment is confirmed - login info inside', 'moowoodle' )
				),
				'content'     =>
					'<h2>' . sprintf(
						/* translators: %s: Site name. */
						esc_html__( 'Welcome to %s! Your Account and Course Access Details', 'moowoodle' ),
						'{site_title}'
					) . '</h2>' .
					'<p>' . sprintf( esc_html__( 'Hi %s,', 'moowoodle' ), '{first_name}' ) . '</p>' .
					'<p>' . sprintf( wp_kses_post( __( 'Welcome to <strong>%s</strong>! We’re excited to have you onboard.', 'moowoodle' ) ), '{site_title}' ) . '</p>' .
					'<p>' . esc_html__( 'An account has been created for you on our learning platform so you can begin your journey with us. Below are your login details:', 'moowoodle' ) . '</p>' .
					'<h3>' . esc_html__( 'Your Account Information', 'moowoodle' ) . '</h3>' .
					'<p><strong>' . esc_html__( 'Website:', 'moowoodle' ) . '</strong> <a href="{site_url}">{site_url}</a><br>' .
					'<strong>' . esc_html__( 'Username:', 'moowoodle' ) . '</strong> {username}</p>' .
					'<p>' . esc_html__( 'You will receive separate password setup/reset emails from WordPress and Moodle. Please check your inbox and follow the instructions to set your password and access your account.', 'moowoodle' ) . '</p>' .
					'<p>{password_reset_notice}</p>' .
					'<h3>' . esc_html__( 'Enrollment Details', 'moowoodle' ) . '</h3>' .
					'<p><strong>' . esc_html__( 'Course(s):', 'moowoodle' ) . '</strong> {courses}</p>' .
					'<h3>' . esc_html__( 'Access Your Courses', 'moowoodle' ) . '</h3>' .
					'<p>' . esc_html__( 'To get started with your courses, please click the link below:', 'moowoodle' ) . '<br>' .
					'👉 <a href="{my_courses_url}" target="_blank">{my_courses_url}</a></p>' .
					'<p>' . $support_message . '</p>' .
					'<p>' . esc_html__( 'Wishing you a great learning experience!', 'moowoodle' ) . '</p>',
			),
		);
	}
}
