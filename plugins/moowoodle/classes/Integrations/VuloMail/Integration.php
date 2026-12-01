<?php
/**
 * VuloMail integration class file.
 *
 * @package MooWoodle
 */

namespace MooWoodle\Integrations\VuloMail;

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
}
