<?php
/**
 * EngagementProvider class file.
 *
 * @package Notifima
 */

namespace Notifima;

defined( 'ABSPATH' ) || exit;

use MultivendorX\Engagement\Engagement;
use MultivendorX\Engagement\VuloCloudTracker;

/**
 * Registers Notifima as the first consumer of the shared MultivendorX Engagement Framework.
 *
 * @package Notifima
 */
class EngagementProvider {

    const SOURCE = 'notifima';

    /**
     * Registers the provider if the shared framework package is available.
     */
    public function __construct() {
        if ( ! class_exists( Engagement::class ) ) {
            return;
        }

        add_action( 'notifima_loaded', array( $this, 'register' ) );
    }

    /**
     * Register this plugin with the shared framework and migrate any existing consent.
     * register_campaigns() is deferred to `init` since `notifima_loaded` fires too early
     * for `__()` calls (triggers WP's "translation loading too early" notice).
     */
    public function register() {
        Engagement::instance()->register_provider( self::SOURCE, Notifima()->rest_namespace );

        new VuloCloudTracker(
            array(
                'plugin_id'            => self::SOURCE,
                'plugin_version'       => Notifima()->version,
                'vulocloud_url'        => NOTIFIMA_VULOCLOUD_URL,
                'vulocloud_org_id'     => NOTIFIMA_VULOCLOUD_ORGANIZATION_ID,
                'rest_namespace'       => Notifima()->rest_namespace,
                'plugin_label'         => 'Notifima',
                'pro_version'          => defined( 'NOTIFIMA_PRO_PLUGIN_VERSION' ) ? NOTIFIMA_PRO_PLUGIN_VERSION : '',
                'plugin_file'          => Notifima()->plugin_path . 'product_stock_alert.php',
                'plugin_base'          => Notifima()->plugin_base,
                'vendor_script_handle' => 'notifima-components-script',
                'admin_script_handle'  => 'notifima-admin-script',
                'admin_style_handle'   => 'notifima-admin-style',
            )
        );

        $this->migrate_existing_consent();

        add_action( 'init', array( $this, 'register_campaigns' ) );
        add_action( 'init', array( $this, 'dispatch_setup_completed_on_install' ) );
        add_action( 'notifima_site_telemetry_daily', array( $this, 'dispatch_feature_used_event' ) );
    }

    /**
     * One-time bridge: if Notifima's own tri-state tracker consent (`notifima_tracking_consent`
     * = 'yes'/'no') was already decided before this plugin integrated the shared framework,
     * mirror that decision into the shared 5-state record so the admin isn't asked twice.
     * Does nothing once the shared record already has its own decision - this only ever
     * seeds an 'undecided' shared record, it never overwrites a later shared decision.
     */
    private function migrate_existing_consent() {
        $shared_consent = Engagement::instance()->telemetry->get_consent();
        if ( 'undecided' !== $shared_consent['status'] ) {
            return;
        }

        $existing = get_option( 'notifima_tracking_consent', false );
        if ( false === $existing ) {
            return; // Tracker's own notice hasn't been answered yet either - let the shared prompt ask once.
        }

        if ( 'yes' === $existing ) {
            Engagement::instance()->telemetry->accept();
        } else {
            Engagement::instance()->telemetry->decline();
        }
    }

    /**
     * Register Notifima's onboarding campaign, shown once `setup_completed` fires. Not gated
     * on usage duration - onboarding is a first-run moment. Priority competes fairly with the
     * consent prompt and other notices (priority must exceed 90 to win, see Notices::render()), nothing is hardcoded
     * to go first. Hooked to `init`, same early-textdomain reason as register().
     */
    public function register_campaigns() {
        if ( ! is_admin() ) {
            return;
        }

        Engagement::instance()->notices->request(
            array(
                'kind'      => 'campaign',
                'id'        => 'notifima_product_discovery',
                'type'      => 'onboarding',
                'source'    => self::SOURCE,
                'priority'  => 40,
                'trigger'   => array(
                    'event' => 'setup_completed',
                ),
                'content'   => array(
                    'title'       => __( 'Explore more stock alert capabilities', 'notifima' ),
                    'description' => __( 'Notifima Pro adds waitlists, bulk back-in-stock exports and automated follow-ups.', 'notifima' ),
                    'layout'      => 'card',
                ),
                'actions'   => array(
                    array(
                        'id'    => 'explore',
                        'label' => __( 'Explore Notifima Pro', 'notifima' ),
                        'type'  => 'url',
                        'url'   => NOTIFIMA_PRO_SHOP_URL,
                    ),
                    array(
                        'id'    => 'dismiss',
                        'label' => __( 'Dismiss', 'notifima' ),
                        'type'  => 'dismiss',
                    ),
                ),
                'frequency' => array(
                    'max_impressions' => 2,
                    'cooldown_days'   => 14,
                ),
            )
        );
    }

    /**
     * Local, consent-independent usage milestone - dispatched daily alongside Tracker's own
     * existing cron hook. Always runs; only actually queued for transmission if telemetry
     * consent is currently accepted (checked inside TelemetryManager::queue_event()).
     */
    public function dispatch_feature_used_event() {
        Engagement::instance()->dispatch(
            'feature_used',
            array( 'feature' => 'stock_alerts' ),
            self::SOURCE
        );
    }

    /**
     * Dispatch `setup_completed` once, the first time `notifima_installed` is seen set.
     *
     * Checked on `init` (not inside `activate()`, which runs before this class's hooks even
     * exist) and gated to wp-admin, same as register_campaigns() - otherwise a non-admin
     * request could burn SETUP_DISPATCHED_FLAG with no listener registered yet to catch it.
     */
    public function dispatch_setup_completed_on_install() {
        if ( ! is_admin() || ! get_option( 'notifima_installed' ) || get_option( 'notifima_engagement_setup_dispatched' ) ) {
            return;
        }

        update_option( 'notifima_engagement_setup_dispatched', 1, false );

        Engagement::instance()->dispatch( 'setup_completed', array(), self::SOURCE );
    }
}
