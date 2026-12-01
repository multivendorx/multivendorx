<?php
/**
 * EngagementProvider class file.
 *
 * @package CatalogX
 */

namespace CatalogX;

defined( 'ABSPATH' ) || exit;

use MultivendorX\Engagement\Engagement;
use MultivendorX\Engagement\VuloCloudTracker;

/**
 * Registers CatalogX as a consumer of the shared MultivendorX Engagement Framework.
 *
 * @package CatalogX
 */
class EngagementProvider {

    const SOURCE = 'catalogx';

    /**
     * Guard option so `setup_completed` is only ever dispatched once per CATALOGX_OTHER_SETTINGS
     * `installed` flag becoming set - same pattern as Notifima's EngagementProvider.
     *
     * @var string
     */
    const SETUP_DISPATCHED_FLAG = 'catalogx_engagement_setup_dispatched';

    /**
     * Registers the provider if the shared framework package is available.
     */
    public function __construct() {
        if ( ! class_exists( Engagement::class ) ) {
            return;
        }

        add_action( 'catalogx_loaded', array( $this, 'register' ) );
    }

    /**
     * Register this plugin with the shared framework. register_campaigns() is deferred to
     * `init` separately (see below) - `catalogx_loaded` fires too early for `__()` calls on
     * the campaign's translatable content (triggers WP's "translation loading too early"
     * notice), same reasoning as Notifima's EngagementProvider.
     */
    public function register() {
        Engagement::instance()->register_provider( self::SOURCE, CatalogX()->rest_namespace );

        new Discovery\Communications();
        new VuloCloudTracker(
            array(
                'plugin_id'            => self::SOURCE,
                'plugin_version'       => CatalogX()->version,
                'vulocloud_url'        => CATALOGX_VULOCLOUD_URL,
                'vulocloud_org_id'     => CATALOGX_VULOCLOUD_ORGANIZATION_ID,
                'rest_namespace'       => CatalogX()->rest_namespace,
                'plugin_label'         => 'CatalogX',
                'pro_version'          => defined( 'CATALOGX_PRO_PLUGIN_VERSION' ) ? CATALOGX_PRO_PLUGIN_VERSION : '',
                'plugin_file'          => CatalogX()->plugin_path . 'Woocommerce_Catalog_Enquiry.php',
                'plugin_base'          => CatalogX()->plugin_base,
                'vendor_script_handle' => 'catalogx-vendor-script',
                'admin_script_handle'  => 'catalogx-admin-script',
                'admin_style_handle'   => 'catalogx-index-style',
            )
        );

        add_action( 'init', array( $this, 'register_campaigns' ) );
        add_action( 'init', array( $this, 'dispatch_setup_completed_on_install' ) );
        add_action( 'catalogx_clear_enquiry', array( $this, 'dispatch_feature_used_event' ) );
    }

    /**
     * Register CatalogX's onboarding campaign, shown once `setup_completed` fires. Not gated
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
                'id'        => 'catalogx_product_discovery',
                'type'      => 'onboarding',
                'source'    => self::SOURCE,
                'priority'  => 40,
                'trigger'   => array(
                    'event' => 'setup_completed',
                ),
                'content'   => array(
                    'title'       => __( 'Explore more catalog capabilities', 'catalogx' ),
                    'description' => __( 'CatalogX Pro adds advanced enquiry/quote workflows, wholesale pricing rules and bulk tools.', 'catalogx' ),
                    'layout'      => 'card',
                ),
                'actions'   => array(
                    array(
                        'id'    => 'explore',
                        'label' => __( 'Explore CatalogX Pro', 'catalogx' ),
                        'type'  => 'url',
                        'url'   => CATALOGX_PRO_SHOP_URL,
                    ),
                    array(
                        'id'    => 'dismiss',
                        'label' => __( 'Dismiss', 'catalogx' ),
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
     * Dispatch `setup_completed` once, the first time the plugin's own `installed` flag is
     * seen set. Checked on `init`, same reasoning as Notifima's EngagementProvider - activation
     * hooks run before this class's own hooks are registered.
     */
    public function dispatch_setup_completed_on_install() {
        if ( ! is_admin() || ! get_option( Utill::CATALOGX_OTHER_SETTINGS['installed'] ) || get_option( self::SETUP_DISPATCHED_FLAG ) ) {
            return;
        }

        update_option( self::SETUP_DISPATCHED_FLAG, 1, false );

        Engagement::instance()->dispatch( 'setup_completed', array(), self::SOURCE );
    }

    /**
     * Local usage milestone - dispatched on `catalogx_clear_enquiry`, the existing action
     * modules/Enquiry/Rest.php already fires once an enquiry is successfully submitted. Only
     * actually queued for transmission if telemetry consent is currently accepted (checked
     * inside TelemetryManager::queue_event()).
     */
    public function dispatch_feature_used_event() {
        Engagement::instance()->dispatch(
            'feature_used',
            array( 'feature' => 'enquiry' ),
            self::SOURCE
        );
    }
}
