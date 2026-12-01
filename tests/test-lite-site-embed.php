<?php
/**
 * Tests for what an embed becomes on a lite page.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * A lite page renders an embed block without reaching the provider, so the
 * block prints its address instead. These cover that address becoming a link
 * a reader can follow, and the cases that are left alone.
 */
class Test_Lite_Site_Embed extends Lite_Site_TestCase {

	/**
	 * Wrap an address in the markup an unresolved embed leaves behind.
	 *
	 * @param string $url The embed address.
	 * @return string The wrapper markup.
	 */
	private function embed_wrapper( string $url ): string {
		return '<div class="wp-block-embed__wrapper">' . "\n" . $url . "\n" . '</div>';
	}

	/**
	 * The address becomes a link to itself.
	 */
	public function test_an_unresolved_embed_becomes_a_link() {
		$url = 'https://www.youtube.com/watch?v=abc123';

		$content = Lite_Site::clean_content( $this->embed_wrapper( $url ) );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'The address should be a link.' );
		$this->assertStringContainsString( '>' . esc_html( $url ) . '</a>', $content, 'The link should read as the address.' );
	}

	/**
	 * The link is treated as any other outbound link on the page.
	 */
	public function test_the_embed_link_is_marked_external() {
		$content = Lite_Site::clean_content( $this->embed_wrapper( 'https://www.youtube.com/watch?v=abc123' ) );

		$this->assertStringContainsString( 'class="lite-site-external"', $content, 'An embed on another site is an external link.' );
	}

	/**
	 * The new tab setting reaches the embed link too.
	 */
	public function test_the_embed_link_follows_the_new_tab_setting() {
		self::set_settings( [ 'external_links_new_tab' => true ] );

		$content = Lite_Site::clean_content( $this->embed_wrapper( 'https://www.youtube.com/watch?v=abc123' ) );

		$this->assertStringContainsString( 'target="_blank"', $content, 'The link should open in a new tab.' );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $content, 'A new tab link needs its rel.' );
	}

	/**
	 * An embed block written as a figure arrives at the same place.
	 */
	public function test_an_embed_in_a_figure_becomes_a_link() {
		$url = 'https://www.youtube.com/watch?v=abc123';

		$content = Lite_Site::clean_content(
			'<figure class="wp-block-embed is-type-video is-provider-youtube">' . $this->embed_wrapper( $url ) . '</figure>'
		);

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'The address should be a link.' );
	}

	/**
	 * A wrapper holding a resolved embed keeps no iframe and gains no link.
	 */
	public function test_a_resolved_embed_is_dropped_rather_than_linked() {
		$content = Lite_Site::clean_content(
			'<div class="wp-block-embed__wrapper"><iframe src="https://www.youtube.com/embed/abc123"></iframe></div>'
		);

		$this->assertStringNotContainsString( '<iframe', $content, 'An iframe should not survive.' );
		$this->assertStringNotContainsString( '<a ', $content, 'A dropped embed should not leave a link behind.' );
	}

	/**
	 * A wrapper holding words as well as an address is left as it is, since
	 * linking part of a sentence would be a guess at what the reader wants.
	 */
	public function test_a_wrapper_with_other_text_is_left_alone() {
		$content = Lite_Site::clean_content(
			'<div class="wp-block-embed__wrapper">Watch it at https://www.youtube.com/watch?v=abc123 today</div>'
		);

		$this->assertStringNotContainsString( '<a ', $content, 'Only a wrapper holding one address is linked.' );
	}

	/**
	 * An address outside an embed wrapper is not linked, so ordinary prose
	 * that names a site keeps reading as prose.
	 */
	public function test_an_address_in_a_paragraph_is_left_alone() {
		$content = Lite_Site::clean_content( '<p>See https://www.youtube.com/watch?v=abc123 for more.</p>' );

		$this->assertStringNotContainsString( '<a ', $content, 'Prose should not gain links.' );
	}

	/**
	 * A double hyphen in the address reaches the link intact.
	 *
	 * A double hyphen is rewritten as an en dash by wptexturize, whose only
	 * exception is punycode. An address read after it would point at a
	 * destination the publisher never wrote, while still reading as the
	 * one they did. Base64url video IDs carry hyphens often enough that
	 * this is ordinary content, not a corner case.
	 */
	public function test_a_double_hyphen_in_the_address_reaches_the_link() {
		$url = 'https://www.youtube.com/watch?v=aB--cDeFgHi';

		$content = Lite_Site::clean_content( $this->embed_wrapper( $url ) );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'The link should point at the address as written.' );
		$this->assertStringContainsString( '>' . esc_html( $url ) . '</a>', $content, 'The link should read as the address as written.' );
		$this->assertStringNotContainsString( '&#8211;', $content, 'Nothing should have been texturized into an en dash.' );
	}

	/**
	 * Three dots in the address reach the link intact, for the same reason.
	 */
	public function test_an_ellipsis_in_the_address_reaches_the_link() {
		$url = 'https://example.test/a...b';

		$content = Lite_Site::clean_content( $this->embed_wrapper( $url ) );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'The link should point at the address as written.' );
	}

	/**
	 * A wrapper a shortcode builds is linked too.
	 *
	 * Shortcodes expand at priority 11, after the pass that reads a rendered
	 * block, so a wrapper that exists only once a shortcode has run is reached
	 * by the second pass rather than the first.
	 */
	public function test_a_wrapper_a_shortcode_builds_becomes_a_link() {
		$url = 'https://www.youtube.com/watch?v=fromShortcode';

		add_shortcode(
			'lite_site_test_embed',
			function () use ( $url ) {
				return $this->embed_wrapper( $url );
			}
		);

		$content = Lite_Site::clean_content( '[lite_site_test_embed]' );

		remove_shortcode( 'lite_site_test_embed' );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'A wrapper a shortcode built should be a link too.' );
	}

	/**
	 * One spelling of WordPress in the address survives.
	 *
	 * The capital_P_dangit callback runs at priority 11 and is a blind string
	 * replacement, so before the address was stashed it rewrote the
	 * destination itself.
	 */
	public function test_a_mis_cased_wordpress_in_the_address_survives() {
		// The W is passed in rather than written into the address. The coding
		// standard ships a fixer that corrects this spelling wherever it appears
		// in source, and a corrected fixture would invert the test.
		$url = sprintf( 'https://example.test/(%sordpress)/x', 'W' );

		$content = Lite_Site::clean_content( $this->embed_wrapper( $url ) );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'The link should point at the address as written.' );
		$this->assertStringNotContainsString( '(WordPress)', $content, 'The address should not have been re-spelled.' );
	}

	/**
	 * A bracketed shortcode tag in the address is not expanded inside the link.
	 */
	public function test_a_shortcode_tag_in_the_address_is_not_expanded() {
		add_shortcode(
			'lite_site_test_tag',
			static function () {
				return 'EXPANDED';
			} 
		);

		$content = Lite_Site::clean_content( $this->embed_wrapper( 'https://example.test/[lite_site_test_tag]/x' ) );

		remove_shortcode( 'lite_site_test_tag' );

		$this->assertStringNotContainsString( 'EXPANDED', $content, 'The shortcode should not run inside the address.' );
		$this->assertStringContainsString( '[lite_site_test_tag]', $content, 'The address should still read as written.' );
	}

	/**
	 * A stashed address never reaches the page as a token.
	 */
	public function test_no_stash_token_reaches_the_page() {
		$content = Lite_Site::clean_content( $this->embed_wrapper( 'https://example.test/ok' ) );

		$this->assertStringNotContainsString( 'NEWSPACKLITEEMBED', $content, 'The stash token should never be shown to a reader.' );
	}

	/**
	 * A sentinel inside a real address does not change where the link goes.
	 *
	 * The stash leaves a token of its own in the content, and the pass that
	 * puts addresses back as text must not run alongside the pass that builds
	 * the link. If it did, it would substitute over a sentinel sitting inside
	 * a finished destination and send the reader somewhere else.
	 */
	public function test_a_sentinel_inside_an_address_keeps_the_destination() {
		$url = 'https://example.test/NEWSPACKLITEEMBEDQ41QNEWSPACKLITEEMBED/tail';

		$content = Lite_Site::clean_content( $this->embed_wrapper( $url ) );

		$this->assertStringContainsString( 'href="' . esc_url( $url ) . '"', $content, 'The destination should be the address as written.' );
	}

	/**
	 * Sentinel text the plugin did not write is left where it is.
	 *
	 * A token this class writes always carries whole bytes, so text that only
	 * looks like one is not decoded and, more to the point, not deleted.
	 */
	public function test_sentinel_text_the_plugin_did_not_write_is_left_alone() {
		foreach ( [ 'NEWSPACKLITEEMBEDQQNEWSPACKLITEEMBED', 'NEWSPACKLITEEMBEDQ4QNEWSPACKLITEEMBED' ] as $text ) {
			$content = Lite_Site::clean_content( '<p>Before ' . $text . ' after</p>' );

			$this->assertStringContainsString( $text, $content, 'Text the plugin did not write should survive.' );
		}
	}

	/**
	 * With the linking pass unhooked, the address is shown rather than a token.
	 */
	public function test_an_address_is_shown_as_text_when_linking_is_unhooked() {
		$url      = 'https://example.test/unhooked';
		$callback = [ Lite_Site::class, 'link_stashed_embed_urls' ];

		remove_filter( 'newspack_lite_site_post_content', $callback, 21 );

		try {
			$content = Lite_Site::clean_content( $this->embed_wrapper( $url ) );
		} finally {
			add_filter( 'newspack_lite_site_post_content', $callback, 21 );
		}

		$this->assertStringNotContainsString( 'NEWSPACKLITEEMBED', $content, 'No token should reach a reader.' );
		$this->assertStringContainsString( $url, $content, 'The address should be shown as text.' );
		$this->assertStringNotContainsString( '<a ', $content, 'With the linking pass gone there is no link to make.' );
	}

	/**
	 * The link text shows where the link goes.
	 *
	 * Escaping drops a character the allowlist omits, which changes the
	 * destination, so the text has to drop it too. A character it merely
	 * encodes does not change the destination, and the address stays readable.
	 */
	public function test_the_link_text_follows_the_destination() {
		$dropped = Lite_Site::clean_content( $this->embed_wrapper( 'https://example.test/a>b' ) );
		$this->assertStringContainsString( '>https://example.test/ab</a>', $dropped, 'A dropped character should go from the text as well.' );

		$encoded = Lite_Site::clean_content( $this->embed_wrapper( 'https://example.test/[tag]/x' ) );
		$this->assertStringContainsString( '>https://example.test/[tag]/x</a>', $encoded, 'An encoded character should stay readable in the text.' );
		$this->assertStringContainsString( 'href="https://example.test/%5Btag%5D/x"', $encoded, 'The destination should carry the encoded form.' );
	}
}
