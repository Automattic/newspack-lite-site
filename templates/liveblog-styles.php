<?php
/**
 * CSS for lite site liveblog pages. Lite_Site::print_styles() prints it as
 * an inline style, so this file prints CSS only.
 *
 * @package newspack-lite-site
 */

namespace Newspack_Lite_Site;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included from Lite_Site::print_inline_style(), so these variables are local to that method.

// The badge text is white, so a currentcolor background would hide it.
$newspack_lite_site_primary_color = Lite_Site::get_primary_color();
// A theme's link color is chosen against its page background, so that pairing stays readable.
$newspack_lite_site_background_color = Lite_Site::get_background_color();

?>
	.liveblog-status {
		background: #767676;
		color: #fff;
		display: inline-block;
		font-size: 0.75rem;
		font-weight: bold;
		margin-bottom: 1.5rem;
		padding: 0.25rem 0.5rem;
		text-transform: uppercase;
	}
	<?php if ( 'currentcolor' !== $newspack_lite_site_primary_color ) : ?>
	.liveblog-status.enable {
		background: <?php echo esc_html( $newspack_lite_site_primary_color ); ?>;
		<?php if ( $newspack_lite_site_background_color ) : ?>
		color: <?php echo esc_html( $newspack_lite_site_background_color ); ?>;
		<?php endif; ?>
	}
	<?php endif; ?>
	.liveblog-entry {
		border-bottom: 1px solid currentcolor;
		margin-bottom: 1.5rem;
		padding-bottom: 1.5rem;
	}
	.liveblog-entry:last-child {
		border-bottom: none;
	}
	.liveblog-entry-meta {
		font-size: 0.85rem;
		margin-bottom: 0.5rem;
		opacity: 0.7;
	}

	<?php
	/**
	 * Fires at the end of the CSS for lite site liveblog pages.
	 */
	do_action( 'newspack_lite_site_liveblog_styles' );
	?>
