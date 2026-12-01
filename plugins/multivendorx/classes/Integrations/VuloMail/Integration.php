<?php
/**
 * Integration class file.
 *
 * @package MultiVendorX
 */

namespace MultiVendorX\Integrations\VuloMail;

use MultiVendorX\Integrations\PluginInstaller;
use VuloLabs\Integrations\VuloMailIntegration;

defined( 'ABSPATH' ) || exit;

/**
 * Wires VuloMail in as MultiVendorX's email transport. Installs VuloMail via the shared
 * `PluginInstaller`; the one-time migration of a site's pre-5.0.21 admin email/SMS settings into
 * VuloMail's own connections lives in the sibling `Migration` class (triggered from `Install.php`'s
 * `do_migration()`). Also replaces `WC()->mailer()->emails[...]` as how MultiVendorX sends the two
 * admin emails that were still reaching for it, falling back to `wp_mail()` when VuloMail isn't
 * active -- those send mechanics live in the shared `VuloMailIntegration`, so only MultiVendorX's
 * own template defaults and source tag are supplied here.
 */
class Integration extends VuloMailIntegration {

    /**
     * Integration constructor.
     */
    public function __construct() {
        new PluginInstaller(
            'vulomail',
            '\VuloMail\VuloMail',
            static function ( $error_message ) {
                return sprintf(
                    /* translators: %s: error message. */
                    __( 'MultiVendorX could not automatically install the VuloMail plugin needed for email and SMS notifications: %s. Please install and activate "VuloMail" manually from the Plugins screen.', 'multivendorx' ),
                    $error_message
                );
            }
        );
        new Templates();
    }

    /**
     * This plugin's own email template defaults.
     *
     * @return array
     */
    protected static function templates() {
        return Templates::defaults();
    }

    /**
     * Identifies this plugin as the sender.
     *
     * @return string
     */
    protected static function source() {
        return 'multivendorx';
    }
}
