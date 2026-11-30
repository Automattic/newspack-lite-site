<?php
/**
 * Tests for the date a lite article shows.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * A lite article is rendered outside the loop, so the date has to come from
 * the post being rendered rather than from whatever the global post is. When
 * it does not, every article shows the date it was viewed (NEWS-3655).
 */
class Test_Lite_Site_Article_Date extends Lite_Site_TestCase {

	/**
	 * Give the site pretty permalinks and a known date format.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'date_format', 'F j, Y' );
	}

	/**
	 * Render the lite single template for a post.
	 *
	 * @param int $post_id The post ID.
	 * @return string The rendered page.
	 */
	private function render_lite_article( $post_id ) {
		$path = get_post_field( 'post_name', $post_id );

		// The template exits on a post it cannot resolve, which would end the
		// test run, so this is checked before rendering rather than after.
		$this->assertNotNull( Lite_Site::resolve_post( $path ), 'The post should resolve before rendering.' );

		set_query_var( 'lite_path', $path );

		ob_start();
		require dirname( __DIR__ ) . '/templates/single.php';

		return (string) ob_get_clean();
	}

	/**
	 * The article shows the date it was published, not the date it is read.
	 */
	public function test_an_article_shows_its_own_publish_date() {
		$post_id = self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_title'    => 'Budget hearing',
				'post_date'     => '2025-04-02 09:00:00',
				'post_date_gmt' => '2025-04-02 09:00:00',
			]
		);

		$html = $this->render_lite_article( $post_id );

		$this->assertStringContainsString( 'April 2, 2025', $html, 'The publish date should show.' );
		$this->assertStringNotContainsString( gmdate( 'F j, Y' ), $html, 'Today\'s date should not show.' );
	}

	/**
	 * Two articles published on different days each keep their own date, which
	 * is what a shared global post would break.
	 */
	public function test_each_article_keeps_its_own_date() {
		$older = self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_date'     => '2025-03-28 09:00:00',
				'post_date_gmt' => '2025-03-28 09:00:00',
			]
		);
		$newer = self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_date'     => '2025-04-10 09:00:00',
				'post_date_gmt' => '2025-04-10 09:00:00',
			]
		);

		$older_html = $this->render_lite_article( $older );
		$newer_html = $this->render_lite_article( $newer );

		$this->assertStringContainsString( 'March 28, 2025', $older_html, 'The older article keeps its date.' );
		$this->assertStringNotContainsString( 'April 10, 2025', $older_html, 'The older article does not borrow the other date.' );
		$this->assertStringContainsString( 'April 10, 2025', $newer_html, 'The newer article keeps its date.' );
	}
}
