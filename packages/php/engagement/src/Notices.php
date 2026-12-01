<?php
/**
 * Notices class file.
 *
 * @package MultivendorX\Engagement
 */

namespace MultivendorX\Engagement;

defined( 'ABSPATH' ) || exit;

/**
 * Single entry point for both direct notice requests and trigger-based campaigns (CampaignManager
 * was folded in here - a campaign is just a notice whose queueing is deferred until its trigger
 * event fires, so splitting them into two classes/entry points added indirection without a real
 * difference in responsibility). A caller distinguishes the two via `$definition['kind']`:
 *
 *     Engagement::instance()->notices()->request( [ 'kind' => 'notice', ... ] );
 *     Engagement::instance()->notices()->request( [ 'kind' => 'campaign', 'trigger' => [ ... ], ... ] );
 *
 * Also owns rendering: `admin_notices`/`admin_post` as plain WordPress admin notices, no
 * JavaScript. render() picks between the top eligible notice and Telemetry's consent
 * prompt by comparing priorities (see CONSENT_PRIORITY).
 *
 * @package MultivendorX\Engagement
 */
class Notices {

    /**
     * Valid values for `$definition['kind']` passed to request().
     *
     * @var string[]
     */
    const KINDS = array( 'notice', 'campaign' );

    /**
     * Admin-post.php action name for every dismiss/consent-decision link this class renders.
     *
     * @var string
     */
    const ACTION = 'multivendorx_engagement_action';

    /**
     * Telemetry consent's priority on the same scale notices use (DEFAULT_PRIORITIES below).
     *
     * @var int
     */
    const CONSENT_PRIORITY = 90;

    const LAYOUTS = array( 'banner', 'card', 'inline' );

    /**
     * Valid notice types, each mapped to its default priority. A single source of truth -
     * used both to validate `$notice['type']` and to look up its default priority, so a type
     * can't exist in one list and not the other (TYPES/DEFAULT_PRIORITIES used to be two
     * separate consts that could silently drift out of sync).
     *
     * @var array<string, int>
     */
    const DEFAULT_PRIORITIES = array(
        'system'                    => 100,
        'operational'               => 90,
        'onboarding'                => 70,
        'feature_announcement'      => 65,
        'product_education'         => 60,
        'contextual_recommendation' => 50,
        'product_discovery'         => 40,
        'feedback_request'          => 30,
        'review_request'            => 20,
    );

    /**
     * Default styling per notice type, applied automatically so plugins don't each have to ship
     * their own CSS for a common look (this is what CatalogX's and Notifima's own
     * `get_vulomail_notice_css()` used to duplicate per plugin). `%1$s` is replaced with the
     * notice's own id, matching the `multivendorx-engagement-notice-{id}` wrapper class
     * render_notice() always adds - selectors target render_notice()'s generic markup (its two
     * `<p>` tags and the action `<a>` elements), not notice-specific classes.
     *
     * A plugin can still override this entirely for one notice by supplying its own
     * `content['css']` in the request() call - see enqueue_custom_css().
     *
     * @var array<string, string>
     */
    const TYPE_STYLES = array(
        'product_discovery' => '
            .multivendorx-engagement-notice-%1$s { border-left-color: #5007aa; }
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:first-of-type {
                border-color: #5007aa; background: #5007aa; color: #fff; font-weight: 600;
            }
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:first-of-type:hover,
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:first-of-type:focus {
                border-color: #3f0588; background: #3f0588; color: #fff;
            }
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:nth-of-type(2) {
                border: none; background: none; box-shadow: none; color: #5007aa; font-weight: 600; text-decoration: none;
            }
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:nth-of-type(2):hover {
                text-decoration: underline;
            }
        ',
        'onboarding'         => '
            .multivendorx-engagement-notice-%1$s { border-left-color: #2271b1; }
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:first-of-type {
                border-color: #2271b1; background: #2271b1; color: #fff; font-weight: 600;
            }
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:first-of-type:hover,
            .multivendorx-engagement-notice-%1$s p:last-of-type a.button-secondary:first-of-type:focus {
                border-color: #135e96; background: #135e96; color: #fff;
            }
        ',
    );

    /**
     * Shared storage instance - also owns notice/campaign state rows (StateManager was
     * folded into it; see Storage's class docblock).
     *
     * @var Storage
     */
    private $storage;

    /**
     * In-memory, registered-but-not-yet-persisted notices from this request only.
     *
     * @var array
     */
    private $queue = array();

    /**
     * Shared telemetry manager - used to decide/render the competing consent prompt.
     *
     * @var Telemetry
     */
    private $telemetry;

    /**
     * Event bus - Engagement itself (its listen()/dispatch() methods) - used by campaign
     * definitions to listen for their trigger event.
     *
     * @var Engagement
     */
    private $events;

    /**
     * Registered campaign definitions, keyed by id.
     *
     * @var array<string, array>
     */
    private $campaigns = array();

    /**
     * Constructor.
     *
     * @param Storage          $storage   Shared storage instance.
     * @param Telemetry $telemetry Shared telemetry manager.
     * @param Engagement       $events    Event bus (Engagement::listen()/dispatch()).
     */
    public function __construct( Storage $storage, Telemetry $telemetry, Engagement $events ) {
        $this->storage   = $storage;
        $this->telemetry = $telemetry;
        $this->events    = $events;

        add_action( 'admin_notices', array( $this, 'render' ) );
        add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_action' ) );
    }

    /**
     * Single entry point for both kinds of definition - `$definition['kind']` picks which:
     * `'notice'` is validated and added to the queue immediately if eligible; `'campaign'` is
     * registered and only turned into a queued notice once its trigger event fires and it's
     * found eligible (see evaluate()). Dispatches to register_notice()/register_campaign() by
     * name rather than an if/else - safe because $kind is already checked against self::KINDS,
     * so it can only ever be one of the two method names that actually exist.
     *
     * @param array $definition Notice or campaign definition - see class docblock.
     * @return bool|\WP_Error True on success, WP_Error on validation failure.
     */
    public function request( array $definition ) {
        $kind = isset( $definition['kind'] ) ? sanitize_key( $definition['kind'] ) : '';

        if ( ! in_array( $kind, self::KINDS, true ) ) {
            return new \WP_Error( 'engagement_invalid_kind', "Request requires 'kind' to be 'notice' or 'campaign'." );
        }

        return $this->{"register_$kind"}( $definition );
    }

    /**
     * Validate a notice definition and add it to the queue if eligible.
     *
     * @param array $notice Notice definition.
     * @return bool|\WP_Error True on success, WP_Error on validation failure.
     */
    private function register_notice( array $notice ) {
        $normalized = $this->normalize( $notice );

        if ( is_wp_error( $normalized ) ) {
            return $normalized;
        }

        $this->add_to_queue( $normalized );

        return true;
    }

    /**
     * Update fields on a previously requested (still pending) notice.
     *
     * @param string $notice_id Notice id.
     * @param array  $changes   Partial fields to override.
     * @return bool|\WP_Error
     */
    public function update( $notice_id, array $changes ) {
        if ( ! isset( $this->queue[ $notice_id ] ) ) {
            return new \WP_Error( 'engagement_notice_not_found', 'Notice is not currently queued.' );
        }

        $merged     = array_replace_recursive( $this->queue[ $notice_id ], $changes );
        $normalized = $this->normalize( $merged );

        if ( is_wp_error( $normalized ) ) {
            return $normalized;
        }

        $this->queue[ $notice_id ] = $normalized;

        return true;
    }

    /**
     * Cancel a queued notice outright (it will not be sent to the frontend this request).
     *
     * @param string $notice_id Notice id.
     */
    public function cancel( $notice_id ) {
        unset( $this->queue[ $notice_id ] );
    }

    /**
     * Register a campaign definition. Ignored if the id is already registered.
     *
     * @param array $campaign Campaign definition.
     * @return bool|\WP_Error
     */
    private function register_campaign( array $campaign ) {
        if ( empty( $campaign['id'] ) || empty( $campaign['trigger']['event'] ) || empty( $campaign['content']['title'] ) ) {
            return new \WP_Error( 'engagement_invalid_campaign', 'Campaign requires id, trigger.event and content.title.' );
        }

        $id = sanitize_key( $campaign['id'] );

        if ( isset( $this->campaigns[ $id ] ) ) {
            return new \WP_Error( 'engagement_duplicate_campaign', 'Campaign id already registered.' );
        }

        $campaign['id']         = $id;
        $this->campaigns[ $id ] = $campaign;

        $event = $campaign['trigger']['event'];
        $this->events->listen(
            $event,
            function () use ( $id ) {
                $this->evaluate( $id );
            }
        );

        return true;
    }

    /**
     * Evaluate one campaign's eligibility and queue it as a notice if eligible.
     *
     * @param string $campaign_id Campaign id.
     */
    private function evaluate( $campaign_id ) {
        $campaign = $this->campaigns[ $campaign_id ] ?? null;
        if ( ! $campaign ) {
            return;
        }

        $state = $this->storage->get_campaign_state( $campaign_id );
        if ( ! empty( $state['completed'] ) ) {
            return;
        }

        $trigger      = $campaign['trigger'];
        $minimum_days = isset( $trigger['minimum_usage_days'] ) ? (int) $trigger['minimum_usage_days'] : 0;
        if ( $minimum_days > 0 && ! $this->meets_minimum_usage_days( $campaign, $minimum_days ) ) {
            return;
        }

        $frequency = (array) ( $campaign['frequency'] ?? array() );
        $notice_id = $campaign_id; // Campaign id doubles as the notice id.

        if ( ! $this->storage->is_notice_eligible( $notice_id, $frequency, false ) ) {
            return;
        }

        $this->register_notice(
            array(
                'id'        => $notice_id,
                'type'      => $campaign['type'] ?? 'product_discovery',
                'source'    => $campaign['source'] ?? '',
                'priority'  => $campaign['priority'] ?? null,
                'content'   => $campaign['content'],
                'actions'   => $campaign['actions'] ?? array(),
                'frequency' => $frequency,
            )
        );

        $this->storage->record_campaign_impression( $campaign_id, $campaign['source'] ?? '' );
    }

    /**
     * Whether the plugin has been active at least $minimum_days.
     *
     * @param array $campaign     Campaign definition.
     * @param int   $minimum_days Minimum days since activation.
     * @return bool
     */
    private function meets_minimum_usage_days( array $campaign, $minimum_days ) {
        $source       = $campaign['source'] ?? '';
        $activated_at = $source ? get_option( $source . '_engagement_activated_at', 0 ) : 0;

        if ( ! $activated_at ) {
            return false;
        }

        return ( time() - (int) $activated_at ) >= ( $minimum_days * DAY_IN_SECONDS );
    }

    /**
     * Validate and normalize a notice definition, filling in defaults.
     *
     * @param array $notice Raw notice definition.
     * @return array|\WP_Error
     */
    private function normalize( array $notice ) {
        if ( empty( $notice['id'] ) || ! is_string( $notice['id'] ) ) {
            return new \WP_Error( 'engagement_invalid_notice', 'Notice id is required.' );
        }

        if ( empty( $notice['type'] ) || ! array_key_exists( $notice['type'], self::DEFAULT_PRIORITIES ) ) {
            return new \WP_Error( 'engagement_invalid_notice', 'Notice type is invalid.' );
        }

        if ( empty( $notice['content']['title'] ) || empty( $notice['content']['description'] ) ) {
            return new \WP_Error( 'engagement_invalid_notice', 'Notice content requires a title and description.' );
        }

        $layout = isset( $notice['content']['layout'] ) ? $notice['content']['layout'] : 'card';
        if ( ! in_array( $layout, self::LAYOUTS, true ) ) {
            return new \WP_Error( 'engagement_invalid_notice', 'Notice layout is invalid.' );
        }

        $actions      = (array) ( $notice['actions'] ?? array() );
        $action_types = array( 'url', 'dismiss', 'event' );
        foreach ( $actions as $action ) {
            if ( empty( $action['id'] ) || empty( $action['type'] ) || ! in_array( $action['type'], $action_types, true ) ) {
                return new \WP_Error( 'engagement_invalid_notice', 'Notice action is invalid.' );
            }
            if ( 'url' === $action['type'] && empty( $action['url'] ) ) {
                return new \WP_Error( 'engagement_invalid_notice', 'URL action requires a url.' );
            }
        }

        $priority = isset( $notice['priority'] ) ? (int) $notice['priority'] : self::DEFAULT_PRIORITIES[ $notice['type'] ];

        $frequency = array(
            'max_impressions' => isset( $notice['frequency']['max_impressions'] ) ? (int) $notice['frequency']['max_impressions'] : null,
            'cooldown_days'   => isset( $notice['frequency']['cooldown_days'] ) ? (int) $notice['frequency']['cooldown_days'] : null,
        );
        $frequency = array_filter( $frequency, static fn( $v ) => null !== $v );

        return array(
            'id'        => sanitize_key( $notice['id'] ),
            'type'      => $notice['type'],
            'source'    => isset( $notice['source'] ) ? sanitize_key( $notice['source'] ) : '',
            'priority'  => $priority,
            'content'   => array(
                'title'       => wp_strip_all_tags( $notice['content']['title'] ),
                'description' => wp_strip_all_tags( $notice['content']['description'] ),
                'layout'      => $layout,
                // Raw CSS, not sanitized as text - the caller is trusted plugin code, same trust
                // level as any other PHP it ships, not end-user input. Scope selectors to the
                // notice's own wrapper class (see render_notice()) to avoid bleeding into other notices.
                'css'         => isset( $notice['content']['css'] ) ? (string) $notice['content']['css'] : '',
            ),
            'actions'   => array_map(
                static function ( $action ) {
                    return array(
                        'id'    => sanitize_key( $action['id'] ),
                        'label' => isset( $action['label'] ) ? wp_strip_all_tags( $action['label'] ) : '',
                        'type'  => $action['type'],
                        'url'   => isset( $action['url'] ) ? esc_url_raw( $action['url'] ) : '',
                    );
                },
                $actions
            ),
            'frequency' => $frequency,
        );
    }

    /**
     * Add a normalized notice to the in-request queue if eligible and not a duplicate.
     *
     * @param array $notice Normalized notice.
     */
    private function add_to_queue( array $notice ) {
        if ( isset( $this->queue[ $notice['id'] ] ) ) {
            return; // Duplicate within this request.
        }

        $is_operational = $this->is_operational_type( $notice['type'] );
        if ( ! $this->storage->is_notice_eligible( $notice['id'], $notice['frequency'], $is_operational ) ) {
            return;
        }

        $this->queue[ $notice['id'] ] = $notice;
    }

    /**
     * Current queue, sorted by priority, capped to one promotional notice at a time.
     *
     * @return array
     */
    public function get_eligible_notices() {
        $queue = array_values( $this->queue );

        usort(
            $queue,
            static function ( $a, $b ) {
                return $b['priority'] - $a['priority'];
            }
        );

        $operational      = array();
        $top_promotional  = null;
        foreach ( $queue as $notice ) {
            if ( $this->is_operational_type( $notice['type'] ) ) {
                $operational[] = $notice;
            } elseif ( null === $top_promotional ) {
                $top_promotional = $notice; // Highest priority wins - $queue is already sorted.
            }
        }

        return null === $top_promotional ? $operational : array_merge( $operational, array( $top_promotional ) );
    }

    /**
     * Handle a reported user interaction.
     *
     * @param string $notice_id   Notice id.
     * @param string $interaction One of impression|dismiss|snooze|action.
     * @param array  $payload     Extra interaction data (e.g. snooze_days, action_id).
     * @return bool|\WP_Error
     */
    public function handle_interaction( $notice_id, $interaction, array $payload = array() ) {
        $notice_id = sanitize_key( $notice_id );

        switch ( $interaction ) {
            case 'impression':
                $this->storage->record_notice_impression( $notice_id, $payload['source'] ?? '' );
                return true;

            case 'dismiss':
                $this->storage->dismiss_notice( $notice_id );
                return true;

            case 'snooze':
                $days = isset( $payload['snooze_days'] ) ? (int) $payload['snooze_days'] : 7;
                $this->storage->snooze_notice( $notice_id, time() + ( $days * DAY_IN_SECONDS ) );
                return true;

            case 'action':
                // No separate state bucket for action clicks.
                return true;

            default:
                return new \WP_Error( 'engagement_invalid_interaction', 'Unknown interaction type.' );
        }
    }

    /**
     * Render whichever of the consent prompt or top eligible notice has higher priority.
     */
    public function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $consent_due = $this->telemetry->should_prompt_for_consent();

        $eligible    = $this->get_eligible_notices();
        $top_notice  = $eligible[0] ?? null;
        $notice_wins = $top_notice && ( ! $consent_due || $top_notice['priority'] > self::CONSENT_PRIORITY );

        if ( $notice_wins ) {
            $this->render_notice( $top_notice );
            return;
        }

        if ( $consent_due ) {
            $this->telemetry->render_consent_prompt();
        }
    }

    /**
     * Render one notice and record its impression synchronously.
     *
     * @param array $notice Eligible notice from get_eligible_notices().
     */
    private function render_notice( array $notice ) {
        $this->handle_interaction( $notice['id'], 'impression', array( 'source' => $notice['source'] ) );

        $this->enqueue_custom_css( $notice );

        $css_class  = $this->severity_class( $notice['type'] );
        $notice_css_class = 'multivendorx-engagement-notice-' . $notice['id'];
        ?>
        <div class="notice <?php echo esc_attr( $css_class ); ?> multivendorx-engagement-notice <?php echo esc_attr( $notice_css_class ); ?>">
            <p><strong><?php echo esc_html( $notice['content']['title'] ); ?></strong></p>
            <p><?php echo esc_html( $notice['content']['description'] ); ?></p>
            <p>
                <?php foreach ( $notice['actions'] as $action ) : ?>
                    <?php if ( 'url' === $action['type'] ) : ?>
                        <a
                            class="button button-secondary"
                            style="margin-right: 6px;"
                            href="<?php echo esc_url( $action['url'] ); ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                        >
                            <?php echo esc_html( $action['label'] ); ?>
                        </a>
                    <?php elseif ( 'dismiss' === $action['type'] ) : ?>
                        <?php $dismiss_url = self::build_action_url( 'notice', $notice['id'], 'dismiss' ); ?>
                        <a class="button button-link" href="<?php echo esc_url( $dismiss_url ); ?>">
                            <?php echo esc_html( $action['label'] ); ?>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </p>
        </div>
        <?php
    }

    /**
     * Enqueue this notice's CSS: whatever the requester supplied in `content['css']` (an
     * explicit per-notice override), or else this type's entry in TYPE_STYLES, if any. Either
     * way, the technique is the one CatalogX's/Notifima's own now-removed `get_vulomail_notice_css()`
     * duplicated per plugin (wp_register_style() with no source file, then wp_add_inline_style()) -
     * centralized here so plugins get a type's look for free and only write CSS when they
     * actually want something different. One style handle per notice id, so two different
     * notices' CSS never collide or re-enqueue.
     *
     * @param array $notice Normalized notice, as built by normalize().
     */
    private function enqueue_custom_css( array $notice ) {
        $css = $notice['content']['css'];

        if ( '' === $css && isset( self::TYPE_STYLES[ $notice['type'] ] ) ) {
            $css = sprintf( self::TYPE_STYLES[ $notice['type'] ], $notice['id'] );
        }

        if ( '' === $css ) {
            return;
        }

        $handle = 'multivendorx-engagement-notice-' . $notice['id'];

        if ( ! wp_style_is( $handle, 'registered' ) ) {
            wp_register_style( $handle, false, array(), false );
        }

        wp_enqueue_style( $handle );
        wp_add_inline_style( $handle, $css );
    }

    /**
     * Map a notice type to a WordPress admin-notice severity class.
     *
     * @param string $type Notice type.
     * @return string
     */
    private function severity_class( $type ) {
        return $this->is_operational_type( $type ) ? 'notice-warning' : 'notice-info';
    }

    /**
     * Whether a notice type is exempt from promotional frequency limits.
     *
     * @param string $type Notice type.
     * @return bool
     */
    private function is_operational_type( $type ) {
        return in_array( $type, array( 'system', 'operational' ), true );
    }

    /**
     * Build a nonced admin-post.php URL for a dismiss/consent decision.
     *
     * @param string $kind      'notice' or 'consent'.
     * @param string $notice_id Notice id - empty for a consent decision.
     * @param string $decision  'dismiss' (notice) or 'accept'|'decline'|'dismiss' (consent).
     * @return string
     */
    public static function build_action_url( $kind, $notice_id, $decision ) {
        return wp_nonce_url(
            add_query_arg(
                array(
                    'action'    => self::ACTION,
                    'kind'      => $kind,
                    'notice_id' => $notice_id,
                    'decision'  => $decision,
                ),
                admin_url( 'admin-post.php' )
            ),
            self::ACTION
        );
    }

    /**
     * Admin-post.php handler for every link rendered above.
     */
    public function handle_action() {
        check_admin_referer( self::ACTION );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', $this->events->text_domain() ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified above via check_admin_referer().
        $kind      = sanitize_key( (string) filter_input( INPUT_GET, 'kind', FILTER_UNSAFE_RAW ) );
        $decision  = sanitize_key( (string) filter_input( INPUT_GET, 'decision', FILTER_UNSAFE_RAW ) );
        $notice_id = sanitize_key( (string) filter_input( INPUT_GET, 'notice_id', FILTER_UNSAFE_RAW ) );
        // phpcs:enable

        if ( 'consent' === $kind ) {
            $this->telemetry->apply_consent_decision( $decision );
        } elseif ( 'notice' === $kind && 'dismiss' === $decision && $notice_id ) {
            $this->handle_interaction( $notice_id, 'dismiss' );
        }

        $redirect_url = wp_get_referer() ?: admin_url(); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
        wp_safe_redirect( $redirect_url );
        exit;
    }
}
