<?php
/**
 * VuloMailIntegration class file.
 *
 * @package VuloLabs\Integrations
 */

namespace VuloLabs\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and sends a plugin's transactional emails, replacing `WC_Email`/`WC()->mailer()->emails[...]`.
 * Subject/content come from VuloMail's own editable copy when it's active; when it isn't, the
 * plugin's own `Templates::defaults()` are used directly and the email goes out through plain
 * `wp_mail()` instead.
 *
 * Each consuming plugin (free and Pro alike) subclasses this and supplies only its own template
 * defaults and `source` tag -- the VuloMail registry override, tag substitution and `wp_mail()`
 * fallback are identical everywhere and live here once.
 */
abstract class VuloMailIntegration {

	/**
	 * The subclass's own template defaults, `name => ['subject' => ..., 'content' => ...]`.
	 *
	 * @return array
	 */
	abstract protected static function templates();

	/**
	 * Identifies which plugin sent the email, passed through to `vulomail_send_email()`.
	 *
	 * @return string
	 */
	abstract protected static function source();

	/**
	 * Builds and sends one of the subclass's templates, through VuloMail when it's active and
	 * plain `wp_mail()` when it isn't.
	 *
	 * @param string $name        `plugin/name` registered in the subclass's `Templates::defaults()`.
	 * @param string $to          Recipient(s) -- a single address, or a comma-separated string for more than one.
	 * @param array  $tags        `{tag}` => replacement value, applied to both subject and content.
	 * @param string $headers     Optional extra headers (e.g. a `Cc:` line), same format `wp_mail()` accepts.
	 * @param array  $attachments Optional absolute file paths.
	 * @return bool Whether the email was sent.
	 */
	public static function send( $name, $to, array $tags, $headers = '', array $attachments = array() ) {
		$default = static::templates()[ $name ] ?? null;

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

		$subject = static::substitute_tags( $subject, $tags, true );
		$content = static::substitute_tags( $content, $tags, false );

		if ( function_exists( 'vulomail_send_email' ) ) {
			$result = vulomail_send_email(
				array(
					'to'          => $to,
					'subject'     => $subject,
					'message'     => $content,
					'headers'     => $headers,
					'attachments' => $attachments,
					'source'      => static::source(),
				)
			);

			return ! is_wp_error( $result );
		}

		$mail_headers   = $headers ? (array) $headers : array();
		$mail_headers[] = 'Content-Type: text/html; charset=UTF-8';

		return (bool) wp_mail( $to, $subject, $content, $mail_headers, $attachments );
	}

	/**
	 * Fills `{tag}` placeholders into a subject/content string. Delegates to VuloMail's own
	 * `vulomail_substitute_tags()` (every VuloLabs plugin sending through VuloMail shares that
	 * one implementation instead of each keeping its own copy -- which had already drifted:
	 * Notifima's copy used case-sensitive `strtr()` and silently left differently-cased tags
	 * unsubstituted). Falls back to the same logic locally so sending still works with VuloMail
	 * inactive.
	 *
	 * @param string $text           Subject or content, `{tag}` placeholders intact.
	 * @param array  $tags           `{tag}` => replacement value.
	 * @param bool   $strip_newlines True for a subject line -- see `vulomail_substitute_tags()`.
	 * @return string
	 */
	public static function substitute_tags( $text, array $tags, $strip_newlines = false ) {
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
