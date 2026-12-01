<?php
/**
 * Tracker class file.
 *
 * @package MultivendorX\Engagement
 */

namespace MultivendorX\Engagement;

defined( 'ABSPATH' ) || exit;

/**
 * Generic opt-in usage tracking for any consuming plugin (WordPress.org guideline 7) - nothing
 * is sent until the admin opts in via the shared Engagement Framework consent UI. One instance
 * per consuming plugin, fully configured through the constructor's `$config` array - no
 * plugin-specific code lives here, so every plugin gets identical behavior from one copy of
 * this class instead of duplicating it (this absorbed what used to be a near-identical
 * Notifima\Discovery\Tracker and CatalogX\Discovery\Tracker in each plugin).
 *
 * Required `$config` keys: `plugin_id`, `plugin_version`, `vulocloud_url`, `vulocloud_org_id`,
 * `rest_namespace`, `plugin_label` (the payload's 'Plugin' field, e.g. 'Notifima').
 *
 * Optional: `plugin_file` (absolute path, enables the deactivation cron-clear hook), `pro_version`
 * (defaults to ''), `plugin_base` + `vendor_script_handle` + `admin_script_handle` +
 * `admin_style_handle` (all four together enable the deactivation popup - omit any one to skip
 * it entirely, e.g. for a plugin with no such React component yet).
 *
 * @package MultivendorX\Engagement
 */
class Tracker {

    /**
     * Normalized configuration, see class docblock for the key list.
     *
     * @var array<string, string>
     */
    private $config;

    /**
     * Shared VuloCloud transport client, configured for this plugin.
     *
     * @var VuloCloudClient
     */
    private $client;

    /**
     * Constructor. Registers the shared-consent reaction, retry, cron, REST and (if configured)
     * deactivation-popup hooks.
     *
     * @param array $config See class docblock for required/optional keys.
     */
    public function __construct( array $config ) {
        $this->config = wp_parse_args(
            $config,
            array(
                'plugin_id'            => '',
                'plugin_version'       => '',
                'vulocloud_url'        => '',
                'vulocloud_org_id'     => '',
                'rest_namespace'       => '',
                'plugin_label'         => '',
                'pro_version'          => '',
                'plugin_file'          => '',
                'plugin_base'          => '',
                'vendor_script_handle' => '',
                'admin_script_handle'  => '',
                'admin_style_handle'   => '',
            )
        );

        $this->client = new VuloCloudClient(
            $this->config['vulocloud_url'],
            $this->config['vulocloud_org_id'],
            $this->config['plugin_id'],
            $this->config['plugin_version'],
            $this->config['plugin_id']
        );

        if ( class_exists( Engagement::class ) ) {
            add_action( 'multivendorx_engagement_telemetry_consent_changed', array( $this, 'handle_shared_consent_changed' ) );
        }

        // Retry a failed registration quietly on later admin visits - only ever after consent.
        add_action( 'admin_init', array( $this, 'maybe_retry_registration' ) );

        add_action( 'init', array( $this, 'ensure_daily_report_scheduled' ) );
        add_action( $this->cron_hook(), array( $this, 'report_current_state' ) );
        add_action( 'rest_api_init', array( $this, 'register_verification_route' ) );

        if ( $this->deactivation_popup_configured() ) {
            add_filter( 'plugin_action_links_' . $this->config['plugin_base'], array( $this, 'wrap_deactivate_link' ) );
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_deactivation_assets' ) );
            add_action( 'wp_ajax_' . $this->ajax_action(), array( $this, 'handle_deactivation_report_request' ) );
        }

        if ( $this->config['plugin_file'] ) {
            register_deactivation_hook( $this->config['plugin_file'], array( $this, 'on_plugin_deactivated' ) );
        }
    }

    /**
     * Whether tracking may actually run right now - delegates to the shared framework's
     * consent record.
     *
     * @return bool
     */
    private function is_tracking_enabled(): bool {
        if ( ! class_exists( Engagement::class ) ) {
            return false;
        }

        return Engagement::instance()->telemetry()->has_valid_consent();
    }

    /**
     * Shared-consent reaction: start/stop the VuloCloud registration/report cycle.
     *
     * @param string $status New shared consent status.
     */
    public function handle_shared_consent_changed( $status ): void {
        if ( 'accepted' === $status ) {
            $this->start_tracking();
            return;
        }

        if ( in_array( $status, array( 'declined', 'revoked' ), true ) ) {
            $this->stop_tracking();
        }
    }

    /**
     * Whether this build is configured to reach VuloCloud at all.
     *
     * @return bool
     */
    private function is_configured(): bool {
        return $this->client->is_configured();
    }

    /**
     * Whether this site holds a VuloCloud ConnectedSite credential.
     *
     * @return bool
     */
    public function is_connected(): bool {
        return $this->client->is_connected();
    }

    /**
     * Register with VuloCloud (first snapshot travels with the registration) or, if already
     * registered, send a fresh snapshot. Only ever called after consent.
     */
    private function start_tracking(): void {
        if ( ! $this->is_configured() ) {
            return;
        }

        $credential = $this->client->get_site_credential();
        if ( null === $credential ) {
            $this->register_site();
            return;
        }

        $this->report( $credential['site_id'], $credential['secret'], $this->get_tracking_payload() );
    }

    /**
     * Opt-out: best-effort, non-blocking revoke request, then forget the credential locally
     * either way - never blocked by, or dependent on, network reachability.
     */
    private function stop_tracking(): void {
        $credential = $this->client->get_site_credential();
        if ( null !== $credential && $this->is_configured() ) {
            $this->client->disconnect( $credential['site_id'], $credential['secret'] );
        }
    }

    /**
     * Retry a failed registration quietly on a later admin visit (once per day at most).
     */
    public function maybe_retry_registration(): void {
        if ( ! $this->is_tracking_enabled() || ! $this->is_configured() || $this->is_connected() || wp_doing_ajax() ) {
            return;
        }

        $last_attempt   = $this->client->get_last_register_attempt();
        $retry_interval = (int) apply_filters( $this->config['plugin_id'] . '_tracking_register_retry_interval', DAY_IN_SECONDS );

        if ( $last_attempt && ( time() - $last_attempt ) < $retry_interval ) {
            return;
        }

        $this->register_site();
    }

    /**
     * Expose the in-flight verification token so VuloCloud can confirm this domain registered
     * itself. Public by design - single-use, lives ten minutes, 404 when none is in flight.
     */
    public function register_verification_route(): void {
        $this->client->register_verification_route( $this->config['rest_namespace'] );
    }

    /**
     * Register with VuloCloud and store the returned credential - thin wrapper around the
     * shared client, which already publishes the verification token and parses the response.
     *
     * @return true|false|\WP_Error False only when skipped outright (an AJAX request).
     */
    public function register_site() {
        if ( wp_doing_ajax() ) {
            return false;
        }

        return $this->client->register_site( $this->get_tracking_payload() );
    }

    /*
    |--------------------------------------------------------------------------
    | Telemetry
    |--------------------------------------------------------------------------
    */

    /**
     * Schedule the daily report if it isn't already.
     */
    public function ensure_daily_report_scheduled(): void {
        if ( ! wp_next_scheduled( $this->cron_hook() ) ) {
            wp_schedule_event( time(), 'daily', $this->cron_hook() );
        }
    }

    /**
     * Daily cron callback - a no-op without consent.
     */
    public function report_current_state(): void {
        if ( ! $this->is_tracking_enabled() ) {
            return;
        }
        $this->start_tracking();
    }

    /**
     * Stop the daily cron on deactivation. No network call here - this hook fires on every
     * deactivation path (bulk, WP-CLI) a deactivation popup can't intercept; the popup's own
     * AJAX handler (if configured) sends the final report before this ever runs.
     */
    public function on_plugin_deactivated(): void {
        wp_clear_scheduled_hook( $this->cron_hook() );
    }

    /**
     * Build the snapshot sent to VuloCloud - the generic site/environment fields come from
     * the shared client; only this plugin's own identity fields are added here.
     *
     * @return array
     */
    public function get_tracking_payload(): array {
        $payload                = VuloCloudClient::build_site_snapshot();
        $payload['Plugin']      = $this->config['plugin_label'];
        $payload['Version']     = $this->config['plugin_version'];
        $payload['Status']      = 'active';
        $payload['Pro Version'] = $this->config['pro_version'];

        return apply_filters( $this->config['plugin_id'] . '_tracking_payload', $payload );
    }

    /**
     * POST one snapshot to VuloCloud for the already-registered connection - thin wrapper
     * around the shared client, which already handles the 401/403/404-drops-connection case.
     *
     * @param string $site_id           ConnectedSite id.
     * @param string $secret            Plaintext site secret.
     * @param array  $payload           Snapshot from get_tracking_payload().
     * @param bool   $blocking          Wait for the response instead of fire-and-forget.
     * @param bool   $allow_during_ajax Send even during wp_doing_ajax() - the deactivation popup only.
     * @return bool True if VuloCloud acknowledged the ping (always false when non-blocking).
     */
    public function report( string $site_id, string $secret, array $payload, bool $blocking = false, bool $allow_during_ajax = false ): bool {
        if ( ! $this->is_configured() || ! $this->is_tracking_enabled() ) {
            return false;
        }

        return $this->client->report( $site_id, $secret, $payload, $blocking, $allow_during_ajax );
    }

    /*
    |--------------------------------------------------------------------------
    | Deactivation popup - only wired up if `plugin_base` + the three script handles were
    | all given in $config (see deactivation_popup_configured()).
    |--------------------------------------------------------------------------
    */

    /**
     * Whether enough config was given to wire up the deactivation popup.
     *
     * @return bool
     */
    private function deactivation_popup_configured(): bool {
        return (bool) ( $this->config['plugin_base'] && $this->config['vendor_script_handle'] && $this->config['admin_script_handle'] && $this->config['admin_style_handle'] );
    }

    /**
     * Wrap the Plugins-screen "Deactivate" link with the React popup.
     *
     * @param array $links Existing plugin action links.
     * @return array
     */
    public function wrap_deactivate_link( array $links ): array {
        if ( ! isset( $links['deactivate'] ) || ! preg_match( '/href="([^"]+)"/', $links['deactivate'], $matches ) ) {
            return $links;
        }

        $deactivate_url = html_entity_decode( $matches[1], ENT_QUOTES );

        // Nonce/action travel as data attributes on the same mount point rather than a separate
        // wp_localize_script() call - one fewer inline <script> and global for the popup to read.
        $links['deactivate'] = str_replace( '<a ', '<a id="' . esc_attr( $this->link_id() ) . '" ', $links['deactivate'] )
            . '<div id="' . esc_attr( $this->popup_root_id() ) . '"'
            . ' data-deactivate-url="' . esc_attr( $deactivate_url ) . '"'
            . ' data-action="' . esc_attr( $this->ajax_action() ) . '"'
            . ' data-nonce="' . esc_attr( wp_create_nonce( $this->nonce_action() ) ) . '"'
            . '></div>';

        return $links;
    }

    /**
     * Enqueue the plugin's own admin React bundle on the Plugins screen only, so its
     * DeactivationPopup component can mount there too.
     *
     * @param string $hook_suffix Current admin page, as passed by the 'admin_enqueue_scripts' action.
     */
    public function enqueue_deactivation_assets( string $hook_suffix ): void {
        if ( 'plugins.php' !== $hook_suffix ) {
            return;
        }

        wp_enqueue_script( 'wp-element' );
        wp_enqueue_script( $this->config['vendor_script_handle'] );
        wp_enqueue_script( $this->config['admin_script_handle'] );
        wp_enqueue_style( $this->config['admin_style_handle'] );
    }

    /**
     * AJAX handler behind the popup's "Send report & Deactivate" button. Always responds
     * success - a failed report must never block deactivation.
     */
    public function handle_deactivation_report_request(): void {
        check_ajax_referer( $this->nonce_action(), 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( null, 403 );
        }

        if ( $this->is_configured() ) {
            $payload                     = $this->get_tracking_payload();
            $payload['Status']           = 'Deactivated';
            $payload['Deactivated Date'] = time();

            $credential = $this->is_connected() ? $this->client->get_site_credential() : null;

            if ( null !== $credential && $this->is_tracking_enabled() ) {
                $this->report( $credential['site_id'], $credential['secret'], $payload, true, true );
            } elseif ( null === $credential ) {
                $this->send_one_time_deactivation_report( $payload );
            }
        }

        wp_send_json_success();
    }

    /**
     * One-time report for a deactivating site with no ongoing credential - thin wrapper
     * around the shared client, which handles the register-then-ingest flow and never stores
     * anything locally for this case.
     *
     * @param array $payload Final snapshot to send (Status already set to "Deactivated").
     */
    private function send_one_time_deactivation_report( array $payload ): void {
        if ( ! $this->is_configured() ) {
            return;
        }

        $this->client->send_one_time_report( $payload, 'deactivation_report' );
    }

    /**
     * Daily telemetry cron hook name, derived from the plugin id.
     *
     * @return string
     */
    private function cron_hook(): string {
        return $this->config['plugin_id'] . '_site_telemetry_daily';
    }

    /**
     * Deactivation-report AJAX action name, derived from the plugin id.
     *
     * @return string
     */
    private function ajax_action(): string {
        return $this->config['plugin_id'] . '_deactivation_report';
    }

    /**
     * Deactivation-report nonce action name, derived from the plugin id.
     *
     * @return string
     */
    private function nonce_action(): string {
        return $this->config['plugin_id'] . '_deactivation_nonce';
    }

    /**
     * DOM id of the "Deactivate" link the popup listens for clicks on.
     *
     * @return string
     */
    private function link_id(): string {
        return $this->config['plugin_id'] . '-deactivate-link';
    }

    /**
     * DOM id of the popup's own mount point/data-attribute carrier.
     *
     * @return string
     */
    private function popup_root_id(): string {
        return $this->config['plugin_id'] . '-deactivation-popup';
    }
}
