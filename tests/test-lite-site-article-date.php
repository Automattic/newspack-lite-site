<?php
/**
 * Tests for the date a lite article shows.
 *
 * @package newspack-lite-site
 */

/**
 * A lite article is rendered outside the loop, so the date has to come from
 * the post being rendered rather than from whatever the global post is. When
 * it does not, every article shows the date it was viewed (NEWS-3655).
 */
class Test_Lite_Site_Article_Date extends Lite_Site_TestCase {

	/**
	 * When the decoy post was published.
	 *
	 * Later than every article in this file, so the decoy stands in for the
	 * newest post, which is the one WordPress leaves in the global on a real
	 * request. An article dated after this would stop mirroring that.
	 */
	private const DECOY_POST_DATE = '2025-06-15 09:00:00';

	/**
	 * The decoy post's date as a page would print it.
	 */
	private const DECOY_DATE = 'June 15, 2025';

	/**
	 * The post that stands in the global while another one is rendered.
	 *
	 * @var int
	 */
	private $decoy_post_id;

	/**
	 * Give the site pretty permalinks, a known date format and a decoy post.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'date_format', 'F j, Y' );

		$this->decoy_post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Another story',
				'post_date'   => self::DECOY_POST_DATE,
			]
		);

		// The two constants are kept in step by hand, and the date format is
		// set just above. If either drifts, the assertion that the decoy's
		// date is absent would stop matching anything and pass for free.
		$this->assertSame(
			self::DECOY_DATE,
			get_the_date( '', $this->decoy_post_id ),
			'The decoy has to render as DECOY_DATE for its absence to be worth asserting.'
		);
	}

	/**
	 * Render the lite single template for a post.
	 *
	 * The global post is pointed at a different post first. Nothing in the
	 * plugin sets that global, so without this the broken version of the
	 * template prints no date at all, and the tests would pass on the absence
	 * of a date rather than on the presence of the right one. On a real
	 * request the global holds the first post of the main query, which is
	 * where the date of an unrelated article came from.
	 *
	 * @param int $post_id The post ID.
	 * @return string The rendered page.
	 */
	private function render_lite_article( $post_id ) {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for what WordPress leaves here on a real request.
		$GLOBALS['post'] = get_post( $this->decoy_post_id );

		set_query_var( 'newspack_lite_site_path', get_post_field( 'post_name', $post_id ) );

		ob_start();
		require dirname( __DIR__ ) . '/templates/single.php';

		return (string) ob_get_clean();
	}

	/**
	 * The article shows the date it was published, not the date of the post
	 * sitting in the global.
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

		// Asserted first so a post that stops resolving reads as a lookup
		// failure rather than as a date failure: the template answers an
		// unresolved path with the not-found page, which carries no date.
		$this->assertStringContainsString( 'Budget hearing', $html, 'The article itself should render.' );
		$this->assertStringContainsString( 'April 2, 2025', $html, 'The publish date should show.' );
		$this->assertStringNotContainsString( self::DECOY_DATE, $html, 'The date of the post in the global should not show.' );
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
		$this->assertStringNotContainsString( 'March 28, 2025', $newer_html, 'The newer article does not carry over the date of the render before it.' );
	}
}
