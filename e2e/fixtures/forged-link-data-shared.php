<?php
/**
 * Shared constants for the forged link data seeder and cleaner.
 */

use Internet_Archive\Wayback_Machine_Link_Fixer\Settings\Settings;

// Where the seeder stashes the previous value of every option it overwrites.
if ( ! defined( 'IAWMLF_E2E_FORGED_BACKUP' ) ) {
	define( 'IAWMLF_E2E_FORGED_BACKUP', 'iawmlf_e2e_forged_backup' );
}

// Where the seeder stashes the IDs of the posts it created.
if ( ! defined( 'IAWMLF_E2E_FORGED_POSTS' ) ) {
	define( 'IAWMLF_E2E_FORGED_POSTS', 'iawmlf_e2e_forged_posts' );
}

// The Contributor who writes the forged span.
if ( ! defined( 'IAWMLF_E2E_FORGED_USER' ) ) {
	define( 'IAWMLF_E2E_FORGED_USER', 'iawmlf_e2e_forger' );
}

// A broken link with a snapshot, which the front end script must still replace.
if ( ! defined( 'IAWMLF_E2E_FORGED_SENTINEL_URL' ) ) {
	define( 'IAWMLF_E2E_FORGED_SENTINEL_URL', 'https://example.com/iawmlf-e2e-forged-sentinel' );
}

// A link the forged span points at a snapshot of another site.
if ( ! defined( 'IAWMLF_E2E_FORGED_ARCHIVE_TARGET_URL' ) ) {
	define( 'IAWMLF_E2E_FORGED_ARCHIVE_TARGET_URL', 'https://example.com/iawmlf-e2e-forged-archive-target' );
}

if ( ! function_exists( 'iawmlf_e2e_forged_options' ) ) {
	/**
	 * Every option the seeder overwrites, and so every option the cleaner restores.
	 *
	 * @return array<int, string>
	 */
	function iawmlf_e2e_forged_options(): array {
		return array(
			Settings::FIXER_OPTION,
			Settings::LINK_EXCLUSIONS,
		);
	}
}
