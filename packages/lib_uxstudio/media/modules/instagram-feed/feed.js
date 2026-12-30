/**
 * UX1 Studio social feed: arrows, dots, autoplay, "Load more", tabs, captions,
 * sharing and the popup. Without this script every post is still a plain link.
 */
( function () {
	'use strict';

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function all( root, selector ) {
		return Array.prototype.slice.call( root.querySelectorAll( selector ) );
	}

	// Only web addresses and the sample pictures of the editor preview.
	function safe( url ) {
		return /^(https?:|\/|data:image\/svg\+xml;base64,)/i.test( url || '' ) ? url : '';
	}

	// Sent only where the site already runs Google Analytics or a tag manager.
	function track( feed, action, link ) {
		if ( '1' !== feed.dataset.ga ) {
			return;
		}
		if ( 'function' === typeof window.gtag ) {
			window.gtag( 'event', 'instagram_feed', { feed_action: action, link_url: link || '' } );
		} else if ( window.dataLayer ) {
			window.dataLayer.push( { event: 'instagram_feed', feed_action: action, link_url: link || '' } );
		}
	}

	function stepSize( feed, list ) {
		var item = list.querySelector( '.uxstudio-ig__item' );
		var gap = parseFloat( getComputedStyle( list ).columnGap ) || 0;
		if ( ! item ) {
			return 0;
		}
		return 'page' === feed.dataset.scroll ? list.clientWidth + gap : item.getBoundingClientRect().width + gap;
	}

	function move( feed, direction ) {
		var list = feed.querySelector( '.uxstudio-ig__list' );
		if ( ! list ) {
			return;
		}
		var end = list.scrollWidth - list.clientWidth - 2;
		var loop = '0' !== feed.dataset.loop;
		if ( direction > 0 && list.scrollLeft >= end ) {
			if ( loop ) {
				list.scrollTo( { left: 0, behavior: 'smooth' } );
			}
		} else if ( direction < 0 && list.scrollLeft <= 2 ) {
			if ( loop ) {
				list.scrollTo( { left: list.scrollWidth, behavior: 'smooth' } );
			}
		} else {
			list.scrollBy( { left: direction * stepSize( feed, list ), behavior: 'smooth' } );
		}
	}

	function dots( feed ) {
		var list = feed.querySelector( '.uxstudio-ig__list' );
		var box = el( 'div', 'uxstudio-ig__dots' );
		feed.querySelector( '.uxstudio-ig__viewport' ).after( box );

		// One page is what is visible plus the gap before the next post.
		function gap() {
			return parseFloat( getComputedStyle( list ).columnGap ) || 0;
		}

		function page() {
			return Math.max( 1, list.clientWidth + gap() );
		}

		function mark() {
			var current = Math.round( list.scrollLeft / page() );
			if ( list.scrollLeft >= list.scrollWidth - list.clientWidth - 2 ) {
				current = box.children.length - 1;
			}
			all( box, 'button' ).forEach( function ( dot, index ) {
				dot.setAttribute( 'aria-current', index === current ? 'true' : 'false' );
			} );
		}

		function build() {
			var pages = Math.ceil( ( list.scrollWidth + gap() - 2 ) / page() );
			if ( pages !== box.children.length ) {
				box.textContent = '';
				for ( var i = 0; i < pages && pages > 1; i++ ) {
					var dot = el( 'button' );
					dot.type = 'button';
					dot.setAttribute( 'aria-label', String( i + 1 ) );
					dot.addEventListener( 'click', function () {
						var index = all( box, 'button' ).indexOf( this );
						list.scrollTo( { left: index * page(), behavior: 'smooth' } );
					} );
					box.append( dot );
				}
			}
			mark();
		}

		list.addEventListener( 'scroll', mark, { passive: true } );
		window.addEventListener( 'resize', build );
		window.addEventListener( 'load', build );
		build();
	}

	var dialog = null;

	// Players of the networks only; anything else is not framed.
	function player( url, play ) {
		if ( ! /^https:\/\/(www\.youtube-nocookie\.com\/embed\/|www\.tiktok\.com\/|www\.facebook\.com\/plugins\/video\.php)/.test( url || '' ) ) {
			return null;
		}
		var frame = el( 'iframe', 'uxstudio-ig__player' + ( url.indexOf( 'tiktok' ) > -1 ? ' uxstudio-ig__player--tall' : '' ) );
		frame.src = url + ( play ? ( url.indexOf( '?' ) > -1 ? '&' : '?' ) + 'autoplay=1' : '' );
		frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
		frame.allowFullscreen = true;
		frame.referrerPolicy = 'strict-origin-when-cross-origin';
		return frame;
	}

	function media( feed, data, play ) {
		var box = el( 'div', 'uxstudio-ig-popup__media' );
		var node = player( data.embed, play && '1' === feed.dataset.video );
		if ( node ) {
			box.append( node );
			return box;
		}
		if ( safe( data.video ) ) {
			node = el( 'video' );
			node.src = safe( data.video );
			node.poster = safe( data.image );
			node.controls = true;
			node.autoplay = play && '1' === feed.dataset.video;
			node.playsInline = true;
			node.preload = 'none';
		} else if ( safe( data.image ) ) {
			node = el( 'img' );
			node.src = safe( data.image );
			node.alt = '';
			node.loading = 'lazy';
		}
		if ( node ) {
			box.append( node );
		}
		return box;
	}

	function details( feed, data ) {
		var side = el( 'div', 'uxstudio-ig-popup__side' );
		if ( data.user && '1' === feed.dataset.popupUser ) {
			var user = el( 'div', 'uxstudio-ig-popup__user' );
			if ( safe( data.avatar ) ) {
				var avatar = el( 'img' );
				avatar.src = safe( data.avatar );
				avatar.alt = '';
				user.append( avatar );
			}
			user.append( el( 'span', '', data.user ) );
			side.append( user );
		}
		if ( data.likes || data.comments ) {
			var meta = el( 'div', 'uxstudio-ig-popup__meta' );
			if ( data.likes ) {
				meta.append( el( 'span', '', '\u2661 ' + data.likes ) );
			}
			if ( data.comments ) {
				meta.append( el( 'span', '', '\ud83d\udcac ' + data.comments ) );
			}
			side.append( meta );
		}
		if ( data.title ) {
			side.append( el( 'strong', '', data.title ) );
		}
		if ( data.caption && data.caption !== data.title ) {
			side.append( el( 'div', 'uxstudio-ig-popup__caption', data.caption ) );
		}
		if ( data.date ) {
			side.append( el( 'div', 'uxstudio-ig-popup__date', data.date ) );
		}
		if ( safe( data.link ) && data.open ) {
			var open = el( 'a', '', data.open );
			open.href = safe( data.link );
			open.target = '_blank';
			open.rel = 'noopener noreferrer';
			side.append( open );
		}
		return side;
	}

	function openPopup( feed, link ) {
		// Posts still waiting behind "Load more" stay out.
		var links = all( feed, '.uxstudio-ig__item:not([hidden]) [data-ig-popup]' ).filter( function ( other ) {
			return ! other.closest( '.is-filtered' );
		} );
		var index = links.indexOf( link );
		var asFeed = 'feed' === feed.dataset.popup;

		if ( dialog ) {
			dialog.remove();
		}
		// Inside the feed, so the popup takes over its colours and font.
		dialog = el( 'dialog', 'uxstudio-ig-popup' + ( asFeed ? ' uxstudio-ig-popup--feed' : '' ) );

		function button( label, symbol, attr, value ) {
			var b = el( 'button', '', symbol );
			b.type = 'button';
			b.setAttribute( 'aria-label', label || '' );
			b.setAttribute( attr, value );
			dialog.append( b );
		}

		var inner = el( 'div', asFeed ? 'uxstudio-ig-popup__scroll' : 'uxstudio-ig-popup__inner' );
		dialog.append( inner );
		button( feed.dataset.labelClose, '\u00d7', 'data-close', '' );
		if ( ! asFeed && links.length > 1 ) {
			button( feed.dataset.labelPrev, '\u2039', 'data-step', '-1' );
			button( feed.dataset.labelNext, '\u203a', 'data-step', '1' );
		}

		function show() {
			inner.textContent = '';
			inner.append( media( feed, links[ index ].dataset, true ), details( feed, links[ index ].dataset ) );
		}

		function step( direction ) {
			index = ( index + direction + links.length ) % links.length;
			show();
		}

		if ( asFeed ) {
			links.forEach( function ( other ) {
				var post = el( 'div', 'uxstudio-ig-popup__post' );
				post.append( media( feed, other.dataset, other === link ), details( feed, other.dataset ) );
				inner.append( post );
			} );
			// One video at a time, and none that has been scrolled away.
			var videos = all( inner, 'video' );
			inner.addEventListener( 'play', function ( event ) {
				videos.forEach( function ( video ) {
					if ( video !== event.target ) {
						video.pause();
					}
				} );
			}, true );
			if ( window.IntersectionObserver ) {
				var watcher = new IntersectionObserver( function ( entries ) {
					entries.forEach( function ( entry ) {
						if ( entry.intersectionRatio < 0.5 ) {
							entry.target.pause();
						}
					} );
				}, { root: inner, threshold: 0.5 } );
				videos.forEach( function ( video ) {
					watcher.observe( video );
				} );
			}
		} else {
			show();
			dialog.addEventListener( 'keydown', function ( event ) {
				if ( links.length > 1 && ( 'ArrowLeft' === event.key || 'ArrowRight' === event.key ) ) {
					step( 'ArrowLeft' === event.key ? -1 : 1 );
				}
			} );
		}

		dialog.addEventListener( 'click', function ( event ) {
			var target = event.target.closest( 'button' );
			if ( event.target === dialog || ( target && target.hasAttribute( 'data-close' ) ) ) {
				dialog.close();
			} else if ( target && target.dataset.step ) {
				step( Number( target.dataset.step ) );
			}
		} );
		dialog.addEventListener( 'close', function () {
			this.remove();
			if ( dialog === this ) {
				dialog = null;
			}
		} );

		feed.append( dialog );
		dialog.showModal();
		if ( asFeed && index > 0 ) {
			inner.scrollTop = inner.children[ index ].offsetTop - inner.offsetTop;
		}
		track( feed, 'popup', link.dataset.link );
	}

	// Show the posts of one source, or everything again.
	function filter( feed, button ) {
		var source = button.dataset.igSource;
		all( feed, '[data-ig-source]' ).forEach( function ( tab ) {
			tab.setAttribute( 'aria-pressed', tab === button ? 'true' : 'false' );
		} );
		all( feed, '.uxstudio-ig__item' ).forEach( function ( item ) {
			// Remember what waits behind "Load more", so "All" can put it back there.
			if ( item.hidden ) {
				item.dataset.waiting = '1';
			}
			item.classList.toggle( 'is-filtered', '' !== source && item.dataset.source !== source );
			// A filtered view shows all of the source, "Load more" or not.
			item.hidden = '' === source && '1' === item.dataset.waiting;
		} );
		var more = feed.querySelector( '.uxstudio-ig__more-wrap' );
		if ( more ) {
			more.hidden = '' !== source;
		}
		var list = feed.querySelector( '.uxstudio-ig__list' );
		list.scrollTo( { left: 0, top: 0 } );
		window.dispatchEvent( new Event( 'resize' ) );
	}

	function view( feed, button ) {
		all( feed, '[data-ig-view]' ).forEach( function ( tab ) {
			tab.setAttribute( 'aria-pressed', tab === button ? 'true' : 'false' );
		} );
		feed.classList.toggle( 'uxstudio-ig--photos', 'photos' === button.dataset.igView );
	}

	function share( feed, button ) {
		var url = safe( button.dataset.igShare );
		if ( ! url ) {
			return;
		}
		track( feed, 'share', url );
		if ( navigator.share ) {
			navigator.share( { url: url } ).catch( function () {} );
		} else if ( navigator.clipboard ) {
			navigator.clipboard.writeText( url ).then( function () {
				button.title = feed.dataset.labelCopied || '';
				var note = el( 'span', '', feed.dataset.labelCopied );
				button.after( note );
				setTimeout( function () {
					note.remove();
				}, 2000 );
			} );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var feed = event.target.closest && event.target.closest( '.uxstudio-ig' );
		if ( ! feed || event.target.closest( '.uxstudio-ig-popup' ) ) {
			return;
		}
		var target = event.target.closest( '[data-ig-move],[data-ig-more],[data-ig-expand],[data-ig-share],[data-ig-popup],[data-ig-inline],[data-ig-source][type],[data-ig-view],a[href]' );
		if ( ! target || ! feed.contains( target ) ) {
			return;
		}
		if ( target.dataset.igMove ) {
			move( feed, Number( target.dataset.igMove ) );
		} else if ( target.dataset.igMore ) {
			var waiting = all( feed, '.uxstudio-ig__item[hidden]' );
			var count = Number( target.dataset.igMore );
			waiting.slice( 0, count ).forEach( function ( item ) {
				item.hidden = false;
				delete item.dataset.waiting;
			} );
			if ( waiting.length <= count ) {
				target.parentNode.remove();
			}
		} else if ( target.hasAttribute( 'data-ig-expand' ) ) {
			var caption = target.parentNode;
			caption.querySelector( '[data-ig-short]' ).hidden = true;
			caption.querySelector( '[data-ig-full]' ).hidden = false;
			target.remove();
		} else if ( target.hasAttribute( 'data-ig-view' ) ) {
			view( feed, target );
		} else if ( target.hasAttribute( 'data-ig-source' ) && 'BUTTON' === target.tagName ) {
			filter( feed, target );
		} else if ( target.hasAttribute( 'data-ig-inline' ) && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey ) {
			var frame = player( target.dataset.embed, true );
			if ( frame ) {
				event.preventDefault();
				var holder = el( 'div', 'uxstudio-ig__media' );
				holder.append( frame );
				target.replaceWith( holder );
				track( feed, 'play', target.dataset.link );
			}
		} else if ( target.dataset.igShare ) {
			share( feed, target );
		} else if ( target.hasAttribute( 'data-ig-popup' ) && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey && window.HTMLDialogElement ) {
			event.preventDefault();
			openPopup( feed, target );
		} else if ( target.href ) {
			track( feed, target.classList.contains( 'uxstudio-ig__follow' ) ? 'follow' : 'link', target.href );
		}
	} );

	function start() {
		var calm = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		all( document, '.uxstudio-ig' ).forEach( function ( feed ) {
			if ( feed.dataset.ready ) {
				return;
			}
			feed.dataset.ready = '1';
			if ( '1' === feed.dataset.dots ) {
				dots( feed );
			}
			var seconds = Number( feed.dataset.autoplay );
			if ( seconds && ! calm ) {
				setInterval( function () {
					if ( ! dialog && ! feed.matches( ':hover, :focus-within' ) ) {
						move( feed, 1 );
					}
				}, seconds * 1000 );
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
