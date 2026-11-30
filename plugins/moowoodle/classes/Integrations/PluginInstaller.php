<?php
/**
 * PluginInstaller class file.
 *
 * @package MooWoodle
 */

namespace MooWoodle\Integrations;

use MooWoodle\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Installs or activates a companion plugin the first time MooWoodle loads in the admin.
 */
class PluginInstaller {

	/**
	 * Companion plugin's WordPress.org slug.
	 *
	 * @var string
	 */
	private $plugin_slug;

	/**
	 * Companion plugin's main class, used to determine whether it is active.
	 *
	 * @var string
	 */
	private $plugin_class;

	/**
	 * Builds the translated failure notice from an error message.
	 *
	 * @var callable
	 */
	private $failure_message;

	/**
	 * PluginInstaller constructor.
	 *
	 * @param string   $plugin_slug     Companion plugin's WordPress.org slug.
	 * @param string   $plugin_class    Companion plugin's fully-qualified main class.
	 * @param callable $failure_message Builds the user-facing failure notice.
	 */
	public function __construct( $plugin_slug, $plugin_class, callable $failure_message ) {
		$this->plugin_slug     = $plugin_slug;
		$this->plugin_class    = $plugin_class;
		$this->failure_message = $failure_message;

		add_action( 'admin_init', array( $this, 'maybe_install' ) );
		add_action( 'admin_notices', array( $this, 'installation_failed_notice' ) );
	}

	/**
	 * Option recording that an installation attempt was made.
	 *
	 * @return string
	 */
	protected function get_attempted_option() {
		return 'moowoodle_' . $this->plugin_slug . '_install_attempted';
	}

	/**
	 * Option holding the last installation or activation failure.
	 *
	 * @return string
	 */
	protected function get_failure_option() {
		return 'moowoodle_' . $this->plugin_slug . '_install_failed';
	}

	/**
	 * Whether the companion plugin is active.
	 *
	 * @return bool
	 */
	public function is_installed() {
		return class_exists( $this->plugin_class );
	}

	/**
	 * Install or activate the companion once, if the current user has permission.
	 *
	 * @return void
	 */
	public function maybe_install() {
		if ( $this->is_installed() ) {
			delete_option( $this->get_failure_option() );
			return;
		}

		if ( get_option( $this->get_attempted_option() ) ) {
			return;
		}

		if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		update_option( $this->get_attempted_option(), time() );

		$plugin_file = $this->installed_plugin_file();

		if ( $plugin_file ) {
			$this->activate( $plugin_file );
			return;
		}

		$this->install_and_activate();
	}

	/**
	 * Get the main plugin file if the companion is installed but inactive.
	 *
	 * @return string Plugin file relative to the plugins directory, or an empty string.
	 */
	public function installed_plugin_file() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$main_file = $this->plugin_slug . '.php';

		foreach ( array_keys( get_plugins() ) as $plugin_file ) {
			if ( basename( $plugin_file ) === $main_file ) {
				return $plugin_file;
			}
		}

		return '';
	}

	/**
	 * Activate an installed copy of the companion plugin.
	 *
	 * @param string $plugin_file Plugin file relative to the plugins directory.
	 * @return void
	 */
	protected function activate( $plugin_file ) {
		$activated = activate_plugin( $plugin_file );

		if ( is_wp_error( $activated ) ) {
			$this->record_failure( $activated );
			return;
		}

		delete_option( $this->get_failure_option() );
	}

	/**
	 * Download and activate the companion from WordPress.org.
	 *
	 * @return void
	 */
	private function install_and_activate() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$plugin_information = plugins_api(
			'plugin_information',
			array(
				'slug'   => $this->plugin_slug,
				'fields' => array( 'sections' => false ),
			)
		);

		if ( is_wp_error( $plugin_information ) || ! is_object( $plugin_information ) || empty( $plugin_information->download_link ) ) {
			$failure = is_wp_error( $plugin_information )
				? $plugin_information
				: new \WP_Error(
					'companion_information_unavailable',
					sprintf(
						/* translators: %s: companion plugin slug, e.g. vulomail. */
						__( '%s could not be installed.', 'moowoodle' ),
						$this->plugin_slug
					)
				);

			$this->record_failure( $failure );
			return;
		}

		$upgrader = new \Plugin_Upgrader( new \Automatic_Upgrader_Skin() );
		$result   = $upgrader->install( $plugin_information->download_link );

		if ( is_wp_error( $result ) || ! $result ) {
			$failure = is_wp_error( $result )
				? $result
				: new \WP_Error(
					'companion_install_failed',
					sprintf(
						/* translators: %s: companion plugin slug, e.g. vulomail. */
						__( '%s could not be installed.', 'moowoodle' ),
						$this->plugin_slug
					)
				);

			$this->record_failure( $failure );
			return;
		}

		$plugin_file = $upgrader->plugin_info();

		if ( ! $plugin_file ) {
			$this->record_failure(
				new \WP_Error(
					'companion_activation_failed',
					sprintf(
						/* translators: %s: companion plugin slug, e.g. vulomail. */
						__( '%s was installed but could not be activated automatically.', 'moowoodle' ),
						$this->plugin_slug
					)
				)
			);
			return;
		}

		$this->activate( $plugin_file );
	}

	/**
	 * Save and log an installation or activation failure.
	 *
	 * @param \WP_Error $error The error to store and log.
	 * @return void
	 */
	private function record_failure( \WP_Error $error ) {
		update_option( $this->get_failure_option(), $error->get_error_message() );
		Util::log( $error );
	}

	/**
	 * Display the stored failure to users who can install plugins.
	 *
	 * @return void
	 */
	public function installation_failed_notice() {
		$message = get_option( $this->get_failure_option() );

		if ( ! $message || ! current_user_can( 'install_plugins' ) ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p><?php echo esc_html( call_user_func( $this->failure_message, $message ) ); ?></p>
		</div>
		<?php
	}
}
