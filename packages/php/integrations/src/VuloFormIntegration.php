<?php
/**
 * VuloFormIntegration class file.
 *
 * @package VuloLabs\Integrations
 */

namespace VuloLabs\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Install-state resolution for a VuloForm-backed form. Subclassed by each plugin's own
 * `VuloForm\Integration`, which keeps the parts that genuinely differ -- which form id to
 * resolve, and what to do with a submission.
 */
abstract class VuloFormIntegration {

	/**
	 * The install-state/form-id data a settings tab's `FormPreview` needs, localized into
	 * `appLocalizer` rather than fetched over REST. Identical for every consuming plugin: only
	 * the form id resolver differs, and it's called only once VuloForm is confirmed active.
	 *
	 * @param callable $resolve_form_id Returns the resolved VuloForm form id for this form.
	 * @return array {installed, plugin_url, can_activate, form_id}
	 */
	public static function build_install_state( callable $resolve_form_id ) {
		// "Installed" (active) means VuloForm's classes autoload -- they only do while active.
		$installed = class_exists( '\VuloForm\VuloForm' );

		if ( $installed ) {
			return array(
				'installed'    => true,
				'plugin_url'   => '',
				'can_activate' => false,
				'form_id'      => $resolve_form_id(),
			);
		}

		$plugin_file  = 'vuloform/vuloform.php';
		$file_present = file_exists( WP_PLUGIN_DIR . '/' . $plugin_file );

		return array(
			'installed'    => false,
			'plugin_url'   => $file_present
				? wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . $plugin_file ), 'activate-plugin_' . $plugin_file )
				: admin_url( 'plugin-install.php?s=VuloForm&tab=search&type=term' ),
			'can_activate' => $file_present,
			'form_id'      => 0,
		);
	}
}
