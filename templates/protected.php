<?php
/**
 * Template for the page that stands in for a password-protected post.
 *
 * A lite page is cached and served to every reader, so it has no way to check
 * a password and never renders a protected post's content. This says so and
 * points at the full version, where the password can be entered, rather than
 * leaving the reader with a page that says the story is not there.
 *
 * @package newspack-lite-site
 */

namespace Newspack_Lite_Site;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Included from Lite_Site::include_single_template(), so these variables are local to that method.

?>
<!DOCTYPE html>
<html lang="<?php bloginfo( 'language' ); ?>">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo esc_html( $protected_post->post_title ); ?> - <?php bloginfo( 'name' ); ?></title>
	<link rel="canonical" href="<?php echo esc_url( get_permalink( $protected_post ) ); ?>">
	<meta name="robots" content="noindex, follow">
	<?php
	Lite_Site::print_font_stylesheet();
	require __DIR__ . '/lite-site-styles.php';
	Lite_Site::print_custom_css();
	Lite_Site::print_analytics_tag();
	?>
</head>
<body>
	<header class="back">
		<a href="<?php echo esc_url( home_url( '/' . Lite_Site::get_url_base() ) ); ?>">← <?php esc_html_e( 'Back to Lite Site homepage', 'newspack-lite-site' ); ?></a> |
		<a href="<?php echo esc_url( get_permalink( $protected_post ) ); ?>"><?php esc_html_e( 'View full version', 'newspack-lite-site' ); ?></a>
	</header>
	<main>
		<article>
			<h1><?php echo esc_html( $protected_post->post_title ); ?></h1>
			<hr class="separator">
			<div class="content">
				<p><?php esc_html_e( 'This post is password protected. Open the full version to enter the password.', 'newspack-lite-site' ); ?></p>
			</div>
		</article>
	</main>
	<?php
	$footer_html = Lite_Site::get_footer_html();
	if ( ! empty( $footer_html ) ) :
		?>
		<footer class="site-footer">
			<?php echo Lite_Site::sanitize_fragment( $footer_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitize_fragment() strips this plugin's control classes and runs wp_kses_post(). ?>
		</footer>
	<?php endif; ?>
</body>
</html>
