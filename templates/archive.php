<?php
/**
 * Template for the lite site archive page.
 *
 * @package newspack-lite-site
 */

namespace Newspack_Lite_Site;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included from Lite_Site::handle_lite_site_templates(), so these variables are local to that method.

$categories          = Lite_Site::get_categories();
$tags                = Lite_Site::get_tags();
$excluded_categories = Lite_Site::get_excluded_categories();
$excluded_tags       = Lite_Site::get_excluded_tags();
$current_page        = max( 1, absint( get_query_var( 'lite_page', 1 ) ) );

$archive_page = Lite_Site::get_archive_page( $current_page );
$lite_posts   = $archive_page['posts'];
$total_pages  = $archive_page['total_pages'];
$current_page = min( $current_page, $total_pages );

?>
<!DOCTYPE html>
<html lang="<?php bloginfo( 'language' ); ?>">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="robots" content="noindex, follow">
	<title><?php bloginfo( 'name' ); ?></title>
	<?php
	Lite_Site::print_font_stylesheet();
	require __DIR__ . '/lite-site-styles.php';
	Lite_Site::print_custom_css();
	Lite_Site::print_analytics_tag();
	?>
</head>
<body>
	<header class="back">
		<a href="<?php echo esc_url( home_url() ); ?>"><?php esc_html_e( 'View full site', 'newspack-lite-site' ); ?></a>
	</header>
	<main>
		<h1><?php bloginfo( 'name' ); ?></h1>
		<hr class="separator">
		<ul class="post-list">
			<?php require __DIR__ . '/post-list.php'; ?>
		</ul>

		<?php
		$pagination = paginate_links(
			[
				'base'    => home_url( Lite_Site::get_url_base() . '/%_%' ),
				'format'  => 'page/%#%/',
				'current' => $current_page,
				'total'   => $total_pages,
			]
		);
		if ( $pagination ) :
			?>
			<nav class="pagination" aria-label="<?php esc_attr_e( 'Pagination', 'newspack-lite-site' ); ?>">
				<?php echo wp_kses_post( $pagination ); ?>
			</nav>
		<?php endif; ?>
	</main>

	<?php
	$footer_html = Lite_Site::get_footer_html();
	if ( ! empty( $footer_html ) ) :
		?>
		<hr class="separator">
		<footer class="site-footer">
			<?php echo wp_kses_post( $footer_html ); ?>
		</footer>
	<?php endif; ?>

	<?php
	/**
	 * Fires after the footer of the lite site archive page.
	 */
	do_action( 'newspack_lite_site_archive_after_footer' );
	?>

</body>
</html>
