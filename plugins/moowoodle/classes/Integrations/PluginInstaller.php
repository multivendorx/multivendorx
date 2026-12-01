<?php
/**
 * PluginInstaller class file.
 *
 * @package MooWoodle
 */

namespace MooWoodle\Integrations;

use MooWoodle\Util;
use VuloLabs\Integrations\PluginInstaller as BasePluginInstaller;

defined( 'ABSPATH' ) || exit;

/**
 * Silently installs/activates a companion plugin (VuloMail, VuloForm) if it isn't already active.
 * All of the install/activate/notice mechanics live in the shared `BasePluginInstaller`; this
 * subclass only supplies MooWoodle's option prefix, logger and fallback failure copy.
 */
class PluginInstaller extends BasePluginInstaller {

    /**
     * Prefix for this plugin's own option keys.
     *
     * @return string
     */
    protected function option_prefix() {
        return 'moowoodle_';
    }

    /**
     * Records an install/activation failure in this plugin's own log.
     *
     * @param mixed $error Usually a `WP_Error`.
     * @return void
     */
    protected function log( $error ) {
        Util::log( $error );
    }

    /**
     * Fallback copy for when the upgrader fails without a message of its own.
     *
     * @param string $plugin_slug The companion's slug, e.g. 'vulomail'.
     * @return string
     */
    protected function install_failed_message( $plugin_slug ) {
        return sprintf(
            /* translators: %s: companion plugin slug, e.g. vulomail. */
            __( '%s could not be installed.', 'moowoodle' ),
            $plugin_slug
        );
    }
}
