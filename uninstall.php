<?php
/**
 * Uninstall Bigfoot Content Health.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'ibfbch_schema_version' );
delete_option( 'ibfbch_freshness_months' );
delete_option( 'ibfbch_last_scan_at' );
delete_option( 'ibfbch_finding_records' );
delete_option( 'ibfbch_scan_findings' );
delete_option( 'ibfbch_published_snapshot' );
delete_option( 'ibfbch_snapshot_authority' );
delete_option( 'ibfbch_scan_job' );

// Remove bounded internal stage keys, including crash-created unreferenced
// chunks. Never touch general options or content owned by other plugins.
global $wpdb;
$ibfbch_stage_prefix = 'ibfbch_scan_stage_';
$ibfbch_stages = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $ibfbch_stage_prefix ) . '%' )
);
foreach ( $ibfbch_stages as $ibfbch_stage_name ) {
	if ( 0 === strpos( $ibfbch_stage_name, $ibfbch_stage_prefix ) ) {
		delete_option( $ibfbch_stage_name );
	}
}

delete_post_meta_by_key( 'ibfbch_reviewed_at' );
delete_post_meta_by_key( 'ibfbch_content_state' );
