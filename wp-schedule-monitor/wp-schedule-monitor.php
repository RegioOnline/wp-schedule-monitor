<?php
/**
 * Plugin Name: WP Schedule Monitor
 * Plugin URI: https://github.com/RegioOnline/wp-schedule-monitor
 * Description: Monitors missed scheduled WordPress posts and safely recovers them through the official WordPress publishing function.
 * Version: 1.0.1
 * Author: Egbert van den Bosch
 * Author URI: https://regioonline.nl/
 * Text Domain: wp-schedule-monitor
 * Domain Path: /languages
 * Update URI: https://github.com/RegioOnline/wp-schedule-monitor
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * License: GPL-2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class WPSM_Monitor {
    const VERSION        = '1.0.1';
    const VERSION_OPTION = 'wpsm_plugin_version';
    const SETTINGS       = 'wpsm_settings';
    const STATUS         = 'wpsm_status';
    const HOOK           = 'wpsm_check_missed_scheduled_posts';
    const SCHEDULE       = 'wpsm_every_five_minutes';
    const TABLE          = 'wpsm_recovery_log';
    const LOCK           = 'wpsm_run_lock';
    const TABLE_CHECK    = 'wpsm_table_check';
    const SCHEDULE_RETRY = 'wpsm_schedule_retry';

    private static ?self $instance = null;

    // Never use the WordPress object cache as the authority for lock ownership.
    private array $held_locks = [];
    private bool $lock_failed = false;

    public static function instance(): self {
        return self::$instance ??= new self();
    }

    private function __construct() {
        add_action( 'plugins_loaded', [ $this, 'load_textdomain' ] );
        add_filter( 'cron_schedules', [ $this, 'cron_schedule' ] );
        add_action( self::HOOK, [ $this, 'run' ] );
        add_action( 'init', [ $this, 'maybe_upgrade' ], 5 );
        add_action( 'init', [ $this, 'ensure_table' ], 6 );
        add_action( 'init', [ $this, 'ensure_schedule' ], 10 );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_menu', [ $this, 'menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'wp_dashboard_setup', [ $this, 'dashboard_widget' ] );
        add_action( 'admin_post_wpsm_run_now', [ $this, 'run_now' ] );
        add_action( 'admin_post_wpsm_clear_log', [ $this, 'clear_log' ] );
        add_action( 'admin_post_wpsm_export_log', [ $this, 'export_log' ] );
        add_action( 'wp_ajax_wpsm_status', [ $this, 'ajax_status' ] );
    }

    public function load_textdomain(): void {
        load_plugin_textdomain( 'wp-schedule-monitor', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }

    public static function activate(): void {
        $monitor = self::instance();
        $token = $monitor->acquire_lock( self::LOCK, 4 * MINUTE_IN_SECONDS );
        if ( false === $token ) {
            // Normal initialization will retry the migration/schedule when safe.
            return;
        }

        try {
            $table_ready = self::create_table();

            if ( false === get_option( self::SETTINGS, false ) ) {
                add_option( self::SETTINGS, self::settings_defaults(), '', false );
            } else {
                update_option( self::SETTINGS, wp_parse_args( (array) get_option( self::SETTINGS, [] ), self::settings_defaults() ), false );
            }

            if ( false === get_option( self::STATUS, false ) ) {
                add_option( self::STATUS, self::status_defaults(), '', false );
            } else {
                update_option( self::STATUS, wp_parse_args( (array) get_option( self::STATUS, [] ), self::status_defaults() ), false );
            }

            if ( ! $table_ready ) {
                self::instance()->record_internal_error(
                    __( 'The recovery log table could not be created.', 'wp-schedule-monitor' ),
                    'Activation could not create or verify the recovery log table.'
                );
            }

            self::upgrade_retention();
            $activation_settings = wp_parse_args( (array) get_option( self::SETTINGS, [] ), self::settings_defaults() );
            if ( ! empty( $activation_settings['enabled'] ) ) {
                $schedule_result = self::schedule_aligned_event();
                self::instance()->scheduling_failed( $schedule_result, 'Activation scheduling error' );
            } else {
                $cleared = wp_clear_scheduled_hook( self::HOOK, [], true );
                self::instance()->unscheduling_failed( $cleared, 'Activation unscheduling error' );
            }
            if ( $monitor->owns_lock( self::LOCK ) ) {
                update_option( self::VERSION_OPTION, self::VERSION, false );
            }
        } finally {
            $monitor->release_lock( self::LOCK, $token );
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook( self::HOOK );
        delete_transient( self::TABLE_CHECK );
        delete_transient( self::SCHEDULE_RETRY );
    }

    private static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    private static function table_exists(): bool {
        global $wpdb;
        $table = self::table_name();
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        return $table === $found;
    }

    private static function create_table(): bool {
        global $wpdb;
        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();
        $sql     = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL,
            post_title text NOT NULL,
            scheduled_gmt datetime NOT NULL,
            detected_gmt datetime NOT NULL,
            result varchar(20) NOT NULL,
            message text NOT NULL,
            PRIMARY KEY (id),
            KEY post_id (post_id),
            KEY detected_gmt (detected_gmt),
            KEY result (result)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
        $ready = self::table_exists();
        set_transient( self::TABLE_CHECK, $ready ? 'ready' : 'failed', $ready ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
        return $ready;
    }

    private static function settings_defaults(): array {
        return [
            'enabled'                  => 1,
            'grace_minutes'            => 2,
            'batch_size'               => 20,
            'log_retention_days'       => 365,
            'dashboard_widget_enabled' => 1,
            'remove_data_on_uninstall' => 0,
        ];
    }

    private static function status_defaults(): array {
        return [
            'last_check_gmt'          => '',
            'last_result'             => 'never',
            'last_found'              => 0,
            'last_published'          => 0,
            'last_failed'             => 0,
            'total_checks'            => 0,
            'total_found'             => 0,
            'total_published'         => 0,
            'total_failed'            => 0,
            'last_recovery_gmt'       => '',
            'last_recovery_post_id'   => 0,
            'last_internal_error_gmt' => '',
            'last_internal_error'     => '',
        ];
    }

    private function settings(): array {
        return wp_parse_args( (array) get_option( self::SETTINGS, [] ), self::settings_defaults() );
    }

    private function status(): array {
        return wp_parse_args( (array) get_option( self::STATUS, [] ), self::status_defaults() );
    }

    public function cron_schedule( array $schedules ): array {
        $schedules[ self::SCHEDULE ] = [
            'interval' => 5 * MINUTE_IN_SECONDS,
            'display'  => __( 'Every five minutes', 'wp-schedule-monitor' ),
        ];
        return $schedules;
    }

    private static function next_five_minute_timestamp(): int {
        $interval = 5 * MINUTE_IN_SECONDS;
        return ( (int) floor( time() / $interval ) + 1 ) * $interval;
    }

    private static function schedule_aligned_event() {
        $cleared = wp_clear_scheduled_hook( self::HOOK, [], true );
        if ( is_wp_error( $cleared ) ) {
            return $cleared;
        }
        if ( false === $cleared ) {
            return new WP_Error( 'wpsm_unschedule_failed', 'The existing monitoring task could not be removed.' );
        }
        return wp_schedule_event( self::next_five_minute_timestamp(), self::SCHEDULE, self::HOOK, [], true );
    }

    private function record_internal_error( string $message, string $debug_detail = '' ): void {
        $status        = $this->status();
        $previous_time = empty( $status['last_internal_error_gmt'] ) ? false : strtotime( $status['last_internal_error_gmt'] . ' UTC' );
        if (
            $message === $status['last_internal_error'] &&
            false !== $previous_time &&
            $previous_time > time() - ( 5 * MINUTE_IN_SECONDS )
        ) {
            return;
        }

        $status['last_internal_error_gmt'] = current_time( 'mysql', true );
        $status['last_internal_error']     = $message;
        update_option( self::STATUS, $status, false );

        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && $debug_detail ) {
            error_log( '[WP Schedule Monitor] ' . $debug_detail ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    private function scheduling_failed( $result, string $context ): bool {
        if ( true === $result ) {
            delete_transient( self::SCHEDULE_RETRY );
            return false;
        }

        set_transient( self::SCHEDULE_RETRY, 1, 5 * MINUTE_IN_SECONDS );
        $detail = is_wp_error( $result ) ? $result->get_error_message() : 'The scheduling API returned false.';
        $this->record_internal_error(
            __( 'WordPress could not register the monitoring task.', 'wp-schedule-monitor' ),
            $context . ': ' . $detail
        );
        return true;
    }

    private function unscheduling_failed( $result, string $context ): bool {
        if ( false !== $result && ! is_wp_error( $result ) ) {
            return false;
        }

        $detail = is_wp_error( $result ) ? $result->get_error_message() : 'The unscheduling API returned false.';
        $this->record_internal_error(
            __( 'WordPress could not remove the disabled monitoring task.', 'wp-schedule-monitor' ),
            $context . ': ' . $detail
        );
        return true;
    }

    /**
     * A connection-scoped database mutex prevents live workers from overlapping
     * even after the legacy option lease expires. The option provides a bounded
     * crash-recovery delay and compatibility with an existing 1.0 lease.
     */
    private function acquire_lock( string $name, int $ttl ) {
        global $wpdb;

        $this->lock_failed = false;
        if ( isset( $this->held_locks[ $name ] ) ) {
            return false;
        }

        // Named locks are server-wide; isolate databases, sites and lock types.
        $mutex = 'wpsm:' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->options . ':' . $name ), 0, 59 );
        $session = $wpdb->get_row( $wpdb->prepare(
            'SELECT GET_LOCK(%s, 0) AS acquired, CONNECTION_ID() AS connection_id',
            $mutex
        ) );
        if ( ! $session || ! isset( $session->acquired ) ) {
            $this->lock_error( 'Could not acquire database mutex: ' . $wpdb->last_error );
            return false;
        }
        if ( '1' !== (string) $session->acquired ) {
            return false;
        }

        $connection = (int) $session->connection_id;
        $retain     = false;
        try {
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                $name
            ) );
            if ( $wpdb->last_error ) {
                $this->lock_error( 'Could not read lock option: ' . $wpdb->last_error );
                return false;
            }

            $now     = time();
            $current = $row ? maybe_unserialize( $row->option_value ) : false;
            $expires = is_array( $current ) ? (int) ( $current['expires'] ?? 0 ) : (int) $current;
            if ( $expires > $now ) {
                return false;
            }

            $token = wp_generate_uuid4();
            $value = maybe_serialize( [ 'token' => $token, 'expires' => $now + $ttl ] );

            // Compare the exact bytes read, not a cached value or just the expiry.
            // Also require the original database session to still hold the mutex.
            if ( $row ) {
                $changed = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no'
                    WHERE option_name = %s AND BINARY option_value = BINARY %s
                    AND CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()",
                    $value, $name, $row->option_value, $connection, $mutex
                ) );
            } else {
                $changed = $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
                    SELECT %s, %s, 'no' WHERE CONNECTION_ID() = %d
                    AND IS_USED_LOCK(%s) = CONNECTION_ID()",
                    $name, $value, $connection, $mutex
                ) );
            }

            if ( false === $changed ) {
                $this->lock_error( 'Could not write lock option: ' . $wpdb->last_error );
                return false;
            }
            if ( 1 !== $changed ) {
                return false;
            }

            $this->held_locks[ $name ] = [
                'token' => $token, 'value' => $value, 'mutex' => $mutex,
                'connection' => $connection,
            ];
            $retain = true;
            $this->invalidate_lock_cache( $name, $row && 'no' !== $row->autoload );
            return $token;
        } finally {
            if ( ! $retain ) {
                $this->release_mutex( $mutex, $connection );
            }
        }
    }

    private function invalidate_lock_cache( string $name, bool $possibly_autoloaded = false ): void {
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        if ( $possibly_autoloaded ) {
            wp_cache_delete( 'alloptions', 'options' );
        }
    }

    private function lock_error( string $detail ): void {
        $this->lock_failed = true;
        // Never overwrite shared cumulative status without the run lock.
        if ( $this->owns_lock( self::LOCK ) ) {
            $this->record_internal_error(
                __( 'The check stopped because of an unexpected internal error.', 'wp-schedule-monitor' ),
                $detail
            );
        } elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( '[WP Schedule Monitor] ' . $detail );
        }
    }

    private function owns_lock( string $name ): bool {
        global $wpdb;
        $held = $this->held_locks[ $name ] ?? null;
        if ( ! $held ) {
            return false;
        }

        return '1' === (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->options} WHERE option_name = %s
            AND BINARY option_value = BINARY %s AND CONNECTION_ID() = %d
            AND IS_USED_LOCK(%s) = CONNECTION_ID()",
            $name, $held['value'], $held['connection'], $held['mutex']
        ) );
    }

    private function release_mutex( string $mutex, int $connection ): void {
        global $wpdb;
        // A reconnect must never release a successor's lock.
        $wpdb->get_var( $wpdb->prepare(
            'SELECT IF(CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID(), RELEASE_LOCK(%s), 0)',
            $connection, $mutex, $mutex
        ) );
    }

    private function release_lock( string $name, string $token ): void {
        global $wpdb;
        $held = $this->held_locks[ $name ] ?? null;
        if ( ! $held || ! hash_equals( $held['token'], $token ) ) {
            return;
        }

        try {
            $changed = $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s
                AND BINARY option_value = BINARY %s AND CONNECTION_ID() = %d
                AND IS_USED_LOCK(%s) = CONNECTION_ID()",
                $name, $held['value'], $held['connection'], $held['mutex']
            ) );
            if ( false === $changed ) {
                $this->lock_error( 'Could not release lock option: ' . $wpdb->last_error );
            } elseif ( 1 === $changed ) {
                $this->invalidate_lock_cache( $name );
            }
        } finally {
            unset( $this->held_locks[ $name ] );
            $this->release_mutex( $held['mutex'], $held['connection'] );
        }
    }

    private static function upgrade_retention(): void {
        if ( version_compare( (string) get_option( self::VERSION_OPTION, '0' ), '1.0', '<' ) ) {
            $settings = wp_parse_args( (array) get_option( self::SETTINGS, [] ), self::settings_defaults() );
            $settings['log_retention_days'] = 365;
            update_option( self::SETTINGS, $settings, false );
        }
    }

    public function maybe_upgrade(): void {
        if ( self::VERSION === (string) get_option( self::VERSION_OPTION, '' ) ) {
            return;
        }

        // Serialize migration with recovery runs. Do not delete another worker's lock.
        $token = $this->acquire_lock( self::LOCK, 4 * MINUTE_IN_SECONDS );
        if ( false === $token ) {
            return;
        }

        try {
            global $wpdb;
            $stored_version = $wpdb->get_var( $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                self::VERSION_OPTION
            ) );
            if ( $wpdb->last_error || ! $this->owns_lock( self::LOCK ) ) {
                return;
            }
            if ( self::VERSION === (string) $stored_version ) {
                return;
            }

            // 1.0.1 does not change settings, schema, counters or scheduling.
            // Older versions still receive their original retention/cron migration.
            if ( version_compare( (string) $stored_version, '1.0', '<' ) ) {
                self::upgrade_retention();
                $this->ensure_table( true );
                $settings = $this->settings();
                if ( ! empty( $settings['enabled'] ) ) {
                    $this->scheduling_failed( self::schedule_aligned_event(), 'Upgrade scheduling error' );
                } else {
                    $cleared = wp_clear_scheduled_hook( self::HOOK, [], true );
                    $this->unscheduling_failed( $cleared, 'Upgrade unscheduling error' );
                }
            }

            if ( $this->owns_lock( self::LOCK ) ) {
                update_option( self::VERSION_OPTION, self::VERSION, false );
            }
        } finally {
            $this->release_lock( self::LOCK, $token );
        }
    }

    public function ensure_schedule(): void {
        $settings = $this->settings();
        if ( empty( $settings['enabled'] ) ) {
            return;
        }
        if ( get_transient( self::SCHEDULE_RETRY ) ) {
            return;
        }

        $event = wp_get_scheduled_event( self::HOOK );
        $next  = $event ? (int) $event->timestamp : false;
        if ( ! $next || 0 !== ( $next % ( 5 * MINUTE_IN_SECONDS ) ) ) {
            $this->scheduling_failed( self::schedule_aligned_event(), 'Schedule self-repair error' );
        }
    }

    public function ensure_table( bool $force = false ): bool {
        $cached = get_transient( self::TABLE_CHECK );
        if ( ! $force && false !== $cached ) {
            return 'ready' === $cached;
        }

        $ready = self::table_exists() || self::create_table();
        if ( ! $ready ) {
            $this->record_internal_error(
                __( 'The recovery log table is unavailable.', 'wp-schedule-monitor' ),
                'Runtime schema check could not create or verify the recovery log table.'
            );
        }
        return $ready;
    }

    public function register_settings(): void {
        register_setting(
            'wpsm_group',
            self::SETTINGS,
            [
                'type'              => 'array',
                'sanitize_callback' => [ $this, 'sanitize' ],
                'default'           => self::settings_defaults(),
            ]
        );
    }

    public function sanitize( $input ): array {
        $input = is_array( $input ) ? $input : [];
        $clean = [
            'enabled'                  => empty( $input['enabled'] ) ? 0 : 1,
            'grace_minutes'            => max( 1, min( 60, absint( $input['grace_minutes'] ?? 2 ) ) ),
            'batch_size'               => max( 1, min( 100, absint( $input['batch_size'] ?? 20 ) ) ),
            'log_retention_days'       => max( 28, min( 365, absint( $input['log_retention_days'] ?? 365 ) ) ),
            'dashboard_widget_enabled' => empty( $input['dashboard_widget_enabled'] ) ? 0 : 1,
            'remove_data_on_uninstall' => empty( $input['remove_data_on_uninstall'] ) ? 0 : 1,
        ];

        if ( ! $clean['enabled'] ) {
            $cleared = wp_clear_scheduled_hook( self::HOOK, [], true );
            $this->unscheduling_failed( $cleared, 'Settings unscheduling error' );
        } elseif ( ! wp_next_scheduled( self::HOOK ) ) {
            $this->scheduling_failed( self::schedule_aligned_event(), 'Settings scheduling error' );
        }

        return $clean;
    }

    public function menu(): void {
        add_menu_page(
            'WP Schedule Monitor',
            __( 'Schedule Monitor', 'wp-schedule-monitor' ),
            'manage_options',
            'wp-schedule-monitor',
            [ $this, 'page' ],
            'dashicons-clock',
            81
        );
    }

    public function assets( string $hook ): void {
        if ( 'toplevel_page_wp-schedule-monitor' === $hook || 'index.php' === $hook ) {
            wp_enqueue_style( 'wpsm-admin', plugins_url( 'assets/admin.css', __FILE__ ), [], self::VERSION );
            wp_enqueue_script( 'wpsm-admin', plugins_url( 'assets/admin.js', __FILE__ ), [], self::VERSION, true );
            wp_localize_script(
                'wpsm-admin',
                'wpsmStatus',
                [
                    'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
                    'nonce'    => wp_create_nonce( 'wpsm_status' ),
                    'interval' => 30000,
                ]
            );
        }
    }

    public function dashboard_widget(): void {
        $settings = $this->settings();
        if ( current_user_can( 'manage_options' ) && ! empty( $settings['dashboard_widget_enabled'] ) ) {
            wp_add_dashboard_widget( 'wpsm_widget', 'WP Schedule Monitor', [ $this, 'widget' ] );
        }
    }

    public function run( bool $manual = false ): array {
        $settings = $this->settings();
        if ( ! $manual && empty( $settings['enabled'] ) ) {
            return $this->summary( __( 'Automatic monitoring is disabled.', 'wp-schedule-monitor' ) );
        }
        $run_token = $this->acquire_lock( self::LOCK, 4 * MINUTE_IN_SECONDS );
        if ( false === $run_token ) {
            return $this->summary( $this->lock_failed
                ? __( 'The check stopped because of an unexpected internal error.', 'wp-schedule-monitor' )
                : __( 'Another check is still running.', 'wp-schedule-monitor' ) );
        }

        $summary = $this->summary( '' );

        try {
            $posts            = $this->find_missed( $settings );
            $summary['found'] = count( $posts );

            foreach ( $posts as $post ) {
                if ( ! $this->owns_lock( self::LOCK ) ) {
                    throw new RuntimeException( 'Run lock ownership was lost.' );
                }
                $result = $this->recover( $post, $settings );
                if ( 'published' === $result ) {
                    $summary['published']++;
                } elseif ( 'failed' === $result ) {
                    $summary['failed']++;
                } else {
                    $summary['skipped']++;
                }
            }

            if ( ! $this->owns_lock( self::LOCK ) ) {
                throw new RuntimeException( 'Run lock ownership was lost.' );
            }
            $this->cleanup( (int) $settings['log_retention_days'] );
            if ( ! $this->owns_lock( self::LOCK ) ) {
                throw new RuntimeException( 'Run lock ownership was lost during cleanup.' );
            }
            $this->update_status( $summary );
            $summary['message'] = sprintf(
                /* translators: 1: found, 2: published, 3: failed, 4: skipped. */
                __( 'Found: %1$d. Published: %2$d. Failed: %3$d. Skipped: %4$d.', 'wp-schedule-monitor' ),
                $summary['found'],
                $summary['published'],
                $summary['failed'],
                $summary['skipped']
            );
        } catch ( Throwable $e ) {
            $summary['failed']  = max( 1, $summary['failed'] );
            $summary['message'] = __( 'The check stopped because of an unexpected internal error.', 'wp-schedule-monitor' );
            if ( $this->owns_lock( self::LOCK ) ) {
                $this->record_internal_error(
                    $summary['message'],
                    'Monitor run exception (' . get_class( $e ) . '): ' . $e->getMessage()
                );
                $this->update_status( $summary );
            } elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                error_log( '[WP Schedule Monitor] Run lock lost: ' . $e->getMessage() );
            }
        } finally {
            $this->release_lock( self::LOCK, $run_token );
        }

        return $summary;
    }

    private function summary( string $message ): array {
        return [
            'found'     => 0,
            'published' => 0,
            'failed'    => 0,
            'skipped'   => 0,
            'message'   => $message,
        ];
    }

    private function find_missed( array $settings ): array {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $settings['grace_minutes'] * MINUTE_IN_SECONDS ) );
        $sql    = $wpdb->prepare(
            "SELECT ID, post_title, post_date_gmt FROM {$wpdb->posts}
            WHERE post_status = %s AND post_type = %s AND post_date_gmt <> '0000-00-00 00:00:00'
            AND post_date_gmt < %s ORDER BY post_date_gmt ASC LIMIT %d",
            'future',
            'post',
            $cutoff,
            (int) $settings['batch_size']
        );
        $posts = $wpdb->get_results( $sql );
        if ( null === $posts && $wpdb->last_error ) {
            $this->record_internal_error(
                __( 'The database query for missed scheduled posts failed.', 'wp-schedule-monitor' ),
                'Candidate query error: ' . $wpdb->last_error
            );
            throw new RuntimeException( 'Candidate query failed.' );
        }
        return (array) $posts;
    }

    private function recover( object $post_row, array $settings ): string {
        $post_id = (int) $post_row->ID;
        $lock    = 'wpsm_post_lock_' . $post_id;

        $post_token = $this->acquire_lock( $lock, 10 * MINUTE_IN_SECONDS );
        if ( false === $post_token ) {
            return $this->lock_failed ? 'failed' : 'skipped';
        }

        try {
            // Refresh the candidate after acquiring the post lock (including Redis).
            wp_cache_delete( $post_id, 'posts' );
            $post = get_post( $post_id );
            if ( ! $post || 'future' !== $post->post_status || 'post' !== $post->post_type ) {
                return 'skipped';
            }

            $scheduled_timestamp = strtotime( $post->post_date_gmt . ' UTC' );
            $grace               = (int) $settings['grace_minutes'] * MINUTE_IN_SECONDS;
            if ( false === $scheduled_timestamp || $scheduled_timestamp >= ( time() - $grace ) ) {
                return 'skipped';
            }

            if ( ! $this->owns_lock( self::LOCK ) || ! $this->owns_lock( $lock ) ) {
                return 'skipped';
            }
            wp_publish_post( $post_id );
            // A database reconnect may have invalidated ownership during a hook.
            if ( ! $this->owns_lock( self::LOCK ) || ! $this->owns_lock( $lock ) ) {
                return 'skipped';
            }
            $new_status = get_post_status( $post_id );

            if ( 'publish' === $new_status ) {
                $this->log(
                    $post_id,
                    (string) $post_row->post_title,
                    (string) $post_row->post_date_gmt,
                    'success',
                    __( 'Missed scheduled post was published automatically.', 'wp-schedule-monitor' )
                );
                $status                          = $this->status();
                $status['last_recovery_gmt']     = current_time( 'mysql', true );
                $status['last_recovery_post_id'] = $post_id;
                update_option( self::STATUS, $status, false );
                return 'published';
            }

            $this->log(
                $post_id,
                (string) $post_row->post_title,
                (string) $post_row->post_date_gmt,
                'failed',
                sprintf(
                    /* translators: %s: current post status. */
                    __( 'Publishing was attempted, but the post status is still: %s', 'wp-schedule-monitor' ),
                    (string) $new_status
                )
            );
            return 'failed';
        } catch ( Throwable $e ) {
            if ( ! $this->owns_lock( self::LOCK ) || ! $this->owns_lock( $lock ) ) {
                return 'skipped';
            }
            $message = __( 'An unexpected internal error interrupted the recovery attempt.', 'wp-schedule-monitor' );
            $this->record_internal_error(
                $message,
                'Recovery exception for post ' . $post_id . ' (' . get_class( $e ) . '): ' . $e->getMessage()
            );
            $this->log( $post_id, (string) $post_row->post_title, (string) $post_row->post_date_gmt, 'error', $message );
            return 'failed';
        } finally {
            $this->release_lock( $lock, $post_token );
        }
    }

    private function update_status( array $summary ): void {
        $status                    = $this->status();
        $status['last_check_gmt']  = current_time( 'mysql', true );
        $status['last_found']      = (int) $summary['found'];
        $status['last_published']  = (int) $summary['published'];
        $status['last_failed']     = (int) $summary['failed'];
        $status['total_checks']++;
        $status['total_found']     += (int) $summary['found'];
        $status['total_published'] += (int) $summary['published'];
        $status['total_failed']    += (int) $summary['failed'];
        $status['last_result']     = $summary['failed'] ? 'failed' : ( $summary['published'] ? 'recovered' : 'ok' );
        update_option( self::STATUS, $status, false );
    }

    private function insert_log_row( array $data ) {
        global $wpdb;
        return $wpdb->insert(
            self::table_name(),
            $data,
            [ '%d', '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    private function log( int $post_id, string $title, string $scheduled, string $result, string $message ): bool {
        global $wpdb;
        $data = [
            'post_id'       => $post_id,
            'post_title'    => $title,
            'scheduled_gmt' => $scheduled,
            'detected_gmt'  => current_time( 'mysql', true ),
            'result'        => $result,
            'message'       => $message,
        ];

        $inserted = $this->insert_log_row( $data );
        if ( false === $inserted ) {
            $first_error = $wpdb->last_error;
            if ( $this->ensure_table( true ) ) {
                $inserted = $this->insert_log_row( $data );
            }
            if ( false === $inserted ) {
                $this->record_internal_error(
                    __( 'A recovery result could not be written to the log.', 'wp-schedule-monitor' ),
                    'Recovery log insert error: ' . ( $wpdb->last_error ?: $first_error )
                );
                return false;
            }
        }
        return true;
    }

    private function cleanup( int $days ): bool {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
        $result = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table_name() . ' WHERE detected_gmt < %s', $cutoff ) );
        if ( false === $result ) {
            $this->record_internal_error(
                __( 'Old recovery log entries could not be removed.', 'wp-schedule-monitor' ),
                'Recovery log cleanup error: ' . $wpdb->last_error
            );
            return false;
        }
        return true;
    }

    private function log_counts(): array {
        global $wpdb;
        $table = self::table_name();
        if ( ! $this->ensure_table() ) {
            return [ 'success' => 0, 'failed' => 0 ];
        }
        $success = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE result = 'success'" );
        if ( null === $success && $wpdb->last_error ) {
            $this->record_internal_error(
                __( 'The recovery log is currently unavailable.', 'wp-schedule-monitor' ),
                'Recovery log success-count error: ' . $wpdb->last_error
            );
            return [ 'success' => 0, 'failed' => 0 ];
        }
        $failed = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE result IN ('failed','error')" );
        if ( null === $failed && $wpdb->last_error ) {
            $this->record_internal_error(
                __( 'The recovery log is currently unavailable.', 'wp-schedule-monitor' ),
                'Recovery log failure-count error: ' . $wpdb->last_error
            );
            return [ 'success' => (int) $success, 'failed' => 0 ];
        }
        return [
            'success' => (int) $success,
            'failed'  => (int) $failed,
        ];
    }

    private function logs( string $filter = 'all' ): array {
        global $wpdb;
        $table = self::table_name();
        if ( ! $this->ensure_table() ) {
            return [];
        }
        if ( 'success' === $filter ) {
            $sql = "SELECT * FROM {$table} WHERE result = 'success' ORDER BY id DESC LIMIT 250";
        } elseif ( 'failed' === $filter ) {
            $sql = "SELECT * FROM {$table} WHERE result IN ('failed','error') ORDER BY id DESC LIMIT 250";
        } else {
            $sql = "SELECT * FROM {$table} ORDER BY id DESC LIMIT 250";
        }

        $rows = $wpdb->get_results( $sql );
        if ( null === $rows && $wpdb->last_error ) {
            $this->record_internal_error(
                __( 'The recovery log is currently unavailable.', 'wp-schedule-monitor' ),
                'Recovery log read error: ' . $wpdb->last_error
            );
            return [];
        }
        return (array) $rows;
    }

    private function health(): array {
        $settings = $this->settings();
        $status   = $this->status();

        if ( empty( $settings['enabled'] ) ) {
            return [ 'neutral', __( 'Automatic monitoring is disabled', 'wp-schedule-monitor' ), __( 'Enable automatic monitoring in the settings below.', 'wp-schedule-monitor' ) ];
        }
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            return [ 'bad', __( 'Monitoring task is missing', 'wp-schedule-monitor' ), __( 'The scheduled WordPress task is not registered.', 'wp-schedule-monitor' ) ];
        }
        if ( empty( $status['last_check_gmt'] ) ) {
            return [ 'neutral', __( 'Waiting for the first check', 'wp-schedule-monitor' ), __( 'The first automatic check has not run yet.', 'wp-schedule-monitor' ) ];
        }
        if ( 'failed' === $status['last_result'] ) {
            return [ 'bad', __( 'The last check failed', 'wp-schedule-monitor' ), __( 'An internal error or failed recovery was recorded during the last check.', 'wp-schedule-monitor' ) ];
        }

        $last_check = strtotime( $status['last_check_gmt'] . ' UTC' );
        $age        = false === $last_check ? PHP_INT_MAX : time() - $last_check;

        if ( $age > 20 * MINUTE_IN_SECONDS ) {
            return [ 'bad', __( 'Monitoring appears to have stopped', 'wp-schedule-monitor' ), __( 'The last successful check was more than 20 minutes ago.', 'wp-schedule-monitor' ) ];
        }
        if ( $age > 10 * MINUTE_IN_SECONDS ) {
            return [ 'warning', __( 'Monitoring is delayed', 'wp-schedule-monitor' ), __( 'The last successful check was more than 10 minutes ago.', 'wp-schedule-monitor' ) ];
        }

        return [ 'good', __( 'Active', 'wp-schedule-monitor' ), __( 'Scheduled posts are being monitored.', 'wp-schedule-monitor' ) ];
    }

    private function local( string $gmt, string $fallback = '' ): string {
        if ( $gmt ) {
            return get_date_from_gmt( $gmt, 'd-m-Y H:i' );
        }
        return $fallback ?: __( 'Not yet available', 'wp-schedule-monitor' );
    }

    private function next(): string {
        $next = wp_next_scheduled( self::HOOK );
        return $next ? wp_date( 'd-m-Y H:i', $next ) : __( 'Not scheduled', 'wp-schedule-monitor' );
    }

    private function log_url( string $filter = 'all' ): string {
        return add_query_arg( [ 'page' => 'wp-schedule-monitor', 'log_filter' => $filter ], admin_url( 'admin.php' ) ) . '#wpsm-log';
    }

    private function status_cards_html(): string {
        $status = $this->status();
        $counts = [ 'success' => (int) $status['total_published'], 'failed' => (int) $status['total_failed'] ];
        [ $health_class, $health_label, $health_detail ] = $this->health();

        ob_start();
        ?>
        <div class="wpsm-card wpsm-card-wide">
            <span class="wpsm-label"><?php esc_html_e( 'Status', 'wp-schedule-monitor' ); ?></span>
            <p class="wpsm-health wpsm-health-<?php echo esc_attr( $health_class ); ?>"><span class="wpsm-dot"></span><strong><?php echo esc_html( $health_label ); ?></strong></p>
            <p class="description wpsm-health-detail"><?php echo esc_html( $health_detail ); ?></p>
        </div>
        <div class="wpsm-card"><span class="wpsm-label"><?php esc_html_e( 'Last check', 'wp-schedule-monitor' ); ?></span><strong><?php echo esc_html( $this->local( $status['last_check_gmt'] ) ); ?></strong></div>
        <div class="wpsm-card"><span class="wpsm-label"><?php esc_html_e( 'Next check', 'wp-schedule-monitor' ); ?></span><strong><?php echo esc_html( $this->next() ); ?></strong></div>
        <div class="wpsm-card"><span class="wpsm-label"><?php esc_html_e( 'Last recovery', 'wp-schedule-monitor' ); ?></span><strong><?php echo esc_html( $this->local( $status['last_recovery_gmt'], __( 'No recovery recorded yet', 'wp-schedule-monitor' ) ) ); ?></strong></div>
        <div class="wpsm-card">
            <span class="wpsm-label"><?php esc_html_e( 'Total recovered', 'wp-schedule-monitor' ); ?></span>
            <?php if ( $counts['success'] > 0 ) : ?><a class="wpsm-count wpsm-count-success" href="<?php echo esc_url( $this->log_url( 'success' ) ); ?>"><?php echo esc_html( number_format_i18n( $counts['success'] ) ); ?></a><?php else : ?><strong class="wpsm-count wpsm-count-zero">0</strong><?php endif; ?>
        </div>
        <div class="wpsm-card">
            <span class="wpsm-label"><?php esc_html_e( 'Total failures', 'wp-schedule-monitor' ); ?></span>
            <?php if ( $counts['failed'] > 0 ) : ?><a class="wpsm-count wpsm-count-failed" href="<?php echo esc_url( $this->log_url( 'failed' ) ); ?>"><?php echo esc_html( number_format_i18n( $counts['failed'] ) ); ?></a><?php else : ?><strong class="wpsm-count wpsm-count-zero">0</strong><?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public function ajax_status(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to perform this action.', 'wp-schedule-monitor' ) ], 403 );
        }
        check_ajax_referer( 'wpsm_status', 'nonce' );
        wp_send_json_success( [ 'html' => $this->status_cards_html() ] );
    }

    public function run_now(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-schedule-monitor' ) );
        }
        check_admin_referer( 'wpsm_run_now' );
        $result = $this->run( true );
        wp_safe_redirect(
            add_query_arg(
                [
                    'page'      => 'wp-schedule-monitor',
                    'wpsm_ran'  => 1,
                    'found'     => $result['found'],
                    'published' => $result['published'],
                    'failed'    => $result['failed'],
                    'skipped'   => $result['skipped'],
                ],
                admin_url( 'admin.php' )
            )
        );
        exit;
    }

    public function clear_log(): void {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-schedule-monitor' ) );
        }
        check_admin_referer( 'wpsm_clear_log' );
        $result = $wpdb->query( 'TRUNCATE TABLE ' . self::table_name() );
        if ( false === $result ) {
            $truncate_error = $wpdb->last_error;
            $result         = $wpdb->query( 'DELETE FROM ' . self::table_name() );
            if ( false === $result ) {
                $this->record_internal_error(
                    __( 'The recovery log could not be cleared.', 'wp-schedule-monitor' ),
                    'Log clear error. TRUNCATE: ' . $truncate_error . '; DELETE fallback: ' . $wpdb->last_error
                );
            }
        }
        $notice = false === $result ? 'wpsm_log_clear_failed' : 'wpsm_log_cleared';
        wp_safe_redirect( add_query_arg( [ 'page' => 'wp-schedule-monitor', $notice => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private function csv_safe_cell( $value ): string {
        $value = is_scalar( $value ) ? (string) $value : '';
        if ( preg_match( '/^[\x00-\x20]*[=+\-@]/', $value ) ) {
            return "'" . $value;
        }
        return $value;
    }

    public function export_log(): void {
        global $wpdb;
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-schedule-monitor' ) );
        }
        check_admin_referer( 'wpsm_export_log' );

        if ( ! $this->ensure_table() ) {
            wp_die( esc_html__( 'The recovery log is currently unavailable.', 'wp-schedule-monitor' ) );
        }

        $rows = $wpdb->get_results(
            'SELECT id, post_id, post_title, scheduled_gmt, detected_gmt, result, message FROM ' . self::table_name() . ' ORDER BY id DESC',
            ARRAY_A
        );
        if ( null === $rows && $wpdb->last_error ) {
            $this->record_internal_error(
                __( 'The recovery log could not be exported.', 'wp-schedule-monitor' ),
                'CSV export query error: ' . $wpdb->last_error
            );
            wp_die( esc_html__( 'The recovery log could not be exported.', 'wp-schedule-monitor' ) );
        }

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="wp-schedule-monitor-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
        $output = fopen( 'php://output', 'w' );
        if ( false === $output ) {
            wp_die( esc_html__( 'The recovery log could not be exported.', 'wp-schedule-monitor' ) );
        }
        fputcsv( $output, [ 'ID', 'Post ID', 'Post title', 'Scheduled GMT', 'Detected GMT', 'Result', 'Message' ], ',', '"', '' );
        foreach ( (array) $rows as $row ) {
            fputcsv( $output, array_map( [ $this, 'csv_safe_cell' ], $row ), ',', '"', '' );
        }
        fclose( $output );
        exit;
    }

    public function widget(): void {
        $status = $this->status();
        $counts = [ 'success' => (int) $status['total_published'], 'failed' => (int) $status['total_failed'] ];
        [ $health_class, $health_label ] = $this->health();
        ?>
        <div class="wpsm-widget">
            <p class="wpsm-health wpsm-health-<?php echo esc_attr( $health_class ); ?>"><span class="wpsm-dot"></span><strong><?php echo esc_html( $health_label ); ?></strong></p>
            <p><strong><?php esc_html_e( 'Last check:', 'wp-schedule-monitor' ); ?></strong> <?php echo esc_html( $this->local( $status['last_check_gmt'] ) ); ?></p>
            <p><strong><?php esc_html_e( 'Last recovery:', 'wp-schedule-monitor' ); ?></strong> <?php echo esc_html( $this->local( $status['last_recovery_gmt'], __( 'No recovery recorded yet', 'wp-schedule-monitor' ) ) ); ?></p>
            <p>
                <strong><?php esc_html_e( 'Total recovered:', 'wp-schedule-monitor' ); ?></strong>
                <?php if ( $counts['success'] > 0 ) : ?><a href="<?php echo esc_url( $this->log_url( 'success' ) ); ?>"><?php echo esc_html( number_format_i18n( $counts['success'] ) ); ?></a><?php else : ?>0<?php endif; ?>
                &nbsp;·&nbsp;
                <strong><?php esc_html_e( 'Total failures:', 'wp-schedule-monitor' ); ?></strong>
                <?php if ( $counts['failed'] > 0 ) : ?><a href="<?php echo esc_url( $this->log_url( 'failed' ) ); ?>"><?php echo esc_html( number_format_i18n( $counts['failed'] ) ); ?></a><?php else : ?>0<?php endif; ?>
            </p>
            <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wp-schedule-monitor' ) ); ?>"><?php esc_html_e( 'Open monitor', 'wp-schedule-monitor' ); ?></a></p>
        </div>
        <?php
    }

    public function page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $settings   = $this->settings();
        $counts     = $this->log_counts();
        $log_filter = sanitize_key( $_GET['log_filter'] ?? 'all' );
        if ( ! in_array( $log_filter, [ 'all', 'success', 'failed' ], true ) ) {
            $log_filter = 'all';
        }
        $logs = $this->logs( $log_filter );
        ?>
        <div class="wrap wpsm-wrap">
            <div class="wpsm-header">
                <div>
                    <h1>WP Schedule Monitor</h1>
                    <p class="description"><?php esc_html_e( 'Monitors scheduled WordPress posts and recovers missed publications.', 'wp-schedule-monitor' ); ?></p>
                </div>
                <div class="wpsm-mark" aria-hidden="true"><span class="dashicons dashicons-clock"></span><span class="dashicons dashicons-yes-alt"></span></div>
            </div>

            <?php if ( isset( $_GET['wpsm_ran'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php
                    printf(
                        esc_html__( 'Check completed. Found: %1$d. Published: %2$d. Failed: %3$d. Skipped: %4$d.', 'wp-schedule-monitor' ),
                        absint( $_GET['found'] ?? 0 ),
                        absint( $_GET['published'] ?? 0 ),
                        absint( $_GET['failed'] ?? 0 ),
                        absint( $_GET['skipped'] ?? 0 )
                    );
                ?></p></div>
            <?php endif; ?>
            <?php if ( isset( $_GET['wpsm_log_cleared'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The recovery log has been cleared.', 'wp-schedule-monitor' ); ?></p></div>
            <?php endif; ?>
            <?php if ( isset( $_GET['wpsm_log_clear_failed'] ) ) : ?>
                <div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The recovery log could not be cleared.', 'wp-schedule-monitor' ); ?></p></div>
            <?php endif; ?>

            <div id="wpsm-status-grid" class="wpsm-status-grid" aria-live="polite">
                <?php echo $this->status_cards_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
            </div>

            <p class="description"><?php esc_html_e( 'Lifetime counters are independent of log retention. Total failures also include internal check failures.', 'wp-schedule-monitor' ); ?></p>

            <div class="wpsm-section">
                <h2><?php esc_html_e( 'Settings', 'wp-schedule-monitor' ); ?></h2>
                <form method="post" action="options.php">
                    <?php settings_fields( 'wpsm_group' ); ?>
                    <table class="form-table">
                        <tr><th><?php esc_html_e( 'Automatic monitoring', 'wp-schedule-monitor' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( self::SETTINGS ); ?>[enabled]" value="1" <?php checked( 1, (int) $settings['enabled'] ); ?>> <?php esc_html_e( 'Enable monitoring and recovery', 'wp-schedule-monitor' ); ?></label></td></tr>
                        <tr><th><label for="wpsm-grace"><?php esc_html_e( 'Safety margin', 'wp-schedule-monitor' ); ?></label></th><td><input id="wpsm-grace" type="number" min="1" max="60" name="<?php echo esc_attr( self::SETTINGS ); ?>[grace_minutes]" value="<?php echo esc_attr( $settings['grace_minutes'] ); ?>"> <?php esc_html_e( 'minutes', 'wp-schedule-monitor' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Maximum per check', 'wp-schedule-monitor' ); ?></th><td><input type="number" min="1" max="100" name="<?php echo esc_attr( self::SETTINGS ); ?>[batch_size]" value="<?php echo esc_attr( $settings['batch_size'] ); ?>"> <?php esc_html_e( 'posts', 'wp-schedule-monitor' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Keep log', 'wp-schedule-monitor' ); ?></th><td><input type="number" min="28" max="365" name="<?php echo esc_attr( self::SETTINGS ); ?>[log_retention_days]" value="<?php echo esc_attr( $settings['log_retention_days'] ); ?>"> <?php esc_html_e( 'days', 'wp-schedule-monitor' ); ?><p class="description"><?php esc_html_e( 'The minimum retention period is 28 days. The default is 365 days.', 'wp-schedule-monitor' ); ?></p></td></tr>
                        <tr><th><?php esc_html_e( 'WordPress dashboard', 'wp-schedule-monitor' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( self::SETTINGS ); ?>[dashboard_widget_enabled]" value="1" <?php checked( 1, (int) $settings['dashboard_widget_enabled'] ); ?>> <?php esc_html_e( 'Show the WP Schedule Monitor dashboard widget', 'wp-schedule-monitor' ); ?></label></td></tr>
                        <tr><th><?php esc_html_e( 'Remove on uninstall', 'wp-schedule-monitor' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( self::SETTINGS ); ?>[remove_data_on_uninstall]" value="1" <?php checked( 1, (int) $settings['remove_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Remove the log table, settings and status when the plugin is deleted.', 'wp-schedule-monitor' ); ?></label><p class="description"><?php esc_html_e( 'Deactivation does not remove stored data. This option only applies when the plugin is deleted.', 'wp-schedule-monitor' ); ?></p></td></tr>
                    </table>
                    <?php submit_button( __( 'Save settings', 'wp-schedule-monitor' ) ); ?>
                </form>
            </div>

            <div class="wpsm-section">
                <h2><?php esc_html_e( 'Manual check', 'wp-schedule-monitor' ); ?></h2>
                <p><?php esc_html_e( 'Run the same safe check immediately.', 'wp-schedule-monitor' ); ?></p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="wpsm_run_now">
                    <?php wp_nonce_field( 'wpsm_run_now' ); ?>
                    <?php submit_button( __( 'Check and recover now', 'wp-schedule-monitor' ), 'secondary', 'submit', false ); ?>
                </form>
            </div>

            <div id="wpsm-log" class="wpsm-section">
                <div class="wpsm-section-heading">
                    <div>
                        <h2><?php esc_html_e( 'Recovery log', 'wp-schedule-monitor' ); ?></h2>
                        <p><?php esc_html_e( 'Only actual recovery attempts are stored. Routine checks only update the current status.', 'wp-schedule-monitor' ); ?></p>
                    </div>
                    <div class="wpsm-log-actions">
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="wpsm_export_log">
                            <?php wp_nonce_field( 'wpsm_export_log' ); ?>
                            <?php submit_button( __( 'Download CSV', 'wp-schedule-monitor' ), 'secondary', 'submit', false ); ?>
                        </form>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="wpsm_clear_log">
                            <?php wp_nonce_field( 'wpsm_clear_log' ); ?>
                            <?php submit_button( __( 'Clear log', 'wp-schedule-monitor' ), 'delete', 'submit', false, [ 'onclick' => "return confirm('" . esc_js( __( 'Are you sure you want to clear the recovery log? Lifetime counters will be retained.', 'wp-schedule-monitor' ) ) . "');" ] ); ?>
                        </form>
                    </div>
                </div>

                <nav class="wpsm-filter-links" aria-label="<?php esc_attr_e( 'Log filters', 'wp-schedule-monitor' ); ?>">
                    <a class="<?php echo 'all' === $log_filter ? 'current' : ''; ?>" href="<?php echo esc_url( $this->log_url( 'all' ) ); ?>"><?php esc_html_e( 'All', 'wp-schedule-monitor' ); ?></a>
                    <a class="<?php echo 'success' === $log_filter ? 'current' : ''; ?>" href="<?php echo esc_url( $this->log_url( 'success' ) ); ?>"><?php printf( esc_html__( 'Recovered (%d)', 'wp-schedule-monitor' ), $counts['success'] ); ?></a>
                    <a class="<?php echo 'failed' === $log_filter ? 'current' : ''; ?>" href="<?php echo esc_url( $this->log_url( 'failed' ) ); ?>"><?php printf( esc_html__( 'Failed (%d)', 'wp-schedule-monitor' ), $counts['failed'] ); ?></a>
                </nav>

                <?php if ( ! $logs ) : ?>
                    <p><?php esc_html_e( 'No recovery attempts have been recorded for this filter.', 'wp-schedule-monitor' ); ?></p>
                <?php else : ?>
                    <div class="wpsm-table-wrap">
                        <table class="widefat striped">
                            <thead><tr><th><?php esc_html_e( 'Detected', 'wp-schedule-monitor' ); ?></th><th><?php esc_html_e( 'Post', 'wp-schedule-monitor' ); ?></th><th><?php esc_html_e( 'Scheduled', 'wp-schedule-monitor' ); ?></th><th><?php esc_html_e( 'Result', 'wp-schedule-monitor' ); ?></th><th><?php esc_html_e( 'Details', 'wp-schedule-monitor' ); ?></th></tr></thead>
                            <tbody>
                            <?php foreach ( $logs as $log ) :
                                $is_success = 'success' === $log->result;
                                $edit_link  = get_edit_post_link( (int) $log->post_id );
                                ?>
                                <tr>
                                    <td><?php echo esc_html( get_date_from_gmt( $log->detected_gmt, 'd-m-Y H:i:s' ) ); ?></td>
                                    <td><?php if ( $edit_link ) : ?><a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( '#' . (int) $log->post_id . ' – ' . $log->post_title ); ?></a><?php else : ?><?php echo esc_html( '#' . (int) $log->post_id . ' – ' . $log->post_title ); ?><?php endif; ?></td>
                                    <td><?php echo esc_html( get_date_from_gmt( $log->scheduled_gmt, 'd-m-Y H:i:s' ) ); ?></td>
                                    <td><span class="wpsm-result wpsm-result-<?php echo $is_success ? 'success' : 'failed'; ?>"><?php echo esc_html( $is_success ? __( 'Recovered', 'wp-schedule-monitor' ) : __( 'Failed', 'wp-schedule-monitor' ) ); ?></span></td>
                                    <td><?php echo esc_html( $log->message ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="wpsm-section wpsm-diagnostics">
                <h2><?php esc_html_e( 'Diagnostics', 'wp-schedule-monitor' ); ?></h2>
                <table class="widefat striped">
                    <tbody>
                        <tr><th><?php esc_html_e( 'Plugin version', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( self::VERSION ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'WordPress version', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( get_bloginfo( 'version' ) ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'PHP version', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( PHP_VERSION ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Site timezone', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( wp_timezone_string() ?: 'UTC' ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Cron event', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( wp_next_scheduled( self::HOOK ) ? __( 'Scheduled', 'wp-schedule-monitor' ) : __( 'Missing', 'wp-schedule-monitor' ) ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Recovery log table', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( self::table_exists() ? __( 'Available', 'wp-schedule-monitor' ) : __( 'Missing', 'wp-schedule-monitor' ) ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Object cache', 'wp-schedule-monitor' ); ?></th><td><?php echo esc_html( wp_using_ext_object_cache() ? __( 'External object cache active', 'wp-schedule-monitor' ) : __( 'Default WordPress object cache', 'wp-schedule-monitor' ) ); ?></td></tr>
                        <tr><th><?php esc_html_e( 'Last internal error', 'wp-schedule-monitor' ); ?></th><td><?php
                            if ( $status['last_internal_error'] ) {
                                echo esc_html( $this->local( $status['last_internal_error_gmt'] ) . ' - ' . $status['last_internal_error'] );
                            } else {
                                esc_html_e( 'None recorded', 'wp-schedule-monitor' );
                            }
                        ?></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="wpsm-section wpsm-support">
                <h2><?php esc_html_e( 'Questions, bugs and suggestions', 'wp-schedule-monitor' ); ?></h2>
                <p><?php esc_html_e( 'For a bug report, include the plugin version, WordPress version, PHP version, site timezone and the relevant log entry.', 'wp-schedule-monitor' ); ?></p>
                <p><strong><?php esc_html_e( 'GitHub Issues:', 'wp-schedule-monitor' ); ?></strong> <a href="https://github.com/RegioOnline/wp-schedule-monitor/issues" target="_blank" rel="noopener">github.com/RegioOnline/wp-schedule-monitor/issues</a><br><strong><?php esc_html_e( 'Email:', 'wp-schedule-monitor' ); ?></strong> <a href="mailto:communicatie@regioonline.nl">communicatie@regioonline.nl</a><br><strong><?php esc_html_e( 'Project page:', 'wp-schedule-monitor' ); ?></strong> <a href="https://github.com/RegioOnline/wp-schedule-monitor" target="_blank" rel="noopener">github.com/RegioOnline/wp-schedule-monitor</a><br><strong><?php esc_html_e( 'Version:', 'wp-schedule-monitor' ); ?></strong> <?php echo esc_html( self::VERSION ); ?></p>
            </div>
        </div>
        <?php
    }
}

register_activation_hook( __FILE__, [ 'WPSM_Monitor', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'WPSM_Monitor', 'deactivate' ] );
WPSM_Monitor::instance();
