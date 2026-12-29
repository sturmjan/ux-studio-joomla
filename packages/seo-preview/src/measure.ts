export interface Font {
	size: number;
	bold?: boolean;
}

export type Measure = ( text: string, font: Font ) => number;

const NARROW = new Set( "ijlíì'|.,:;!ftIÍ[]/ " );
const SLIM = new Set( 'r()-"ŕř' );
const SMALL = new Set( 'cksvxyzJčšžýć' );
const WIDE = new Set( 'mwMW%@' );

/** Arial-like estimate for places without a canvas (tests, server rendering). */
export const tableMeasure: Measure = ( text, font ) => {
	let total = 0;
	for ( const c of text ) {
		total += NARROW.has( c ) ? 0.27 : SLIM.has( c ) ? 0.34 : SMALL.has( c ) ? 0.5 : WIDE.has( c ) ? 0.85
			: c !== c.toLowerCase() ? 0.69 : 0.556;
	}
	return total * font.size * ( font.bold ? 1.06 : 1 );
};

export function canvasMeasure( family = 'Arial, sans-serif' ): Measure {
	const context = typeof document === 'undefined' ? null : document.createElement( 'canvas' ).getContext( '2d' );
	if ( ! context ) {
		return tableMeasure;
	}
	return ( text, font ) => {
		context.font = ( font.bold ? 'bold ' : '' ) + font.size + 'px ' + family;
		return context.measureText( text ).width;
	};
}

let shared: Measure | undefined;
export function defaultMeasure(): Measure {
	shared ??= canvasMeasure();
	return shared;
}

const ELLIPSIS = ' ...';

/** Longest prefix that fits, preferably ending at a word, with an ellipsis. */
export function truncate( text: string, maxWidth: number, font: Font, measure: Measure ): string {
	const value = text.replace( /\s+/g, ' ' ).trim().slice( 0, 2000 );
	if ( measure( value, font ) <= maxWidth ) {
		return value;
	}
	const chars = [ ...value ];
	let low = 0;
	let high = chars.length;
	while ( low < high ) {
		const middle = Math.ceil( ( low + high ) / 2 );
		if ( measure( chars.slice( 0, middle ).join( '' ) + ELLIPSIS, font ) <= maxWidth ) {
			low = middle;
		} else {
			high = middle - 1;
		}
	}
	let cut = chars.slice( 0, low ).join( '' );
	const space = cut.lastIndexOf( ' ' );
	if ( chars[ low ] !== ' ' && space > cut.length * 0.6 ) {
		cut = cut.slice( 0, space );
	}
	return cut.replace( /[\s,;:|.(\-]+$/, '' ) + ELLIPSIS;
}

/** Breaks text into at most `lines` lines of `maxWidth`; the last one is truncated. */
export function wrapLines( text: string, maxWidth: number, lines: number, font: Font, measure: Measure ): string[] {
	const parts = text.replace( /\s+/g, ' ' ).trim().slice( 0, 2000 ).split( ' ' ).filter( Boolean );
	const out: string[] = [];
	let line = '';
	for ( let i = 0; i < parts.length; i++ ) {
		const next = line ? line + ' ' + parts[ i ] : ( parts[ i ] as string );
		if ( measure( next, font ) <= maxWidth ) {
			line = next;
			continue;
		}
		if ( out.length === lines - 1 || ! line ) {
			out.push( truncate( ( line ? line + ' ' : '' ) + parts.slice( i ).join( ' ' ), maxWidth, font, measure ) );
			return out;
		}
		out.push( line );
		line = '';
		i--;
	}
	if ( line ) {
		out.push( line );
	}
	return out;
}
