/**
 * Lite Site single post page: images that load on a tap, and tables that
 * become a tab stop once they scroll. Printed inline by
 * Lite_Site::print_single_script(), so the page needs no request beyond itself.
 */

( function () {
	// A single template can render inside another, so this block can
	// be printed twice. A class declaration would throw on the second.
	if ( window.newspackLiteSiteImageLoaderReady ) {
		return;
	}
	window.newspackLiteSiteImageLoaderReady = true;

	function buildFigure( placeholder ) {
		const { src, srcset, alt = '', caption = '', width = '', height = '' } = placeholder.dataset;

		const figure = document.createElement( 'figure' );
		const img = document.createElement( 'img' );

		// Not in the tab order, but focusable by script, so focus can
		// follow the image that replaces the button.
		figure.setAttribute( 'tabindex', '-1' );

		img.alt = alt;

		// With `w` descriptors and no sizes the browser assumes the
		// image fills the viewport and downloads a candidate for the
		// whole screen rather than for a 39.5rem column. Both are set
		// before src so the first fetch is the right one.
		if ( srcset ) {
			const renderedWidth = Math.ceil( placeholder.getBoundingClientRect().width );

			if ( renderedWidth > 0 ) {
				img.sizes = renderedWidth + 'px';
			}

			img.srcset = srcset;
		}

		img.src = src;

		// Declared so the browser can reserve the space before the
		// bytes arrive. Without them the article reflows under the
		// reader, on exactly the connections this page is for.
		if ( width && height ) {
			img.width = width;
			img.height = height;
		}

		figure.appendChild( img );

		if ( caption ) {
			const figcaption = document.createElement( 'figcaption' );
			figcaption.textContent = caption;
			figure.appendChild( figcaption );
		}

		return figure;
	}

	function handleClick( e ) {
		// Only a button, and only one whose class reached the page
		// from this plugin rather than from post content. A class is
		// not provenance on its own: everything a placeholder is made
		// of passes kses, so a Custom HTML block or an imported feed
		// item could write one and have this fetch whatever host it
		// named. What makes the class trustworthy is that it is
		// cleared from incoming content before any pass adds it. See
		// RESERVED_CLASSES.
		const btn = e.target.closest( 'button.lite-image-load-btn' );
		const placeholder = ( btn || e.target ).closest( '.lite-image-placeholder' );

		if ( ! placeholder || ! placeholder.dataset.src ) {
			return;
		}

		// Inside a linked image the whole placeholder sits in the
		// <a>, so a tap on the label or the caption follows the link
		// even though it never reached the button. Anywhere in the
		// placeholder loads the image instead.
		if ( ! btn && ! placeholder.closest( 'a' ) ) {
			return;
		}

		// The classic editor links an image to the full-size original
		// by default, so this button can sit inside an <a>. Without
		// this the tap would navigate the reader to that file -- the
		// heaviest asset on the site, over the connection this page
		// exists to protect -- instead of inlining the smaller one.
		// Once the image is in place the link works as it should.
		e.preventDefault();

		const figure = buildFigure( placeholder );
		placeholder.parentNode.replaceChild( figure, placeholder );

		// replaceChild destroys the button that was focused, which
		// drops a keyboard or screen reader user back to the document
		// with nothing announced. Move focus to what replaced it.
		figure.focus();
	}

	document.addEventListener( 'click', handleClick );
} )();

// A table wrapper is a tab stop, and announces that it scrolls, only
// once it actually overflows. The server cannot know: the same table
// fits in landscape and scrolls in portrait. Re-checked on resize so
// turning the phone is enough to change it.
( function () {
	const wrappers = document.querySelectorAll( '.lite-table-scroll' );

	if ( ! wrappers.length ) {
		return;
	}

	function sync() {
		wrappers.forEach( function ( wrapper ) {
			const scrolls = wrapper.scrollWidth > wrapper.clientWidth;

			if ( scrolls ) {
				wrapper.setAttribute( 'tabindex', '0' );
				wrapper.setAttribute( 'role', 'group' );
				wrapper.setAttribute( 'aria-label', wrapper.dataset.scrollLabel || '' );
				return;
			}

			wrapper.removeAttribute( 'tabindex' );
			wrapper.removeAttribute( 'role' );
			wrapper.removeAttribute( 'aria-label' );
		} );
	}

	sync();

	let pending = null;
	window.addEventListener( 'resize', function () {
		window.clearTimeout( pending );
		pending = window.setTimeout( sync, 150 );
	} );
} )();
