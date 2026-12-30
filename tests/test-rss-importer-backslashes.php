<?php
/**
 * Tests that the RSS importer stores backslashes as the feed sent them.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Post_Type;
use Newspack_Lite_Site\RSS_Importer;

/**
 * WordPress takes one level of backslashes off anything handed to its post and
 * meta functions, so a value passed as is comes back changed.
 */
class Test_RSS_Importer_Backslashes extends Lite_Site_TestCase {

	/**
	 * The feed the items come from.
	 */
	const FEED_URL = 'http://93.184.216.34/feed.xml';

	/**
	 * Remove the files the featured image test adds.
	 */
	public function tear_down() {
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Run an import of a feed that holds one item.
	 *
	 * @param string $guid    Item GUID.
	 * @param string $title   Item title.
	 * @param string $content Item content.
	 * @return array|WP_Error The import result.
	 */
	private function import_feed( $guid, $title, $content ) {
		$body  = '<?xml version="1.0"?><rss version="2.0"><channel><title>Test</title><link>http://93.184.216.34/</link><description>Test</description>'
			. '<item><title>' . esc_xml( $title ) . '</title><guid isPermaLink="false">' . esc_xml( $guid ) . '</guid><description>' . esc_xml( $content ) . '</description></item>'
			. '</channel></rss>';
		$serve = static function () use ( $body ) {
			return [
				'headers'  => [ 'content-type' => 'application/rss+xml' ],
				'body'     => $body,
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
			];
		};

		add_filter( 'pre_http_request', $serve );
		$result = RSS_Importer::run_import( self::FEED_URL, self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		remove_filter( 'pre_http_request', $serve );

		return $result;
	}

	/**
	 * Every imported entry.
	 *
	 * @return WP_Post[]
	 */
	private function entries() {
		return get_posts(
			[
				'post_type'   => Post_Type::POST_TYPE,
				'post_status' => 'any',
			]
		);
	}

	/**
	 * An entry's title and content keep their backslashes.
	 */
	public function test_keeps_backslashes_in_title_and_content() {
		$title   = 'Where to find C:\new\reports';
		$content = '<p>Open C:\new\reports, then \\\\server\share.</p>';

		$result = $this->import_feed( 'backslashes-in-text', $title, $content );
		$this->assertSame( 1, $result['imported'], 'The item should be imported.' );

		$entry = $this->entries()[0];
		$this->assertSame( $title, $entry->post_title, 'The title should be stored as the feed sent it.' );
		$this->assertSame( $content, $entry->post_content, 'The content should be stored as the feed sent it.' );
	}

	/**
	 * An item whose GUID has a backslash is recognized on the next import.
	 */
	public function test_guid_with_a_backslash_is_imported_once() {
		$guid = 'newsroom\story\123';

		$first = $this->import_feed( $guid, 'A story', '<p>Text.</p>' );
		$this->assertSame( 1, $first['imported'], 'The first import should add the item.' );

		$second = $this->import_feed( $guid, 'A story', '<p>Text.</p>' );
		$this->assertSame( 0, $second['imported'], 'The second import should add nothing.' );
		$this->assertTrue( $second['up_to_date'], 'The second import should find the first entry.' );
		$this->assertCount( 1, $this->entries() );
	}

	/**
	 * A featured image takes its title from the entry, backslashes included.
	 */
	public function test_keeps_backslashes_in_featured_image_title() {
		$title = 'Where to find C:\new\reports';
		$serve = static function ( $response, $args ) {
			copy( DIR_TESTDATA . '/images/canola.jpg', $args['filename'] );
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [],
				'cookies'  => [],
				'body'     => '',
				'filename' => $args['filename'],
			];
		};
		add_filter( 'pre_http_request', $serve, 10, 2 );

		$item = new Lite_Site_Test_Feed_Item(
			[
				'id'      => 'backslashes-in-image-title',
				'title'   => $title,
				'content' => '<p>Text.</p><img src="http://93.184.216.34/image.jpg">',
			]
		);
		self::invoke_private( RSS_Importer::class, 'import_item', [ $item, self::FEED_URL, self::factory()->user->create( [ 'role' => 'administrator' ] ) ] );
		remove_filter( 'pre_http_request', $serve );

		$image = get_post( get_post_thumbnail_id( $this->entries()[0] ) );
		$this->assertInstanceOf( WP_Post::class, $image, 'The entry should have a featured image.' );
		$this->assertSame( $title, $image->post_title );
	}
}
