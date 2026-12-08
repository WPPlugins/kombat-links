<?php
/**
 * Smart Linker – Uninstall
 *
 * Runs when the plugin is deleted from the WordPress admin.
 * Removes all plugin options from the database.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'kmbtl_link_rules' );
delete_option( 'kmbtl_settings' );
wp_clear_scheduled_hook( 'kmbtl_weekly_relink' );
