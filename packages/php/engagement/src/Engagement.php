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
 * Usage from a consuming plugin:
 *
 *     Engagement::instance()->register_provider( 'your-plugin-slug', 'your-plugin-slug/v1' );
 *     Engagement::instance()->notices()->request( [ 'kind' => 'notice', ... ] );
 *     Engagement::instance()->notices()->request( [ 'kind' => 'campaign', ... ] );
 *     Engagement::instance()->dispatch_for( 'your-plugin-slug', 'setup_completed', [ ... ] );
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
     * Shared storage instance.
     *
     * @var Storage
     */
    private $storage;

    /**
     * Shared notice manager - also owns campaign definitions (CampaignManager was folded into
     * it; see Manager's class docblock).
     *
     * @var Manager
     */
    private $notices;

    /**
     * Shared telemetry manager.
     *
     * @var TelemetryManager
     */
    private $telemetry;

    /**
     * Event listeners, keyed by event name.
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
     * value is that provider's own REST namespace. Used by dispatch_for() to validate a source
     * before attributing an event to it, so a typo'd/unregistered slug can't silently queue
     * telemetry under a product name nothing ever registered.
     *
     * @var array<string, string>
     */
    private $providers = array();

    /**
     * Text domain used for the framework's own UI strings (consent prompt, permission-denied
     * message, VuloCloud transport errors) - the first registered provider's slug, since free
     * plugin slugs are also their text domain (see i18n.md). Framework UI only ever renders for
     * one plugin's admin context per request, so "first registrant wins" is enough - there's no
     * need to track a domain per notice/campaign.
     *
     * @var string
     */
    private $text_domain = '';

    /**
     * Private constructor - use instance().
     */
    private function __construct() {
        $this->storage   = new Storage();
        $this->telemetry = new TelemetryManager( $this->storage, $this );
        $this->notices   = new Manager( $this->storage, $this->telemetry, $this );

        add_action( 'init', array( $this, 'ensure_telemetry_cron_scheduled' ) );
        add_action( 'multivendorx_engagement_telemetry_transmit', array( $this->telemetry, 'transmit_queued_events' ) );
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
     * Run local listeners, then queue the event for optional telemetry. No product attribution -
     * use dispatch_for() when the caller is a registered provider and wants its events attributed.
     * Kept working as-is for backward compatibility with existing callers.
     *
     * @param string $event   Event name.
     * @param array  $payload Event payload.
     */
    public function dispatch( $event, array $payload = array() ) {
        $this->run_listeners( $event, $payload );
        $this->telemetry->queue_event( $event, $payload );
    }

    /**
     * Same as dispatch(), but attributes the event to a specific registered provider - the
     * source is passed as a separate argument, never written into $payload, so local listeners
     * keep receiving exactly the payload the caller gave them. Unlike a mutable "current plugin"
     * property, this is safe when multiple plugins' hooks run in the same request: each call
     * states its own source explicitly, nothing is left to ambient/global state.
     *
     * @param string $source  Plugin slug previously passed to register_provider().
     * @param string $event   Event name.
     * @param array  $payload Event payload - unchanged, no 'product' key added here.
     * @return true|\WP_Error True on success, WP_Error if $source was never registered.
     */
    public function dispatch_for( $source, $event, array $payload = array() ) {
        $source = sanitize_key( $source );

        if ( ! isset( $this->providers[ $source ] ) ) {
            return new \WP_Error( 'engagement_unregistered_source', 'Source is not a registered provider.' );
        }

        $this->run_listeners( $event, $payload );
        $this->telemetry->queue_event( $event, $payload, $source );

        return true;
    }

    /**
     * Shared listener-running step for dispatch() and dispatch_for().
     *
     * @param string $event   Event name.
     * @param array  $payload Event payload, passed through unchanged.
     */
    private function run_listeners( $event, array $payload ) {
        foreach ( $this->listeners[ $event ] ?? array() as $callback ) {
            call_user_func( $callback, $payload );
        }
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

        if ( ! $this->text_domain ) {
            $this->text_domain = $source;
        }

        if ( in_array( $rest_namespace, $this->registered_namespaces, true ) ) {
            return;
        }

        new RESTController( $rest_namespace, $this->notices, $this->telemetry );
        $this->registered_namespaces[] = $rest_namespace;
    }

    /**
     * Get the shared notice manager.
     *
     * @return Manager
     */
    public function notices() {
        return $this->notices;
    }

    /**
     * The event bus is Engagement itself (see listen()/dispatch() above).
     *
     * @return self
     */
    public function events() {
        return $this;
    }

    /**
     * Get the shared telemetry manager.
     *
     * @return TelemetryManager
     */
    public function telemetry() {
        return $this->telemetry;
    }

    /**
     * Get the shared storage instance - also owns notice/campaign state rows (StateManager
     * was folded into it, see Storage's class docblock).
     *
     * @return Storage
     */
    public function storage() {
        return $this->storage;
    }

    /**
     * Text domain to translate the framework's own UI strings under - see $text_domain.
     * Falls back to 'default' (untranslated passthrough) if no provider has registered yet.
     *
     * @return string
     */
    public function text_domain() {
        return $this->text_domain ?: 'default';
    }
}
