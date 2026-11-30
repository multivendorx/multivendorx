<?php
/**
 * VuloFormMigration class file.
 *
 * @package VuloLabs\Integrations
 */

namespace VuloLabs\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * The parts of resolving/creating a VuloForm-backed form that are the same for every consuming
 * plugin. Each plugin's own `Migration` class keeps what genuinely differs: which setting the
 * resolved form id is persisted under, and how its legacy pre-VuloForm fields map to a schema.
 */
abstract class VuloFormMigration {

	/**
	 * Whether VuloForm is active enough to create or render a form. Both checks matter: the class
	 * only autoloads while the plugin is active, and the render helper is what an embed needs.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return class_exists( '\VuloForm\VuloForm' ) && function_exists( 'vuloform_render' );
	}

	/**
	 * Publishes a VuloForm form from one of VuloForm's own starter templates.
	 *
	 * @param string $template_id A `VuloForm\Forms\Templates::all()` key.
	 * @return int 0 on failure.
	 */
	public static function create_form_from_template( $template_id ) {
		if ( ! class_exists( '\VuloForm\Forms\Templates' ) ) {
			return 0;
		}

		$templates = \VuloForm\Forms\Templates::all();

		if ( ! isset( $templates[ $template_id ] ) ) {
			return 0;
		}

		return (int) VuloForm()->forms->create(
			$templates[ $template_id ]['title'],
			$templates[ $template_id ]['schema'],
			'published'
		);
	}
}
