<?php
/**
 * Tests for the RSS importer's memory of permanently deleted entries.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Post_Type;
use Newspack_Lite_Site\RSS_Importer;

/**
 * Covers what happens to an imported entry an editor deletes for good.
 *
 * Deduplication on its own cannot carry this. It reads the GUIDs off the
 * entries that still exist, and permanent deletion takes the post meta with
 * the post, so the feed item looks new on the next run and comes back
 * published. An editor removing a retracted story reads that as the deletion
 * not having worked.
 */
class Test_RSS_Importer_Deleted_Guids extends Lite_Site_TestCase {

	/**
	 * A safe, routable feed URL. The request never leaves the test: the
	 * pre_http_request filter below answers it.
	 */
	const FEED_URL = 'http://93.184.216.34/feed.xml';

	/**
	 * A second feed, carrying the same item, for checking that the record is
	 * kept per feed.
	 */
	const OTHER_FEED_URL = 'http://93.184.216.34/other-feed.xml';

	/**
	 * The GUID of the single item both stub feeds carry.
	 */
	const ITEM_GUID = 'https://yourgroovydomain.com/?p=4181';

	/**
	 * The author every import in this file runs as.
	 *
	 * @var int
	 */
	private $author_id;

	/**
	 * Give the importer an author who can publish, a feed to read, and a feed
	 * registry, which is what a scheduled or on-demand import always has.
	 */
	public function set_up() {
		parent::set_up();

		$this->author_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		add_filter( 'pre_http_request', [ $this, 'serve_stub_feed' ], 1, 3 );

		// fetch_feed() caches the parsed feed, which would hide the second
		// run's request behind the first run's copy.
		add_filter( 'wp_feed_cache_transient_lifetime', '__return_zero' );

		$this->register_feed( self::FEED_URL );
	}

	/**
	 * Clear the feed registry and the deleted-GUID record between tests.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', [ $this, 'serve_stub_feed' ], 1 );
		remove_filter( 'wp_feed_cache_transient_lifetime', '__return_zero' );
		delete_option( RSS_Importer::FEEDS_OPTION_NAME );
		delete_option( RSS_Importer::DELETED_GUIDS_OPTION_NAME );
		parent::tear_down();
	}

	/**
	 * Answer a feed request with a canned document.
	 *
	 * Short-circuits ahead of the importer's own SSRF guard, so the fetch,
	 * parsing and post creation all run for real and only the network call is
	 * substituted.
	 *
	 * @param false|array|WP_Error $preempt Whatever an earlier filter returned.
	 * @param array                $args    Request arguments.
	 * @param string               $url     The requested URL.
	 * @return false|array The canned response, or $preempt for other URLs.
	 */
	public function serve_stub_feed( $preempt, $args, $url ) {
		if ( ! in_array( $url, [ self::FEED_URL, self::OTHER_FEED_URL ], true ) ) {
			return $preempt;
		}

		$body = '<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
	<channel>
		<title>Partner Wire</title>
		<link>https://yourgroovydomain.com/</link>
		<description>Shared regional coverage.</description>
		<item>
			<title>Transit board meets Thursday</title>
			<link>https://yourgroovydomain.com/transit-board/</link>
			<guid>' . self::ITEM_GUID . '</guid>
			<pubDate>Mon, 23 Nov 2026 14:00:00 +0000</pubDate>
			<description>The board will take public comment on the fare proposal.</description>
		</item>
	</channel>
</rss>';

		return [
			'headers'  => [ 'content-type' => 'application/rss+xml' ],
			'body'     => $body,
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * Add a feed to the registry, as the admin screens would.
	 *
	 * @param string $feed_url The feed URL.
	 * @return string The feed ID.
	 */
	private function register_feed( $feed_url ) {
		$feed_id = RSS_Importer::get_feed_id( $feed_url );
		$feeds   = RSS_Importer::get_feeds();

		$feeds[ $feed_id ] = [
			'feed_url'    => $feed_url,
			'interval'    => 'daily',
			'author_id'   => $this->author_id,
			'status'      => 'active',
			'last_run'    => null,
			'last_result' => null,
		];

		update_option( RSS_Importer::FEEDS_OPTION_NAME, [ 'feeds' => $feeds ] );

		return $feed_id;
	}

	/**
	 * Delete one feed through the action route the admin screens use.
	 *
	 * @param string $feed_id The feed ID.
	 * @return WP_REST_Response|WP_Error The REST response.
	 */
	private function delete_feed_via_rest( $feed_id ) {
		wp_set_current_user( $this->author_id );

		$request = new WP_REST_Request( 'POST', '/newspack-lite-site/v1/rss-feeds/' . $feed_id . '/action' );
		$request->set_body_params(
			[
				'id'     => $feed_id,
				'action' => 'delete',
			]
		);

		return rest_do_request( $request );
	}

	/**
	 * Delete feeds through the bulk route the admin screens use.
	 *
	 * @param string[] $feed_ids Feed IDs.
	 * @return WP_REST_Response|WP_Error The REST response.
	 */
	private function bulk_delete_feeds_via_rest( array $feed_ids ) {
		wp_set_current_user( $this->author_id );

		$request = new WP_REST_Request( 'POST', '/newspack-lite-site/v1/rss-feeds/delete' );
		$request->set_body_params( [ 'ids' => $feed_ids ] );

		return rest_do_request( $request );
	}

	/**
	 * Run one import of a stub feed.
	 *
	 * @param string $feed_url The feed to import, defaulting to the main one.
	 * @return array|WP_Error The importer's result.
	 */
	private function import( $feed_url = self::FEED_URL ) {
		return RSS_Importer::run_import( $feed_url, $this->author_id );
	}

	/**
	 * Every entry the importer has created, whatever its status.
	 *
	 * The statuses are named one by one because `any` leaves out `trash`, and
	 * a trashed entry is exactly what some of these tests are counting.
	 *
	 * @return int[] Entry post IDs.
	 */
	private function entry_ids() {
		return get_posts(
			[
				'post_type'        => Post_Type::POST_TYPE,
				'post_status'      => [ 'publish', 'draft', 'pending', 'future', 'private', 'trash' ],
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => false,
			]
		);
	}

	/**
	 * The GUIDs remembered for one feed.
	 *
	 * @param string $feed_url The feed URL.
	 * @return array<string, true> Map of remembered GUIDs.
	 */
	private function remembered_for( $feed_url ) {
		return self::invoke_private(
			RSS_Importer::class,
			'get_deleted_guids_for_feed',
			[ $feed_url ]
		);
	}

	/**
	 * The importer brings in the stub feed's one item, which is the ground the
	 * rest of this file stands on.
	 */
	public function test_import_creates_the_entry() {
		$result = $this->import();

		$this->assertIsArray( $result, 'The import should not fail: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
		$this->assertSame( 1, $result['imported'], 'The feed has one item to import.' );
		$this->assertCount( 1, $this->entry_ids(), 'That item should become one entry.' );
	}

	/**
	 * An entry deleted for good stays gone on the next import.
	 */
	public function test_permanently_deleted_entry_is_not_reimported() {
		$this->import();

		$entries = $this->entry_ids();
		$this->assertCount( 1, $entries, 'The first import should create the entry.' );

		wp_delete_post( $entries[0], true );
		$this->assertCount( 0, $this->entry_ids(), 'Permanent deletion should leave nothing behind.' );

		$result = $this->import();

		$this->assertCount( 0, $this->entry_ids(), 'The deleted entry should not return.' );
		$this->assertSame( 0, $result['imported'], 'The importer should report nothing imported.' );
	}

	/**
	 * Deleting an entry records its GUID against the feed it came from.
	 */
	public function test_deletion_records_the_guid_against_its_feed() {
		$this->import();

		wp_delete_post( $this->entry_ids()[0], true );

		$this->assertSame(
			[ self::ITEM_GUID => true ],
			$this->remembered_for( self::FEED_URL ),
			'The item GUID should be remembered for this feed.'
		);
	}

	/**
	 * Trashing an entry needs no record: a trashed post keeps its meta, so
	 * deduplication already finds it. This is the behavior the ticket's
	 * workaround relied on, so it is worth holding in place.
	 */
	public function test_trashed_entry_is_not_reimported() {
		$this->import();

		wp_trash_post( $this->entry_ids()[0] );

		$result = $this->import();

		$this->assertCount( 1, $this->entry_ids(), 'The trashed entry should be the only one.' );
		$this->assertSame( 0, $result['imported'], 'A trashed entry should still count as imported.' );
		$this->assertSame(
			[],
			$this->remembered_for( self::FEED_URL ),
			'Trashing should record nothing, since the post and its meta remain.'
		);
	}

	/**
	 * Emptying the trash is a permanent deletion, and the entry stays gone.
	 *
	 * This is the route the ticket describes, and it reaches the deletion hook
	 * from a different direction than deleting an untrashed entry.
	 */
	public function test_entry_deleted_from_the_trash_is_not_reimported() {
		$this->import();

		$entry_id = $this->entry_ids()[0];
		wp_trash_post( $entry_id );
		wp_delete_post( $entry_id, true );

		$this->import();

		$this->assertCount( 0, $this->entry_ids(), 'An entry emptied from the trash should not return.' );
	}

	/**
	 * The record is kept per feed, so another feed carrying the same item is
	 * unaffected.
	 */
	public function test_another_feed_still_imports_the_same_item() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$this->register_feed( self::OTHER_FEED_URL );
		$result = $this->import( self::OTHER_FEED_URL );

		$this->assertSame( 1, $result['imported'], 'A different feed should import the item on its own terms.' );
		$this->assertCount( 1, $this->entry_ids(), 'That import should create an entry.' );
	}

	/**
	 * Removing a feed drops what was remembered for it, so adding the feed
	 * back imports it afresh.
	 */
	public function test_deleting_the_feed_forgets_its_remembered_guids() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$feed_id  = RSS_Importer::get_feed_id( self::FEED_URL );
		$response = $this->delete_feed_via_rest( $feed_id );

		$this->assertNotWPError( $response, 'Deleting the feed should succeed.' );
		$this->assertArrayNotHasKey( $feed_id, RSS_Importer::get_feeds(), 'The feed should be gone.' );
		$this->assertSame(
			[],
			$this->remembered_for( self::FEED_URL ),
			'The feed going should take its record with it.'
		);

		$this->register_feed( self::FEED_URL );
		$result = $this->import();

		$this->assertSame( 1, $result['imported'], 'A feed added back should import from scratch.' );
	}

	/**
	 * The bulk delete route drops the record too, which is the other way the
	 * admin screens remove a feed.
	 */
	public function test_bulk_deleting_a_feed_forgets_its_remembered_guids() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$feed_id  = RSS_Importer::get_feed_id( self::FEED_URL );
		$response = $this->bulk_delete_feeds_via_rest( [ $feed_id ] );

		$this->assertNotWPError( $response, 'The bulk delete should succeed.' );
		$this->assertArrayNotHasKey( $feed_id, RSS_Importer::get_feeds(), 'The feed should be gone.' );
		$this->assertSame(
			[],
			$this->remembered_for( self::FEED_URL ),
			'The feed going should take its record with it.'
		);
	}

	/**
	 * An entry whose feed is no longer configured records nothing, since no
	 * import will read it.
	 */
	public function test_entry_of_an_unconfigured_feed_is_not_remembered() {
		$this->import();
		$entry_id = $this->entry_ids()[0];

		delete_option( RSS_Importer::FEEDS_OPTION_NAME );
		wp_delete_post( $entry_id, true );

		$this->assertSame(
			[],
			$this->remembered_for( self::FEED_URL ),
			'With the feed unconfigured there is nothing to remember against.'
		);
	}

	/**
	 * Deleting a post of another type leaves no record, even when it carries
	 * the importer's meta.
	 */
	public function test_post_of_another_type_is_not_remembered() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_rss_import_guid', self::ITEM_GUID );
		update_post_meta( $post_id, '_rss_import_feed_url', self::FEED_URL );

		wp_delete_post( $post_id, true );

		$this->assertSame(
			[],
			$this->remembered_for( self::FEED_URL ),
			'Only the importer\'s own entries should be remembered.'
		);

		$result = $this->import();

		$this->assertSame( 1, $result['imported'], 'The feed item should still import.' );
	}

	/**
	 * The record is capped, and drops the oldest GUID first.
	 */
	public function test_the_record_is_capped_per_feed() {
		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );
		$known   = [];

		for ( $i = 0; $i < RSS_Importer::MAX_DELETED_GUIDS_PER_FEED; $i++ ) {
			$known[ 'guid-' . $i ] = true;
		}

		update_option( RSS_Importer::DELETED_GUIDS_OPTION_NAME, [ $feed_id => $known ], false );

		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$remembered = $this->remembered_for( self::FEED_URL );

		$this->assertCount(
			RSS_Importer::MAX_DELETED_GUIDS_PER_FEED,
			$remembered,
			'The record should stay at the cap.'
		);
		$this->assertArrayHasKey( self::ITEM_GUID, $remembered, 'The newest GUID should be kept.' );
		$this->assertArrayNotHasKey( 'guid-0', $remembered, 'The oldest GUID should be dropped.' );
	}
}
