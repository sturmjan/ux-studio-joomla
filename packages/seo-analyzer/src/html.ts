// Small tolerant HTML reader. Every character is visited a constant number of times: no backtracking regex.

export interface ParsedLink {
	href: string;
	rel: string;
}

export interface ParsedImage {
	src: string;
	alt: string;
}

export interface ParsedContent {
	/** Visible text, blocks separated by new lines. */
	text: string;
	paragraphs: string[];
	subheadings: string[];
	links: ParsedLink[];
	images: ParsedImage[];
	videos: number;
	hasToc: boolean;
}

const ENTITIES: Record<string, string> = {
	amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', ndash: '-', mdash: '-', hellip: '...',
	bdquo: '"', ldquo: '"', rdquo: '"', lsquo: "'", rsquo: "'", euro: '€', shy: '', zwnj: '', zwj: '',
	aacute: 'á', eacute: 'é', iacute: 'í', oacute: 'ó', uacute: 'ú', yacute: 'ý', scaron: 'š',
};

export function decodeEntities( value: string ): string {
	if ( value.indexOf( '&' ) < 0 ) {
		return value;
	}
	return value.replace( /&(#[xX][0-9a-fA-F]{1,6}|#[0-9]{1,7}|[a-zA-Z]{2,8});/g, ( all: string, name: string ) => {
		if ( name[ 0 ] === '#' ) {
			const hex = name[ 1 ] === 'x' || name[ 1 ] === 'X';
			const code = parseInt( name.slice( hex ? 2 : 1 ), hex ? 16 : 10 );
			return code > 0 && code <= 0x10ffff ? String.fromCodePoint( code ) : ' ';
		}
		return Object.hasOwn( ENTITIES, name ) ? ( ENTITIES[ name ] as string ) : all;
	} );
}

const BLOCK = new Set( [
	'address', 'article', 'aside', 'blockquote', 'br', 'dd', 'details', 'div', 'dl', 'dt', 'figcaption', 'figure', 'footer',
	'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'summary',
	'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul',
] );
const RAW = new Set( [ 'script', 'style', 'noscript', 'template', 'textarea', 'svg' ] );
/** Text directly inside these counts as a paragraph. */
const PARAGRAPH_CONTEXT = new Set( [ '', 'p', 'div', 'section', 'article', 'blockquote', 'main' ] );
const VIDEO_HOSTS = [ 'youtube.', 'youtu.be', 'youtube-nocookie.', 'vimeo.', 'dailymotion.', 'videopress.', 'stream.cz' ];

interface Tag {
	name: string;
	closing: boolean;
	attrs: Map<string, string>;
	end: number;
}

function isSpace( c: number ): boolean {
	return c === 32 || c === 10 || c === 9 || c === 13 || c === 12;
}

function isNameChar( c: number ): boolean {
	return ( c >= 97 && c <= 122 ) || ( c >= 65 && c <= 90 ) || ( c >= 48 && c <= 57 ) || c === 45 || c === 58 || c === 95;
}

/** Reads the tag starting at `start` ('<'). Returns null when it is just a '<' in text. */
function readTag( html: string, start: number ): Tag | null {
	const n = html.length;
	let i = start + 1;
	const closing = html.charCodeAt( i ) === 47;
	if ( closing ) {
		i++;
	}
	const first = html.charCodeAt( i );
	if ( ! ( ( first >= 97 && first <= 122 ) || ( first >= 65 && first <= 90 ) ) ) {
		return null;
	}
	let j = i;
	while ( j < n && isNameChar( html.charCodeAt( j ) ) ) {
		j++;
	}
	const tag: Tag = { name: html.slice( i, j ).toLowerCase(), closing, attrs: new Map(), end: n };
	i = j;
	while ( i < n ) {
		const c = html.charCodeAt( i );
		if ( c === 62 ) {
			tag.end = i + 1;
			return tag;
		}
		if ( c === 60 ) {
			tag.end = i;
			return tag;
		}
		if ( isSpace( c ) || c === 47 || c === 34 || c === 39 || c === 61 ) {
			i++;
			continue;
		}
		let k = i;
		while ( k < n ) {
			const d = html.charCodeAt( k );
			if ( isSpace( d ) || d === 61 || d === 62 || d === 60 || d === 47 ) {
				break;
			}
			k++;
		}
		const name = html.slice( i, k ).toLowerCase();
		i = k;
		while ( i < n && isSpace( html.charCodeAt( i ) ) ) {
			i++;
		}
		let value = '';
		if ( html.charCodeAt( i ) === 61 ) {
			i++;
			while ( i < n && isSpace( html.charCodeAt( i ) ) ) {
				i++;
			}
			const q = html[ i ];
			if ( q === '"' || q === "'" ) {
				const close = html.indexOf( q, i + 1 );
				const stop = close < 0 ? n : close;
				value = html.slice( i + 1, stop );
				i = close < 0 ? n : close + 1;
			} else {
				let v = i;
				while ( v < n ) {
					const d = html.charCodeAt( v );
					if ( isSpace( d ) || d === 62 || d === 60 ) {
						break;
					}
					v++;
				}
				value = html.slice( i, v );
				i = v;
			}
		}
		if ( ! tag.attrs.has( name ) ) {
			tag.attrs.set( name, decodeEntities( value ) );
		}
	}
	return tag;
}

export function parseHtml( input: string ): ParsedContent {
	const html = typeof input === 'string' ? input : '';
	const out: ParsedContent = { text: '', paragraphs: [], subheadings: [], links: [], images: [], videos: 0, hasToc: false };
	const texts: string[] = [];
	const stack: string[] = [];
	let buffer = '';
	let anchorLinks = 0;

	const context = (): string => stack[ stack.length - 1 ] ?? '';
	const flush = (): void => {
		// Classic editor content has no <p>: a blank line ends a paragraph.
		const current = context();
		if ( ! buffer ) {
			return;
		}
		for ( const piece of buffer.indexOf( '\n' ) < 0 ? [ buffer ] : buffer.split( /\n[ \t\r]*\n/ ) ) {
			const clean = stripShortcodes( decodeEntities( piece ), out ).replace( /[\n\r\t\f\v\u00a0]| {2,}/g, ' ' ).replace( / {2,}/g, ' ' ).trim();
			if ( ! clean ) {
				continue;
			}
			texts.push( clean );
			if ( /^h[2-6]$/.test( current ) ) {
				out.subheadings.push( clean );
			} else if ( PARAGRAPH_CONTEXT.has( current ) ) {
				out.paragraphs.push( clean );
			}
		}
		buffer = '';
	};

	const n = html.length;
	let i = 0;
	while ( i < n ) {
		const lt = html.indexOf( '<', i );
		if ( lt < 0 ) {
			buffer += html.slice( i );
			break;
		}
		buffer += html.slice( i, lt );
		if ( html.startsWith( '<!--', lt ) ) {
			const close = html.indexOf( '-->', lt + 4 );
			const comment = html.slice( lt + 4, close < 0 ? n : close );
			if ( /^\s*wp:[a-z0-9-]*\/?(table-of-contents|toc)\b/i.test( comment.slice( 0, 80 ) ) ) {
				out.hasToc = true;
			}
			i = close < 0 ? n : close + 3;
			continue;
		}
		const tag = readTag( html, lt );
		if ( ! tag ) {
			buffer += '<';
			i = lt + 1;
			continue;
		}
		i = tag.end;
		const name = tag.name;
		if ( ! tag.closing && RAW.has( name ) ) {
			const closer = new RegExp( '</' + name + '(?![a-z0-9])', 'ig' );
			closer.lastIndex = i;
			const found = closer.exec( html );
			const gt = found ? html.indexOf( '>', found.index ) : -1;
			i = gt < 0 ? n : gt + 1;
			continue;
		}
		if ( BLOCK.has( name ) ) {
			flush();
			if ( name !== 'br' && name !== 'hr' ) {
				if ( tag.closing ) {
					const at = stack.lastIndexOf( name );
					if ( at >= 0 ) {
						stack.length = at;
					}
				} else if ( stack.length < 64 ) {
					// An open paragraph or list item ends where the next one starts.
					if ( ( name === 'p' || name === 'li' ) && context() === name ) {
						stack.pop();
					}
					stack.push( name );
				}
			}
		}
		if ( tag.closing ) {
			continue;
		}
		if ( ! out.hasToc && tag.attrs.size ) {
			const cls = ( ( tag.attrs.get( 'class' ) ?? '' ) + ' ' + ( tag.attrs.get( 'id' ) ?? '' ) ).toLowerCase();
			out.hasToc = /(^|[\s_-])(toc|table-of-contents|ez-toc-container)([\s_-]|$)/.test( cls );
		}
		if ( name === 'a' ) {
			const href = ( tag.attrs.get( 'href' ) ?? '' ).trim();
			if ( href.startsWith( '#' ) && href.length > 1 ) {
				anchorLinks++;
			} else if ( href ) {
				out.links.push( { href, rel: ( tag.attrs.get( 'rel' ) ?? '' ).toLowerCase() } );
			}
		} else if ( name === 'img' ) {
			out.images.push( { src: tag.attrs.get( 'src' ) ?? '', alt: tag.attrs.get( 'alt' ) ?? '' } );
		} else if ( name === 'video' ) {
			out.videos++;
		} else if ( name === 'iframe' || name === 'embed' ) {
			const src = ( tag.attrs.get( 'src' ) ?? '' ).toLowerCase();
			if ( VIDEO_HOSTS.some( ( h ) => src.includes( h ) ) ) {
				out.videos++;
			}
		}
	}
	flush();
	if ( anchorLinks >= 3 ) {
		out.hasToc = true;
	}
	out.text = texts.join( '\n' );
	return out;
}

/** Removes WordPress-like shortcodes and remembers the media and contents tables they stand for. */
function stripShortcodes( text: string, out: ParsedContent ): string {
	if ( text.indexOf( '[' ) < 0 ) {
		return text;
	}
	return text.replace( /\[\/?([a-zA-Z][\w-]{1,40})(?:[ \t][^[\]\n]{0,400})?\/?\]/g, ( _all: string, name: string ) => {
		const key = name.toLowerCase();
		if ( key === 'video' || key === 'youtube' ) {
			out.videos++;
		} else if ( key === 'gallery' ) {
			out.images.push( { src: '', alt: '' } );
		} else if ( key.includes( 'toc' ) ) {
			out.hasToc = true;
		}
		return ' ';
	} );
}
