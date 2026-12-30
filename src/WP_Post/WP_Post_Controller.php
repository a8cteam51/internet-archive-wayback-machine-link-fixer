<?php

/**
 * Handles the various post actions.
 *
 * Registered as an integration in src/Integrations.php
 *
 * @since 1.2.0
 */

declare(strict_types=1);

namespace Internet_Archive\Wayback_Machine_Link_Fixer\WP_Post;

use Exception;
use Throwable;
use Internet_Archive\Wayback_Machine_Link_Fixer\Link\Link;
use Internet_Archive\Wayback_Machine_Link_Fixer\Settings\Settings;
use Internet_Archive\Wayback_Machine_Link_Fixer\Link\Link_Exclusion;
use Internet_Archive\Wayback_Machine_Link_Fixer\Rest\Link_Check_Rest;
use Internet_Archive\Wayback_Machine_Link_Fixer\Link\Link_Repository;
use Internet_Archive\Wayback_Machine_Link_Fixer\Processor\Post_Processor;
use Internet_Archive\Wayback_Machine_Link_Fixer\Processor\Content_Scanner;
use Internet_Archive\Wayback_Machine_Link_Fixer\Event\Process_Local_Post_Event;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the various post actions.
 */
class WP_Post_Controller {

	/**
	 * The link repository.
	 *
	 * @var Link_Repository
	 */
	private $link_repository;

	/**
	 * The links of the posts rendered on the page, by link id.
	 *
	 * @var Link[]
	 */
	private $loop_links = array();

	/**
	 * The ids of the posts whose links are in $loop_links.
	 *
	 * @var integer[]
	 */
	private $loop_posts = array();

	/**
	 * Creates a new instance of the post handler.
	 */
	public function __construct() {
		$this->link_repository = new Link_Repository();
	}

	/**
	 * Initialize and register all hooks
	 *
	 * @return void
	 */
	public function initialize(): void {
		$this->register_hooks();
	}

	/**
	 * Register all hooks.
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		add_action( 'save_post', array( $this, 'on_save_post_process_post_links' ), 10, 3 );
		add_action( 'save_post', array( $this, 'on_save_post_process_own_post' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_script' ) );
		add_filter( 'the_content', array( $this, 'collect_loop_link_data' ) );
		// Priority 9 runs after every post is rendered and before WordPress prints the footer scripts at 10.
		add_action( 'wp_print_footer_scripts', array( $this, 'add_loop_link_data' ), 9 );
	}

	/**
	 * Handles the save post action.
	 *
	 * @param integer  $post_id The post id.
	 * @param \WP_Post $post    The post object.
	 * @param boolean  $update  Whether this is an existing post being updated or not.
	 *
	 * @return void
	 */
	public function on_save_post_process_post_links( int $post_id, \WP_Post $post, bool $update ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// If doing auto save, return.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// If the post is not published, return.
		if ( 'publish' !== $post->post_status ) {
			return;
		}

		// If the option to process links is not set, return.
		if ( ! Settings::is_link_processing_enabled() ) {
			return;
		}

		// Check the post type is one we are checking.
		if ( in_array( $post->post_type, Settings::get_allowed_post_types(), true ) === false ) {
			return;
		}

		$this->process_links_in_content( $post_id );
	}

	/**
	 * Handles the save post action for adding own links.
	 *
	 * @param integer  $post_id The post id.
	 * @param \WP_Post $post    The post object.
	 * @param boolean  $update  Whether this is an existing post being updated or not.
	 *
	 * @return void
	 */
	public function on_save_post_process_own_post( int $post_id, \WP_Post $post, bool $update ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// If doing auto save, return.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Check if we should be adding our own links.
		if ( ! Settings::add_own_links() ) {
			return;
		}

		// Get the allowed post types.
		if ( ! in_array( $post->post_type, Settings::own_link_allowed_post_types(), true ) ) {
			return;
		}

		// If the post is not published, return.
		if ( 'publish' !== $post->post_status ) {
			return;
		}

		try {
			$this->add_own_post_to_wayback_machine( $post_id );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Do nothing! Squiz.PHP.CommentedOutCode.Found
		}
	}

	/**
	 * Adds the permalink of a post to the wayback machine.
	 *
	 * @param integer      $post_id The post id.
	 * @param integer|null $delay   The queue delay in seconds, null for the default of 1 hour.
	 *
	 * @return void
	 *
	 * @throws \Exception If the post id is not valid.
	 */
	public function add_own_post_to_wayback_machine( int $post_id, ?int $delay = null ): void {

		// Get the post.
		$post = get_post( $post_id );

		// If the post is not valid, throw an exception.
		if ( ! $post ) {
			throw new Exception( 'Invalid post id' );
		}

		$is_excluded = in_array( $post_id, Settings::get_auto_archiver_excluded_posts(), true );
		$can_add     = apply_filters( 'iawmlf_own_content_allow_post', ! $is_excluded, $post );

		if ( $can_add ) {
			if ( null === $delay ) {
				Process_Local_Post_Event::add_to_queue_with_delay( $post_id );
			} else {
				Process_Local_Post_Event::add_to_queue_with_delay( $post_id, $delay );
			}
		}
	}

	/**
	 * Process a single post.
	 *
	 * @param integer $post_id The post id.
	 *
	 * @return void
	 */
	public function process_links_in_content( int $post_id ): void {
		// Bail if the post is in the excluded posts list.
		if ( in_array( $post_id, Settings::get_link_fixer_excluded_posts(), true ) ) {
			return;
		}

		// Create an instance of the processor.
		$post_processor = new Post_Processor( $post_id );
		$links          = $post_processor->process();

		// Remove any excluded links.
		$links = Link_Exclusion::get_instance()->filter_excluded( $links, $post_id );

		// Update the link meta.
		$this->update_link_meta( $post_id, $links );
	}

	/**
	 * Update link meta for a post.
	 *
	 * @param integer $post_id The post id.
	 * @param Link[]  $links   The links.
	 *
	 * @return void
	 */
	private function update_link_meta( int $post_id, array $links ): void {
		// Get the link ids.
		$links = array_map(
			function ( Link $link ): int {
				return absint( $link->get_id() );
			},
			$links
		);

		// Update the post meta.
		update_post_meta( $post_id, Settings::LINK_META_KEY, array_filter( $links ) );
	}

	/**
	 * Enqueue the frontend script for rendering the links.
	 *
	 * @return void
	 */
	public function enqueue_frontend_script(): void {

		// If the HTML link output should not be rendered, do not enqueue the script.
		if ( ! Settings::should_render_html_link_output() ) {
			return;
		}

		// Get the post id. On a page that lists posts, this is the first one listed.
		$post_id     = get_the_ID();
		$is_excluded = is_numeric( $post_id ) && in_array( (int) $post_id, Settings::get_link_fixer_excluded_posts(), true );

		// An excluded single post needs no script. A listing page still does, for the other posts' link data.
		if ( $is_excluded && is_singular() ) {
			return;
		}

		// Get the links.
		$links = ! $is_excluded && is_numeric( $post_id ) && get_post_status( $post_id )
			? $this->link_repository->get_links_for_post( $post_id, true )
			: array();

		// Get the scripts assets file.
		$script_assets = IAWMLF_PATH . 'assets/js/build/front_link_checker.asset.php';

		// If the script cant be found, return.
		if ( ! file_exists( $script_assets ) ) {
			return;
		}

		$assets = require $script_assets;

		// Register the script.
		wp_register_script(
			'iawm-link-fixer-front-link-checker',
			IAWMLF_URL . 'assets/js/build/front_link_checker.js',
			$assets['dependencies'],
			$assets['version'],
			true
		);

		// localise the script.
		wp_localize_script(
			'iawm-link-fixer-front-link-checker',
			'iawmlfArchivedLinks',
			array(
				'links'           => wp_json_encode( $links ),
				'linkCheckNonce'  => wp_create_nonce( 'wp_rest' ),
				'linkDelayInDays' => Settings::get_link_check_duration(),
				'fixerOption'     => Settings::get_fixer_option(),
				'restUrl'         => rest_url( Link_Check_Rest::NAMESPACE . Link_Check_Rest::ROUTE ),
			)
		);

		// Enqueue the script.
		wp_enqueue_script( 'iawm-link-fixer-front-link-checker' );

		// Enqueue the link icon CSS if set.
		$link_icon_css = Settings::get_link_icon_css();
		if ( '' !== $link_icon_css ) {
			wp_register_style( 'iawmlf-link-icons', false, array(), IAWMLF_VERSION );
			wp_enqueue_style( 'iawmlf-link-icons' );
			wp_add_inline_style( 'iawmlf-link-icons', $link_icon_css );
		}
	}

	/**
	 * Collects the link data of each post rendered on the page, once per post.
	 *
	 * Authors control post content, so the link data must never travel in it.
	 *
	 * @since 1.5.0
	 *
	 * @param string $content The rendered post content.
	 *
	 * @return string
	 */
	public function collect_loop_link_data( string $content ): string {
		// A scan renders content to find links, and needs no link data.
		if ( Content_Scanner::is_rendering() ) {
			return $content;
		}

		// wp_trim_excerpt() runs the_content, then strips the links, so an excerpt needs no link data.
		if ( doing_filter( 'get_the_excerpt' ) ) {
			return $content;
		}

		if ( ! Settings::should_render_html_link_output() ) {
			return $content;
		}

		$post_id = get_the_ID();

		// If the ID is not set, or is in the array, return.
		if ( ! is_numeric( $post_id ) || in_array( $post_id, $this->loop_posts, true ) ) {
			return $content;
		}

		// Bail if the post is in the excluded posts list.
		if ( in_array( (int) $post_id, Settings::get_link_fixer_excluded_posts(), true ) ) {
			return $content;
		}

		// Add the post id to the array.
		$this->loop_posts[] = $post_id;

		// If not a post or a an allowed post type, return.
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, Settings::get_allowed_post_types(), true ) ) {
			return $content;
		}

		foreach ( $this->link_repository->get_links_for_post( $post_id, true )->get_links() as $link ) {
			$this->loop_links[ (int) $link->get_id() ] = $link;
		}

		return $content;
	}

	/**
	 * Hands the collected link data to the front end script.
	 *
	 * @return void
	 */
	public function add_loop_link_data(): void {
		$handle = 'iawm-link-fixer-front-link-checker';

		if ( empty( $this->loop_links ) || ! wp_script_is( $handle, 'enqueued' ) ) {
			return;
		}

		$json = wp_json_encode( array_values( $this->loop_links ), JSON_HEX_TAG | JSON_HEX_AMP );

		wp_add_inline_script( $handle, 'var iawmlfLoopLinks = ' . $json . ';', 'before' );

		$this->loop_links = array();
	}

	/**
	 * Clear all post meta.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public static function clear_all_post_meta(): void {
		global $wpdb;

		$meta_keys = array( Settings::LINK_META_KEY, Settings::OWN_LINK_LAST_PROCESSED );

		foreach ( $meta_keys as $meta_key ) {
			// This finds ALL meta entries, regardless of post type status
			$wpdb->delete(
				$wpdb->postmeta,
				array( 'meta_key' => esc_attr( $meta_key ) ),
				array( '%s' )
			);
		}
	}
}
