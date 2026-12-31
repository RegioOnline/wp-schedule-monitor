<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$settings = (array) get_option( 'wpsm_settings', [] );
wp_clear_scheduled_hook( 'wpsm_check_missed_scheduled_posts' );
delete_transient( 'wpsm_run_lock' );
delete_option( 'wpsm_run_lock' );
delete_transient( 'wpsm_table_check' );
delete_transient( 'wpsm_schedule_retry' );

global $wpdb;
$like_option    = $wpdb->esc_like( 'wpsm_post_lock_' ) . '%';
$like_transient = $wpdb->esc_like( '_transient_wpsm_post_lock_' ) . '%';
$like_timeout   = $wpdb->esc_like( '_transient_timeout_wpsm_post_lock_' ) . '%';
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
        $like_option,
        $like_transient,
        $like_timeout
    )
);

if ( empty( $settings['remove_data_on_uninstall'] ) ) {
    return;
}

$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'wpsm_recovery_log' );
delete_option( 'wpsm_settings' );
delete_option( 'wpsm_status' );
delete_option( 'wpsm_plugin_version' );
