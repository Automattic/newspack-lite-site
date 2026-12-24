<?php
/**
 * Lite Site functionality.
 *
 * @package newspack-lite-site
 */

namespace Newspack_Lite_Site;

defined( 'ABSPATH' ) || exit;

/**
 * Lite Site class.
 */
class Lite_Site {

	/**
	 * How many pages below a moved or deleted page, nearest first and of any
	 * status, have their caches cleared by that change. It bounds the work
	 * one save or delete takes on; pages past it keep serving from their
	 * caches until those expire.
	 */
	const MAX_DESCENDANTS_CLEARED = 100;

	/**
	 * The longest srcset, in characters, this page will carry.
	 *
	 * @var int
	 */
	const SRCSET_MAX_LENGTH = 2048;

	/**
	 * ASCII whitespace, as the HTML srcset grammar defines it.
	 *
	 * @var string
	 */
	const SRCSET_WHITESPACE = " \t\n\r\f";

	/**
	 * Image source attributes in the order a reader should get them, each
	 * paired with the srcset belonging to the same image.
	 *
	 * @var array
	 */
	const IMAGE_SOURCE_PAIRS = [
		[ 'data-src', 'data-srcset' ],
		[ 'data-lazy-src', 'data-lazy-srcset' ],
		[ 'data-original', '' ],
		[ 'src', 'srcset' ],
	];

	/**
	 * Every attribute of an <img> this class reads.
	 *
	 * @var array
	 */
	const IMAGE_ATTRIBUTES = [
		'src',
		'srcset',
		'data-src',
		'data-srcset',
		'data-lazy-src',
		'data-lazy-srcset',
		'data-original',
		'alt',
	];

	/**
	 * Classes this plugin emits and the lite page's own script acts on.
	 *
	 * They are stripped from incoming content before any pass adds them, so a
	 * class in a post or an imported feed item cannot stand in for one of
	 * ours. A class is not provenance, and kses allows every piece of markup a
	 * placeholder is made of.
	 *
	 * @var string[]
	 */
	const RESERVED_CLASSES = [
		'lite-image-placeholder',
		'lite-image-label',
		'lite-image-caption',
		'lite-image-load-btn',
		'lite-table-scroll',
		'lite-site-external',
	];

	/**
	 * The wrapper an unresolved embed leaves, holding nothing but one address.
	 */
	private const EMBED_WRAPPER_PATTERN = '#(<div\\b[^>]*class="[^"]*\\bwp-block-embed__wrapper\\b[^"]*"[^>]*>)(\\s*)(https?://[^\\s<"]+)(\\s*)(</div>)#i';

	/**
	 * Opening sentinel of a stashed address. Q is not a hexadecimal digit, so
	 * it cannot be confused with the body, and no callback in the content
	 * chain rewrites a run of letters and digits.
	 */
	private const EMBED_TOKEN_OPEN = 'NEWSPACKLITEEMBEDQ';

	/**
	 * Closing sentinel of a stashed address.
	 */
	private const EMBED_TOKEN_CLOSE = 'QNEWSPACKLITEEMBED';

	/**
	 * Matches a stashed address and captures its body.
	 *
	 * Built from the sentinels above rather than spelling them a second time,
	 * so the pattern cannot drift from what stash_embed_urls() writes. The
	 * body is whole bytes only: a token this class wrote always matches, and
	 * sentinel text it did not write never does, so such text is left alone
	 * instead of being decoded or dropped.
	 */
	private const EMBED_TOKEN_PATTERN = '/' . self::EMBED_TOKEN_OPEN . '((?:[0-9a-f]{2})+)' . self::EMBED_TOKEN_CLOSE . '/';

	/**
	 * In-memory cache for the plugin settings option.
	 *
	 * @var array|null
	 */
	private static $settings = null;

	/**
	 * The block theme's global styles, read once per request because core rebuilds them on every call.
	 *
	 * @var array|null
	 */
	private static $theme_styles = null;

	/**
	 * Lite paths that posts being updated in this request were published at
	 * before the update, keyed by post ID.
	 *
	 * @var array<int, string[]>
	 */
	private static $lite_paths_before_update = [];

	/**
	 * Initialize the lite site functionality.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_rewrite_rules' ] );
		add_filter( 'query_vars', [ __CLASS__, 'register_query_vars' ] );
		add_action( 'template_redirect', [ __CLASS__, 'handle_lite_site_templates' ] );
		add_filter( 'offline_template', [ __CLASS__, 'get_offline_template' ] );
		add_filter( 'wp_offline_error_precache_entry', [ __CLASS__, 'vary_offline_precache_entry' ] );
		add_action( 'pre_post_update', [ __CLASS__, 'remember_lite_path' ] );
		// Not save_post: a block-editor save stores the post's terms after
		// save_post fires, and a %category% permalink depends on them.
		add_action( 'wp_after_insert_post', [ __CLASS__, 'invalidate_post_caches' ], 10, 4 );
		// Not delete_post: by then the pages below the post have moved up,
		// and its terms, which a %category% permalink depends on, are gone.
		add_action( 'before_delete_post', [ __CLASS__, 'invalidate_deleted_post_caches' ] );

		/** Add content filters to mimic 'the_content'. See 'wp-includes/default-filters.php' for reference. */
		add_filter( 'newspack_lite_site_post_content', 'capital_P_dangit', 11 );
		add_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'do_blocks' ], 9 );
		// An unresolved embed's address is taken out of the chain's way at 9,
		// registered after do_blocks so it reads rendered blocks, and again at
		// 12 for a wrapper do_shortcode built at 11. It comes back as a link at
		// 21, after the last callback below, so nothing between the two can
		// rewrite the destination or the text the reader sees.
		add_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'stash_embed_urls' ], 9 );
		add_filter( 'newspack_lite_site_post_content', 'wptexturize' );
		add_filter( 'newspack_lite_site_post_content', 'convert_smilies', 20 );
		add_filter( 'newspack_lite_site_post_content', 'wpautop' );
		add_filter( 'newspack_lite_site_post_content', 'shortcode_unautop' );
		add_filter( 'newspack_lite_site_post_content', 'prepend_attachment' );
		add_filter( 'newspack_lite_site_post_content', 'wp_filter_content_tags' );
		add_filter( 'newspack_lite_site_post_content', 'wp_replace_insecure_home_url' );
		add_filter( 'newspack_lite_site_post_content', 'do_shortcode', 11 );
		add_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'stash_embed_urls' ], 12 );
		add_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'link_stashed_embed_urls' ], 21 );
	}

	/**
	 * Return the plugin settings, reading the option once per request.
	 *
	 * @return array Plugin settings.
	 */
	private static function get_settings(): array {
		if ( null === self::$settings ) {
			self::$settings = get_option( Lite_Site_Settings::OPTION_NAME, [] );
		}
		return self::$settings;
	}

	/**
	 * Use the lite site offline template while Lite Site is on.
	 *
	 * @param string $template The offline template found so far, which is kept while Lite Site is off.
	 * @return string Absolute path to the offline template file.
	 */
	public static function get_offline_template( $template = '' ) {
		if ( ! self::is_enabled() ) {
			return $template;
		}
		return NEWSPACK_LITE_SITE_PLUGIN_DIR . 'templates/offline.php';
	}

	/**
	 * Vary the PWA plugin's precached offline page by whether Lite Site is on
	 * and by its offline template, so readers' devices fetch it again when
	 * either changes.
	 *
	 * @param array|false $entry The precache entry, with `url` and `revision`, or false when nothing is precached.
	 * @return array|false
	 */
	public static function vary_offline_precache_entry( $entry ) {
		if ( ! is_array( $entry ) ) {
			return $entry;
		}

		$revision = ';newspack-lite-site=' . ( self::is_enabled() ? 'on' : 'off' );
		if ( self::is_enabled() ) {
			$template  = NEWSPACK_LITE_SITE_PLUGIN_DIR . 'templates/offline.php';
			$revision .= ',' . md5_file( $template );
		}
		$entry['revision'] = ( $entry['revision'] ?? '' ) . $revision;

		return $entry;
	}

	/**
	 * Check if the lite site feature is enabled.
	 *
	 * @return bool True if enabled, false otherwise.
	 */
	public static function is_enabled() {
		$settings = self::get_settings();
		return ! empty( $settings['enabled'] );
	}

	/**
	 * Check whether Lite Site is on or has been turned on before.
	 *
	 * Its addresses exist only then: once it has been on, links shared while
	 * it was on keep reaching the full site after it is turned off.
	 *
	 * @return bool
	 */
	public static function has_been_enabled(): bool {
		return self::is_enabled() || (bool) get_option( Lite_Site_Settings::WAS_ENABLED_OPTION_NAME );
	}

	/**
	 * Record that Lite Site has been turned on.
	 */
	public static function remember_enabled() {
		if ( ! get_option( Lite_Site_Settings::WAS_ENABLED_OPTION_NAME ) ) {
			update_option( Lite_Site_Settings::WAS_ENABLED_OPTION_NAME, true, true );
		}
	}

	/**
	 * Check if the current request is for the lite site.
	 *
	 * @return bool True if it's a lite site request, false otherwise.
	 */
	public static function is_lite_site_request() {
		$is_lite = get_query_var( 'is_lite' );
		return ! empty( $is_lite );
	}

	/**
	 * Get the URL base (slug used for lite pages).
	 *
	 * @return string The URL base slug.
	 */
	public static function get_url_base() {
		$settings = self::get_settings();
		return ! empty( $settings['url_base'] ) ? $settings['url_base'] : 'lite';
	}

	/**
	 * Get the number of posts to display per page in the archive.
	 *
	 * Falls back to the WordPress Reading setting (Blog pages show at most) if not explicitly configured.
	 *
	 * @return int Posts per page.
	 */
	public static function get_posts_per_page() {
		$settings = self::get_settings();
		return ! empty( $settings['posts_per_page'] )
			? intval( $settings['posts_per_page'] )
			: (int) get_option( 'posts_per_page', 10 );
	}

	/**
	 * Get the selected categories, optionally expanded to include all descendants.
	 *
	 * Returns an empty array when no categories are selected (meaning all categories).
	 * When include_subcategories is true (the default), child categories of each
	 * selected term are appended automatically.
	 *
	 * @return int[] Category IDs, or empty array for all categories.
	 */
	public static function get_categories() {
		$settings = self::get_settings();
		if ( empty( $settings['categories'] ) ) {
			return [];
		}

		$selected = array_map( 'intval', (array) $settings['categories'] );

		$include_subcategories = $settings['include_subcategories'] ?? true;
		if ( ! $include_subcategories ) {
			return $selected;
		}

		$all_ids = $selected;
		foreach ( $selected as $term_id ) {
			$children = get_term_children( $term_id, 'category' );
			if ( ! is_wp_error( $children ) ) {
				$all_ids = array_merge( $all_ids, array_map( 'intval', $children ) );
			}
		}

		return array_unique( $all_ids );
	}

	/**
	 * Get the selected tags for inclusion filtering.
	 *
	 * @return int[] Tag IDs, or empty array for no tag filter.
	 */
	public static function get_tags() {
		$settings = self::get_settings();
		return ! empty( $settings['tags'] ) ? array_map( 'intval', $settings['tags'] ) : [];
	}

	/**
	 * Get the categories excluded from the lite site.
	 *
	 * @return int[] Category IDs to exclude, or empty array for none.
	 */
	public static function get_excluded_categories() {
		$settings = self::get_settings();
		return ! empty( $settings['excluded_categories'] ) ? array_map( 'intval', $settings['excluded_categories'] ) : [];
	}

	/**
	 * Get the tags excluded from the lite site.
	 *
	 * @return int[] Tag IDs to exclude, or empty array for none.
	 */
	public static function get_excluded_tags() {
		$settings = self::get_settings();
		return ! empty( $settings['excluded_tags'] ) ? array_map( 'intval', $settings['excluded_tags'] ) : [];
	}
	/**
	 * Get the query arguments every lite listing query shares.
	 *
	 * Paging and ordering are left to the caller, so the sticky query and the
	 * query for the rest of the listing filter on exactly the same rules.
	 *
	 * `suppress_filters` is set because `get_posts()` turns the `posts_*`
	 * filters off by default and `WP_Query` leaves them on. Without it, a post
	 * another plugin filters out of the listing comes back when it is sticky.
	 *
	 * @return array Query arguments, without paging.
	 */
	private static function get_archive_query_args(): array {
		$args = [
			'post_type'           => [ 'post', Post_Type::POST_TYPE ],
			'post_status'         => 'publish',
			'has_password'        => false,
			'ignore_sticky_posts' => true,
			'suppress_filters'    => false,
		];

		$categories = self::get_categories();
		if ( ! empty( $categories ) ) {
			$args['category__in'] = $categories;
		}
		$tags = self::get_tags();
		if ( ! empty( $tags ) ) {
			$args['tag__in'] = $tags;
		}
		$excluded_categories = self::get_excluded_categories();
		if ( ! empty( $excluded_categories ) ) {
			$args['category__not_in'] = $excluded_categories;
		}
		$excluded_tags = self::get_excluded_tags();
		if ( ! empty( $excluded_tags ) ) {
			$args['tag__not_in'] = $excluded_tags;
		}

		return $args;
	}

	/**
	 * Get the sticky posts that belong in the lite listing, newest first.
	 *
	 * The site's sticky posts are filtered on the listing's own rules, so a
	 * sticky post in an excluded category is not sticky here: it is absent,
	 * the same as any other excluded post.
	 *
	 * @return int[] Sticky post IDs, newest first.
	 */
	private static function get_archive_sticky_ids(): array {
		$sticky = array_filter( array_map( 'intval', (array) get_option( 'sticky_posts', [] ) ) );

		if ( empty( $sticky ) ) {
			return [];
		}

		return array_map(
			'intval',
			get_posts(
				array_merge(
					self::get_archive_query_args(),
					[
						'post__in'       => $sticky,
						'posts_per_page' => count( $sticky ),
						'orderby'        => 'date',
						'order'          => 'DESC',
						'fields'         => 'ids',
					]
				)
			)
		);
	}

	/**
	 * Get one page of the lite listing, sticky posts first.
	 *
	 * WP_Query's own sticky handling is built for a site's main query: it
	 * pulls the sticky posts in ahead of the posts it was asked for, outside
	 * the category and tag filters and outside the page window. On a lite
	 * listing that shows a post the publisher excluded, and shows a sticky
	 * post twice on the same page, so the order is built here instead.
	 *
	 * The sticky posts hold the front of the whole listing, which is where a
	 * reader expects them in an emergency, and the rest of the listing
	 * follows in date order. Every post appears once, and a page holds
	 * exactly as many posts as the publisher asked for.
	 *
	 * @param int $page Page number, 1 for the first page.
	 * @return array{posts: \WP_Post[], total_pages: int} The page's posts and the number of pages.
	 */
	public static function get_archive_page( int $page ): array {
		// The reading setting this falls back to can hold zero or -1, which
		// would turn the slice below into a negative length and the page
		// count into a division by zero.
		$per_page = max( 1, self::get_posts_per_page() );

		// The page number comes from the URL, where the rewrite rule puts no
		// ceiling on the digits. Past the page below, the offset stops being a
		// whole number, and array_slice() refuses a float outright. Cap it at
		// the last page whose offset still fits, so an absurd page answers
		// empty the way any other page past the end does.
		$page = min( max( 1, $page ), intdiv( PHP_INT_MAX, $per_page ) );

		$base = self::get_archive_query_args();

		$sticky_ids   = self::get_archive_sticky_ids();
		$sticky_total = count( $sticky_ids );
		$offset       = ( $page - 1 ) * $per_page;

		// The slice of the sticky run this page shows. Past the sticky run
		// this is empty and the page is filled from the rest of the listing.
		$posts        = [];
		$sticky_slice = array_slice( $sticky_ids, $offset, $per_page );

		if ( ! empty( $sticky_slice ) ) {
			$posts = get_posts(
				array_merge(
					$base,
					[
						'post__in'       => $sticky_slice,
						'posts_per_page' => count( $sticky_slice ),
						'orderby'        => 'post__in',
					]
				)
			);
		}

		$wanted = $per_page - count( $posts );

		if ( ! empty( $sticky_ids ) ) {
			// The list holds the site's sticky posts, a handful at most, and it
			// is what keeps a sticky post from showing up a second time further
			// down the listing.
			$base['post__not_in'] = $sticky_ids; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Bounded by the number of sticky posts, as explained above.
		}

		// A page filled by sticky posts alone still needs the count of what
		// follows, so this query runs either way and its posts are dropped
		// when the page has no room left for them.
		$rest = new \WP_Query(
			array_merge(
				$base,
				[
					'posts_per_page' => max( 1, $wanted ),
					'offset'         => max( 0, $offset - $sticky_total ),
					'orderby'        => 'date',
					'order'          => 'DESC',
				]
			)
		);

		if ( $wanted > 0 ) {
			$posts = array_merge( $posts, $rest->posts );
		}

		$total = $sticky_total + (int) $rest->found_posts;

		// A page comes up short when it held a post the reader is kept from.
		// A restriction is answered per post rather than queried, so the page
		// count above still counts it.
		$posts = self::exclude_restricted_posts( $posts );

		return [
			'posts'       => $posts,
			'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
		];
	}

	/**
	 * Get whether external links should open in a new tab.
	 *
	 * @return bool True if external links should open in a new tab (default), false otherwise.
	 */
	public static function get_external_links_new_tab(): bool {
		$settings = self::get_settings();
		return isset( $settings['external_links_new_tab'] ) ? (bool) $settings['external_links_new_tab'] : true;
	}

	/**
	 * Get the custom CSS to inject into lite site pages.
	 *
	 * @return string Custom CSS, or empty string if not set.
	 */
	public static function get_custom_css() {
		$settings = self::get_settings();
		return ! empty( $settings['custom_css'] ) ? $settings['custom_css'] : '';
	}

	/**
	 * Print the custom CSS in a style element.
	 *
	 * The CSS prints as written. A style element is raw text, so HTML
	 * escaping would turn `>` into an entity that is never decoded, and
	 * stripping tags would cut CSS such as `content: "<"`. The element can
	 * only end at `</style`, so each one becomes `<\/style`, which CSS reads
	 * as the same text inside a string, a url() or a comment.
	 */
	public static function print_custom_css() {
		$custom_css = preg_replace( '#</(?=style)#i', '<\\/', self::get_custom_css() );
		if ( '' === $custom_css ) {
			return;
		}
		?>
		<style id="newspack-lite-site-custom-css"><?php echo $custom_css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every `</style` is escaped above, so the CSS can't end the style element; HTML escaping would break selectors such as `>`. ?></style>
		<?php
	}

	/**
	 * Get the footer HTML.
	 *
	 * @return string Footer HTML, or empty string if not set.
	 */
	public static function get_footer_html() {
		$settings = self::get_settings();
		return ! empty( $settings['footer_html'] ) ? $settings['footer_html'] : '';
	}

	/**
	 * Get the GA4 Measurement ID.
	 *
	 * @return string GA4 Measurement ID, or empty string if not set.
	 */
	public static function get_ga4_measurement_id() {
		$settings = self::get_settings();
		return ! empty( $settings['ga4_measurement_id'] ) ? $settings['ga4_measurement_id'] : '';
	}

	/**
	 * Get the primary color: on a block theme, the theme's link color; otherwise the
	 * admin setting, then the theme default.
	 *
	 * @return string The primary color.
	 */
	public static function get_primary_color() {
		if ( wp_is_block_theme() ) {
			return self::get_theme_primary_color();
		}

		$settings = self::get_settings();
		if ( ! empty( $settings['primary_color'] ) ) {
			return $settings['primary_color'];
		}

		return self::get_theme_primary_color();
	}

	/**
	 * Get the theme's primary color, ignoring any admin override.
	 *
	 * @return string Hex color or 'currentcolor' if undetectable.
	 */
	public static function get_theme_primary_color() {
		if ( wp_is_block_theme() ) {
			$link_color = self::get_theme_style( [ 'elements', 'link', 'color', 'text' ] );
			return '' !== $link_color ? $link_color : 'currentcolor';
		}

		if ( ! function_exists( 'newspack_get_primary_color' ) ) {
			return 'currentcolor';
		}

		$primary_color = newspack_get_primary_color();

		if ( 'default' !== get_theme_mod( 'theme_colors' ) ) {
			$primary_color = get_theme_mod( 'primary_color_hex', $primary_color );
		}

		return $primary_color;
	}

	/**
	 * Get the page background color from the block theme's global styles.
	 *
	 * @return string CSS color, or an empty string when the theme sets none.
	 */
	public static function get_background_color(): string {
		return self::get_theme_style( [ 'color', 'background' ] );
	}

	/**
	 * Get the page text color from the block theme's global styles.
	 *
	 * @return string CSS color, or an empty string when the theme sets none.
	 */
	public static function get_text_color(): string {
		return self::get_theme_style( [ 'color', 'text' ] );
	}

	/**
	 * Get one value from the block theme's global styles, which include Site Editor changes.
	 *
	 * Lite pages load no theme CSS, so preset references are resolved to their values here.
	 *
	 * @param string[] $path Path inside the global styles, such as [ 'color', 'text' ].
	 * @return string Value safe to print in a style element, or an empty string.
	 */
	private static function get_theme_style( array $path ): string {
		if ( null === self::$theme_styles ) {
			self::$theme_styles = wp_is_block_theme() ? (array) wp_get_global_styles() : [];
		}

		$value = _wp_array_get( self::$theme_styles, $path, '' );
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = self::get_css_value( self::resolve_preset( $value ) );

		// Lite pages load no theme CSS, so a reference left unresolved would point at nothing.
		return false === stripos( $value, 'var(' ) && false === stripos( $value, 'var:' ) ? $value : '';
	}

	/**
	 * Resolve a color or font family preset reference to the preset's value.
	 *
	 * Accepts both forms theme.json uses: var:preset|color|base and
	 * var(--wp--preset--color--base). Anything else is returned unchanged.
	 *
	 * @param string $value Raw style value.
	 * @return string Resolved value.
	 */
	private static function resolve_preset( string $value ): string {
		if ( ! preg_match( '/^var(?::preset\|([a-z-]+)\|([a-z0-9_-]+)|\(--wp--preset--([a-z-]+)--([a-z0-9_-]+)\))$/i', trim( $value ), $matches ) ) {
			return $value;
		}

		$type    = '' !== $matches[1] ? $matches[1] : $matches[3];
		$slug    = _wp_to_kebab_case( '' !== $matches[2] ? $matches[2] : $matches[4] );
		$sources = [
			'color'       => [ [ 'color', 'palette' ], 'color' ],
			'font-family' => [ [ 'typography', 'fontFamilies' ], 'fontFamily' ],
		];
		if ( ! isset( $sources[ $type ] ) ) {
			return $value;
		}

		[ $settings_path, $value_key ] = $sources[ $type ];
		$presets                        = wp_get_global_settings( $settings_path );
		foreach ( [ 'custom', 'theme', 'default' ] as $origin ) {
			foreach ( (array) ( $presets[ $origin ] ?? [] ) as $preset ) {
				if ( is_array( $preset ) && isset( $preset['slug'], $preset[ $value_key ] ) && _wp_to_kebab_case( $preset['slug'] ) === $slug ) {
					return (string) $preset[ $value_key ];
				}
			}
		}

		return $value;
	}

	/**
	 * Check a theme value before it is printed inside a style element.
	 *
	 * @param mixed $value Raw value.
	 * @return string The value, 'currentcolor' for any casing of it, or an empty string when unusable.
	 */
	public static function get_css_value( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = trim( $value );
		if ( '' === $value || preg_match( '/[;{}<>]/', $value ) ) {
			return '';
		}

		return 0 === strcasecmp( $value, 'currentcolor' ) ? 'currentcolor' : $value;
	}

	/**
	 * Get the font import URL set in the lite site settings.
	 *
	 * @return string Font provider URL, or empty string if not set.
	 */
	public static function get_font_import_url() {
		$settings = self::get_settings();
		return ! empty( $settings['font_import_url'] ) ? $settings['font_import_url'] : '';
	}

	/**
	 * Print the fonts the settings choose: on a block theme, the font faces of the chosen
	 * theme fonts; otherwise the font provider stylesheet, when one is set.
	 *
	 * Lite pages write their own <head> without wp_head(), so this prints
	 * only this stylesheet: not the rest of what the site enqueues, and not
	 * the wp_print_styles callbacks, which can echo markup of their own.
	 */
	public static function print_font_stylesheet() {
		if ( wp_is_block_theme() ) {
			self::print_theme_font_faces();
			return;
		}

		$font_import_url = self::get_font_import_url();
		if ( ! $font_import_url ) {
			return;
		}

		// No version: a ver argument would change the URL the font provider receives.
		wp_enqueue_style( 'newspack-lite-site-fonts', $font_import_url, [], null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_styles()->do_items( 'newspack-lite-site-fonts' );
	}

	/**
	 * Print the font faces of the theme fonts chosen as Body Font and Heading Font, so only those families download.
	 */
	private static function print_theme_font_faces() {
		$families = [];
		foreach ( [ 'font_body', 'font_heading' ] as $setting ) {
			$font = self::get_chosen_theme_font( $setting );
			if ( null !== $font ) {
				$families[ strtolower( $font['family'] ) ] = true;
			}
		}
		if ( ! $families ) {
			return;
		}

		$faces = array_filter(
			\WP_Font_Face_Resolver::get_fonts_from_theme_json(),
			static function ( $family_faces ) use ( $families ) {
				return isset( $family_faces[0]['font-family'] ) && isset( $families[ strtolower( trim( $family_faces[0]['font-family'], " \t\"'" ) ) ] );
			}
		);
		if ( $faces ) {
			wp_print_font_faces( array_values( $faces ) );
		}
	}

	/**
	 * Get the font families a block theme registers, from theme.json and the Site Editor's font library.
	 *
	 * @return array[] Each with 'family', the first name in its stack, and 'stack', its CSS font-family value.
	 */
	public static function get_theme_fonts(): array {
		if ( ! wp_is_block_theme() ) {
			return [];
		}

		$generic_names = [ 'serif', 'sans-serif', 'monospace', 'system-ui', 'ui-serif', 'ui-sans-serif', 'ui-monospace', '-apple-system', 'blinkmacsystemfont' ];
		$presets       = wp_get_global_settings( [ 'typography', 'fontFamilies' ] );
		$fonts         = [];
		foreach ( [ 'theme', 'custom' ] as $origin ) {
			foreach ( (array) ( $presets[ $origin ] ?? [] ) as $preset ) {
				if ( ! is_array( $preset ) || empty( $preset['fontFamily'] ) || ! is_string( $preset['fontFamily'] ) ) {
					continue;
				}
				$family = trim( explode( ',', $preset['fontFamily'] )[0], " \t\"'" );
				if ( '' === $family || isset( $fonts[ strtolower( $family ) ] ) || in_array( strtolower( $family ), $generic_names, true ) ) {
					continue;
				}
				$fonts[ strtolower( $family ) ] = [
					'family' => $family,
					'stack'  => $preset['fontFamily'],
				];
			}
		}

		return array_values( $fonts );
	}

	/**
	 * Get the theme font a font setting names, if it names one the theme registers.
	 *
	 * @param string $setting 'font_body' or 'font_heading'.
	 * @return array|null The font, shaped as in get_theme_fonts(), or null.
	 */
	private static function get_chosen_theme_font( string $setting = 'font_body' ): ?array {
		$settings = self::get_settings();
		$name     = ! empty( $settings[ $setting ] ) ? (string) $settings[ $setting ] : '';
		if ( '' === $name ) {
			return null;
		}

		foreach ( self::get_theme_fonts() as $font ) {
			if ( 0 === strcasecmp( $font['family'], $name ) ) {
				return $font;
			}
		}

		return null;
	}

	/**
	 * Print the GA4 tag, when a Measurement ID is set.
	 *
	 * Like print_font_stylesheet(), this prints only this script.
	 * wp_print_scripts() would also fire the wp_print_scripts action, even
	 * when given a handle. The config runs before the async loader, which
	 * picks up the queued calls from dataLayer when it arrives.
	 */
	public static function print_analytics_tag() {
		$measurement_id = self::get_ga4_measurement_id();
		if ( ! $measurement_id ) {
			return;
		}

		wp_enqueue_script(
			'newspack-lite-site-gtag',
			'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $measurement_id ),
			[],
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Served by Google, not versioned by the plugin.
			[ 'strategy' => 'async' ]
		);
		wp_add_inline_script(
			'newspack-lite-site-gtag',
			sprintf(
				"window.dataLayer = window.dataLayer || [];\nfunction gtag(){dataLayer.push(arguments);}\ngtag('js', new Date());\ngtag('config', %s);",
				wp_json_encode( $measurement_id )
			),
			'before'
		);
		wp_scripts()->do_items( 'newspack-lite-site-gtag' );
	}

	/**
	 * Get the font family for the lite site body text.
	 *
	 * Family names are quoted so names that are invalid as bare CSS identifiers,
	 * such as "Source Serif 4", still apply. The value is safe to print inside a
	 * style element without further escaping.
	 *
	 * @return string CSS font-family value.
	 */
	public static function get_font_family(): string {
		if ( wp_is_block_theme() ) {
			$font   = self::get_chosen_theme_font();
			$family = null !== $font ? self::build_font_family( $font['stack'] ) : '';

			return '' !== $family ? $family : self::get_system_font_stack( self::get_theme_style( [ 'typography', 'fontFamily' ] ) );
		}

		$settings  = self::get_settings();
		$font_body = ! empty( $settings['font_body'] ) ? $settings['font_body'] : '';
		$family    = self::build_font_family( (string) $font_body );

		return '' !== $family ? $family : 'system-ui, -apple-system, sans-serif';
	}

	/**
	 * Get the font family for headings: a chosen Heading Font, or on a block theme the system
	 * font of the same kind as the theme's heading font when it differs from the body.
	 *
	 * @return string CSS font-family value, or an empty string when headings follow the body text.
	 */
	public static function get_heading_font_family(): string {
		$body_font    = self::get_chosen_theme_font();
		$heading_font = self::get_chosen_theme_font( 'font_heading' );
		if ( null !== $heading_font ) {
			if ( null !== $body_font && $body_font['family'] === $heading_font['family'] ) {
				return '';
			}

			return self::build_font_family( $heading_font['stack'] );
		}

		$theme_font = self::get_theme_style( [ 'elements', 'heading', 'typography', 'fontFamily' ] );
		if ( '' === $theme_font ) {
			$theme_font = self::get_theme_style( [ 'typography', 'fontFamily' ] );
		}
		if ( null === self::get_font_kind( $theme_font ) ) {
			return '';
		}

		if ( null !== $body_font && 0 === strcasecmp( trim( explode( ',', $theme_font )[0], " \t\"'" ), $body_font['family'] ) ) {
			return '';
		}

		$stack = self::get_system_font_stack( $theme_font );

		return self::get_font_family() !== $stack ? $stack : '';
	}

	/**
	 * Get the system font stack of the same kind as a theme font.
	 *
	 * Lite pages download no theme fonts, so a theme's web font is replaced by the
	 * reader's own serif, sans-serif or monospace font, judged from the
	 * generic family at the end of the theme's stack.
	 *
	 * @param string $theme_stack Theme font-family value.
	 * @return string CSS font-family value, safe to print inside a style element.
	 */
	public static function get_system_font_stack( string $theme_stack ): string {
		$stacks = [
			'serif'     => 'ui-serif, Georgia, Cambria, "Times New Roman", Times, serif',
			'monospace' => 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
		];

		$kind = self::get_font_kind( $theme_stack );

		return null !== $kind && isset( $stacks[ $kind ] ) ? $stacks[ $kind ] : 'system-ui, -apple-system, sans-serif';
	}

	/**
	 * Read the kind of font from the last generic family in a font stack.
	 *
	 * @param string $font_stack CSS font-family value.
	 * @return string|null 'serif', 'sans-serif' or 'monospace', or null when the stack names none.
	 */
	private static function get_font_kind( string $font_stack ): ?string {
		$kinds = [
			'serif'        => 'serif',
			'ui-serif'     => 'serif',
			'monospace'    => 'monospace',
			'ui-monospace' => 'monospace',
			'sans-serif'   => 'sans-serif',
			'system-ui'    => 'sans-serif',
		];

		foreach ( array_reverse( explode( ',', strtolower( $font_stack ) ) ) as $family ) {
			$kind = $kinds[ trim( $family, " \t\"'" ) ] ?? null;
			if ( null !== $kind ) {
				return $kind;
			}
		}

		return null;
	}

	/**
	 * Turn a comma-separated list of font names into a valid CSS font-family value.
	 *
	 * Generic families and vendor keywords stay unquoted, other names are
	 * double-quoted, and characters that could end the declaration or the style
	 * element are removed. No fallback family is added. Returns an empty string
	 * when no usable name remains.
	 *
	 * @param string $value Raw font setting.
	 * @return string CSS font-family value, or an empty string.
	 */
	private static function build_font_family( string $value ): string {
		$generics = [
			'serif',
			'sans-serif',
			'monospace',
			'cursive',
			'fantasy',
			'system-ui',
			'ui-serif',
			'ui-sans-serif',
			'ui-monospace',
			'ui-rounded',
			'emoji',
			'math',
			'fangsong',
			'-apple-system',
			'blinkmacsystemfont',
		];

		$value = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $value );
		$value = preg_replace( '/[;{}<>]/', '', (string) $value );
		preg_match_all( '/"[^"]*"|\'[^\']*\'|[^,]+/', (string) $value, $matches );

		$families = [];
		foreach ( $matches[0] as $name ) {
			$name = trim( $name );
			if ( strlen( $name ) >= 2 && ( ( '"' === $name[0] && '"' === substr( $name, -1 ) ) || ( "'" === $name[0] && "'" === substr( $name, -1 ) ) ) ) {
				$name = substr( $name, 1, -1 );
			}
			$name = trim( preg_replace( '/\s+/', ' ', trim( $name, " \"'" ) ) );
			if ( '' === $name ) {
				continue;
			}
			if ( in_array( strtolower( $name ), $generics, true ) ) {
				$families[] = $name;
				continue;
			}
			$families[] = '"' . str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], $name ) . '"';
		}

		if ( empty( $families ) ) {
			return '';
		}
		return implode( ', ', $families );
	}

	/**
	 * Get the lite version URL for a post.
	 *
	 * @param WP_Post $post The post object.
	 * @return string The lite site URL for the post, or the original permalink if external.
	 */
	public static function get_lite_page_url( $post ) {
		$permalink = untrailingslashit( get_permalink( $post ) );

		if ( self::is_external_url( $permalink ) ) {
			return $permalink;
		}

		return home_url( self::get_url_base() . '/' . self::get_lite_path( $permalink ) );
	}

	/**
	 * Get the part of a permalink's lite URL after the URL base, the path
	 * resolve_post() receives when that URL is requested.
	 *
	 * @param string $permalink A permalink on this site.
	 * @return string The lite path, without leading or trailing slashes.
	 */
	private static function get_lite_path( string $permalink ): string {
		return ltrim( str_replace( untrailingslashit( home_url() ), '', untrailingslashit( $permalink ) ), '/' );
	}

	/**
	 * Checks whether a URL points to a different domain than the current site.
	 *
	 * Returns false for relative URLs, anchors, and non-HTTP protocols so they
	 * are never treated as external.
	 *
	 * @param string $url The URL to check.
	 * @return bool True if the URL is external, false otherwise.
	 */
	public static function is_external_url( string $url ): bool {
		$link_host = strtolower( wp_parse_url( $url, PHP_URL_HOST ) ?? '' );
		$site_host = strtolower( wp_parse_url( home_url(), PHP_URL_HOST ) ?? '' );

		// If no host could be parsed (e.g. relative URL), treat as internal.
		if ( ! $link_host ) {
			return false;
		}

		// Normalize both hosts: strip 'www.' prefix for comparison.
		$link_host = preg_replace( '/^www\./i', '', $link_host );
		$site_host = preg_replace( '/^www\./i', '', $site_host );

		return $link_host !== $site_host;
	}

	/**
	 * Register rewrite rules for lite site pages and flush if a settings change is pending.
	 *
	 * The rules exist only once Lite Site has been turned on. Until then,
	 * rules saved while they were registered for every site are flushed once.
	 */
	public static function register_rewrite_rules() {
		if ( self::is_enabled() ) {
			self::remember_enabled();
		}

		$url_base = self::get_url_base();
		$flush    = (bool) get_transient( 'nls_flush_rewrite_rules' );

		if ( self::has_been_enabled() ) {
			// Archive: /{url_base}.
			add_rewrite_rule(
				'^' . $url_base . '/?$',
				'index.php?is_lite=archive',
				'top'
			);

			// Archive paginated: /{url_base}/page/{n}. Must come before the single post catch-all.
			add_rewrite_rule(
				'^' . $url_base . '/page/([0-9]+)/?$',
				'index.php?is_lite=archive&lite_page=$matches[1]',
				'top'
			);

			// Single: /{url_base}/{post-slug}.
			add_rewrite_rule(
				'^' . $url_base . '/(.+)/?$',
				'index.php?is_lite=single&lite_path=$matches[1]',
				'top'
			);
		} else {
			$saved_rules = get_option( 'rewrite_rules' );
			$saved_query = is_array( $saved_rules ) ? ( $saved_rules[ '^' . $url_base . '/?$' ] ?? '' ) : '';
			// The lock keeps requests that arrive together, before the first flush is saved, from each flushing.
			if ( is_string( $saved_query ) && 0 === strpos( $saved_query, 'index.php?is_lite=' ) && ! get_transient( 'nls_flush_lock' ) ) {
				set_transient( 'nls_flush_lock', 1, MINUTE_IN_SECONDS );
				$flush = true;
			}
		}

		// Deferred flush: triggered by a settings change, runs here so rules are already in $wp_rewrite.
		if ( $flush ) {
			delete_transient( 'nls_flush_rewrite_rules' );
			flush_rewrite_rules(); // phpcs:ignore
		}
	}

	/**
	 * Register custom query variables.
	 *
	 * @param array $vars The array of query variables.
	 * @return array The modified array of query variables.
	 */
	public static function register_query_vars( $vars ) {
		if ( ! self::has_been_enabled() ) {
			return $vars;
		}

		return array_merge(
			$vars,
			[
				'is_lite',
				'lite_path',
				'lite_page',
			]
		);
	}

	/**
	 * Handle template routing for lite site pages.
	 *
	 * While Lite Site is off, its addresses redirect temporarily to the full
	 * site, so they work again as soon as it is turned back on.
	 */
	public static function handle_lite_site_templates() {
		$is_lite = get_query_var( 'is_lite' );

		if ( ! $is_lite ) {
			return;
		}

		if ( ! self::is_enabled() ) {
			wp_safe_redirect( self::get_full_version_url( $is_lite ), 302 );
			exit;
		}

		// Disable all other output.
		remove_all_actions( 'wp_head' );
		remove_all_actions( 'wp_footer' );

		if ( 'archive' === $is_lite ) {
			echo self::render_archive_page(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is fully escaped at the template level.
			exit;
		}

		$cache_key = self::get_request_page_cache_key();
		$cached    = self::stored_page_to_serve( $cache_key );

		if ( is_string( $cached ) ) {
			echo $cached; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is fully escaped at the template level.
			exit;
		}

		if ( null === $cached ) {
			// A restriction that keeps the page out of the transient has to
			// keep it out of any page cache in front of the site as well. The
			// other reasons can_fill_page_cache() refuses a request are ones
			// Batcache skips on its own, so they are not mirrored here.
			self::forbid_page_caches();
		}

		echo self::cache_single_page( $cache_key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is fully escaped at the template level.
		exit;
	}

	/**
	 * The full-site address a lite address leads to while Lite Site is off.
	 *
	 * @param string $is_lite The request's `is_lite` query var.
	 * @return string The permalink of the article at the lite address, or the homepage for any other lite address.
	 */
	private static function get_full_version_url( $is_lite ): string {
		if ( 'single' !== $is_lite ) {
			return home_url( '/' );
		}

		$post_id = self::request_post_id();
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, self::get_supported_post_types(), true ) ) {
			return home_url( '/' );
		}

		$permalink = get_permalink( $post );
		return $permalink && ! self::is_external_url( $permalink ) ? $permalink : home_url( '/' );
	}

	/**
	 * Locates an <img> tag so the parser can be pointed at it.
	 *
	 * Close to how wp_kses_split() finds a tag, but not identical: kses
	 * tolerates a tag left unterminated at the end of the input and this
	 * requires the '>'. Like kses, it stops at the first '>', so a '>' inside
	 * a quoted attribute truncates the match -- img_to_placeholder() hands
	 * such a tag back untouched rather than acting on half of it.
	 *
	 * Attributes are read with WP_HTML_Tag_Processor, which handles attribute
	 * case, quoting styles, entities, and the difference between an absent
	 * and an empty alt.
	 *
	 * @var string
	 */
	const IMG_TAG_PATTERN = '<img\b[^>]*>';

	/**
	 * The largest declared edge, in pixels, at which an image is treated as a
	 * tracking beacon rather than content.
	 *
	 * One edge is enough: no photograph is four pixels wide, and spacers and
	 * rules come through as 1x100 or 100x1 as often as 1x1.
	 *
	 * @var int
	 */
	const TRACKING_PIXEL_MAX_SIZE = 4;

	/**
	 * The longest inline data: image, in characters, this page will carry.
	 *
	 * An inline image needs no request, but its bytes ride in the HTML whether
	 * or not the reader ever taps Load image -- which is the one cost this page
	 * exists to avoid. Below this an icon or a sparkline is cheaper than the
	 * request a placeholder would invite; above it the blob is dropped rather
	 * than pushed down a connection that is already struggling.
	 *
	 * @var int
	 */
	const DATA_IMAGE_MAX_LENGTH = 2048;

	/**
	 * Whether the page being rendered is a lite not-found page.
	 *
	 * A not-found page must never be stored in the page cache: the post it
	 * asked for may be published a moment later, and the cached 404 would
	 * outlive it.
	 *
	 * @var bool
	 */
	private static bool $is_not_found = false;

	/**
	 * How many renders are on the stack.
	 *
	 * Only the outermost render owns the response. A nested one — a shortcode
	 * or an after-footer callback rendering another lite page — must not hand
	 * its own status and cache headers to the page that contains it.
	 *
	 * @var int
	 */
	private static int $render_depth = 0;

	/**
	 * Whether the page being rendered sits inside another render.
	 *
	 * @return bool
	 */
	public static function is_nested_render(): bool {
		return self::$render_depth > 1;
	}

	/**
	 * Record that the page being rendered is a lite not-found page.
	 *
	 * Called by the templates, which render the page themselves.
	 */
	public static function mark_not_found(): void {
		self::$is_not_found = true;
	}

	/**
	 * Render a lite single page and, when the request allows, store it in the page cache.
	 *
	 * The page renders as a signed-out reader sees it whether or not this
	 * visit stores it, so signing in can't change it, as Newspack's block
	 * visibility rules otherwise would, and a reader signed in without a
	 * session cookie can't store their own view. The not-found template returns
	 * rather than exiting, so the reader is restored either way.
	 *
	 * @param string $cache_key Transient key from get_page_cache_key(), or an empty string to store nothing.
	 * @return string The page HTML.
	 */
	public static function cache_single_page( string $cache_key ): string {
		$reader_id          = get_current_user_id();
		$was_not_found      = self::$is_not_found;
		self::$is_not_found = false;
		wp_set_current_user( 0 );

		$is_not_found = true;

		++self::$render_depth;

		ob_start();
		try {
			self::include_single_template();
			$is_not_found = self::$is_not_found;
		} finally {
			$output             = ob_get_clean();
			self::$is_not_found = $was_not_found;
			--self::$render_depth;
			wp_set_current_user( $reader_id );
		}

		if ( '' !== $cache_key && ! $is_not_found && self::can_fill_page_cache() ) {
			set_transient( $cache_key, $output, 15 * MINUTE_IN_SECONDS );
		}

		return $output;
	}

	/**
	 * Include the lite single template.
	 *
	 * Kept out of cache_single_page() so the template's variables can't
	 * overwrite that method's own, such as the reader it restores.
	 */
	private static function include_single_template() {
		include NEWSPACK_LITE_SITE_PLUGIN_DIR . 'templates/single.php';
	}

	/**
	 * Render the lite archive page.
	 *
	 * The render is counted, and the not-found flag fenced, the way
	 * cache_single_page() does both for a single page. Without the count an
	 * after-footer callback rendering a missing lite page would hand its 404
	 * and its no-store headers to an archive that rendered perfectly well.
	 * Without the fence a missing archive nested inside a single render would
	 * leave the flag set, and the article around it would go unstored though
	 * it rendered fine. The archive itself is not stored: the page cache holds
	 * single pages only.
	 *
	 * No no-store headers are sent here, unlike a single page, and that rests
	 * on a convention worth stating. The listing is filtered for the reader at
	 * hand, so it can differ between readers, and a cache in front of the site
	 * keys it by address alone. What keeps those renders apart is that every
	 * way Newspack lets a reader past a restriction carries a cookie whose
	 * name begins with `wp`, which such a cache skips, and which is the same
	 * prefix list can_fill_page_cache() checks. A restriction answered from
	 * anything else in the request, such as an address or a header, would
	 * break that, and this page would then need the same refusal a single page
	 * gets.
	 *
	 * @return string The page HTML.
	 */
	public static function render_archive_page(): string {
		$was_not_found      = self::$is_not_found;
		self::$is_not_found = false;

		++self::$render_depth;

		ob_start();
		try {
			self::include_archive_template();
		} finally {
			$output             = ob_get_clean();
			self::$is_not_found = $was_not_found;
			--self::$render_depth;
		}

		return $output;
	}

	/**
	 * Include the lite archive template.
	 *
	 * Kept out of render_archive_page() so the template's variables can't
	 * overwrite that method's own, such as the markup it returns.
	 */
	private static function include_archive_template() {
		include NEWSPACK_LITE_SITE_PLUGIN_DIR . 'templates/archive.php';
	}

	/**
	 * Whether the current request's render may be stored for every reader.
	 *
	 * The page cache keys on the path alone, so a render shaped by anything
	 * else in the request would reach every reader after it. A request fills
	 * it only when it's a GET or HEAD sent to the site's own host, with no
	 * query in the URL it requested and none of the cookies Batcache skips a
	 * request for. Other cookies and request headers aren't read.
	 *
	 * @return bool
	 */
	private static function can_fill_page_cache(): bool {
		// A form's posted fields reach the page through $_REQUEST, as query
		// parameters do.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return false;
		}

		// Code that prints the requested URL takes its host from the request,
		// which WordPress doesn't check against the site's. Browsers send the
		// host in lowercase, with the port only when it isn't the scheme's
		// default.
		$home         = wp_parse_url( home_url() );
		$default_port = 'https' === ( $home['scheme'] ?? '' ) ? 443 : 80;
		$home_port    = isset( $home['port'] ) && $default_port !== $home['port'] ? ':' . $home['port'] : '';
		$home_host    = strtolower( ( $home['host'] ?? '' ) . $home_port );
		if ( ! isset( $_SERVER['HTTP_HOST'] ) || $home_host !== $_SERVER['HTTP_HOST'] ) {
			return false;
		}

		// The query the visitor sent, which code that prints the requested URL
		// carries even when it holds no parameters. Read from the request URI,
		// since a server rewrite can add a query string of its own.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only checked for a "?".
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( false !== strpos( $request_uri, '?' ) ) {
			return false;
		}

		// Batcache skips a request carrying a cookie with one of these
		// prefixes: they mark a visitor whose pages can differ, such as a
		// session or an access bypass. The cookie WordPress sets to test
		// cookie support does not.
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Reads cookie names only.
		foreach ( array_keys( $_COOKIE ) as $name ) {
			// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- A cookie name prefix.
			if ( 'wordpress_test_cookie' !== $name && preg_match( '/^(?:wp|wordpress|comment_author)/', (string) $name ) ) {
				return false;
			}
		}

		// Asked of the post itself, not of the reader, so the answer does not
		// turn on who filled the cache: a post carrying a restriction for
		// anyone is never stored. Read from the routed path, the same source
		// the key is built from and the same one the decision on the way in
		// uses, so the two cannot drift apart.
		$post_id = self::routed_post_id();
		if ( null === $post_id || ( $post_id && ! self::is_post_page_cacheable( $post_id ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Remember the lite path a published post has before an update changes it.
	 *
	 * Read here rather than from the `$post_before` that wp_after_insert_post
	 * passes: a %category% permalink is built from the terms the post has at
	 * that moment, and by then the save may have changed them.
	 *
	 * @param int $post_id The ID of the post about to be updated.
	 */
	public static function remember_lite_path( int $post_id ) {
		$post = get_post( $post_id );
		if ( $post && 'publish' === $post->post_status ) {
			self::$lite_paths_before_update[ $post_id ][] = self::get_lite_path( get_permalink( $post ) );
		}
	}

	/**
	 * Clear the cached page and post lookup at each lite path a post was
	 * published at, before or after a save, and at those of the published
	 * pages below it when the save moves it.
	 *
	 * A path the post left, by moving or being unpublished, would otherwise
	 * go on serving it from the page cache for minutes, and from the lookup
	 * for hours after a move. A path it takes could hold a lookup that found
	 * no post there, such as a signed-out visit while it was scheduled, and
	 * the post would show as not found until that entry expired.
	 *
	 * Where permalinks include %category%, renaming a category moves its
	 * posts without saving them, and the pages cached at their old paths are
	 * left to expire: clearing them would mean reading every post in the
	 * category. The lookup there needs no clearing, since WordPress finds a
	 * post by its slug whatever category the path names.
	 *
	 * @param int          $post_id     The saved post ID.
	 * @param WP_Post|null $post        The saved post.
	 * @param bool         $update      Whether the save updated an existing post.
	 * @param WP_Post|null $post_before The post before the save, or null for a new post.
	 */
	public static function invalidate_post_caches( int $post_id, $post = null, $update = false, $post_before = null ) {
		$paths = self::$lite_paths_before_update[ $post_id ] ?? [];
		unset( self::$lite_paths_before_update[ $post_id ] );

		$saved_post = get_post( $post_id );

		// Trashing a post adds `__trashed` to its slug before pre_post_update
		// fires, so the path it was published at is also read from the post
		// as it was before the save.
		foreach ( [ $post_before, $saved_post ] as $version ) {
			if ( $version instanceof \WP_Post && 'publish' === $version->post_status ) {
				$paths[] = self::get_lite_path( get_permalink( $version ) );
			}
		}

		if ( $saved_post && $post_before instanceof \WP_Post && is_post_type_hierarchical( $saved_post->post_type ) ) {
			$paths = array_merge( $paths, self::get_descendant_lite_paths( $saved_post, (string) get_page_uri( $post_before ) ) );
		}

		self::clear_lite_path_caches( $paths );
	}

	/**
	 * Clear the cached page and post lookup at the lite path of a published
	 * post about to be permanently deleted, and at those of the published
	 * pages below it, which move up to its parent.
	 *
	 * Deleting saves nothing, so invalidate_post_caches() never runs, and
	 * the page cache would go on serving the post for minutes.
	 *
	 * @param int $post_id The ID of the post about to be deleted.
	 */
	public static function invalidate_deleted_post_caches( int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$paths = 'publish' === $post->post_status ? [ self::get_lite_path( get_permalink( $post ) ) ] : [];

		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$parent_uri = $post->post_parent ? (string) get_page_uri( $post->post_parent ) : '';
			$paths      = array_merge( $paths, self::get_descendant_lite_paths( $post, $parent_uri ) );
		}

		self::clear_lite_path_caches( $paths );
	}

	/**
	 * Get the lite paths of the published pages below a post, both where
	 * they are and where they are at the other end of a move of the post.
	 *
	 * A page's permalink is built from the slugs of the pages above it, so
	 * renaming, re-parenting, trashing, or deleting a page moves every page
	 * below it without saving them. Each one's path at the other end of the
	 * move is its current path with the post's part swapped for $other_uri.
	 *
	 * @param \WP_Post $post      A post of a hierarchical type.
	 * @param string   $other_uri The post's page URI at the other end of the move: before a save, or its parent's after a delete.
	 * @return string[] Lite paths, as resolve_post() receives them.
	 */
	private static function get_descendant_lite_paths( \WP_Post $post, string $other_uri ): array {
		$uri = (string) get_page_uri( $post );
		if ( $uri === $other_uri ) {
			return [];
		}

		$paths = [];
		foreach ( self::get_descendants( $post ) as $descendant ) {
			if ( 'publish' !== $descendant->post_status ) {
				continue;
			}

			$path    = self::get_lite_path( get_permalink( $descendant ) );
			$paths[] = $path;

			// A permalink that doesn't end in the page URI, as a plugin could
			// filter it to, gives no way to tell its path at the other end.
			$descendant_uri = (string) get_page_uri( $descendant );
			if ( 0 === strpos( $descendant_uri, $uri . '/' ) && substr( $path, -strlen( $descendant_uri ) ) === $descendant_uri ) {
				$other_descendant_uri = ltrim( $other_uri . substr( $descendant_uri, strlen( $uri ) ), '/' );
				$paths[]              = substr( $path, 0, -strlen( $descendant_uri ) ) . $other_descendant_uri;
			}
		}

		return $paths;
	}

	/**
	 * Get the posts below a post, of any status, nearest first, up to
	 * MAX_DESCENDANTS_CLEARED of them.
	 *
	 * Any status, because a published page can sit below a draft. The limit
	 * also ends the walk on a parent loop, which WordPress prevents on save
	 * but not in the database.
	 *
	 * @param \WP_Post $post A post of a hierarchical type.
	 * @return \WP_Post[]
	 */
	private static function get_descendants( \WP_Post $post ): array {
		$descendants = [];
		$parent_ids  = [ $post->ID ];
		$remaining   = self::MAX_DESCENDANTS_CLEARED;

		while ( $parent_ids && $remaining > 0 ) {
			$children    = get_posts(
				[
					'post_type'              => $post->post_type,
					'post_status'            => array_keys( get_post_stati() ),
					'post_parent__in'        => $parent_ids,
					'posts_per_page'         => $remaining,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				]
			);
			$descendants = array_merge( $descendants, $children );
			$parent_ids  = wp_list_pluck( $children, 'ID' );
			$remaining  -= count( $children );
		}

		return $descendants;
	}

	/**
	 * Clear the cached page and post lookup at each of a set of lite paths.
	 *
	 * @param string[] $paths Lite paths, as resolve_post() receives them.
	 */
	private static function clear_lite_path_caches( array $paths ) {
		foreach ( array_unique( $paths ) as $path ) {
			wp_cache_delete( self::get_post_lookup_cache_key( $path ), 'newspack_lite_site' );
			// Keyed from the path below the home URL, the shape of the path
			// WordPress routes, so it matches whether or not the request URI
			// carries a subdirectory's path.
			delete_transient( self::get_page_cache_key( self::get_url_base() . '/' . $path ) );
		}
	}

	/**
	 * Clear the lite caches for a post.
	 *
	 * @deprecated 0.2.0 Use invalidate_post_caches().
	 *
	 * @param int $post_id The post ID.
	 */
	public static function invalidate_page_cache( int $post_id ) {
		_deprecated_function( __METHOD__, '0.2.0', __CLASS__ . '::invalidate_post_caches' );
		self::invalidate_post_caches( $post_id );
	}

	/**
	 * Build the transient key for the lite single page the current request is for.
	 *
	 * @return string The transient key, or an empty string when WordPress routed no path for the request.
	 */
	public static function get_request_page_cache_key(): string {
		global $wp;

		// The path WordPress routed, below the home URL and as received: the
		// string the lite rule reads `lite_path` from, so the key follows the
		// page that renders. Sanitizing it would drop characters and could give
		// two different pages one key.
		$routed_path = isset( $wp->request ) ? (string) $wp->request : '';

		// With no routed path every such request would share one key, so they
		// get none and their pages aren't cached.
		return '' === $routed_path ? '' : self::get_page_cache_key( $routed_path );
	}

	/**
	 * Build the transient key that caches a lite single page.
	 *
	 * Keyed on the path and the current page cache generation, so a settings
	 * save leaves every page cached before it unreachable; see
	 * rotate_page_cache_generation(). Nothing else enters the key, so
	 * cache-busting query strings can't mint unbounded transients. A page can
	 * still read the query string, so a request carrying one doesn't fill the
	 * cache; see can_fill_page_cache().
	 * The path otherwise stays as WordPress routes it, so two paths that can
	 * render different pages never share a key: it's cut only at the first
	 * `?`, and only the letter case of its percent-encoding is normalized,
	 * because WordPress links slugs with lowercase escapes while a browser
	 * sends uppercase ones for a URL typed or pasted in Unicode.
	 *
	 * @param string $path A path below the home URL, with or without a query string.
	 * @return string The transient key.
	 */
	public static function get_page_cache_key( string $path ): string {
		$path = self::lowercase_percent_escapes( explode( '?', $path, 2 )[0] );
		return 'nls_page_' . md5( self::get_page_cache_generation() . '|' . trim( $path, '/' ) );
	}

	/**
	 * The generation the lite page cache keys are built from.
	 *
	 * Read from the option on each call rather than kept for the request, so
	 * a key built after a rotation uses the generation the rotation set.
	 *
	 * @return string The current generation, or an empty string before the first rotation.
	 */
	private static function get_page_cache_generation(): string {
		return (string) get_option( Lite_Site_Settings::PAGE_CACHE_GENERATION_OPTION_NAME, '' );
	}

	/**
	 * Drop every cached lite page, by moving the page cache keys to a
	 * generation that has not been used before.
	 *
	 * The keys are built from the path, no index of them is kept, and a
	 * persistent object cache offers no way to list transients, so a save has
	 * nothing it could find and delete. Moving the generation leaves the pages
	 * cached before it unreachable, to expire on their own.
	 *
	 * A fresh token, not a fingerprint of the settings: were the keys derived
	 * from the settings, settings put back to a value they held before would
	 * bring back the keys used under it, and the pages cached at them. Saving
	 * a post clears the key in use at the time and no other, so a page brought
	 * back that way could be one the post has moved on from, or one for an
	 * article withdrawn in between. One generation is live at a time, so the
	 * page cached at a path is the one clear_lite_path_caches() reaches.
	 */
	public static function rotate_page_cache_generation() {
		update_option( Lite_Site_Settings::PAGE_CACHE_GENERATION_OPTION_NAME, wp_generate_password( 12, false ), true );
	}

	/**
	 * Build the object cache key for the post lookup of a lite path.
	 *
	 * @param string $path Lite path, as resolve_post() receives it.
	 * @return string The cache key.
	 */
	private static function get_post_lookup_cache_key( string $path ): string {
		// Keyed on the path, not the full URL: home_url() takes its scheme
		// from the current request, so the request that saves the post and a
		// reader's could otherwise hash different keys. The escapes are
		// lowercased so a lite URL a browser sends shares the entry that
		// saving clears, but not decoded: misses are cached too, and a decoded
		// key would let a variant that finds nothing, like `my%2Dpost`, cache
		// a miss for `my-post`.
		return 'nls_post_' . md5( self::lowercase_percent_escapes( trim( $path, '/' ) ) );
	}

	/**
	 * Lowercase the percent-escapes in a path.
	 *
	 * @param string $path The path.
	 * @return string The path with lowercase escapes.
	 */
	private static function lowercase_percent_escapes( string $path ): string {
		return preg_replace_callback(
			'/%[0-9a-f]{2}/i',
			function ( $escape ) {
				return strtolower( $escape[0] );
			},
			$path
		);
	}

	/**
	 * Get the supported post types for lite site rendering.
	 *
	 * @return string[] Array of supported post type slugs.
	 */
	public static function get_supported_post_types() {
		/**
		 * Filter the post types eligible for lite site rendering.
		 *
		 * @param string[] $types Array of post type slugs.
		 */
		return apply_filters( 'newspack_lite_site_supported_post_types', [ 'post', 'page', Post_Type::POST_TYPE ] );
	}

	/**
	 * Find the ID of the post at a path, through the post lookup cache.
	 *
	 * The ID is cached by path for every visitor, whatever the post's status,
	 * so callers check the post themselves.
	 *
	 * @param string $path URL path without leading slash.
	 * @return int The post ID, or 0 when no post is at the path.
	 */
	private static function lookup_post_id( string $path ): int {
		$cache_key = self::get_post_lookup_cache_key( $path );
		$post_id   = wp_cache_get( $cache_key, 'newspack_lite_site' );

		if ( false === $post_id ) {
			$post_id = url_to_postid( home_url( '/' . ltrim( $path, '/' ) ) ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.url_to_postid_url_to_postid
			if ( $post_id ) {
				wp_cache_set( $cache_key, (int) $post_id, 'newspack_lite_site', 3 * HOUR_IN_SECONDS );
			} else {
				// A miss is kept for minutes: saving the post can't clear a
				// miss written after it, such as a lookup that read the post
				// just before it was published, or one for a variant of its URL.
				wp_cache_set( $cache_key, 0, 'newspack_lite_site', 5 * MINUTE_IN_SECONDS );
			}
		}

		return (int) $post_id;
	}

	/**
	 * Resolve a URL path to a published WP_Post.
	 *
	 * @param mixed $path URL path without leading slash. Anything but a non-empty string resolves to nothing.
	 * @return WP_Post|null The resolved post, or null if not found, not published, or excluded by term filters.
	 */
	public static function resolve_post( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return null;
		}

		$post_id = self::lookup_post_id( $path );

		if ( ! $post_id ) {
			return null;
		}

		$post = get_post( $post_id );

		if ( ! $post || 'publish' !== $post->post_status ) {
			return null;
		}

		// Lite pages render raw post content with no password form, so a
		// protected post must not resolve at all. The rendered page is cached
		// for every reader, so this can't depend on the visitor's password
		// cookie, as post_password_required() does.
		if ( '' !== $post->post_password ) {
			return null;
		}

		// A lite page prints post content with none of the full site's gating
		// layer, so this check is all that stands between a restricted post
		// and the reader.
		if ( self::is_post_restricted( $post->ID ) ) {
			return null;
		}

		return self::passes_term_filters( $post ) ? $post : null;
	}

	/**
	 * Whether the reader this page is rendered for is kept from the post's
	 * content on the full site.
	 *
	 * Newspack's content gates and its WooCommerce Memberships integration
	 * answer this. Where neither is present the filter goes unanswered and no
	 * post is restricted.
	 *
	 * An article page is rendered as a signed-out reader whoever asked for it
	 * (see cache_single_page()), so there the answer is the signed-out one and
	 * the same for every reader. The listing is rendered for the reader at
	 * hand, so a reader allowed past a restriction can see a post listed whose
	 * page then refuses them. That way round is the safe one: no reader is
	 * shown content a signed-out visitor would be kept from.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_post_restricted( $post_id ) {
		/** This filter is documented in newspack-plugin, Content_Gate::is_post_restricted(). */
		return (bool) apply_filters( 'newspack_is_post_restricted', false, (int) $post_id );
	}

	/**
	 * Whether a rendered lite page for the post may be stored in the page cache.
	 *
	 * This asks whether the post carries a restriction for anyone, not
	 * whether it is restricted for the reader at hand. The cache is keyed by
	 * address alone and shared by every reader, and a restriction can start
	 * or stop applying without the post being saved, which is what clears its
	 * cached page. So a post that carries one is rendered fresh every time.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_post_page_cacheable( $post_id ) {
		/** This filter is documented in newspack-plugin, Content_Gate::post_has_restrictions(). */
		return ! apply_filters( 'newspack_post_has_restrictions', false, (int) $post_id );
	}

	/**
	 * The ID of the post the current lite request is for.
	 *
	 * The path lookup is cached, so asking more than once in a request is
	 * cheap. The post is returned whatever its status: callers check it.
	 *
	 * @return int The post ID, or 0 when the request is not for one.
	 */
	private static function request_post_id(): int {
		$path = get_query_var( 'lite_path' );
		return is_string( $path ) && '' !== $path ? self::lookup_post_id( $path ) : 0;
	}

	/**
	 * The ID of the post the routed path belongs to.
	 *
	 * Read from the path WordPress routed, not from the `lite_path` query
	 * var. That var is public, so a request can override it from the query
	 * string, while the page cache key is built from the routed path. A
	 * decision about a stored page has to be made about the page the key
	 * names, or `?lite_path=missing` would unlock a stored page for an
	 * address whose post is restricted.
	 *
	 * @return int|null The post ID; 0 when the routed path carries the base but no post is at it; null when the post cannot be named from the routed path, which includes there being none.
	 */
	private static function routed_post_id(): ?int {
		global $wp;

		$routed = isset( $wp->request ) ? trim( (string) $wp->request, '/' ) : '';

		if ( '' === $routed ) {
			// No routed path means no key either, since the key is built from
			// the same string, so there is nothing stored to decide about.
			// stored_page_to_serve() still refuses the request, because the
			// query vars can route an article at the site root.
			return 0;
		}

		$prefix = trim( self::get_url_base(), '/' ) . '/';

		if ( 0 !== strpos( $routed, $prefix ) ) {
			// A rewrite rule matches the decoded path while `$wp->request`
			// keeps the path as received, so `/%6Cite/a-story` routes a lite
			// article whose routed path does not carry the base. The post
			// can't be named from it while the cache key still can, so this
			// answers "don't know" and both callers refuse. Reading it as
			// "nothing to restrict" is what would let a post that carries a
			// restriction be stored or served. An article asked for the
			// ordinary way comes through the rewrite rule, so it always
			// carries the base.
			return null;
		}

		return self::lookup_post_id( substr( $routed, strlen( $prefix ) ) );
	}

	/**
	 * Whether a page stored for this request's address may be served.
	 *
	 * Refuses when the routed post carries a restriction, and equally when it
	 * cannot be named from the routed path: the key is built from that path,
	 * so not knowing which post it names is not a reason to hand over what is
	 * stored under it.
	 *
	 * @return bool
	 */
	private static function cached_page_may_be_served(): bool {
		$post_id = self::routed_post_id();

		if ( null === $post_id ) {
			return false;
		}

		return ! $post_id || self::is_post_page_cacheable( $post_id );
	}

	/**
	 * Ask every page cache in front of the site not to keep this response.
	 *
	 * `nocache_headers()` returns early once headers have been sent, and
	 * nothing in the handler prints before this runs, so a false answer means
	 * something outside the plugin printed early and the response went out
	 * cacheable. `batcache_cancel()` still works either way, and is absent
	 * under PHPUnit, which is why it is guarded.
	 *
	 * @return bool Whether the no-store headers went out.
	 */
	private static function forbid_page_caches(): bool {
		if ( function_exists( 'batcache_cancel' ) ) {
			batcache_cancel();
		}

		if ( headers_sent() ) {
			return false;
		}

		nocache_headers();

		return true;
	}

	/**
	 * The stored page to serve for this request, where there is one to serve.
	 *
	 * The refusal is here rather than only on the way in, because a post can
	 * start carrying a restriction after its page was stored: nothing clears
	 * that page, so a copy made before the restriction would go on being
	 * served until it expired.
	 *
	 * Answers the three outcomes apart, so the caller knows whether a page was
	 * refused or merely absent without asking again.
	 *
	 * @param string $cache_key The request's page cache key.
	 * @return string|false|null The stored page; false when there is none to serve; null when one may not be served for this request.
	 */
	private static function stored_page_to_serve( string $cache_key ): string|false|null {
		// An empty key is a request with no routed path, which the public
		// query vars can still route an article at: `?is_lite=single` with a
		// `lite_path` at the site root. Nothing can be served or stored for
		// it, and the post cannot be named from a path it does not have, so
		// it is refused rather than merely a miss. `resolve_post()` is no
		// guard there: it asks whether this reader is restricted, while what
		// keeps a page out of the caches is whether the post carries a
		// restriction for anyone.
		if ( '' === $cache_key || ! self::cached_page_may_be_served() ) {
			return null;
		}

		return get_transient( $cache_key );
	}

	/**
	 * Drop the posts the reader is kept from out of a listing.
	 *
	 * @param \WP_Post[] $posts Posts as queried.
	 * @return \WP_Post[] The posts the reader may see, re-indexed from zero.
	 */
	public static function exclude_restricted_posts( array $posts ) {
		return array_values(
			array_filter(
				$posts,
				static function ( $post ) {
					return ! self::is_post_restricted( $post->ID );
				}
			)
		);
	}

	/**
	 * Get the password-protected post a lite path belongs to.
	 *
	 * Only for the notice that stands in for a protected post's page. The
	 * post it returns must never have its content rendered: a lite page is
	 * cached and served to every reader, so there is nothing to check a
	 * password against, which is why resolve_post() refuses these outright.
	 *
	 * A post the filters leave out is not returned, so an excluded post is
	 * still absent rather than announced.
	 *
	 * @param string $path Lite path.
	 * @return \WP_Post|null The protected post, or null when the path is not one.
	 */
	public static function get_protected_post( $path ) {
		if ( empty( $path ) || ! is_string( $path ) ) {
			return null;
		}

		$post_id = self::lookup_post_id( $path );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post || 'publish' !== $post->post_status || '' === $post->post_password ) {
			return null;
		}

		if ( ! in_array( $post->post_type, self::get_supported_post_types(), true ) ) {
			return null;
		}

		return self::passes_term_filters( $post ) ? $post : null;
	}

	/**
	 * Check a post against the Lite Site's category and tag filters.
	 *
	 * @param \WP_Post $post The post.
	 * @return bool Whether the post is within the filters.
	 */
	private static function passes_term_filters( $post ) {
		if ( is_object_in_taxonomy( $post->post_type, 'category' ) ) {
			$post_categories     = wp_get_post_categories( $post->ID );
			$included_categories = self::get_categories();

			if ( ! empty( $included_categories ) && ! array_intersect( $included_categories, $post_categories ) ) {
				return false;
			}
			$excluded_categories = self::get_excluded_categories();
			if ( ! empty( $excluded_categories ) && array_intersect( $excluded_categories, $post_categories ) ) {
				return false;
			}
		}

		if ( is_object_in_taxonomy( $post->post_type, 'post_tag' ) ) {
			$post_tag_ids  = wp_get_post_tags( $post->ID, [ 'fields' => 'ids' ] );
			$included_tags = self::get_tags();

			if ( ! empty( $included_tags ) && ! array_intersect( $included_tags, $post_tag_ids ) ) {
				return false;
			}
			$excluded_tags = self::get_excluded_tags();
			if ( ! empty( $excluded_tags ) && array_intersect( $excluded_tags, $post_tag_ids ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get the author(s) for a post.
	 *
	 * @param WP_Post $post The post object.
	 * @return string The formatted author(s) string with links.
	 */
	public static function get_authors( $post ) {
		// An active Newspack custom byline replaces the author-derived byline.
		// Guarded because the plugin runs standalone, without the Newspack stack.
		if ( class_exists( '\Newspack\Bylines' ) && method_exists( '\Newspack\Bylines', 'get_custom_byline_html' ) ) {
			$custom_byline = \Newspack\Bylines::get_custom_byline_html( $post->ID );
			if ( ! empty( $custom_byline ) ) {
				return $custom_byline;
			}
		}

		if ( function_exists( 'coauthors_posts_links' ) ) {
			$authors      = get_coauthors( $post->ID );
			$author_links = array_map(
				function ( $author ) {
					return sprintf(
						'<a href="%s">%s</a>',
						esc_url( get_author_posts_url( $author->ID, $author->user_nicename ) ),
						esc_html( $author->display_name )
					);
				},
				$authors
			);

			if ( count( $author_links ) > 1 ) {
				$last_author   = array_pop( $author_links );
				$first_authors = implode(
					', ',
					$author_links
				);

				$author_string = sprintf(
					/* translators: %1$s: a comma separated list of authors names with links and, after the "and" %2$s: one last author link */
					__( '%1$s and %2$s', 'newspack-lite-site' ),
					$first_authors,
					$last_author
				);

			} else {
				$author_string = $author_links[0] ?? '';
			}
		} else {
			$author_string = sprintf(
				'<a href="%s">%s</a>',
				esc_url( get_author_posts_url( $post->post_author ) ),
				esc_html( get_the_author_meta( 'display_name', $post->post_author ) )
			);
		}

		return sprintf(
			/* translators: %s: author name(s) */
			__( 'By %s', 'newspack-lite-site' ),
			$author_string
		);
	}

	/**
	 * Check if a post is an active or archived liveblog.
	 *
	 * @param WP_Post $post The post object.
	 * @return bool True if the post is an active or archived liveblog, false otherwise.
	 */
	public static function is_liveblog( $post ) {
		$state = self::get_liveblog_state( $post );
		return in_array( $state, [ 'enable', 'archive' ], true );
	}

	/**
	 * Get the liveblog state for a post.
	 *
	 * @param WP_Post $post The post object.
	 * @return string 'enable', 'archive', or 'disable'.
	 */
	public static function get_liveblog_state( $post ) {
		return get_post_meta( $post->ID, 'liveblog', true );
	}

	/**
	 * Get liveblog entries for a post, with replaced/deleted entries filtered out.
	 *
	 * @param int $post_id The post ID.
	 * @param int $limit   Max number of entries to return.
	 * @return WP_Comment[] Array of liveblog comment entries.
	 */
	public static function get_liveblog_entries( $post_id, $limit = 100 ) {
		$post_id = absint( $post_id );
		$limit   = absint( $limit );

		if ( ! $post_id ) {
			return [];
		}

		$entries = get_comments(
			[
				'post_id' => $post_id,
				'type'    => 'liveblog',
				'status'  => 'liveblog',
				'orderby' => 'comment_date_gmt',
				'order'   => 'DESC',
				'number'  => $limit,
			]
		);

		if ( empty( $entries ) ) {
			return [];
		}

		return array_values(
			array_filter(
				$entries,
				function ( $entry ) {
					return ! get_comment_meta( $entry->comment_ID, 'liveblog_replaces', true );
				}
			)
		);
	}

	/**
	 * The port this site is served from.
	 *
	 * @return int The port in the home address, or the default for its scheme.
	 */
	private static function get_home_port(): int {
		$home = wp_parse_url( home_url( '/' ) );

		if ( ! empty( $home['port'] ) ) {
			return (int) $home['port'];
		}

		return 'https' === ( $home['scheme'] ?? '' ) ? 443 : 80;
	}

	/**
	 * Take this site's own directory off a path, when the path is inside it.
	 *
	 * On an installation in a subdirectory, a path outside that directory
	 * belongs to something else on the same host, so it has no lite page and
	 * is not this plugin's to move. The boundary matters: `/newsletter` is
	 * not inside `/news`.
	 *
	 * @param string $path A path from a link on this host.
	 * @return string|null The path relative to this site, or null when it is outside.
	 */
	private static function strip_home_path( string $path ) {
		$home_path = untrailingslashit( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?? '' ) );

		if ( '' === $home_path ) {
			return $path;
		}

		if ( $path === $home_path ) {
			return '/';
		}

		if ( 0 === strpos( $path, $home_path . '/' ) ) {
			return substr( $path, strlen( $home_path ) );
		}

		return null;
	}

	/**
	 * Point a lite page's internal links at lite pages.
	 *
	 * A reader is on a lite page because the full site is more than their
	 * connection can take, so a link that leads back to it undoes the point:
	 * on this plugin's own test content the same article is 21 KB here and
	 * 121 KB there, before the full page fetches an image or a script.
	 *
	 * Only a link whose post actually has a lite page is moved. That takes
	 * both of the checks the lite single page makes: resolve_post(), and the
	 * supported post types, which resolve_post() does not look at. Everything
	 * else is left exactly as the
	 * publisher wrote it: a page, an archive, the homepage, a post type this
	 * plugin does not serve, and a post the filters leave out. Sending a
	 * reader to a lite address that answers "Page not found" would be worse
	 * than the heavy page they were going to get.
	 *
	 * A password-protected post is left pointing at the full site on purpose.
	 * Its lite page can only say the post is protected, while the full site
	 * can take the password.
	 *
	 * @param string $html HTML content to process.
	 * @return string The content, with internal links pointing at lite pages.
	 */
	public static function link_internal_lite_pages( string $html ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( 'a' ) ) {
			$href = $processor->get_attribute( 'href' );

			if ( ! is_string( $href ) || '' === $href || self::is_external_url( $href ) ) {
				continue;
			}

			$lite_url = self::get_lite_url_for_href( $href );

			if ( $lite_url ) {
				$processor->set_attribute( 'href', $lite_url );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Get the lite address for a link on this site, when it has one.
	 *
	 * @param string $href The link's href, absolute or site-relative.
	 * @return string|null The lite address, or null when the link has no lite page.
	 */
	private static function get_lite_url_for_href( string $href ) {
		$parts = wp_parse_url( $href );

		if ( false === $parts || empty( $parts['path'] ) ) {
			return null;
		}

		// A link into part of a page is left alone. Lite pages keep no anchor
		// targets, since wp_kses() drops the ids that headings and anchors
		// carry, so moving one would land the reader at the top of the lite
		// article instead of the place the link named.
		if ( ! empty( $parts['fragment'] ) ) {
			return null;
		}

		// Anything that is not a web address is not a post, and a scheme like
		// mailto or ftp can carry a path that would otherwise be looked up.
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

		if ( '' !== $scheme && ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return null;
		}

		// Matching the host is not enough: another port on the same host can
		// serve something else entirely.
		if ( ! empty( $parts['port'] ) && (int) $parts['port'] !== self::get_home_port() ) {
			return null;
		}

		$path = self::strip_home_path( $parts['path'] );

		if ( null === $path ) {
			return null;
		}

		$post = self::resolve_post( trim( $path, '/' ) );

		// The single template takes the post type as well, so this has to too,
		// or a link could be sent to an address that answers "Page not found".
		if ( ! $post || ! in_array( $post->post_type, self::get_supported_post_types(), true ) ) {
			return null;
		}

		$url = self::get_lite_page_url( $post );

		// A query string can carry meaning the lite page reads, so it rides along.
		if ( ! empty( $parts['query'] ) ) {
			$url .= '?' . $parts['query'];
		}

		return $url;
	}

	/**
	 * Add external link attributes to all external <a> tags in an HTML string.
	 *
	 * Adds class, target, and rel attributes to any link whose href points to
	 * a different domain.
	 *
	 * @param string $html HTML content to process.
	 * @return string Processed HTML with external link attributes added.
	 */
	public static function add_external_link_attrs( string $html ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor    = new \WP_HTML_Tag_Processor( $html );
		$open_new_tab = self::get_external_links_new_tab();

		while ( $processor->next_tag( 'a' ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( ! $href || ! self::is_external_url( $href ) ) {
				continue;
			}
			$processor->set_attribute( 'class', 'lite-site-external' );
			if ( $open_new_tab ) {
				$processor->set_attribute( 'target', '_blank' );
				$processor->set_attribute( 'rel', 'noopener noreferrer' );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Parses dynamic blocks and re-renders them.
	 *
	 * Copy of do_blocks() from wp-includes/blocks.php but targeting newspack_lite_site_post_content
	 * instead of the_content for the wpautop filter handling.
	 *
	 * @param string $content Post content.
	 * @return string Rendered content.
	 */
	public static function do_blocks( $content ) {
		$blocks = parse_blocks( $content );
		$output = '';

		foreach ( $blocks as $block ) {
			$output .= render_block( $block );
		}

		// Block content handles its own paragraph spacing, so suppress wpautop when blocks are present.
		$priority = has_filter( 'newspack_lite_site_post_content', 'wpautop' );
		if ( false !== $priority && doing_filter( 'newspack_lite_site_post_content' ) && has_blocks( $content ) ) {
			remove_filter( 'newspack_lite_site_post_content', 'wpautop', $priority );
			add_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'restore_wpautop_hook' ], $priority + 1 );
		}

		return $output;
	}

	/**
	 * Restore the wpautop hook to newspack_lite_site_post_content after do_blocks() removed it.
	 *
	 * @param string $content Post content.
	 * @return string Unchanged content.
	 */
	public static function restore_wpautop_hook( $content ) {
		add_filter( 'newspack_lite_site_post_content', 'wpautop' );
		remove_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'restore_wpautop_hook' ] );
		return $content;
	}

	/**
	 * Clean the post content for lite display.
	 *
	 * @param string $content The post content.
	 * @return string The cleaned content.
	 */
	public static function clean_content( $content ) {
		// Apply the full WP content pipeline without plugin callbacks from the_content.
		// A third-party callback on this public filter can return anything, and
		// the rest of this method needs a string.
		$filtered = apply_filters( 'newspack_lite_site_post_content', $content );
		$content  = is_string( $filtered ) ? $filtered : ( is_string( $content ) ? $content : '' );

		// The linking pass consumes every token it finds, so this is for the
		// case where a publisher has unhooked it. Running it unconditionally
		// would let it reach inside a link that pass had already built, past
		// the escaping that made the link safe.
		if ( ! has_filter( 'newspack_lite_site_post_content', [ __CLASS__, 'link_stashed_embed_urls' ] ) ) {
			$content = self::unstash_embed_urls( $content );
		}

		// Remove HTML comments. The single-token `.` with the `s` modifier stays
		// linear on an unclosed `<!--`, where alternation-based patterns
		// backtrack catastrophically and preg_replace returns null.
		$content = self::or_original( preg_replace( '/<!--.*?--!?>/s', '', $content ), $content );

		// Remove script and style tags along with their contents. wp_kses would
		// strip the tags but leave raw CSS/JS behind as text. This runs before
		// the image passes so an <img> written inside a script string cannot
		// become a Load image button for a URL that was never on the page.
		$content = self::or_original( preg_replace( '/<script.*?>.*?<\/script>/is', '', $content ), $content );
		$content = self::or_original( preg_replace( '/<style.*?>.*?<\/style>/is', '', $content ), $content );

		// This comes before the passes below because an unfinished tag would
		// run on to the next `>` in them, and take the copy in between with it.
		$content = self::remove_unfinished_markup( $content );

		$content = self::unwrap_atomic_elements( $content );

		$content = self::resolve_noscript_fallbacks( $content );

		$content = self::unwrap_truncating_elements( $content );

		// Clear the classes this plugin's own script acts on. This runs after
		// the passes above because each of them can rewrite text: a comment
		// inside a class value, say, is removed at this point rather than
		// later, where it would join `lite-image-place<!---->holder` back into
		// a reserved name after the walk had already passed over it. It runs
		// before the figure pass below, which is where the plugin adds those
		// names itself. See RESERVED_CLASSES.
		$content = self::strip_reserved_classes( $content );

		// Replace figures with lazy-load placeholders before stripping. The
		// pattern stops at a following `<figure` as well as at a closing tag,
		// so a figure left unclosed cannot swallow the content up to the next
		// figure's close. A tempered pattern would say this more directly and
		// is deliberately avoided: per-character alternation over figure
		// content exhausts the PCRE JIT stack at about 24.6 KB of content and
		// returns null, which blanks the article.
		$content = self::or_original(
			preg_replace_callback(
				'/<figure\b[^>]*>.*?(?:(?=<figure\b)|<\/figure>)/is',
				[ __CLASS__, 'figure_to_placeholder' ],
				$content
			),
			$content
		);

		// Any <img> left is one no figure wrapped, from the classic editor, a
		// custom HTML block or an imported feed item. Without this it would be
		// stripped by wp_kses() below, taking its alt text with it, and the
		// reader would never know an image had been there.
		$content = self::or_original(
			preg_replace_callback(
				'/' . self::IMG_TAG_PATTERN . '/i',
				[ __CLASS__, 'img_to_placeholder' ],
				$content
			),
			$content
		);
		// Define allowed HTML elements for text-only content.
		$allowed_html = [
			'p'          => [ 'class' => true ],
			'h1'         => [],
			'h2'         => [],
			'h3'         => [],
			'h4'         => [],
			'h5'         => [],
			'h6'         => [],
			'ul'         => [],
			'ol'         => [],
			'li'         => [],
			'blockquote' => [],
			'strong'     => [],
			'em'         => [],
			'b'          => [],
			'i'          => [],
			'a'          => [
				'href'  => true,
				'title' => true,
			],
			'br'         => [],
			'table'      => [],
			'thead'      => [],
			'tbody'      => [],
			'tfoot'      => [],
			'tr'         => [],
			'th'         => [
				'colspan' => true,
				'rowspan' => true,
				'scope'   => true,
			],
			'td'         => [
				'colspan' => true,
				'rowspan' => true,
			],
			'caption'    => [],
			'figcaption' => [],
			'div'        => [
				'class' => true,
			],
			'span'       => [
				'class'        => true,
				'data-src'     => true,
				'data-srcset'  => true,
				'data-alt'     => true,
				'data-caption' => true,
				'data-width'   => true,
				'data-height'  => true,
			],
			'button'     => [
				'class' => true,
				'type'  => true,
			],
		];

		/**
		 * Filters the elements and attributes that lite page content keeps.
		 *
		 * Lets a plugin whose blocks render on lite pages keep the markup its
		 * own script relies on, such as data attributes. It runs just before
		 * wp_kses(), after scripts and styles are removed and figures holding
		 * an image are turned into placeholders, so additions can't bring
		 * those back. Nor can they keep the tags that
		 * unwrap_atomic_elements(), resolve_noscript_fallbacks() and
		 * unwrap_truncating_elements() remove. The single template still
		 * passes the result through wp_kses_post(), which bounds what reaches
		 * a lite single page; other callers of clean_content() get exactly
		 * this list.
		 *
		 * @param array $allowed_html Allowed elements and their attributes, in wp_kses() form.
		 */
		$filtered_html = apply_filters( 'newspack_lite_site_allowed_html', $allowed_html );

		// Same reasoning as the content filter above. A callback returning a
		// string makes wp_kses_attr() index it as a string offset and throw;
		// returning a scalar silently strips every tag on the page.
		$allowed_html = is_array( $filtered_html ) ? $filtered_html : $allowed_html;

		// Strip all HTML except allowed elements.
		$content = wp_kses( $content, $allowed_html );

		// Close what the content left open, and drop a closing tag with no
		// opening one. `wpautop` writes a stray `</p>` after a figure that was
		// never closed, and the allowlist keeps a closing tag whose opening tag
		// it has just removed. This runs before the empty-paragraph pass below
		// so a paragraph that balancing leaves empty is removed with the rest.
		$content = force_balance_tags( $content );

		// Clean up any empty paragraphs.
		$content = self::or_original( preg_replace( '/<p>\s*<\/p>/', '', $content ), $content );

		return self::add_external_link_attrs( self::link_internal_lite_pages( $content ) );
	}

	/**
	 * Take the address out of an unresolved embed's wrapper and stash it.
	 *
	 * A lite page renders an embed block without reaching the provider, so
	 * the block falls back to printing its address inside the embed wrapper.
	 * As text that address is no use to a reader: it names a destination the
	 * page won't take them to. Wrapping it in an anchor costs nothing and
	 * leaves the page honest: an embed either degrades to a link or is
	 * dropped.
	 *
	 * Only a wrapper holding nothing but one address is touched. A resolved
	 * embed holds an iframe, which wp_kses() drops, and that is the other
	 * half of the same rule.
	 *
	 * This is the first of two passes. It takes the address out of the wrapper
	 * and leaves a token of its own in place, so that every callback that runs
	 * afterwards sees an opaque run of upper-case letters and digits rather
	 * than an address it might rewrite. link_stashed_embed_urls() turns the
	 * token into the finished link once the chain is done.
	 *
	 * Splitting it this way is what keeps the link honest. Reading the address
	 * early is not enough on its own: wptexturize rewrites a double hyphen in
	 * the text as an en dash, do_shortcode expands a bracketed tag inside it,
	 * and capital_P_dangit rewrites one spelling of WordPress in both the text
	 * and the address. A token survives all three.
	 *
	 * Runs at priority 9, registered after do_blocks so it reads rendered
	 * blocks, and again at 12 for a wrapper a shortcode built at 11.
	 *
	 * @param string $content Post content.
	 * @return string Content with embed addresses stashed.
	 */
	public static function stash_embed_urls( string $content ): string {
		$stashed = preg_replace_callback(
			self::EMBED_WRAPPER_PATTERN,
			static function ( $matches ) {
				// Only the five entities an escape in this pipeline can have
				// produced. Decoding every named entity would put characters
				// in the address that the publisher did not write.
				$url = wp_specialchars_decode( $matches[3], ENT_QUOTES );

				return $matches[1] . $matches[2] . self::EMBED_TOKEN_OPEN
					. bin2hex( $url )
					. self::EMBED_TOKEN_CLOSE . $matches[4] . $matches[5];
			},
			$content
		);

		// A pattern failure returns null. Handing back the content unchanged
		// costs a link; casting null to a string would cost the article.
		return null === $stashed ? $content : $stashed;
	}

	/**
	 * Turn each stashed address into a link.
	 *
	 * Runs after the last callback this plugin registers on the chain, so none
	 * of them can rewrite the destination or the text the reader sees. A
	 * callback a publisher adds at 21 or later runs after this one and does
	 * see a finished link.
	 *
	 * @param string $content Post content.
	 * @return string Content with the stashed addresses linked.
	 */
	public static function link_stashed_embed_urls( string $content ): string {
		$linked = preg_replace_callback(
			self::EMBED_TOKEN_PATTERN,
			static function ( $matches ) {
				$url  = self::decode_embed_token( $matches[1] );
				$safe = esc_url_raw( $url );

				// An address esc_url_raw() refuses outright, a scheme it does
				// not allow, is shown as text rather than linked to nowhere.
				if ( '' === $safe ) {
					return esc_html( $url );
				}

				// esc_url() both encodes and drops. Encoding changes how the
				// address is spelled and not where it goes, so the address as
				// written is still the honest thing to show. Dropping does
				// change where it goes, and then the reader should see what
				// they will get. Decoding tells the two apart.
				$text = rawurldecode( $safe ) === $url ? $url : $safe;

				return sprintf(
					'<a href="%s">%s</a>',
					esc_url( $url ),
					esc_html( $text )
				);
			},
			$content
		);

		return null === $linked ? $content : $linked;
	}

	/**
	 * Put a stashed address back as plain text.
	 *
	 * The safety net for a token that reaches the end of the chain with no
	 * link made, which happens when a publisher unhooks the linking pass. An
	 * address as text is what a lite page showed before either pass existed; a
	 * token on the page would be worse than both.
	 *
	 * clean_content() calls this only when the linking pass is absent. It must
	 * not run alongside that pass, which has already turned every token into a
	 * link by then: a sentinel inside a real address survives esc_url(), and
	 * substituting over it here would rewrite a destination that was correct.
	 *
	 * @param string $content Post content.
	 * @return string Content with any stashed address back as text.
	 */
	private static function unstash_embed_urls( string $content ): string {
		$plain = preg_replace_callback(
			self::EMBED_TOKEN_PATTERN,
			static function ( $matches ) {
				return esc_html( self::decode_embed_token( $matches[1] ) );
			},
			$content
		);

		return null === $plain ? $content : $plain;
	}

	/**
	 * Read an address back out of a stash token.
	 *
	 * @param string $hex The token's hexadecimal body.
	 * @return string The address, or an empty string when it cannot be read.
	 */
	private static function decode_embed_token( string $hex ): string {
		$url = hex2bin( $hex );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Put each top-level table in its own horizontal scroller.
	 *
	 * Called by the templates on already-sanitized markup, so the wrapper's own
	 * attributes do not depend on what a kses allowlist happens to permit. A
	 * wide table has to be able to overflow its column while staying a table,
	 * so assistive technology still reads it as one, and the scroller is
	 * focusable so it can be scrolled from the keyboard.
	 *
	 * Only outermost tables are wrapped: wrapping a nested one would close the
	 * div inside the outer table, which the HTML parser drops, leaving the
	 * wrapper open over the rest of the article.
	 *
	 * @param string $html Sanitized markup.
	 * @return string
	 */
	public static function wrap_tables_for_scrolling( string $html ): string {
		if ( ! preg_match_all( '/<\/?table\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$depth  = 0;
		$spans  = [];
		$opened = 0;

		foreach ( $matches[0] as $match ) {
			$is_close = '/' === $match[0][1];

			// <table /> survives sanitization and closes nothing, so counting it
			// as an open would strand the walk and unwrap every later table.
			if ( ! $is_close && preg_match( '/\/\s*>$/', $match[0] ) ) {
				continue;
			}

			if ( ! $is_close ) {
				if ( 0 === $depth ) {
					$opened = $match[1];
				}
				++$depth;
				continue;
			}

			if ( 0 === $depth ) {
				continue;
			}

			--$depth;
			if ( 0 === $depth ) {
				$spans[] = [ $opened, $match[1] + strlen( $match[0] ) ];
			}
		}

		foreach ( array_reverse( $spans ) as $span ) {
			list( $from, $to ) = $span;
			$html              = substr( $html, 0, $from )
				. sprintf(
					// The tab stop and the label are added by the page's own
					// script, and only to a table that actually overflows. A
					// two-column table on a phone does not, and announcing
					// scrolling that cannot happen, behind an extra tab stop,
					// is worse than saying nothing.
					'<div class="lite-table-scroll" data-scroll-label="%s">',
					esc_attr__( 'Table, scrolls sideways', 'newspack-lite-site' )
				)
				. substr( $html, $from, $to - $from )
				. '</div>'
				. substr( $html, $to );
		}

		return $html;
	}

	/**
	 * Fall back to the original string when a preg_* call fails.
	 *
	 * A pattern that hits a PCRE limit returns null, and passing that on blanks
	 * the article — on the page a reader reaches when everything else is down.
	 *
	 * The parameters stay loosely typed on purpose, though clean_content() now
	 * coerces its content to a string before the first call, so the non-string
	 * branch should be unreachable. It is kept because the cost is a single
	 * is_string() and the failure it guards against is a fatal on the page a
	 * reader reaches when everything else is already down.
	 *
	 * @param string|null $result   The preg_* result.
	 * @param mixed       $original The string passed in.
	 * @return string
	 */
	private static function or_original( $result, $original ): string {
		if ( is_string( $result ) ) {
			return $result;
		}

		return is_string( $original ) ? $original : '';
	}

	/**
	 * Take out markup that never finishes, and keep the copy after it.
	 *
	 * From WordPress 7.2, wp_kses() drops the rest of the article when it meets
	 * a tag or comment with no end. Posts do not have to be broken to contain
	 * one: wptexturize() curls the closing quote of any attribute with a `>` in
	 * it, so a link titled "Snow > rain" arrives here without its closing quote.
	 *
	 * A quoted value that seems to hold a tag counts as unfinished, because the
	 * likelier reading is a missing quote that has run into the next tag.
	 *
	 * No `<` is left directly before a tag, so that a later pass that removes
	 * the tag cannot join the `<` to the text after it and build a new one.
	 *
	 * @param string $html Post content.
	 * @return string Content in which every tag ends.
	 */
	private static function remove_unfinished_markup( string $html ): string {
		// Quotes only mark out a value straight after an `=`. Elsewhere, as in
		// an unquoted value, they are ordinary characters.
		$finished_tag = '<\/?[a-z](?:[^<>=]++'
			. '|=\s*+"(?:[^"<]++|<(?![a-z\/!]))*+"'
			. '|=\s*+\'(?:[^\'<]++|<(?![a-z\/!]))*+\''
			. '|=(?!\s*+["\']))*+>';

		// Finished tags are matched only to be skipped, so whatever the other
		// alternatives match is unfinished. In order: a comment, a tag, a `</`
		// that does not close a tag, and a `<`, `<?`, `<!` or `<!-` directly
		// before another `<`. Browsers read that `</` as a comment, which hides
		// the copy up to the next `>`.
		$pattern = '/' . $finished_tag . '(*SKIP)(*FAIL)|<!--|<\/?[a-z][^<>]*+>?|<\/(?![a-z>])|<(?:\?|!-?)?(?=<)/i';

		return self::or_original(
			preg_replace_callback(
				$pattern,
				static function ( array $matches ): string {
					// Without a quoted value it is more likely a less-than
					// sign that belongs to the copy.
					$is_markup = '<!--' === $matches[0] || preg_match( '/=\s*["\']/', $matches[0] );

					return $is_markup ? '' : '&lt;' . substr( $matches[0], 1 );
				},
				$html
			),
			$html
		);
	}

	/**
	 * Remove the wrapper tags of elements that can end the article early.
	 *
	 * From WordPress 7.2, wp_kses() drops everything after one of these when it
	 * is left open or its contents do not balance. Only the tags go: their
	 * contents are cleaned like any other markup.
	 *
	 * This follows resolve_noscript_fallbacks(), which needs the noscript tags.
	 *
	 * @param string $html Post content.
	 * @return string Content with those wrappers removed.
	 */
	private static function unwrap_truncating_elements( string $html ): string {
		return self::or_original(
			preg_replace( '/<\/?(?:noscript|svg|math|template|plaintext)\b[^>]*>/i', '', $html ),
			$html
		);
	}

	/**
	 * Remove the wrapper tags of elements the HTML parser treats as atomic.
	 *
	 * WP_HTML_Tag_Processor consumes TITLE, TEXTAREA, IFRAME, XMP, NOEMBED and
	 * NOFRAMES together with everything inside them, so strip_reserved_classes()
	 * never visits markup nested in one and cannot clear a class there. kses
	 * then drops the wrapper and keeps the children, which is how a forged
	 * placeholder hidden in a <textarea> reached the reader complete, from a
	 * post any contributor can write or a feed item this plugin imported. An
	 * unterminated wrapper is worse: the parser stops at it, so every tag after
	 * it goes unvisited too.
	 *
	 * Only the wrapper tags go, not their contents, which is what kses does to
	 * these elements anyway, so nothing a reader would have seen is lost. Their
	 * contents become ordinary markup that the walk can reach.
	 *
	 * script and style are absent on purpose: they are removed whole, contents
	 * and all, before this runs.
	 *
	 * @param string $html Post content.
	 * @return string Content with those wrappers removed.
	 */
	private static function unwrap_atomic_elements( string $html ): string {
		return self::or_original(
			preg_replace( '/<\/?(?:title|textarea|iframe|xmp|noembed|noframes|script|style)\b[^>]*>/i', '', $html ),
			$html
		);
	}

	/**
	 * Remove this plugin's own control classes from incoming content.
	 *
	 * Everything a placeholder is made of -- a container with data-src, a
	 * classed button -- passes wp_kses(), so post content and imported feed
	 * items can write one. The lite page's script would then act on it and a
	 * reader's tap would fetch whatever host it named, from the page whose
	 * promise is that nothing third-party loads unasked.
	 *
	 * Scoping the script's selector cannot fix that: a class is not
	 * provenance. Clearing these names before any pass adds them is what makes
	 * a placeholder on the page one this plugin built.
	 *
	 * @param string $html Post content.
	 * @return string Content with the reserved classes cleared.
	 */
	public static function sanitize_fragment( string $html ): string {
		return wp_kses_post( self::strip_reserved_classes( $html ) );
	}

	/**
	 * Remove this plugin's own control classes from incoming content.
	 *
	 * @param string $html HTML to clean.
	 * @return string The HTML, with this plugin's control classes gone.
	 */
	private static function strip_reserved_classes( string $html ): string {
		// Gate on something that cannot be written any other way. A class
		// VALUE can spell a reserved name with character references, as
		// lite&#45;image-placeholder, which kses later decodes back into the
		// real name -- so a test for the name itself is evadable. An attribute
		// NAME is never entity-decoded, so `class` is always spelled out.
		if ( false === stripos( $html, 'class' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			foreach ( self::RESERVED_CLASSES as $class ) {
				if ( true === $processor->has_class( $class ) ) {
					$processor->remove_class( $class );
				}
			}
		}

		$html = $processor->get_updated_html();

		// The walk and kses do not always read the same markup, and where they
		// disagree the reader gets kses's reading. An unterminated <script>
		// pauses the processor at an incomplete token and everything after it
		// goes unwalked; a `>` inside a quoted attribute hides a tag from the
		// processor that kses later treats as real markup. Either way a
		// reserved name can still be in the string. The walk above is what
		// catches a name spelled with character references, which this cannot
		// see; this is what catches the markup the walk never reached.
		//
		// Only class attribute values are touched. The names are ordinary
		// words, and sweeping the whole document for them cut them out of
		// prose and out of any address that happened to contain one.
		return self::or_original(
			preg_replace_callback(
				'/\bclass\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i',
				static function ( $matches ) {
					$value = $matches[1];

					foreach ( self::RESERVED_CLASSES as $class ) {
						$value = self::or_original(
							preg_replace( '/' . preg_quote( $class, '/' ) . '/i', '', $value ),
							$value
						);
					}

					return 'class=' . $value;
				},
				$html
			),
			$html
		);
	}

	/**
	 * Resolve <noscript> image fallbacks before the image passes run.
	 *
	 * Lazy loaders emit the real image twice: once lazily, and once inside a
	 * <noscript> for readers without JavaScript. A browser shows one. kses
	 * strips the wrapper and keeps the contents, so without this the reader
	 * gets two placeholders and two Load image buttons for one photograph.
	 *
	 * The fallback is only dropped when another image survives outside it. If
	 * the <noscript> holds the only image, the wrapper alone is removed, which
	 * is what kses did before.
	 *
	 * @param string $html Post content.
	 * @return string Content with the duplicate fallbacks resolved.
	 */
	private static function resolve_noscript_fallbacks( string $html ): string {
		if ( false === stripos( $html, '<noscript' ) ) {
			return $html;
		}

		// A lazy loader that keeps the real file on an attribute this plugin
		// does not read, such as Optimole's data-opt-src, leaves nothing here
		// but a stub: a transparent pixel in src. The only real copy of the
		// image is the one inside the fallback. Judged on sources alone the
		// two never match, so the reader is offered both, and one of the two
		// buttons fetches the pixel. Where an image carries nothing but a
		// stub and a fallback follows it, the fallback is the image.
		$html = self::or_original(
			preg_replace_callback(
				'/<img\b[^>]*>\s*<noscript\b[^>]*>(.*?)<\/noscript>/is',
				[ __CLASS__, 'prefer_fallback_over_stub' ],
				$html
			),
			$html
		);

		// The sources already on the page outside any fallback. A lazy loader
		// writes the real file into a data attribute out here and into src
		// inside the fallback, so both kinds of attribute are collected for
		// the two to match.
		$outside = self::or_original( preg_replace( '/<noscript\b[^>]*>.*?<\/noscript>/is', '', $html ), $html );
		$sources = self::image_sources_in( $outside );

		// Each fallback is judged on its own. One that repeats an image the
		// reader is already being offered is a duplicate and goes; one holding
		// anything else is the only copy of it on the page, so its contents
		// stay. Testing the page as a whole would drop a noscript-only
		// evacuation map because some unrelated photograph appeared above it.
		$resolved = preg_replace_callback(
			'/<noscript\b[^>]*>(.*?)<\/noscript>/is',
			static function ( array $matches ) use ( $sources ): string {
				$inner = $matches[1];

				foreach ( self::image_sources_in( $inner ) as $source ) {
					if ( in_array( $source, $sources, true ) ) {
						return '';
					}
				}

				return $inner;
			},
			$html
		);

		return self::or_original( $resolved, $html );
	}

	/**
	 * Replace a stub image and the fallback after it with the fallback.
	 *
	 * The stub's description is carried across when the fallback has none of
	 * its own, since the alt text is usually on the tag the editor wrote
	 * rather than on the one the lazy loader generated.
	 *
	 * @param array $matches Match array; [0] is the image and its fallback, [1] the fallback's contents.
	 * @return string The fallback's contents, or the pair unchanged.
	 */
	private static function prefer_fallback_over_stub( array $matches ): string {
		$stub = self::parse_image_attrs( $matches[0] );

		if ( ! $stub['found'] || ! self::has_only_stub_sources( $stub ) ) {
			return $matches[0];
		}

		$inner    = $matches[1];
		$fallback = self::parse_image_attrs( $inner );

		if ( ! $fallback['found'] ) {
			return $matches[0];
		}

		if ( null === $fallback['alt'] && is_string( $stub['alt'] ) && '' !== $stub['alt'] ) {
			$processor = new \WP_HTML_Tag_Processor( $inner );

			if ( $processor->next_tag( [ 'tag_name' => 'IMG' ] ) ) {
				$processor->set_attribute( 'alt', $stub['alt'] );
				$inner = $processor->get_updated_html();
			}
		}

		return $inner;
	}

	/**
	 * Whether every source an image carries is an inline stub.
	 *
	 * A lazy loader's placeholder is a `data:` pixel. An image whose sources
	 * are all of that kind has no real file behind it on this page.
	 *
	 * @param array $image Attributes from parse_image_attrs().
	 * @return bool True when the image carries at least one source and all of them are inline.
	 */
	private static function has_only_stub_sources( array $image ): bool {
		$found = false;

		foreach ( self::IMAGE_SOURCE_PAIRS as $pair ) {
			foreach ( $pair as $name ) {
				if ( '' === $name ) {
					continue;
				}

				$value = self::browser_url_value( (string) $image[ str_replace( '-', '_', $name ) ] );

				if ( '' === $value ) {
					continue;
				}

				$found = true;

				if ( 0 !== stripos( $value, 'data:' ) ) {
					return false;
				}
			}
		}

		return $found;
	}

	/**
	 * Every source the images in a fragment could load, as written.
	 *
	 * Raw values rather than vetted ones: this answers whether two tags point
	 * at the same file, which is a question about the markup, not about what
	 * the reader should be served.
	 *
	 * @param string $html A fragment.
	 * @return string[] Source values, in no particular order.
	 */
	private static function image_sources_in( string $html ): array {
		if ( false === stripos( $html, '<img' ) ) {
			return [];
		}

		$sources   = [];
		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( [ 'tag_name' => 'IMG' ] ) ) {
			foreach ( self::IMAGE_SOURCE_PAIRS as $pair ) {
				foreach ( $pair as $name ) {
					if ( '' === $name ) {
						continue;
					}

					$value = $processor->get_attribute( $name );

					if ( is_string( $value ) ) {
						$value = self::browser_url_value( $value );

						if ( '' !== $value ) {
							$sources[] = $value;
						}
					}
				}
			}
		}

		return $sources;
	}

	/**
	 * Give a table figure's caption to the table itself.
	 *
	 * The allowlist keeps `figcaption` but drops `figure`, so a Table block's
	 * caption reaches the reader as loose text after the table with nothing
	 * tying the two together. A screen reader announces the table and then,
	 * separately, a sentence. `caption` is the element that belongs to a
	 * table, and the allowlist already keeps it.
	 *
	 * A table that captions itself keeps its own; only a figure's caption is
	 * moved, and only into a table that has none.
	 *
	 * @param string $figure_html A figure known to hold a table.
	 * @return string The figure with its caption moved into the table.
	 */
	private static function table_caption_from_figure( string $figure_html ): string {
		if ( ! preg_match( '/<figcaption[^>]*>(.*?)<\/figcaption>/is', $figure_html, $caption ) ) {
			return $figure_html;
		}

		if ( preg_match( '/<table\b[^>]*>\s*<caption\b/i', $figure_html ) ) {
			return $figure_html;
		}

		$without = self::or_original(
			preg_replace( '/<figcaption[^>]*>.*?<\/figcaption>/is', '', $figure_html ),
			$figure_html
		);

		$inner = $caption[1];

		$moved = preg_replace_callback(
			'/<table\b[^>]*>/i',
			static function ( array $matches ) use ( $inner ): string {
				return $matches[0] . '<caption>' . $inner . '</caption>';
			},
			$without,
			1
		);

		return self::or_original( $moved, $figure_html );
	}

	/**
	 * Convert a <figure> element into a lazy-load image placeholder.
	 *
	 * @param array $matches Regex match array; $matches[0] is the full <figure> HTML.
	 * @return string Placeholder HTML, the figure unchanged if it holds no
	 *                image, or an empty string if the image is furniture.
	 */
	private static function figure_to_placeholder( array $matches ): string {
		$figure_html = $matches[0];

		// A match that stopped at a following `<figure` has no closing tag, so
		// where this figure ends is a guess. Replacing it would delete whatever
		// the guess took in: the prose between the two figures, and the second
		// figure's own image and caption. Leave it to the passes below.
		if ( ! preg_match( '/<\/figure\s*>$/i', $figure_html ) ) {
			return $figure_html;
		}

		// The block editor wraps a table in a figure. An image in any cell would
		// otherwise turn the whole table, cell text and all, into one placeholder.
		if ( preg_match( '/<table\b/i', $figure_html ) ) {
			return self::table_caption_from_figure( $figure_html );
		}

		// parse_image_attrs() reads the first <img>, and the decorative test
		// speaks only for that one. A figure can hold more: a tracking pixel
		// ahead of the photograph is routine in syndicated and imported
		// markup, and deleting the figure would take the photograph and the
		// caption with it. Drop the decorative ones and judge what is left.
		$remaining = $figure_html;

		while ( true ) {
			$image  = self::parse_image_attrs( $remaining );
			$source = self::pick_image_source( $image );

			if ( '' === $source['src'] ) {
				return $figure_html;
			}

			if ( ! self::is_decorative_image( $image, $source['declared'] ) ) {
				break;
			}

			$without = preg_replace( '/' . self::IMG_TAG_PATTERN . '/i', '', $remaining, 1 );

			// Nothing else to offer, so the figure goes. Without it a beacon
			// wrapped in a figure keeps its URL on the page with a button
			// inviting the tap.
			if ( null === $without || ! preg_match( '/<img\b/i', $without ) ) {
				return '';
			}

			$remaining = $without;
		}

		$caption = '';
		if ( preg_match( '/<figcaption[^>]*>(.*?)<\/figcaption>/is', $figure_html, $cap_match ) ) {
			$caption = trim( wp_strip_all_tags( $cap_match[1] ) );
		}

		return self::wrap_placeholder_in_figure_link(
			$remaining,
			self::build_image_placeholder( $source, $image, $caption )
		);
	}

	/**
	 * Escape a link a reader will be sent to, refusing one that would move.
	 *
	 * @param string $href The href as the markup wrote it.
	 * @return string The escaped href, or an empty string when it is not safe.
	 */
	private static function safe_link_href( string $href ): string {
		$href = self::browser_url_value( $href );

		if ( '' === $href ) {
			return '';
		}

		// The same rule safe_image_src() applies, and for the same reason:
		// esc_url() does not reject a document-relative path, it moves it.
		// photo.jpg becomes http://photo.jpg, a registrable host the publisher
		// never wrote, which the external-link pass then decorates and opens
		// in a new tab.
		$has_scheme = 1 === preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $href );

		if ( ! $has_scheme && ! in_array( $href[0], [ '/', '#', '?' ], true ) ) {
			return '';
		}

		return esc_url( $href );
	}

	/**
	 * Carry a figure's own link over to the placeholder that replaces it.
	 *
	 * The block editor puts the anchor inside the figure, so replacing the
	 * figure would take the link with it. The bare path keeps a link for free,
	 * since its pattern matches the <img> alone and leaves the anchor around
	 * it in place; this is the same outcome for the markup the block editor
	 * writes. The whole placeholder goes inside the anchor, which is the shape
	 * the page's script already reads: a tap anywhere in it loads the image,
	 * and the link works once the image is there.
	 *
	 * Only an anchor wrapping the image counts. A photo credit in the caption
	 * is a link in the caption, not a link on the image. An anchor carrying a
	 * '>' inside an attribute value is left alone, as elsewhere in this class,
	 * which costs the link and nothing else.
	 *
	 * @param string $figure_html The full <figure> HTML being replaced.
	 * @param string $placeholder The placeholder built from its image.
	 * @return string The placeholder, wrapped in the figure's link if it had one.
	 */
	private static function wrap_placeholder_in_figure_link( string $figure_html, string $placeholder ): string {
		$pattern = '/<a\b[^>]*\bhref\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)[^>]*>\s*<img\b/i';

		if ( ! preg_match( $pattern, $figure_html, $matches ) ) {
			return $placeholder;
		}

		$href = self::safe_link_href( trim( $matches[1], '"\'' ) );

		// esc_url() empties an href the page must not link to, and an empty one
		// would point the reader at the page they are already on.
		if ( '' === $href ) {
			return $placeholder;
		}

		return sprintf( '<a href="%s">%s</a>', $href, $placeholder );
	}

	/**
	 * Convert a bare <img> element into a lazy-load image placeholder.
	 *
	 * Runs after the figure pass, so every image this sees is one no figure
	 * wrapped: the classic editor, a custom HTML block, or an imported feed
	 * item. Without it wp_kses() would drop the image and its alt text, and
	 * the page would give no sign that an image had been there at all.
	 *
	 * @param array $matches Regex match array; $matches[0] is the full <img> tag.
	 * @return string Placeholder HTML, the tag unchanged if it cannot be read,
	 *                or an empty string if there is nothing a reader could load.
	 */
	private static function img_to_placeholder( array $matches ): string {
		$image = self::parse_image_attrs( $matches[0] );

		// IMG_TAG_PATTERN stops at the first '>', so a '>' inside a quoted
		// attribute hands the parser a truncated tag it cannot read. Give the
		// match back for wp_kses() to remove.
		if ( ! $image['found'] ) {
			return $matches[0];
		}

		$source = self::pick_image_source( $image );

		// Nothing a reader could load. Better no box than a button that
		// fetches the page itself.
		if ( '' === $source['src'] ) {
			return '';
		}

		if ( self::is_decorative_image( $image, $source['declared'] ) ) {
			return '';
		}

		return self::build_image_placeholder( $source, $image, '' );
	}

	/**
	 * Decide whether an image is furniture rather than content.
	 *
	 * An empty alt does not qualify, though it is tempting. get_image_tag()
	 * writes alt="" into every classic editor insert whose attachment has no
	 * alt text, so an undescribed news photograph arrives here looking exactly
	 * like a decorative one, and deleting it is the bug this pass exists to
	 * fix. What does qualify is a Cover block's background and a beacon.
	 *
	 * @param array $image                 Attributes from parse_image_attrs().
	 * @param bool  $size_describes_source True when the declared size belongs to
	 *                                     the source the reader would be offered.
	 * @return bool Whether to leave the image out of the page.
	 */
	private static function is_decorative_image( array $image, bool $size_describes_source = true ): bool {
		// A Cover block's background, dropped by decision rather than by
		// necessity. The lite page loads no block CSS, so a placeholder here
		// would not in fact sit on top of anything; a Cover hero simply does
		// not get a box, which is what the guide tells publishers.
		if ( $image['has_cover_class'] ) {
			return true;
		}

		// Past here the test is the declared size, so it is only worth asking
		// when that size belongs to the source the reader would be offered.
		if ( ! $size_describes_source ) {
			return false;
		}

		// A beacon declares a tiny size. One edge is enough: no photograph is
		// four pixels wide, and spacers come through as 1x100 as often as 1x1.
		// Zero is excluded, because that is what a broken or missing dimension
		// looks like coming out of an importer, not what a beacon writes.
		foreach ( [ 'width', 'height' ] as $side ) {
			if ( null !== $image[ $side ] && $image[ $side ] > 0 && $image[ $side ] <= self::TRACKING_PIXEL_MAX_SIZE ) {
				return true;
			}
		}

		return self::has_beacon_style( $image['style'] );
	}

	/**
	 * Whether a style attribute sizes an image like a beacon.
	 *
	 * Zero counts here, unlike the width and height attributes: nobody writes
	 * style="width:0" by accident, while width="0" is ordinary importer
	 * breakage. Only px and unitless lengths are read, so a 1em icon is left
	 * alone.
	 *
	 * @param string $style Style attribute value.
	 * @return bool Whether the image is sized like a beacon.
	 */
	private static function has_beacon_style( string $style ): bool {
		foreach ( explode( ';', $style ) as $declaration ) {
			$parts = explode( ':', $declaration, 2 );

			if ( count( $parts ) < 2 ) {
				continue;
			}

			// Compared whole, so a min-width:0 reset is not a beacon.
			$property = strtolower( trim( $parts[0] ) );
			$value    = strtolower( trim( $parts[1] ) );

			if ( ! in_array( $property, [ 'width', 'height' ], true ) ) {
				continue;
			}

			// !important is not part of the length. Left on, it reads as part
			// of the unit, and `width:1px !important` stops looking like a
			// beacon.
			$without_important = preg_replace( '/!\s*important\s*$/', '', $value );
			$value             = trim( is_string( $without_important ) ? $without_important : $value );

			// A length may be written without its leading zero, as .5px.
			if ( '' === $value || ( ! ctype_digit( $value[0] ) && '.' !== $value[0] ) ) {
				continue;
			}

			$unit = trim( ltrim( $value, '0123456789.' ) );

			if ( '' !== $unit && 'px' !== $unit ) {
				continue;
			}

			if ( (float) $value <= (float) self::TRACKING_PIXEL_MAX_SIZE ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Choose the source and srcset a reader should load, escaped for output.
	 *
	 * A lazy loader parks a stub on src -- a one-pixel data: URI, or a
	 * placeholder gif file -- and puts the real image on data-src, a
	 * vendor-prefixed variant, or a srcset. Reading src alone hands the reader
	 * a transparent pixel where the photograph was.
	 *
	 * The two are chosen as a pair. Per the HTML standard a srcset candidate
	 * REPLACES src rather than supplementing it, so a stub srcset beside a
	 * vetted src is what the browser would actually load. Keeping each srcset
	 * with the source attribute it was written next to is what stops that.
	 *
	 * @param array $image Attributes from parse_image_attrs().
	 * @return array{src:string,srcset:string,declared:bool} Escaped values, empty
	 *               when unusable; declared says whether the tag's own width,
	 *               height and style describe the source that was chosen.
	 */
	private static function pick_image_source( array $image ): array {
		$pairs = [
			[ 'data_src', 'data_srcset' ],
			[ 'data_lazy_src', 'data_lazy_srcset' ],
			[ 'data_original', '' ],
			[ 'src', 'srcset' ],
		];

		foreach ( $pairs as $pair ) {
			list( $src_key, $srcset_key ) = $pair;

			// width, height and style describe the tag's own src. When the
			// source comes from a loader attribute instead, they describe
			// whatever stub the loader parked in src, and say nothing about
			// the file the reader would get.
			$declared = 'src' === $src_key;

			$srcset = '' === $srcset_key ? '' : self::safe_image_srcset( $image[ $srcset_key ] );
			$src    = self::safe_image_src( $image[ $src_key ] );

			if ( '' !== $src ) {
				return [
					'src'      => $src,
					'srcset'   => $srcset,
					'declared' => $declared,
				];
			}

			// No usable source attribute, but its srcset may carry one.
			if ( '' !== $srcset_key ) {
				$src = self::first_srcset_url( $image[ $srcset_key ] );

				if ( '' !== $src ) {
					return [
						'src'      => $src,
						'srcset'   => $srcset,
						'declared' => $declared,
					];
				}
			}
		}

		// Last, a small inline image. It needs no request at all, which makes
		// it real content when it is all there is, and a stub when it is not.
		foreach ( [ 'data_src', 'src' ] as $key ) {
			$src = self::safe_data_image_src( $image[ $key ] );

			if ( '' !== $src ) {
				return [
					'src'      => $src,
					'srcset'   => '',
					'declared' => 'src' === $key,
				];
			}
		}

		return [
			'src'      => '',
			'srcset'   => '',
			'declared' => true,
		];
	}

	/**
	 * A URL as the browser will read it.
	 *
	 * Browsers drop tab, carriage return and line feed from a URL before
	 * requesting it, so the string this plugin judges has to be the string the
	 * browser will fetch. Without this, a source written as
	 * `da&#10;ta:image/svg+xml;base64,...` fails the scheme test, passes as a
	 * document-relative path, and the browser puts the `data:` scheme back,
	 * past both the SVG rule and the inline size budget. The parser decodes
	 * the entity, so the whitespace is real by the time it is read here.
	 *
	 * @param string $src Raw source value.
	 * @return string The value with browser-ignored whitespace removed.
	 */
	private static function browser_url_value( string $src ): string {
		// Tab, carriage return and line feed go from anywhere in the value.
		$src = str_replace( [ "\t", "\r", "\n" ], '', $src );

		// And every C0 control and space goes from both ends, as the URL
		// parser trims them. trim()'s own default list stops at \x0B, so a
		// form feed written as &#12; would otherwise survive, break the scheme
		// test below, and be put back by the browser.
		return trim( $src, "\x00..\x20" );
	}

	/**
	 * Escape an image source for an attribute, or reject it.
	 *
	 * @param string $src Raw source value.
	 * @return string Escaped source, or an empty string.
	 */
	private static function safe_image_src( string $src ): string {
		$src = self::browser_url_value( $src );

		if ( '' === $src ) {
			return '';
		}

		// A scheme is a letter followed by letters, digits, +, - or . and a
		// colon. Testing for any colon instead would send a relative path like
		// 2026:03:photo.jpg to esc_url(), which reads the first segment as a
		// scheme and empties the whole value.
		$has_scheme = 1 === preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $src );

		// Relative to the document, and the document is the lite page rather
		// than the article: /lite/2026/03/story resolves images/flood.jpg to
		// /lite/2026/03/images/flood.jpg, which is nothing. A feed item's
		// relative paths belong to the partner's site and never resolve here
		// at all. Either way the reader taps Load image and gets a 404, so
		// there is nothing to offer. safe_image_srcset() already rejects these,
		// and src and srcset should agree about what a source is. Root-relative
		// and absolute paths are unaffected. A leading backslash is excluded
		// because browsers normalize \\host to //host.
		if ( ! $has_scheme && ! in_array( $src[0], [ '/', '#', '?', '\\' ], true ) ) {
			return '';
		}

		return esc_url( $src );
	}

	/**
	 * Escape a small inline data: image, which esc_url() will not pass.
	 *
	 * Because data: is not in wp_allowed_protocols(), esc_url() empties it. A
	 * small inline raster image is worth keeping, since it needs no request at
	 * all. A large one is not: see DATA_IMAGE_MAX_LENGTH. SVG is left out
	 * whatever its size, since it is markup, and an <img> is not where this
	 * plugin wants to discover how a given browser treats it.
	 *
	 * @param string $src Raw source value.
	 * @return string Escaped source, or an empty string.
	 */
	private static function safe_data_image_src( string $src ): string {
		$src = self::browser_url_value( $src );

		if ( 0 !== stripos( $src, 'data:image/' ) || 0 === stripos( $src, 'data:image/svg' ) ) {
			return '';
		}

		$escaped = esc_attr( $src );

		// Measured after escaping, which is what the page actually carries.
		if ( strlen( $escaped ) > self::DATA_IMAGE_MAX_LENGTH ) {
			return '';
		}

		return $escaped;
	}

	/**
	 * Rebuild a srcset from candidates this plugin would accept as a source.
	 *
	 * The placeholder's data-src is checked with esc_url(), but data-srcset was
	 * copied through with nothing but attribute escaping. Per the HTML standard
	 * a srcset candidate REPLACES src rather than supplementing it, so an
	 * unvetted candidate here is the image the browser actually loads.
	 *
	 * What this does and does not buy: esc_url() vets the PROTOCOL, so it stops
	 * an inline data: payload and a javascript: URL. It does not stop a
	 * third-party host, which an author could equally have put in src.
	 *
	 * One rejected candidate drops the whole list. A partly filtered set would
	 * still change which image a given screen gets, and the reader still has
	 * the vetted data-src to load.
	 *
	 * @param string $srcset Raw srcset value.
	 * @return string Escaped srcset, or an empty string.
	 */
	private static function safe_image_srcset( string $srcset ): string {
		// Bound the work, not only the output. Without this a megabyte of
		// candidates is parsed and escaped in full before the budget below
		// throws the result away.
		if ( strlen( $srcset ) > self::SRCSET_MAX_LENGTH * 10 ) {
			return '';
		}

		$parts = [];

		foreach ( self::parse_srcset( $srcset ) as $candidate ) {
			// A descriptor is a width or a pixel density, nothing else. The
			// grammar tracks parentheses and parse_srcset() does not, so
			// without this a descriptor like `1x(,)` splits off a second
			// candidate whose URL is `)`, and esc_url() turns that into
			// `http://)`, which is not empty and so slips the test below.
			if ( '' !== $candidate['descriptor'] && 1 !== preg_match( '/^[0-9.]+[wx]$/', $candidate['descriptor'] ) ) {
				return '';
			}

			// esc_url() does not reject a document-relative path, it moves it:
			// photos/flood.jpg becomes http://photos/flood.jpg, a plaintext
			// request to a host named "photos". Because a candidate replaces
			// src, that is the request the browser would actually make.
			$has_scheme = 1 === preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $candidate['url'] );

			if ( ! $has_scheme && ! str_starts_with( $candidate['url'], '/' ) ) {
				return '';
			}

			$url = esc_url( $candidate['url'] );

			if ( '' === $url ) {
				return '';
			}

			// The descriptor is digits, a dot and w or x by the test above, so
			// there is nothing left in it to escape.
			$parts[] = '' === $candidate['descriptor']
				? $url
				: $url . ' ' . $candidate['descriptor'];
		}

		if ( ! $parts ) {
			return '';
		}

		$result = implode( ', ', $parts );

		// Measured after escaping, so the budget counts the bytes the page
		// actually carries rather than the bytes the author wrote.
		return strlen( $result ) > self::SRCSET_MAX_LENGTH ? '' : $result;
	}

	/**
	 * Split a srcset into its candidates, the way the HTML grammar does.
	 *
	 * A URL is collected up to the first ASCII whitespace, not the first
	 * comma, so a CDN path holding a transform like w_800,h_600 survives.
	 * Splitting on commas first truncated it and left a 404 behind a button.
	 *
	 * @param string $srcset Raw srcset value.
	 * @return array<int,array{url:string,descriptor:string}> Candidates, in order.
	 */
	private static function parse_srcset( string $srcset ): array {
		$candidates = [];
		$length     = strlen( $srcset );
		$position   = 0;

		while ( $position < $length ) {
			$position += strspn( $srcset, self::SRCSET_WHITESPACE . ',', $position );

			if ( $position >= $length ) {
				break;
			}

			$url_length = strcspn( $srcset, self::SRCSET_WHITESPACE, $position );
			$url        = substr( $srcset, $position, $url_length );
			$position  += $url_length;
			$descriptor = '';

			if ( str_ends_with( $url, ',' ) ) {
				$url = rtrim( $url, ',' );
			} else {
				$position        += strspn( $srcset, self::SRCSET_WHITESPACE, $position );
				$descriptor_length = strcspn( $srcset, ',', $position );
				$descriptor        = trim( substr( $srcset, $position, $descriptor_length ) );
				$position         += $descriptor_length + 1;
			}

			if ( '' !== $url ) {
				$candidates[] = [
					'url'        => $url,
					'descriptor' => $descriptor,
				];
			}
		}

		return $candidates;
	}

	/**
	 * The first candidate URL in a srcset this plugin would accept.
	 *
	 * @param string $srcset Raw srcset value.
	 * @return string Escaped URL, or an empty string.
	 */
	private static function first_srcset_url( string $srcset ): string {
		foreach ( self::parse_srcset( $srcset ) as $candidate ) {
			$url = self::safe_image_src( $candidate['url'] );

			if ( '' !== $url ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Read an <img>'s attributes with the HTML parser core ships.
	 *
	 * Hand-rolled patterns get this wrong in ways that cost a reader the
	 * picture: an uppercase ALT, an apostrophe inside the alt text, or a
	 * data-alt picked up instead of the alt itself. The parser also decodes
	 * entities, and tells an absent alt apart from an empty one.
	 *
	 * @param string $html HTML holding an <img> tag.
	 * @return array{found:bool,src:string,srcset:string,data_src:string,data_srcset:string,data_lazy_src:string,data_lazy_srcset:string,data_original:string,class:string,style:string,has_cover_class:bool,alt:?string,width:?int,height:?int} Attributes found; alt is null when absent, sizes null when not declared.
	 */
	private static function parse_image_attrs( string $html ): array {
		$image = [
			'found'            => false,
			'src'              => '',
			'srcset'           => '',
			'data_src'         => '',
			'data_srcset'      => '',
			'data_lazy_src'    => '',
			'data_lazy_srcset' => '',
			'data_original'    => '',
			'class'            => '',
			'style'            => '',
			'has_cover_class'  => false,
			'alt'              => null,
			'width'            => null,
			'height'           => null,
		];

		$processor = new \WP_HTML_Tag_Processor( $html );

		if ( ! $processor->next_tag( 'IMG' ) ) {
			return $image;
		}

		$image['found'] = true;

		// data-lazy-* is Jetpack and WP Rocket, data-original older loaders.
		// All of them leave a stub on src, so the real image is only reachable
		// through the name that particular loader used.
		$names = [ 'src', 'srcset', 'data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset', 'data-original', 'class', 'style' ];

		foreach ( $names as $name ) {
			$value = $processor->get_attribute( $name );

			$image[ str_replace( '-', '_', $name ) ] = is_string( $value ) ? $value : '';
		}

		// has_class() splits on whitespace and folds case, where a substring
		// test on the attribute matches my-wp-block-cover__image-background-x.
		$image['has_cover_class'] = true === $processor->has_class( 'wp-block-cover__image-background' );

		// An alt with no value at all is an empty alt, not an absent one: HTML
		// treats `alt` and `alt=""` alike, and the parser reports the first as
		// boolean true. Nothing downstream tells the two apart today, since
		// both render an unlabeled box; this keeps the contract honest.
		$alt = $processor->get_attribute( 'alt' );
		if ( is_string( $alt ) ) {
			$image['alt'] = $alt;
		} elseif ( true === $alt ) {
			$image['alt'] = '';
		}

		foreach ( [ 'width', 'height' ] as $side ) {
			$value = $processor->get_attribute( $side );

			if ( is_string( $value ) && ctype_digit( trim( $value ) ) ) {
				$image[ $side ] = (int) trim( $value );
			}
		}

		return $image;
	}

	/**
	 * Build the placeholder a reader taps to load an image.
	 *
	 * The source and srcset arrive already escaped, from pick_image_source().
	 * They cannot be escaped again here: esc_url() encodes an ampersand as
	 * &#038;, and a second pass would turn that into &amp;#038; and break the
	 * URL. Everything else in the placeholder is escaped at the point of use.
	 *
	 * @param array  $source  Escaped src and srcset, from pick_image_source().
	 * @param array  $image   Attributes from parse_image_attrs().
	 * @param string $caption Caption text, or an empty string.
	 * @return string Placeholder HTML.
	 */
	private static function build_image_placeholder( array $source, array $image, string $caption ): string {
		$alt = (string) $image['alt'];

		$label = '' !== $alt
			? sprintf(
				/* translators: %s: image alt text. */
				__( 'Image: %s', 'newspack-lite-site' ),
				$alt
			)
			: __( 'Image', 'newspack-lite-site' );

		$attrs = sprintf( ' data-src="%s"', $source['src'] );

		if ( '' !== $source['srcset'] ) {
			$attrs .= sprintf( ' data-srcset="%s"', $source['srcset'] );
		}

		if ( '' !== $alt ) {
			$attrs .= sprintf( ' data-alt="%s"', esc_attr( $alt ) );
		}

		if ( '' !== $caption ) {
			$attrs .= sprintf( ' data-caption="%s"', esc_attr( $caption ) );
		}

		// Carried so the figure can reserve the right space when it loads.
		// Without them the article reflows under the reader on exactly the
		// connections this page is for.
		foreach ( [ 'width', 'height' ] as $side ) {
			if ( null !== $image[ $side ] && $image[ $side ] > 0 ) {
				$attrs .= sprintf( ' data-%s="%d"', $side, $image[ $side ] );
			}
		}

		$caption_html = '' !== $caption
			? sprintf(
				'<span class="lite-image-caption">%s</span>',
				esc_html(
					sprintf(
						/* translators: %s: image caption text */
						__( 'Caption: %s', 'newspack-lite-site' ),
						$caption
					)
				)
			)
			: '';

		return sprintf(
			'<span class="lite-image-placeholder"%s><span class="lite-image-label">%s</span>%s<button class="lite-image-load-btn" type="button">%s</button></span>',
			$attrs,
			esc_html( $label ),
			$caption_html,
			esc_html__( 'Load image', 'newspack-lite-site' )
		);
	}
}
