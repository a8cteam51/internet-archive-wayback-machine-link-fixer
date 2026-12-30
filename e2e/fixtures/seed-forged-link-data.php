<?php
/**
 * E2E seeder: a Contributor writes a forged link data span in post content.
 *
 * The front end script once read its link data from a span in the post content.
 * kses lets a Contributor keep a span with a class and data attributes, so a
 * Contributor could write that span and point any link on the page at any
 * address, a javascript: URL included.
 *
 * This saves the same content twice as a Contributor, so kses filters it the way
 * it does for that role. One post stays pending, for the preview. An
 * administrator publishes the other.
 *
 * The content holds:
 *   - a link to the site home, which the forged span points at a javascript: URL
 *   - a link the forged span points at a snapshot of another site
 *   - a broken link with a real snapshot, which the script must still replace
 *
 * Run via: wp eval-file e2e/fixtures/seed-forged-link-data.php
 */

use Internet_Archive\Wayback_Machine_Link_Fixer\Settings\Settings;

if ( ! class_exists( Settings::class ) ) {
	fwrite( STDERR, "Plugin not loaded, is internet-archive-wayback-machine-link-fixer active?\n" );
	exit( 1 );
}

require_once __DIR__ . '/forged-link-data-shared.php';

global $wpdb;

$links_table = Settings::get_link_table_name();
$home_url    = home_url( '/' );

// Back up every option we are about to overwrite.
$backup = array();
foreach ( iawmlf_e2e_forged_options() as $option ) {
	$backup[ $option ] = get_option( $option, null );
}
update_option( IAWMLF_E2E_FORGED_BACKUP, $backup );

// Only 'replace_link' changes an href.
update_option( Settings::FIXER_OPTION, Settings::FIXER_OPTION_REPLACE_LINK );

// A matching exclusion pattern would send us down the wrong code path.
update_option( Settings::LINK_EXCLUSIONS, array() );

// Clear any row left by a previous run before inserting a fresh one.
$wpdb->delete( $links_table, array( 'url' => IAWMLF_E2E_FORGED_SENTINEL_URL ), array( '%s' ) );

$inserted = $wpdb->insert(
	$links_table,
	array(
		'url'             => IAWMLF_E2E_FORGED_SENTINEL_URL,
		'archived'        => 'https://web.archive.org/web/2024/' . IAWMLF_E2E_FORGED_SENTINEL_URL,
		'checks'          => wp_json_encode( array( array( 'date' => gmdate( 'Y-m-d H:i:s' ), 'http_code' => 404 ) ) ),
		'message'         => '',
		'redirect_url'    => '',
		'is_broken'       => 1,
		'excluded'        => 0,
		'archive_process' => 'done',
	),
	array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' )
);

if ( false === $inserted ) {
	fwrite( STDERR, "Insert failed for the sentinel link: {$wpdb->last_error}\n" );
	exit( 1 );
}

$sentinel_id = (int) $wpdb->insert_id;

$forged = array(
	array(
		'id'            => 990001,
		'href'          => $home_url,
		'archived_href' => 'javascript:alert(document.domain)',
		'broken'        => true,
		'last_checked'  => array( 'date' => '2099-01-01 00:00:00' ),
	),
	array(
		'id'            => 990002,
		'href'          => IAWMLF_E2E_FORGED_ARCHIVE_TARGET_URL,
		'archived_href' => 'https://web.archive.org/web/2024/https://example.org/',
		'broken'        => true,
		'last_checked'  => array( 'date' => '2099-01-01 00:00:00' ),
	),
);

// The forged targets come first, so the script reaches them before the sentinel the spec waits on.
$content = sprintf(
	'<p>Home: <a href="%1$s">forged data home target</a></p>'
	. '<p>Archive: <a href="%2$s">forged data archive target</a></p>'
	. '<p>Sentinel: <a href="%3$s">forged data sentinel</a></p>'
	. '<span class="__iawmlf-post-loop-links" data-iawmlf-links="%4$s"></span>',
	esc_url( $home_url ),
	esc_url( IAWMLF_E2E_FORGED_ARCHIVE_TARGET_URL ),
	esc_url( IAWMLF_E2E_FORGED_SENTINEL_URL ),
	esc_attr( wp_json_encode( $forged ) )
);

$forger    = get_user_by( 'login', IAWMLF_E2E_FORGED_USER );
$forger_id = $forger ? $forger->ID : wp_insert_user(
	array(
		'user_login' => IAWMLF_E2E_FORGED_USER,
		'user_pass'  => wp_generate_password(),
		'role'       => 'contributor',
	)
);

if ( is_wp_error( $forger_id ) ) {
	fwrite( STDERR, "wp_insert_user failed: {$forger_id->get_error_message()}\n" );
	exit( 1 );
}

$post_ids = array();

foreach ( array( 'PREVIEW', 'PUBLISHED' ) as $label ) {
	// Save as the Contributor, so kses filters the content the way it does for that role.
	wp_set_current_user( (int) $forger_id );

	$post_id = wp_insert_post(
		array(
			'post_title'   => "IAWMLF E2E Forged {$label}",
			'post_status'  => 'pending',
			'post_type'    => 'post',
			'post_author'  => (int) $forger_id,
			'post_content' => $content,
		)
	);

	wp_set_current_user( 0 );

	if ( is_wp_error( $post_id ) || 0 === $post_id ) {
		fwrite( STDERR, "wp_insert_post failed for {$label}\n" );
		exit( 1 );
	}

	if ( false === strpos( (string) get_post_field( 'post_content', $post_id ), 'data-iawmlf-links' ) ) {
		fwrite( STDERR, "kses removed the forged span from {$label}, so there is nothing to test\n" );
		exit( 1 );
	}

	if ( 'PUBLISHED' === $label ) {
		wp_publish_post( (int) $post_id );
	}

	// Pin the link list rather than relying on save_post having processed it.
	update_post_meta( (int) $post_id, Settings::LINK_META_KEY, array( $sentinel_id ) );

	$post_ids[] = (int) $post_id;

	echo "{$label}_URL=" . add_query_arg(
		array(
			'p'       => $post_id,
			'preview' => 'PREVIEW' === $label ? 'true' : false,
		),
		$home_url
	) . "\n";
}

update_option( IAWMLF_E2E_FORGED_POSTS, $post_ids );

echo 'HOME_URL=' . $home_url . "\n";
echo 'ARCHIVE_TARGET_URL=' . IAWMLF_E2E_FORGED_ARCHIVE_TARGET_URL . "\n";
echo 'SEEDED=' . count( $post_ids ) . "\n";
