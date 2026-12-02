<?php
/**
 * Tests for the RSS importer's record of permanently deleted entries.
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
 *
 * The record is read across every feed, because the deduplication it extends
 * has no feed clause: the same item carried by two feeds is one item. The one
 * exception is a GUID derived from an item's title and date, which two items
 * can share, so it only speaks for the feed it came from.
 */
class Test_RSS_Importer_Deleted_Guids extends Lite_Site_TestCase {

	/**
	 * A safe, routable feed URL. The request never leaves the test: the
	 * pre_http_request filter below answers it.
	 */
	const FEED_URL = 'http://93.184.216.34/feed.xml';

	/**
	 * A second feed, which carries the same item as the first.
	 */
	const OTHER_FEED_URL = 'http://93.184.216.34/other-feed.xml';

	/**
	 * The GUID of the item the first two stub feeds share.
	 */
	const ITEM_GUID = 'https://yourgroovydomain.com/?p=4181';

	/**
	 * GUID of a second item, served only when a test asks for it.
	 */
	const SECOND_ITEM_GUID = 'https://yourgroovydomain.com/?p=4182';

	/**
	 * Whether the stub feed lists a second item.
	 *
	 * @var bool
	 */
	private $serve_second_item = false;

	/**
	 * The author every import in this file runs as.
	 *
	 * @var int
	 */
	private $author_id;

	/**
	 * Give the importer an author who can publish, feeds to read, and a feed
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
	 * Clear the feed registry and the deletion record between tests.
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', [ $this, 'serve_stub_feed' ], 1 );
		remove_filter( 'wp_feed_cache_transient_lifetime', '__return_zero' );
		delete_option( RSS_Importer::FEEDS_OPTION_NAME );
		$this->clear_record();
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
		switch ( $url ) {
			case self::FEED_URL:
			case self::OTHER_FEED_URL:
				$items = $this->item_xml( 'Transit board meets Thursday', self::ITEM_GUID, 'https://yourgroovydomain.com/transit-board/' );

				if ( $this->serve_second_item ) {
					$items .= $this->item_xml( 'Fare proposal goes to a vote', self::SECOND_ITEM_GUID, 'https://yourgroovydomain.com/fare-proposal/' );
				}
				break;


			default:
				return $preempt;
		}

		return $this->feed_response( $items );
	}

	/**
	 * Build the XML for one feed item.
	 *
	 * @param string $title Item title.
	 * @param string $guid  Item GUID.
	 * @param string $link  Item link.
	 * @return string The item XML.
	 */
	private function item_xml( $title, $guid, $link ) {
		return '
		<item>
			<title>' . $title . '</title>
			<link>' . $link . '</link>
			<guid>' . $guid . '</guid>
			<pubDate>Mon, 23 Nov 2026 14:00:00 +0000</pubDate>
			<description>The board will take public comment on the fare proposal.</description>
		</item>';
	}

	/**
	 * Wrap item XML in a feed document and a canned HTTP response.
	 *
	 * @param string $items The items' XML.
	 * @return array The response array.
	 */
	private function feed_response( $items ) {
		$body = '<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
	<channel>
		<title>Partner Wire</title>
		<link>https://yourgroovydomain.com/</link>
		<description>Shared regional coverage.</description>' . $items . '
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
	 * Add a feed to the registry through the REST route the admin screens use,
	 * so that the route's own side effects run.
	 *
	 * @param string $feed_url The feed URL.
	 * @return string The feed ID.
	 */
	private function register_feed( $feed_url ) {
		$this->register_feed_response( $feed_url );

		return RSS_Importer::get_feed_id( $feed_url );
	}

	/**
	 * Add a feed through the REST route and return what the route answered,
	 * for the tests that care whether the add succeeded.
	 *
	 * @param string $feed_url The feed URL.
	 * @return WP_REST_Response|WP_Error The REST response.
	 */
	private function register_feed_response( $feed_url ) {
		wp_set_current_user( $this->author_id );

		$request = new WP_REST_Request( 'POST', '/newspack-lite-site/v1/rss-feeds' );
		$request->set_body_params(
			[
				'feed_url'  => $feed_url,
				'interval'  => 'daily',
				'author_id' => $this->author_id,
				'status'    => 'active',
			]
		);

		return rest_do_request( $request );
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
	 * The whole deletion record.
	 *
	 * @return array<string, string> Map of md5( GUID ) to the feed ID that recorded it.
	 */
	private function record() {
		global $wpdb;

		$prefix = RSS_Importer::DELETED_GUID_OPTION_PREFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		$record = [];
		foreach ( $rows as $row ) {
			$record[ substr( $row->option_name, strlen( $prefix ) ) ] = $row->option_value;
		}

		return $record;
	}

	/**
	 * Write one record row directly, for seeding.
	 *
	 * @param string $hash    md5 of a GUID.
	 * @param string $feed_id The feed that recorded it.
	 */
	private function seed_record( $hash, $feed_id ) {
		add_option( RSS_Importer::DELETED_GUID_OPTION_PREFIX . $hash, $feed_id, '', false );
	}

	/**
	 * Seed many records at once, in the order given.
	 *
	 * One `add_option()` per row is too slow at the size of the cap, so the
	 * rows go in directly. `autoload` is written as core writes it for a
	 * non-autoloaded option, though nothing here reads that column: the
	 * importer looks these rows up by exact name. The options cache is
	 * cleared afterwards, so nothing holds a "no such option" entry for a
	 * name that now exists.
	 *
	 * @param string[] $hashes  md5 hashes to record.
	 * @param string   $feed_id The feed to record them against.
	 */
	private function seed_records( array $hashes, $feed_id ) {
		global $wpdb;

		$prefix = RSS_Importer::DELETED_GUID_OPTION_PREFIX;

		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$placeholders = [];
			$values       = [];

			foreach ( $chunk as $hash ) {
				$placeholders[] = '( %s, %s, %s )';
				$values[]       = $prefix . $hash;
				$values[]       = $feed_id;
				$values[]       = 'off';
			}

			$sql = "INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES " . implode( ', ', $placeholders );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->query( $wpdb->prepare( $sql, $values ) );
		}

		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Remove every record row.
	 */
	private function clear_record() {
		global $wpdb;

		// One query rather than a `delete_option()` for each row, because a
		// test that fills the cap would otherwise spend longer being cleaned
		// up than it does running. The cache is flushed instead of being
		// invalidated row by row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( RSS_Importer::DELETED_GUID_OPTION_PREFIX ) . '%'
			)
		);

		wp_cache_flush();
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
			[ md5( self::ITEM_GUID ) => RSS_Importer::get_feed_id( self::FEED_URL ) ],
			$this->record(),
			'The item should be recorded under the feed that carried it.'
		);
	}

	/**
	 * A deletion speaks for every feed, because the same item carried by two
	 * feeds is one item. This is the behavior the ticket is about: a retracted
	 * wire story reaches a publisher through more than one partner.
	 */
	public function test_another_feed_does_not_reimport_a_deleted_item() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$this->register_feed( self::OTHER_FEED_URL );
		$result = $this->import( self::OTHER_FEED_URL );

		$this->assertCount( 0, $this->entry_ids(), 'A second feed should not bring the item back.' );
		$this->assertSame( 0, $result['imported'], 'The importer should report nothing imported.' );
	}

	/**
	 * Trashing an entry needs no record: a trashed post keeps its meta, so
	 * deduplication already finds it.
	 */
	public function test_trashed_entry_is_not_reimported() {
		$this->import();

		wp_trash_post( $this->entry_ids()[0] );

		$result = $this->import();

		$this->assertCount( 1, $this->entry_ids(), 'The trashed entry should be the only one.' );
		$this->assertSame( 0, $result['imported'], 'A trashed entry should still count as imported.' );
		$this->assertSame( [], $this->record(), 'Trashing should record nothing, since the post and its meta remain.' );
	}

	/**
	 * Choosing Delete Permanently on a trashed entry keeps it gone.
	 *
	 * The entries screen sends this as a forced delete. Core's own scheduled
	 * cleanup reaches deletion by another route, covered by the next test.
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
	 * Core's scheduled trash cleanup keeps a purged entry gone.
	 *
	 * This is the route a site reaches without anyone choosing it, once a
	 * trashed entry passes EMPTY_TRASH_DAYS, and it earns its own test because
	 * `wp_scheduled_delete()` passes no force flag. That still ends in a
	 * permanent deletion here: `wp_delete_post()` only diverts back to the
	 * trash for posts and pages, so an entry of this type goes straight to
	 * deletion and fires the hook the record depends on.
	 */
	public function test_entry_purged_by_core_cleanup_is_not_reimported() {
		$this->import();

		$entry_id = $this->entry_ids()[0];
		wp_trash_post( $entry_id );

		// Backdate the trash so core's cleanup treats the entry as due.
		update_post_meta(
			$entry_id,
			'_wp_trash_meta_time',
			time() - ( ( EMPTY_TRASH_DAYS + 1 ) * DAY_IN_SECONDS )
		);

		wp_scheduled_delete();

		$this->assertNull( get_post( $entry_id ), 'Core cleanup should have deleted the trashed entry.' );
		$this->assertCount( 0, $this->entry_ids(), 'Nothing should be left in the trash.' );

		$this->import();

		$this->assertCount( 0, $this->entry_ids(), 'A purged entry should not be imported again.' );
	}

	/**
	 * Removing a feed keeps what it recorded, because other feeds may still be
	 * listing the item and a retracted item is retracted whoever carried it.
	 */
	public function test_removing_a_feed_keeps_what_it_recorded() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$feed_id  = RSS_Importer::get_feed_id( self::FEED_URL );
		$response = $this->delete_feed_via_rest( $feed_id );

		$this->assertNotWPError( $response, 'Deleting the feed should succeed.' );
		$this->assertArrayNotHasKey( $feed_id, RSS_Importer::get_feeds(), 'The feed should be gone.' );
		$this->assertSame(
			[ md5( self::ITEM_GUID ) => $feed_id ],
			$this->record(),
			'The record should outlive the feed.'
		);
	}

	/**
	 * The bulk delete route keeps the record too.
	 */
	public function test_bulk_removing_a_feed_keeps_what_it_recorded() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$feed_id  = RSS_Importer::get_feed_id( self::FEED_URL );
		$response = $this->bulk_delete_feeds_via_rest( [ $feed_id ] );

		$this->assertNotWPError( $response, 'The bulk delete should succeed.' );
		$this->assertArrayNotHasKey( $feed_id, RSS_Importer::get_feeds(), 'The feed should be gone.' );
		$this->assertSame(
			[ md5( self::ITEM_GUID ) => $feed_id ],
			$this->record(),
			'The record should outlive the feed.'
		);
	}

	/**
	 * Removing one feed must not un-suppress an item another live feed still
	 * carries.
	 *
	 * The feed recorded against a deletion is whichever feed's import created
	 * the entry. Every other feed carrying the same item was deduplicated away
	 * and appears nowhere, so dropping a feed's record on removal would hand
	 * those feeds the item back.
	 */
	public function test_removing_one_feed_keeps_an_item_suppressed_on_another() {
		$this->register_feed( self::OTHER_FEED_URL );

		// The first feed's import creates the entry; the second feed is
		// deduplicated against it and so records nothing of its own.
		$this->import();
		$this->assertSame( 0, $this->import( self::OTHER_FEED_URL )['imported'], 'The second feed should dedupe against the entry.' );

		wp_delete_post( $this->entry_ids()[0], true );
		$this->assertSame( 0, $this->import( self::OTHER_FEED_URL )['imported'], 'Both feeds should skip it while it is recorded.' );

		// The publisher drops the partnership that delivered it.
		$this->delete_feed_via_rest( RSS_Importer::get_feed_id( self::FEED_URL ) );

		$result = $this->import( self::OTHER_FEED_URL );

		$this->assertSame( 0, $result['imported'], 'The item must not come back through the feed that is still configured.' );
		$this->assertCount( 0, $this->entry_ids(), 'The retracted item should still be gone.' );
	}

	/**
	 * Adding a feed clears what an earlier copy of the same URL recorded,
	 * which is the one way back for an item deleted by mistake. It works
	 * however the earlier copy left, including the documented cleanup that
	 * deletes the feeds option by hand.
	 */
	public function test_adding_a_feed_clears_what_an_earlier_copy_recorded() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );
		$this->assertNotSame( [], $this->record(), 'The deletion should be recorded first.' );

		// Remove the feed the way the documented cleanup does, which leaves
		// the record behind.
		delete_option( RSS_Importer::FEEDS_OPTION_NAME );
		$this->assertArrayHasKey( md5( self::ITEM_GUID ), $this->record(), 'The record should have outlived the feed.' );

		$response = $this->register_feed_response( self::FEED_URL );

		$this->assertNotWPError( $response, 'Adding the feed should succeed.' );
		$this->assertArrayHasKey( $feed_id, RSS_Importer::get_feeds(), 'The feed should be listed again.' );
		$this->assertSame( [], $this->record(), 'Adding the feed back should clear what the earlier copy recorded.' );
		$this->assertSame( 1, $this->import()['imported'], 'The item should import again.' );
	}

	/**
	 * A failed add leaves the record alone. Its entries suppress items for
	 * every feed, so dropping them when no feed was added would let live feeds
	 * re-import retracted items after a request the admin was told failed.
	 */
	public function test_a_failed_add_keeps_the_record() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$before = $this->record();
		$this->assertNotSame( [], $before, 'The deletion should be recorded first.' );

		delete_option( RSS_Importer::FEEDS_OPTION_NAME );

		// Make scheduling fail, which is the route's own 500 path.
		add_filter( 'pre_schedule_event', '__return_false' );
		$response = $this->register_feed_response( self::FEED_URL );
		remove_filter( 'pre_schedule_event', '__return_false' );

		$this->assertTrue( is_wp_error( $response ) || $response->is_error(), 'The add should have failed.' );
		$this->assertSame( [], RSS_Importer::get_feeds(), 'No feed should have been added.' );
		$this->assertSame( $before, $this->record(), 'The record should be untouched.' );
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

		$this->assertSame( [], $this->record(), 'Only the importer\'s own entries should be recorded.' );
		$this->assertSame( 1, $this->import()['imported'], 'The feed item should still import.' );
	}

	/**
	 * A deleted item is matched wherever it falls in the feed, not only in the
	 * first batch the importer checks for duplicates.
	 */
	public function test_a_deleted_item_is_matched_beyond_the_first_batch() {
		$batch_size = RSS_Importer::GUID_BATCH_SIZE;
		$target     = 'https://yourgroovydomain.com/?p=' . ( $batch_size + 5 );

		// A feed long enough that the target item sits in the second batch.
		$items = '';
		for ( $i = 0; $i <= $batch_size + 4; $i++ ) {
			$guid   = 'https://yourgroovydomain.com/?p=' . $i;
			$items .= $this->item_xml( 'Item ' . $i, $guid, 'https://yourgroovydomain.com/item-' . $i . '/' );
		}
		$items .= $this->item_xml( 'Target', $target, 'https://yourgroovydomain.com/target/' );

		$long_feed = 'http://93.184.216.34/long-feed.xml';
		$response  = $this->feed_response( $items );

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $long_feed, $response ) {
				return $long_feed === $url ? $response : $preempt;
			},
			1,
			3
		);

		$this->register_feed( $long_feed );
		$this->import( $long_feed );

		$entries = get_posts(
			[
				'post_type'        => Post_Type::POST_TYPE,
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'meta_key'         => '_rss_import_guid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'       => $target, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'           => 'ids',
				'suppress_filters' => false,
			]
		);

		$this->assertCount( 1, $entries, 'The target item should have imported.' );
		$this->assertGreaterThan( $batch_size, count( $this->entry_ids() ), 'The feed should span more than one batch.' );

		wp_delete_post( $entries[0], true );

		$before = count( $this->entry_ids() );
		$this->import( $long_feed );

		$this->assertSame( $before, count( $this->entry_ids() ), 'The deleted item should not come back from a later batch.' );
	}

	/**
	 * Deleting an item that is already recorded moves it to the end of the
	 * record, so the cap forgets older deletions first.
	 */
	public function test_redeleting_an_item_moves_it_to_the_end() {
		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );

		// The item is already recorded, with a later deletion behind it.
		$this->seed_record( md5( self::ITEM_GUID ), $feed_id );
		$this->seed_record( md5( 'a later deletion' ), $feed_id );

		// An entry for the same item, created directly, since an import would
		// skip it while it is recorded.
		$entry_id = self::factory()->post->create( [ 'post_type' => Post_Type::POST_TYPE ] );
		update_post_meta( $entry_id, '_rss_import_guid', self::ITEM_GUID );
		update_post_meta( $entry_id, '_rss_import_feed_url', self::FEED_URL );

		wp_delete_post( $entry_id, true );

		$this->assertSame(
			[ md5( 'a later deletion' ), md5( self::ITEM_GUID ) ],
			array_keys( $this->record() ),
			'Deleting it again should move it behind the later deletion.'
		);
	}

	/**
	 * The record is capped, and forgets the oldest deletion first.
	 */
	public function test_the_record_is_capped() {
		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );

		$hashes = [];
		for ( $i = 0; $i < RSS_Importer::MAX_DELETED_GUIDS; $i++ ) {
			$hashes[] = md5( 'filler-' . $i );
		}
		$this->seed_records( $hashes, $feed_id );

		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$record = $this->record();

		$this->assertCount( RSS_Importer::MAX_DELETED_GUIDS, $record, 'The record should stay at the cap.' );
		$this->assertArrayHasKey( md5( self::ITEM_GUID ), $record, 'The newest deletion should be kept.' );
		$this->assertArrayNotHasKey( md5( 'filler-0' ), $record, 'The oldest deletion should be forgotten.' );
	}

	/**
	 * A numeric-string GUID survives the record.
	 *
	 * Keys are the GUID's md5, which is 32 characters and so too long to be
	 * read as an integer, meaning PHP cannot renumber it on the cap's slice.
	 * This holds that property: a GUID of digits would be the one to break it
	 * if the record ever stored GUIDs as given.
	 */
	public function test_a_numeric_guid_is_matched_after_deletion() {
		$numeric_feed = 'http://93.184.216.34/numeric-feed.xml';
		$response     = $this->feed_response( $this->item_xml( 'Numbered', '1234567890', 'https://yourgroovydomain.com/numbered/' ) );

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $numeric_feed, $response ) {
				return $numeric_feed === $url ? $response : $preempt;
			},
			1,
			3
		);

		$this->register_feed( $numeric_feed );
		$this->import( $numeric_feed );

		$entries = $this->entry_ids();
		$this->assertCount( 1, $entries, 'The numeric-GUID item should import.' );

		wp_delete_post( $entries[0], true );

		$this->assertSame( 0, $this->import( $numeric_feed )['imported'], 'It should not come back.' );
	}

	/**
	 * The record is not autoloaded, since only an import and a feed change
	 * read it.
	 */
	public function test_the_record_is_not_autoloaded() {
		global $wpdb;

		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		// Read straight from the table: WordPress exposes no API for an
		// option's autoload flag, and caching it would defeat the assertion.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$autoload = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
				RSS_Importer::DELETED_GUID_OPTION_PREFIX . md5( self::ITEM_GUID )
			)
		);

		$this->assertNotEmpty( $autoload, 'The row should exist after a deletion.' );
		$this->assertNotContains( $autoload, [ 'yes', 'on' ], 'The record should not be autoloaded.' );
	}

	/**
	 * Clearing the record removes its rows rather than leaving them empty,
	 * since the plugin has no uninstall step.
	 */
	public function test_a_cleared_record_leaves_no_rows() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		// Removing the feed and adding it back is what clears the record.
		$this->delete_feed_via_rest( RSS_Importer::get_feed_id( self::FEED_URL ) );
		$this->register_feed( self::FEED_URL );

		$this->assertSame( [], $this->record(), 'The record should be empty.' );
		$this->assertFalse(
			get_option( RSS_Importer::DELETED_GUID_OPTION_PREFIX . md5( self::ITEM_GUID ), false ),
			'Clearing should leave no row behind.'
		);
	}

	/**
	 * A zero post id records nothing, rather than falling back to whatever
	 * post is in the loop.
	 */
	public function test_the_hook_ignores_an_empty_post_id() {
		$this->import();

		// What get_post() would fall back to on a Lite Site entry page.
		$GLOBALS['post'] = get_post( $this->entry_ids()[0] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for a request rendering an entry.

		RSS_Importer::remember_deleted_entry( 0 );

		$this->assertSame( [], $this->record(), 'A zero id should record nothing.' );
	}

	/**
	 * A row whose value is not a feed ID is ignored rather than trusted.
	 *
	 * With a row per deletion there is nothing to corrupt collectively: a row
	 * the importer did not write is skipped on read, so a hand-edited or
	 * half-written row costs that one suppression and nothing else.
	 */
	public function test_a_row_with_a_junk_value_is_ignored() {
		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );

		// Names this feed's item, so it would suppress it if it were trusted.
		$this->seed_record( md5( self::ITEM_GUID ), 'not-a-feed-id' );

		$result = $this->import();

		$this->assertSame( 1, $result['imported'], 'A value that is not a feed ID should not suppress the item.' );

		wp_delete_post( $this->entry_ids()[0], true );

		$this->assertSame(
			[ md5( self::ITEM_GUID ) => $feed_id ],
			$this->record(),
			'Deleting the entry should write a sound value over it.'
		);
	}

	/**
	 * A run that brought nothing in because its items were deleted here says
	 * so, rather than reporting itself as up to date.
	 *
	 * The feeds screen renders "Up to date" from `up_to_date` with nothing
	 * imported, which is the state hardest to tell apart from a feed with
	 * nothing new, and re-running the import cannot change it.
	 */
	public function test_an_import_reports_items_skipped_as_deleted() {
		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		$result = $this->import();

		$this->assertSame( 0, $result['imported'], 'Nothing should have been imported.' );
		$this->assertSame( 1, $result['previously_deleted'], 'The skipped item should be counted.' );
		$this->assertFalse( $result['up_to_date'], 'A run that skipped a deleted item is not up to date.' );
	}

	/**
	 * A feed with one live entry and one deleted item is up to date.
	 *
	 * The admin message is built from this result, so the two facts have to
	 * stay independent here: a run that still found an entry is up to date,
	 * whatever else it skipped. A renderer that reads only the skipped count
	 * takes "Up to date" away from the feed for good.
	 */
	public function test_a_feed_with_a_live_entry_and_a_deleted_item_is_up_to_date() {
		$this->serve_second_item = true;

		$this->import();
		$this->assertCount( 2, $this->entry_ids(), 'Both items should import.' );

		foreach ( $this->entry_ids() as $entry_id ) {
			if ( self::SECOND_ITEM_GUID === get_post_meta( $entry_id, '_rss_import_guid', true ) ) {
				wp_delete_post( $entry_id, true );
			}
		}

		$this->assertCount( 1, $this->entry_ids(), 'One entry should be left.' );

		$result = $this->import();

		$this->assertSame( 0, $result['imported'], 'Nothing new to import.' );
		$this->assertSame( 0, $result['failed'], 'Nothing should fail.' );
		$this->assertSame( 1, $result['previously_deleted'], 'The deleted item should be counted.' );
		$this->assertTrue( $result['up_to_date'], 'The surviving entry should make the feed up to date.' );
	}

	/**
	 * An item skipped because its entry is still here is still reported as up
	 * to date, which is the ordinary case and must not change.
	 */
	public function test_an_existing_entry_still_reads_as_up_to_date() {
		$this->import();

		$result = $this->import();

		$this->assertSame( 0, $result['imported'], 'Nothing new to import.' );
		$this->assertSame( 0, $result['previously_deleted'], 'Nothing was skipped as deleted.' );
		$this->assertTrue( $result['up_to_date'], 'An existing entry means the feed is up to date.' );
	}

	/**
	 * An entry that is still here decides the message, even with a record.
	 *
	 * Both can describe one GUID at the same time. The import lock is held per
	 * feed, so two feeds carrying the same item can import at once and each
	 * miss the other's insert, leaving two entries on one GUID; deleting one
	 * records the GUID while the other entry stays. A run that finds an entry
	 * should say it is up to date.
	 */
	public function test_an_existing_entry_decides_the_message() {
		$this->import();

		$this->assertCount( 1, $this->entry_ids(), 'The first import should create the entry.' );

		// Record the GUID while its entry is still here.
		$this->seed_record( md5( self::ITEM_GUID ), RSS_Importer::get_feed_id( self::FEED_URL ) );

		$result = $this->import();

		$this->assertSame( 0, $result['previously_deleted'], 'The entry is here, so nothing was skipped as deleted.' );
		$this->assertTrue( $result['up_to_date'], 'A run that found the entry should read as up to date.' );
		$this->assertCount( 1, $this->entry_ids(), 'The entry should still be the only one.' );
	}

	/**
	 * The skipped count reaches the admin screen, which is the whole point of
	 * counting it: `last_result` is stored on the feed and passed through the
	 * REST response unfiltered, so nothing in between can drop the key.
	 */
	public function test_the_skipped_count_reaches_the_rest_response() {
		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );

		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		wp_set_current_user( $this->author_id );
		$request = new WP_REST_Request( 'POST', '/newspack-lite-site/v1/rss-feeds/' . $feed_id . '/action' );
		$request->set_body_params(
			[
				'id'     => $feed_id,
				'action' => 'import',
			]
		);

		$data = rest_do_request( $request )->get_data();
		$row  = null;

		foreach ( $data as $feed ) {
			if ( $feed_id === $feed['id'] ) {
				$row = $feed;
			}
		}

		$this->assertNotNull( $row, 'The feed should be in the response.' );
		$this->assertArrayNotHasKey( 'error', $row['last_result'], 'The import should not have errored.' );
		$this->assertSame( 1, $row['last_result']['previously_deleted'], 'The skipped count should reach the client.' );
		$this->assertFalse( $row['last_result']['up_to_date'], 'The run should not report itself as up to date.' );
	}

	/**
	 * Recording one deletion leaves every other deletion's storage untouched.
	 *
	 * This is what makes a bulk delete safe. The entries screen sends those
	 * deletions as concurrent requests, and the earlier shape of this record
	 * held them all in one option that each request read and rewrote whole, so
	 * the last write won and the rest were lost. A row each cannot contend.
	 * Asserted on the row identity, because a shared structure would have been
	 * rewritten here and a separate row is not.
	 */
	public function test_recording_a_deletion_does_not_touch_other_rows() {
		global $wpdb;

		$feed_id = RSS_Importer::get_feed_id( self::FEED_URL );
		$other   = md5( 'a deletion from another request' );

		$this->seed_record( $other, $feed_id );

		$name = RSS_Importer::DELETED_GUID_OPTION_PREFIX . $other;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$before = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		$this->import();
		wp_delete_post( $this->entry_ids()[0], true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$after = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		$this->assertNotEmpty( $before, 'The other deletion should have been seeded.' );
		$this->assertSame( $before, $after, 'Recording a deletion should not rewrite another one.' );
		$this->assertArrayHasKey( $other, $this->record(), 'The other deletion should survive.' );
		$this->assertArrayHasKey( md5( self::ITEM_GUID ), $this->record(), 'And the new one should be recorded.' );
	}
}
