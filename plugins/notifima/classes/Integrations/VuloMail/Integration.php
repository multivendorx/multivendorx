<?php
/**
 * Integration class file.
 *
 * @package Notifima
 */

namespace Notifima\Integrations\VuloMail;

use VuloLabs\Integrations\VuloMailIntegration;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces `WC_Email`/`WC()->mailer()->emails[...]` as how Notifima actually builds and sends
 * its transactional emails. Subject/content come from VuloMail's own editable copy
 * (`Templates::defaults()` registers them there) when it's active; when it's not, the same
 * defaults are used directly and the email goes out through plain `wp_mail()` instead.
 *
 * The send mechanics all live in the shared `VuloMailIntegration`; only Notifima's own template
 * defaults and source tag are supplied here.
 */
class Integration extends VuloMailIntegration {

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
        return 'notifima';
    }
}
