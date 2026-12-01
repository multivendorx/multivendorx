<?php
/**
 * Storage class file.
 *
 * @package MultivendorX\Engagement
 */

namespace MultivendorX\Engagement;

defined( 'ABSPATH' ) || exit;

/**
 * Centralizes all WordPress Options API access for the Engagement Framework, plus the
 * notice/campaign state rows that live inside `multivendorx_engagement_data` - impressions,
 * dismissals, snoozes and completion. Both are the same concern (read/write persisted
 * engagement data), so state tracking isn't split into a separate class.
 *
 * Two shared, site-scoped options are used: `multivendorx_engagement_settings`
 * (static configuration) and `multivendorx_engagement_data` (dynamic state).
 *
 * @package MultivendorX\Engagement
 */
class Storage {

    const SETTINGS_OPTION = 'multivendorx_engagement_settings';
    const DATA_OPTION     = 'multivendorx_engagement_data';

    const SCHEMA_VERSION = '1.0.0';

    /**
     * Default shape for `multivendorx_engagement_settings`.
     *
     * @return array
     */
    private static function default_settings() {
        return array(
            'version'           => self::SCHEMA_VERSION,
            'features'          => array(
                'notices'   => true,
                'campaigns' => true,
                'events'    => true,
                'telemetry' => true,
            ),
            'frequency'         => array(
                'max_impressions' => 2,
                'cooldown_days'   => 7,
            ),
            'telemetry_consent' => array(
                'status'          => 'undecided',
                'consent_version' => 1,
                'accepted_at'     => null,
                'declined_at'     => null,
                'dismissed_at'    => null,
                'show_again_at'   => null,
                'revoked_at'      => null,
            ),
        );
    }

    /**
     * Default shape for `multivendorx_engagement_data`.
     *
     * @return array
     */
    private static function default_data() {
        return array(
            'notices'     => array(),
            'campaigns'   => array(),
            'event_queue' => array(),
        );
    }

    /**
     * Read `multivendorx_engagement_settings`, initializing and persisting defaults if missing
     * or if the stored schema version is older than the current one.
     *
     * @return array
     */
    public function get_settings() {
        $settings = $this->read_option( self::SETTINGS_OPTION, self::default_settings(), array( $this, 'save_settings' ) );

        if ( empty( $settings['version'] ) || version_compare( $settings['version'], self::SCHEMA_VERSION, '<' ) ) {
            $settings['version'] = self::SCHEMA_VERSION;
            $this->save_settings( $settings );
        }

        return $settings;
    }

    /**
     * Persist `multivendorx_engagement_settings`. Not needed on every page load, so autoload off.
     *
     * @param array $settings Full settings array.
     * @return bool
     */
    public function save_settings( array $settings ) {
        return update_option( self::SETTINGS_OPTION, $settings, false );
    }

    /**
     * Read `multivendorx_engagement_data`, initializing defaults if missing.
     *
     * @return array
     */
    public function get_data() {
        return $this->read_option( self::DATA_OPTION, self::default_data(), array( $this, 'save_data' ) );
    }

    /**
     * Persist `multivendorx_engagement_data`.
     *
     * @param array $data Full data array.
     * @return bool
     */
    public function save_data( array $data ) {
        return update_option( self::DATA_OPTION, $data, false );
    }

    /**
     * Shared read path for both options - default+persist if missing, else merge onto defaults.
     *
     * @param string   $option_key Option name.
     * @param array    $defaults   Default shape for this option.
     * @param callable $save       Callback to persist the defaults when the option is missing.
     * @return array
     */
    private function read_option( $option_key, array $defaults, callable $save ) {
        $stored = get_option( $option_key, null );

        if ( ! is_array( $stored ) ) {
            $save( $defaults );
            return $defaults;
        }

        return $this->merge_recursive( $defaults, $stored );
    }

    /**
     * Recursively fill in missing keys from defaults without discarding stored values.
     *
     * @param array $defaults Default array.
     * @param array $stored   Stored array.
     * @return array
     */
    private function merge_recursive( array $defaults, array $stored ) {
        foreach ( $defaults as $key => $value ) {
            if ( ! array_key_exists( $key, $stored ) ) {
                $stored[ $key ] = $value;
            } elseif ( is_array( $value ) && is_array( $stored[ $key ] ) && ! isset( $value[0] ) ) {
                $stored[ $key ] = $this->merge_recursive( $value, $stored[ $key ] );
            }
        }
        return $stored;
    }

    /*
    |--------------------------------------------------------------------------
    | Notice/campaign state rows (inside the `notices`/`campaigns` buckets of
    | `multivendorx_engagement_data`)
    |--------------------------------------------------------------------------
    */

    /**
     * Get the stored state for a single notice id, or a fresh default row.
     *
     * @param string $notice_id Notice id.
     * @return array
     */
    public function get_notice_state( $notice_id ) {
        return $this->get_state_row( 'notices', $notice_id, $this->default_notice_state() );
    }

    /**
     * Get the stored state for a single campaign id, or a fresh default row.
     *
     * @param string $campaign_id Campaign id.
     * @return array
     */
    public function get_campaign_state( $campaign_id ) {
        return $this->get_state_row( 'campaigns', $campaign_id, $this->default_campaign_state() );
    }

    /**
     * Default fields for a notice's state row.
     *
     * @return array
     */
    private function default_notice_state() {
        return array(
            'source'        => '',
            'status'        => 'pending',
            'impressions'   => 0,
            'first_shown'   => null,
            'last_shown'    => null,
            'dismissed_at'  => null,
            'snoozed_until' => null,
        );
    }

    /**
     * Default fields for a campaign's state row.
     *
     * @return array
     */
    private function default_campaign_state() {
        return array(
            'source'       => '',
            'eligible'     => false,
            'impressions'  => 0,
            'completed'    => false,
            'last_shown'   => null,
            'completed_at' => null,
        );
    }

    /**
     * Record a rendered impression for a notice.
     *
     * @param string $notice_id Notice id.
     * @param string $source    Owning plugin slug.
     */
    public function record_notice_impression( $notice_id, $source = '' ) {
        $state = $this->get_notice_state( $notice_id );

        $now = time();
        if ( empty( $state['first_shown'] ) ) {
            $state['first_shown'] = $now;
        }
        $state['last_shown']  = $now;
        $state['impressions'] = (int) $state['impressions'] + 1;
        $state['source']      = $source ? $source : $state['source'];

        $this->save_state_row( 'notices', $notice_id, $state );
    }

    /**
     * Mark a notice dismissed.
     *
     * @param string $notice_id Notice id.
     */
    public function dismiss_notice( $notice_id ) {
        $state                 = $this->get_notice_state( $notice_id );
        $state['status']       = 'dismissed';
        $state['dismissed_at'] = time();

        $this->save_state_row( 'notices', $notice_id, $state );
    }

    /**
     * Snooze a notice until a future timestamp.
     *
     * @param string $notice_id    Notice id.
     * @param int    $snooze_until Unix timestamp to resume showing the notice.
     */
    public function snooze_notice( $notice_id, $snooze_until ) {
        $state                  = $this->get_notice_state( $notice_id );
        $state['status']        = 'snoozed';
        $state['snoozed_until'] = (int) $snooze_until;

        $this->save_state_row( 'notices', $notice_id, $state );
    }

    /**
     * Mark a campaign eligible/shown/completed and bump its impression counter.
     *
     * @param string $campaign_id Campaign id.
     * @param string $source      Owning plugin slug.
     */
    public function record_campaign_impression( $campaign_id, $source = '' ) {
        $state = $this->get_campaign_state( $campaign_id );

        $state['impressions'] = (int) $state['impressions'] + 1;
        $state['last_shown']  = time();
        $state['source']      = $source ? $source : $state['source'];

        $this->save_state_row( 'campaigns', $campaign_id, $state );
    }

    /**
     * Mark a campaign completed - completed campaigns are never shown again.
     *
     * @param string $campaign_id Campaign id.
     */
    public function complete_campaign( $campaign_id ) {
        $state                 = $this->get_campaign_state( $campaign_id );
        $state['completed']    = true;
        $state['completed_at'] = time();

        $this->save_state_row( 'campaigns', $campaign_id, $state );
    }

    /**
     * Shared read path for a notice/campaign state row, keyed by storage bucket.
     *
     * @param string $bucket        'notices' or 'campaigns'.
     * @param string $id            Notice or campaign id.
     * @param array  $default_state Row to return when nothing is stored yet.
     * @return array
     */
    private function get_state_row( $bucket, $id, array $default_state ) {
        $data = $this->get_data();
        return isset( $data[ $bucket ][ $id ] ) ? $data[ $bucket ][ $id ] : $default_state;
    }

    /**
     * Shared write path for a notice/campaign state row, keyed by storage bucket.
     *
     * @param string $bucket 'notices' or 'campaigns'.
     * @param string $id     Notice or campaign id.
     * @param array  $state  Full state row to store.
     */
    private function save_state_row( $bucket, $id, array $state ) {
        $data                   = $this->get_data();
        $data[ $bucket ][ $id ] = $state;
        $this->save_data( $data );
    }

    /**
     * Whether a notice is currently allowed to be shown.
     *
     * @param string $notice_id      Notice id.
     * @param array  $frequency      Frequency override (max_impressions, cooldown_days).
     * @param bool   $is_operational Operational notices bypass frequency limits.
     * @return bool
     */
    public function is_notice_eligible( $notice_id, array $frequency = array(), $is_operational = false ) {
        $state = $this->get_notice_state( $notice_id );

        if ( 'dismissed' === $state['status'] ) {
            return false;
        }

        if ( ! empty( $state['snoozed_until'] ) && time() < (int) $state['snoozed_until'] ) {
            return false;
        }

        if ( $is_operational ) {
            return true;
        }

        $defaults        = $this->get_settings()['frequency'];
        $max_impressions = isset( $frequency['max_impressions'] ) ? (int) $frequency['max_impressions'] : (int) $defaults['max_impressions'];
        $cooldown_days   = isset( $frequency['cooldown_days'] ) ? (int) $frequency['cooldown_days'] : (int) $defaults['cooldown_days'];

        if ( $state['impressions'] >= $max_impressions ) {
            return false;
        }

        if ( ! empty( $state['last_shown'] ) ) {
            $cooldown_seconds = $cooldown_days * DAY_IN_SECONDS;
            if ( time() < ( (int) $state['last_shown'] + $cooldown_seconds ) ) {
                return false;
            }
        }

        return true;
    }
}
