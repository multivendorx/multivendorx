<?php
/**
 * Engagement class file.
 *
 * @package MultivendorX\Engagement
 */

namespace MultivendorX\Engagement;

defined( 'ABSPATH' ) || exit;

/**
 * Main entry point for the shared MultivendorX Engagement Framework. One singleton per
 * request, shared by every consuming plugin.
 *
 * Exposes its services (`notices`, `telemetry`, `text_domain`) the same way every plugin's own
 * bootstrap class does (see e.g. Notifima\Notifima::__get()) - a container array plus a magic
 * __get(), so a consuming plugin reads them as plain properties, no accessor methods needed:
 *
 *     Engagement::instance()->register_provider( 'your-plugin-slug', 'your-plugin-slug/v1' );
 *     Engagement::instance()->notices->request( [ 'kind' => 'notice', ... ] );
 *     Engagement::instance()->notices->request( [ 'kind' => 'campaign', ... ] );
 *     Engagement::instance()->telemetry->get_consent();
 *     Engagement::instance()->dispatch( 'setup_completed', [ ... ], 'your-plugin-slug' );
 *
 * @package MultivendorX\Engagement
 */
class Engagement {

    /**
     * Singleton instance.
     *
     * @var self|null
     */
    private static $instance = null;

    /**
     * Services exposed as plain properties via __get() - 'storage', 'notices', 'telemetry',
     * 'text_domain'. Not a general-purpose bag; every key is set once in the constructor (or,
     * for 'text_domain', updated once by register_provider()) and nowhere else.
     *
     * @var array<string, mixed>
     */
    private $container = array();

    /**
     * Event listeners, keyed by event name. Internal only - never exposed via __get(), since
     * nothing outside dispatch()/listen() needs direct access to the listener list itself.
     *
     * @var array<string, callable[]>
     */
    private $listeners = array();

    /**
     * REST namespaces already registered.
     *
     * @var string[]
     */
    private $registered_namespaces = array();

    /**
     * Registered providers, keyed by plugin slug - the slug passed to register_provider(),
     * value is that provider's own REST namespace. Used by dispatch() to validate a source
     * before attributing an event to it, so a typo'd/unregistered slug can't silently queue
     * telemetry under a product name nothing ever registered.
     *
     * @var array<string, string>
     */
    private $providers = array();

    /**
     * Private constructor - use instance().
     */
    private function __construct() {
        $this->container['storage']   = new Storage();
        $this->container['telemetry'] = new Telemetry();
        $this->container['notices']   = new Notices();

        // First registered provider's slug wins - see register_provider() and __get()'s
        // 'text_domain' fallback below. Free plugin slugs are also their text domain (i18n.md).
        $this->container['text_domain'] = 'default';

        add_action( 'init', array( $this, 'ensure_telemetry_cron_scheduled' ) );
        add_action( 'multivendorx_engagement_telemetry_transmit', array( $this->container['telemetry'], 'transmit_queued_events' ) );
    }

    /**
     * Register a listener for an event name. Any plugin/campaign manager may listen.
     *
     * @param string   $event    Event name.
     * @param callable $callback Receives (array $payload).
     */
    public function listen( $event, callable $callback ) {
        if ( ! isset( $this->listeners[ $event ] ) ) {
            $this->listeners[ $event ] = array();
        }
        $this->listeners[ $event ][] = $callback;
    }

    /**
     * Run local listeners, then queue the event for optional telemetry. $source is optional -
     * omit it (as every existing caller before provider attribution existed did, and backward
     * compatibility keeps working) for an unattributed event, or pass a plugin slug previously
     * given to register_provider() to attribute it. The source is a plain argument, never
     * written into $payload, so local listeners keep receiving exactly the payload the caller
     * gave them - and unlike a mutable "current plugin" property, this is safe when multiple
     * plugins' hooks run in the same request: each call states its own source explicitly,
     * nothing is left to ambient/global state.
     *
     * @param string $event   Event name.
     * @param array  $payload Event payload, passed through unchanged.
     * @param string $source  Optional plugin slug previously passed to register_provider().
     * @return true|\WP_Error True on success, WP_Error if a given $source was never registered.
     */
    public function dispatch( $event, array $payload = array(), $source = '' ) {
        if ( $source ) {
            $source = sanitize_key( $source );

            if ( ! isset( $this->providers[ $source ] ) ) {
                return new \WP_Error( 'engagement_unregistered_source', 'Source is not a registered provider.' );
            }
        }

        foreach ( $this->listeners[ $event ] ?? array() as $callback ) {
            call_user_func( $callback, $payload );
        }

        $this->container['telemetry']->queue_event( $event, $payload, $source );

        return true;
    }

    /**
     * Schedule the daily telemetry transmission cron event once.
     */
    public function ensure_telemetry_cron_scheduled() {
        if ( ! wp_next_scheduled( 'multivendorx_engagement_telemetry_transmit' ) ) {
            wp_schedule_event( time(), 'daily', 'multivendorx_engagement_telemetry_transmit' );
        }
    }

    /**
     * Get (and lazily create) the shared instance.
     *
     * @return self
     */
    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Whether a given plugin is active on this site or network. Generic helper, not tied to
     * any one plugin - used by consuming plugins to check a third-party dependency (e.g.
     * VuloMail) without each duplicating the same `is_plugin_active()` bootstrap check.
     *
     * @param string $plugin_file Plugin file relative to the plugins directory, e.g. 'vulomail/vulomail.php'.
     * @return bool
     */
    public static function is_plugin_active( $plugin_file ) {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        return is_plugin_active( $plugin_file );
    }

    /**
     * Remove everything the framework itself stored under one plugin's id - called from that
     * plugin's own uninstall.php. Covers every per-plugin key VuloCloudTracker/register_provider()
     * generate from `plugin_id` (connection, verification token, daily cron, activation/setup
     * flags). Deliberately does NOT touch the shared `multivendorx_engagement_settings`/
     * `multivendorx_engagement_data` options - those hold state (notices, campaigns, telemetry
     * consent) that other plugins using the framework still need, so uninstalling one plugin
     * must never wipe them.
     *
     * @param string $plugin_id Plugin slug previously passed to register_provider(), e.g. 'notifima'.
     */
    public static function uninstall_plugin_data( $plugin_id ) {
        $plugin_id = sanitize_key( $plugin_id );

        delete_option( $plugin_id . '_vulocloud_connection' );
        delete_option( $plugin_id . '_engagement_activated_at' );
        delete_option( $plugin_id . '_engagement_setup_dispatched' );
        delete_transient( $plugin_id . '_vulocloud_verification_token' );
        wp_clear_scheduled_hook( $plugin_id . '_site_telemetry_daily' );
    }

    /**
     * Register a plugin as an Engagement Framework provider.
     *
     * @param string $source         Plugin slug, e.g. 'multivendorx', 'catalogx', 'moowoodle', 'notifima'.
     * @param string $rest_namespace Plugin's own REST namespace, e.g. 'your-plugin-slug/v1'.
     */
    public function register_provider( $source, $rest_namespace ) {
        $source = sanitize_key( $source );

        $activated_option = $source . '_engagement_activated_at';
        if ( ! get_option( $activated_option ) ) {
            update_option( $activated_option, time(), false );
        }

        $this->providers[ $source ] = $rest_namespace;

        if ( 'default' === $this->container['text_domain'] ) {
            $this->container['text_domain'] = $source;
        }

        if ( in_array( $rest_namespace, $this->registered_namespaces, true ) ) {
            return;
        }

        new Rest( $rest_namespace );
        $this->registered_namespaces[] = $rest_namespace;
    }

    /**
     * Magic getter - exposes $container entries ('storage', 'notices', 'telemetry',
     * 'text_domain') as plain properties, same convention as every plugin's own bootstrap
     * class (e.g. Notifima\Notifima::__get()).
     *
     * @param  mixed $property Property name.
     * @return mixed|\WP_Error Container value, or WP_Error for an unknown property.
     */
    public function __get( $property ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.propertyFound
        if ( array_key_exists( $property, $this->container ) ) {
            return $this->container[ $property ];
        }

        return new \WP_Error( sprintf( 'Call to unknown property %s.', $property ) );
    }
}
