<?php
/**
 * Rest class file.
 *
 * @package MultivendorX\Engagement
 */

namespace MultivendorX\Engagement;

defined( 'ABSPATH' ) || exit;

/**
 * REST endpoints for the Engagement Framework, registered under each consuming plugin's
 * own REST namespace. Never exposes unrestricted notice creation - only reads the existing
 * queue/preferences or applies an interaction/consent decision a capability check allows.
 *
 * @package MultivendorX\Engagement
 */
class Rest {

    /**
     * Owning REST namespace - the one thing here that genuinely differs per instance (a new
     * Rest is constructed per consuming plugin's namespace, see Engagement::register_provider()).
     * Notices/Telemetry are NOT also stored as properties - they're the same singleton
     * instances Engagement already exposes globally, so every method below reads them via
     * Engagement::instance() instead of keeping a second, redundant copy of the reference.
     *
     * @var string
     */
    private $namespace;

    /**
     * Constructor.
     *
     * @param string $rest_namespace Consuming plugin's own REST namespace (e.g. 'your-plugin-slug/v1').
     */
    public function __construct( $rest_namespace ) {
        $this->namespace = $rest_namespace;

        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    /**
     * Register the four engagement REST routes.
     */
    public function register_routes() {
        register_rest_route(
            $this->namespace,
            '/engagement/notices',
            array(
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_notices' ),
                'permission_callback' => array( $this, 'permissions_check' ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/engagement/notices/(?P<id>[a-z0-9_-]+)/interaction',
            array(
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'post_interaction' ),
                'permission_callback' => array( $this, 'permissions_check' ),
                'args'                => array(
                    'id' => array(
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_key',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/engagement/preferences',
            array(
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => array( $this, 'get_preferences' ),
                'permission_callback' => array( $this, 'permissions_check' ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/engagement/consent',
            array(
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => array( $this, 'post_consent' ),
                'permission_callback' => array( $this, 'permissions_check' ),
            )
        );
    }

    /**
     * Capability + nonce check shared by every engagement route.
     *
     * @param \WP_REST_Request $request Request instance.
     * @return bool
     */
    public function permissions_check( \WP_REST_Request $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }

        $nonce = $request->get_header( 'X-WP-Nonce' );
        return (bool) $nonce && wp_verify_nonce( $nonce, 'wp_rest' );
    }

    /**
     * GET /engagement/notices - eligible, priority-sorted notices.
     *
     * @return \WP_REST_Response
     */
    public function get_notices() {
        return rest_ensure_response( Engagement::instance()->notices->get_eligible_notices() );
    }

    /**
     * POST /engagement/notices/{id}/interaction.
     *
     * @param \WP_REST_Request $request Request instance.
     * @return \WP_REST_Response|\WP_Error
     */
    public function post_interaction( \WP_REST_Request $request ) {
        $result = Engagement::instance()->notices->handle_interaction(
            $request->get_param( 'id' ),
            sanitize_key( (string) $request->get_param( 'interaction' ) ),
            (array) $request->get_param( 'payload' )
        );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( array( 'success' => true ) );
    }

    /**
     * GET /engagement/preferences - current telemetry consent record only.
     *
     * @return \WP_REST_Response
     */
    public function get_preferences() {
        $telemetry = Engagement::instance()->telemetry;

        return rest_ensure_response(
            array(
                'telemetry_consent' => $telemetry->get_consent(),
                'should_prompt'     => $telemetry->should_prompt_for_consent(),
            )
        );
    }

    /**
     * POST /engagement/consent - accept|decline|dismiss|revoke.
     *
     * @param \WP_REST_Request $request Request instance.
     * @return \WP_REST_Response|\WP_Error
     */
    public function post_consent( \WP_REST_Request $request ) {
        $telemetry = Engagement::instance()->telemetry;
        $decision  = sanitize_key( (string) $request->get_param( 'decision' ) );

        if ( ! $telemetry->apply_consent_decision( $decision ) ) {
            return new \WP_Error( 'engagement_invalid_consent_decision', 'Unknown consent decision.', array( 'status' => 400 ) );
        }

        return rest_ensure_response( array( 'telemetry_consent' => $telemetry->get_consent() ) );
    }
}
