<?php
/**
 * VuloMail integration class file.
 *
 * @package MooWoodle
 */

namespace MooWoodle\Integrations\VuloMail;

defined( 'ABSPATH' ) || exit;

/**
 * Sends MooWoodle's enrollment email through VuloMail, with a wp_mail() fallback.
 */
class Integration {

	/**
	 * Send a registered template to its recipient.
	 *
	 * @param string $name Template identifier registered in Templates::defaults().
	 * @param string $to   Recipient email address.
	 * @param array  $tags Placeholder values used in the subject and content.
	 * @return bool Whether the email was sent.
	 */
	public static function send( $name, $to, array $tags ) {
		$default = Templates::defaults()[ $name ] ?? null;

		if ( ! $default || ! $to ) {
			return false;
		}

		$subject = $default['subject'];
		$content = $default['content'];

		if ( class_exists( '\VuloMail\Templates\Registry' ) ) {
			$loaded = \VuloMail\Templates\Registry::load( $name );

			if ( $loaded ) {
				$subject = $loaded['subject'] ?? $subject;
				$content = $loaded['content'] ?? $content;
			}
		}

		$subject = self::substitute_tags( $subject, $tags, true );
		$content = self::substitute_tags( $content, $tags );

		if ( function_exists( 'vulomail_send_email' ) ) {
			$result = vulomail_send_email(
				array(
					'to'      => $to,
					'subject' => $subject,
					'message' => $content,
					'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
					'source'  => 'moowoodle',
				)
			);

			return ! is_wp_error( $result ) && false !== $result;
		}

		return (bool) wp_mail(
			$to,
			$subject,
			$content,
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}

	/**
	 * Substitute template placeholders, using VuloMail's case-insensitive helper when available.
	 *
	 * @param string $text           Subject or content containing placeholders.
	 * @param array  $tags           Placeholder values.
	 * @param bool   $strip_newlines Whether to remove newlines from replacement values.
	 * @return string
	 */
	private static function substitute_tags( $text, array $tags, $strip_newlines = false ) {
		if ( function_exists( 'vulomail_substitute_tags' ) ) {
			return vulomail_substitute_tags( $text, $tags, $strip_newlines );
		}

		if ( $strip_newlines ) {
			$tags = array_map(
				static function ( $value ) {
					return str_replace( array( "\r", "\n" ), ' ', (string) $value );
				},
				$tags
			);
		}

		return str_ireplace( array_keys( $tags ), array_values( $tags ), (string) $text );
	}
}
