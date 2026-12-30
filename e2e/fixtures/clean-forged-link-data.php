<?php
/**
 * E2E clean up for seed-forged-link-data.php.
 *
 * Deletes the posts and the user the seeder created, removes the link rows, and
 * restores every option the seeder overwrote to the value it held before.
 *
 * Run via: wp eval-file e2e/fixtures/clean-forged-link-data.php
 */

use Internet_Archive\Wayback_Machine_Link_Fixer\Settings\Settings;

if ( ! class_exists( Settings::class ) ) {
	fwrite( STDERR, "Plugin not loaded, is internet-archive-wayback-machine-link-fixer active?\n" );
	exit( 1 );
}

require_once __DIR__ . '/forged-link-data-shared.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;

// Remove the posts the seeder created, and their meta with them.
foreach ( (array) get_option( IAWMLF_E2E_FORGED_POSTS, array() ) as $post_id ) {
	wp_delete_post( (int) $post_id, true );
}
delete_option( IAWMLF_E2E_FORGED_POSTS );

$forger = get_user_by( 'login', IAWMLF_E2E_FORGED_USER );
if ( $forger ) {
	wp_delete_user( $forger->ID );
}

// The sentinel row the seeder inserted, and the row a scan of the published post can add.
$links_table = Settings::get_link_table_name();
foreach ( array( IAWMLF_E2E_FORGED_SENTINEL_URL, IAWMLF_E2E_FORGED_ARCHIVE_TARGET_URL ) as $url ) {
	$wpdb->delete( $links_table, array( 'url' => $url ), array( '%s' ) );
}

$backup = get_option( IAWMLF_E2E_FORGED_BACKUP, array() );

foreach ( iawmlf_e2e_forged_options() as $option ) {
	// Absent before means absent after.
	if ( ! is_array( $backup ) || ! array_key_exists( $option, $backup ) || null === $backup[ $option ] ) {
		delete_option( $option );
		continue;
	}

	update_option( $option, $backup[ $option ] );
}

delete_option( IAWMLF_E2E_FORGED_BACKUP );

echo "CLEANED=1\n";
