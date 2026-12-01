<?php
/**
 * VuloCloudTracker class file.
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
 * Also owns the VuloCloud HTTP transport itself (register a site, send a snapshot, disconnect,
 * encrypt/decrypt the stored site secret) - VuloCloudClient was folded in here, since this was
 * its only consumer: Tracker existed purely to orchestrate VuloCloudClient calls with WordPress
 * hooks, so keeping them as two classes added indirection without a real separation of concerns.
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
class VuloCloudTracker {

    /**
     * Normalized configuration, see class docblock for the key list. `plugin_id` doubles as
     * the VuloCloud option/transient prefix and the text domain for this class's own error
     * strings, since every free plugin's slug matches both.
     *
     * @var array<string, string>
     */
    private $config;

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
        return '' !== $this->config['vulocloud_url'] && '' !== $this->config['vulocloud_org_id'];
    }

    /**
     * Whether this site already holds a VuloCloud ConnectedSite credential.
     *
     * @return bool
     */
    public function is_connected(): bool {
        $connection = $this->get_connection();
        return '' !== $connection['site_id'] && '' !== $connection['secret_enc'];
    }

    /**
     * The decrypted site credential, or null when not connected / undecryptable.
     *
     * @return array|null { site_id: string, secret: string }
     */
    private function get_site_credential() {
        $connection = $this->get_connection();
        if ( '' === $connection['site_id'] || '' === $connection['secret_enc'] ) {
            return null;
        }

        $secret = $this->decrypt_secret( $connection['secret_enc'] );
        if ( null === $secret ) {
            return null;
        }

        return array(
            'site_id' => $connection['site_id'],
            'secret'  => $secret,
        );
    }

    /**
     * Register with VuloCloud (first snapshot travels with the registration) or, if already
     * registered, send a fresh snapshot. Only ever called after consent.
     */
    private function start_tracking(): void {
        if ( ! $this->is_configured() ) {
            return;
        }

        $credential = $this->get_site_credential();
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
        $credential = $this->get_site_credential();
        if ( null !== $credential && $this->is_configured() ) {
            $this->disconnect( $credential['site_id'], $credential['secret'] );
        }
    }

    /**
     * Retry a failed registration quietly on a later admin visit (once per day at most).
     */
    public function maybe_retry_registration(): void {
        if ( ! $this->is_tracking_enabled() || ! $this->is_configured() || $this->is_connected() || wp_doing_ajax() ) {
            return;
        }

        $last_attempt   = (int) $this->get_connection()['last_register_attempt'];
        $retry_interval = (int) apply_filters( $this->config['plugin_id'] . '_tracking_register_retry_interval', DAY_IN_SECONDS );

        if ( $last_attempt && ( time() - $last_attempt ) < $retry_interval ) {
            return;
        }

        $this->register_site();
    }

    /**
     * Register a REST route exposing the in-flight verification token. Public by design -
     * single-use, lives ten minutes, 404 when none is in flight.
     */
    public function register_verification_route(): void {
        register_rest_route(
            $this->config['rest_namespace'],
            '/tracking/verification',
            array(
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_verification_token' ),
                'permission_callback' => '__return_true',
            )
        );
    }

    /**
     * REST callback for the verification route registered above.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function get_verification_token() {
        $token = get_transient( $this->verification_transient_key() );
        if ( ! is_string( $token ) || '' === $token ) {
            $message = __( 'No registration is in progress.', $this->config['plugin_id'] ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain
            return new \WP_Error( 'vulocloud_no_pending_verification', $message, array( 'status' => 404 ) );
        }

        $response = new \WP_REST_Response(
            array(
                'token'            => $token,
                'plugin'           => $this->config['plugin_id'],
                'pluginActive'     => true,
                'pluginVersion'    => $this->config['plugin_version'],
                'wordpressVersion' => get_bloginfo( 'version' ),
            )
        );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    /**
     * Register with VuloCloud and store the returned credential.
     *
     * @return true|false|\WP_Error False only when skipped outright (an AJAX request).
     */
    public function register_site() {
        if ( wp_doing_ajax() ) {
            return false;
        }

        $this->save_connection( array( 'last_register_attempt' => time() ) );

        $response = $this->post( '/connected-sites/register', $this->registration_body( $this->get_tracking_payload() ), true );

        $log_context = 'vulocloud_register_' . $this->config['plugin_id'];
        $body        = $this->parse_response( $response, array( 'siteId', 'siteSecret' ), $log_context );
        if ( null === $body ) {
            return new \WP_Error(
                'vulocloud_register_failed',
                __( 'VuloCloud site registration failed.', $this->config['plugin_id'] ) // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain
            );
        }

        $secret_enc = $this->encrypt_secret( (string) $body['siteSecret'] );
        if ( null === $secret_enc ) {
            return new \WP_Error(
                'vulocloud_encryption_unavailable',
                __( 'This server cannot encrypt the VuloCloud credential (OpenSSL is unavailable).', $this->config['plugin_id'] ) // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain
            );
        }

        $this->save_connection(
            array(
                'site_id'               => sanitize_text_field( (string) $body['siteId'] ),
                'secret_enc'            => $secret_enc,
                'connected_at'          => current_time( 'mysql' ),
                'last_reported_at'      => current_time( 'mysql' ),
                'last_register_attempt' => 0,
            )
        );

        return true;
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
     * Build the generic site/environment fields every tracking payload needs (site info,
     * PHP/theme/host details, active/inactive plugin lists), then layer this plugin's own
     * identity fields on top.
     *
     * @return array
     */
    public function get_tracking_payload(): array {
        global $wpdb;

        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins    = array_keys( get_plugins() );
        $active_plugins = (array) get_option( 'active_plugins', array() );
        if ( is_multisite() ) {
            $network_plugins = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
            $active_plugins   = array_merge( $active_plugins, $network_plugins );
        }
        $active_plugins = array_values( array_unique( $active_plugins ) );

        $theme         = wp_get_theme();
        $server_header = filter_input( INPUT_SERVER, 'SERVER_SOFTWARE', FILTER_UNSAFE_RAW );

        $current_user = wp_get_current_user();
        $email        = $current_user->exists() && $current_user->user_email
            ? $current_user->user_email
            : get_bloginfo( 'admin_email' );

        $payload = array(
            'Site Name'          => get_bloginfo( 'name' ),
            'Site Version'       => get_bloginfo( 'version' ),
            'Site Language'      => get_bloginfo( 'language' ),
            'Charset'            => get_bloginfo( 'charset' ),
            'Php Version'        => phpversion(),
            'Multisite'          => is_multisite(),
            'File Location'      => ABSPATH,
            'Email'              => sanitize_email( $email ),
            'Server'             => sanitize_text_field( (string) ( $server_header ?? getenv( 'SERVER_SOFTWARE' ) ) ),
            'Text Direction'     => is_rtl() ? 'rtl' : 'ltr',
            'Theme'              => sanitize_text_field( (string) $theme->get( 'Name' ) ),
            'Theme Version'      => sanitize_text_field( (string) $theme->get( 'Version' ) ),
            'Platform'           => 'WordPress',
            'Database'           => $wpdb->db_version(),
            'Environment'        => wp_get_environment_type(),
            'Hosting Type'       => $this->detect_hosting_type(),
            'Commerce Platform'  => defined( 'WC_VERSION' ) ? 'WooCommerce ' . WC_VERSION : '',
            'Site URL'           => home_url(),
            'Active Plugins'     => $active_plugins,
            'Inactive Plugins'   => array_values( array_diff( $all_plugins, $active_plugins ) ),
            'Plugin'             => $this->config['plugin_label'],
            'Version'            => $this->config['plugin_version'],
            'Status'             => 'active',
            'Pro Version'        => $this->config['pro_version'],
        );

        return apply_filters( $this->config['plugin_id'] . '_tracking_payload', $payload );
    }

    /**
     * Best-effort recognition of hosts via a well-known constant/function.
     *
     * @return string
     */
    private function detect_hosting_type(): string {
        if ( defined( 'WPE_APIKEY' ) ) {
            return 'WP Engine';
        }
        if ( defined( 'KINSTAMYSQLTUNNEL' ) || function_exists( 'kinsta_cache_purge' ) ) {
            return 'Kinsta';
        }
        if ( defined( 'PANTHEON_ENVIRONMENT' ) ) {
            return 'Pantheon';
        }
        if ( defined( 'IS_PRESSABLE' ) && IS_PRESSABLE ) {
            return 'Pressable';
        }
        if ( defined( 'FLYWHEEL_CONFIG_DIR' ) ) {
            return 'Flywheel';
        }
        if ( defined( 'GD_SYSTEM_PLUGIN_DIR' ) ) {
            return 'GoDaddy';
        }
        if ( defined( 'WPCOMSH__FILE__' ) ) {
            return 'WordPress.com';
        }
        return '';
    }

    /**
     * POST one snapshot to VuloCloud for the already-registered connection. A 401/403/404
     * drops the stored connection.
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

        if ( wp_doing_ajax() && ! $allow_during_ajax ) {
            return false;
        }

        $response = $this->post(
            '/connected-sites/ingest',
            array(
                'siteId'  => $site_id,
                'secret'  => $secret,
                'payload' => $payload,
            ),
            $blocking
        );

        if ( ! $blocking || is_wp_error( $response ) ) {
            return false;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );

        if ( in_array( $status, array( 401, 403, 404 ), true ) ) {
            $this->clear_connection();
            return false;
        }

        if ( $status >= 200 && $status < 300 ) {
            $this->save_connection( array( 'last_reported_at' => current_time( 'mysql' ) ) );
            return true;
        }

        return false;
    }

    /**
     * Best-effort opt-out request, then forget the credential locally either way.
     *
     * @param string $site_id ConnectedSite id.
     * @param string $secret  Plaintext site secret.
     */
    private function disconnect( string $site_id, string $secret ): void {
        $this->post(
            '/connected-sites/disconnect',
            array(
                'siteId' => $site_id,
                'secret' => $secret,
            ),
            false,
            10
        );
        $this->clear_connection();
    }

    /**
     * One-time report for a site with no ongoing credential. Never stores anything locally.
     *
     * @param array  $payload Snapshot to send.
     * @param string $purpose Sent to VuloCloud as the registration's `purpose` field.
     * @return bool
     */
    private function send_one_time_report( array $payload, string $purpose = 'one_time_report' ): bool {
        $registration_body = $this->registration_body( $payload, $purpose );
        $response           = $this->post( '/connected-sites/register', $registration_body, true );

        $log_context = 'vulocloud_one_time_register_' . $this->config['plugin_id'];
        $body        = $this->parse_response( $response, array( 'siteId', 'reportToken' ), $log_context );
        if ( null === $body ) {
            return false;
        }

        $response = $this->post(
            '/connected-sites/ingest',
            array(
                'siteId'      => sanitize_text_field( (string) $body['siteId'] ),
                'reportToken' => (string) $body['reportToken'],
                'payload'     => $payload,
            ),
            true
        );

        return ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) < 300;
    }

    /**
     * Build the `/connected-sites/register` request body.
     *
     * @param array       $payload Snapshot to send.
     * @param string|null $purpose Optional `purpose` field for a one-time registration.
     * @return array
     */
    private function registration_body( array $payload, $purpose = null ): array {
        $body = array(
            'organizationId'    => $this->config['vulocloud_org_id'],
            'pluginId'          => $this->config['plugin_id'],
            'domain'            => home_url(),
            'verificationToken' => $this->publish_verification_token(),
        );

        if ( null !== $purpose ) {
            $body['purpose'] = $purpose;
        }

        $body['payload'] = $payload;

        return $body;
    }

    /**
     * POST JSON to a VuloCloud endpoint.
     *
     * @param string $path     Endpoint path, e.g. '/connected-sites/register'.
     * @param array  $body     Request body, JSON-encoded as-is.
     * @param bool   $blocking True to wait for the response; false (default) to fire-and-forget.
     * @param int    $timeout  Request timeout in seconds.
     * @return array|\WP_Error Same shape wp_remote_post() returns.
     */
    private function post( string $path, array $body, bool $blocking = false, int $timeout = 15 ) {
        return wp_remote_post(
            $this->config['vulocloud_url'] . $path,
            array(
                'timeout'    => $timeout,
                'blocking'   => $blocking,
                'headers'    => array( 'Content-Type' => 'application/json' ),
                'user-agent' => $this->get_user_agent(),
                'body'       => wp_json_encode( $body ),
            )
        );
    }

    /**
     * Parse a wp_remote_post() response, decoding the JSON body and checking required keys.
     *
     * @param array|\WP_Error $response      Result of a post() call.
     * @param string[]        $required_keys Body keys that must be non-empty for success.
     * @param string          $log_context   Passed through to error_log() on failure.
     * @return array|null Decoded body on success, null on any failure.
     */
    private function parse_response( $response, array $required_keys, string $log_context ) {
        if ( is_wp_error( $response ) ) {
            $this->log( $log_context, array( 'error' => $response->get_error_message() ) );
            return null;
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        $has_required_keys = is_array( $body );
        foreach ( $required_keys as $key ) {
            if ( empty( $body[ $key ] ) ) {
                $has_required_keys = false;
                break;
            }
        }

        if ( $status < 200 || $status >= 300 || ! $has_required_keys ) {
            $this->log(
                $log_context,
                array(
                    'status' => $status,
                    'body'   => wp_remote_retrieve_body( $response ),
                )
            );
            return null;
        }

        return $body;
    }

    /**
     * Log a failure to WP's own debug log.
     *
     * @param string $context Log context label.
     * @param array  $data    Extra data to log.
     */
    private function log( string $context, array $data ): void {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional debug-only diagnostic, no plugin-specific logger to depend on from a shared package.
            error_log( sprintf( '[%s] %s', $context, wp_json_encode( $data ) ) );
        }
    }

    /**
     * Publish a fresh one-time verification token for an in-flight registration.
     *
     * @return string The token to send along with the registration request.
     */
    private function publish_verification_token(): string {
        $token = wp_generate_password( 48, false, false );
        set_transient( $this->verification_transient_key(), $token, 10 * MINUTE_IN_SECONDS );
        return $token;
    }

    /**
     * Transient key for this plugin's in-flight verification token.
     *
     * @return string
     */
    private function verification_transient_key(): string {
        return $this->config['plugin_id'] . '_vulocloud_verification_token';
    }

    /**
     * Option key for this plugin's stored VuloCloud connection.
     *
     * @return string
     */
    private function connection_option_key(): string {
        return $this->config['plugin_id'] . '_vulocloud_connection';
    }

    /**
     * The stored connection merged with defaults.
     *
     * @return array
     */
    private function get_connection(): array {
        return wp_parse_args(
            get_option( $this->connection_option_key(), array() ),
            array(
                'site_id'               => '',
                'secret_enc'            => '',
                'connected_at'          => '',
                'last_reported_at'      => '',
                'last_register_attempt' => 0,
            )
        );
    }

    /**
     * Merge partial fields into the stored connection.
     *
     * @param array $fields Partial connection fields.
     */
    private function save_connection( array $fields ): void {
        $connection = array_merge( $this->get_connection(), $fields );
        update_option( $this->connection_option_key(), $connection, false );
    }

    /**
     * Forget the stored credential.
     */
    private function clear_connection(): void {
        delete_option( $this->connection_option_key() );
    }

    /**
     * User-Agent sent on every VuloCloud request.
     *
     * @return string
     */
    private function get_user_agent(): string {
        return $this->config['plugin_id'] . ' Tracker/' . $this->config['plugin_version'] . '; ' . md5( esc_url_raw( home_url( '/' ) ) );
    }

    /**
     * 32 raw key bytes derived from this site's auth salt.
     *
     * @return string
     */
    private function get_encryption_key(): string {
        return hash( 'sha256', wp_salt( 'auth' ), true );
    }

    /**
     * Encrypt the site secret for storage.
     *
     * @param string $plaintext Plaintext site secret.
     * @return string|null Base64 IV + ciphertext, or null when OpenSSL is unavailable.
     */
    private function encrypt_secret( string $plaintext ) {
        if ( ! function_exists( 'openssl_encrypt' ) ) {
            return null;
        }

        $iv         = random_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
        $ciphertext = openssl_encrypt( $plaintext, 'aes-256-cbc', $this->get_encryption_key(), OPENSSL_RAW_DATA, $iv );
        if ( false === $ciphertext ) {
            return null;
        }

        return base64_encode( $iv . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary-to-text encoding of AES ciphertext, not obfuscation.
    }

    /**
     * Decrypt a value produced by encrypt_secret().
     *
     * @param string $encoded Stored value.
     * @return string|null Plaintext, or null if malformed/undecryptable.
     */
    private function decrypt_secret( string $encoded ) {
        if ( ! function_exists( 'openssl_decrypt' ) ) {
            return null;
        }

        $raw       = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reversing encrypt_secret()'s binary-to-text encoding, not obfuscation.
        $iv_length = openssl_cipher_iv_length( 'aes-256-cbc' );

        if ( false === $raw || strlen( $raw ) <= $iv_length ) {
            return null;
        }

        $plaintext = openssl_decrypt(
            substr( $raw, $iv_length ),
            'aes-256-cbc',
            $this->get_encryption_key(),
            OPENSSL_RAW_DATA,
            substr( $raw, 0, $iv_length )
        );

        return false === $plaintext ? null : $plaintext;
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

            $credential = $this->is_connected() ? $this->get_site_credential() : null;

            if ( null !== $credential && $this->is_tracking_enabled() ) {
                $this->report( $credential['site_id'], $credential['secret'], $payload, true, true );
            } elseif ( null === $credential ) {
                $this->send_one_time_report( $payload, 'deactivation_report' );
            }
        }

        wp_send_json_success();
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
