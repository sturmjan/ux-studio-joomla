const fold = ( s: string ): string => s.toLowerCase().normalize( 'NFD' ).replace( /\p{M}+/gu, '' );

export interface Segment {
	text: string;
	bold: boolean;
}

/** Marks the words that are forms of a keyword word (same beginning, similar length). */
export function highlight( text: string, keywords: string[] = [] ): Segment[] {
	const wanted = keywords.flatMap( ( k ) => fold( k ).match( /[\p{L}\p{N}]+/gu ) ?? [] ).filter( ( w ) => w.length >= 3 );
	if ( ! wanted.length ) {
		return text ? [ { text, bold: false } ] : [];
	}
	const matches = ( word: string ): boolean => {
		const value = fold( word );
		return wanted.some( ( key ) => {
			if ( value === key ) {
				return true;
			}
			const need = Math.max( 4, key.length - 2 );
			return Math.abs( value.length - key.length ) <= 3 && value.slice( 0, need ) === key.slice( 0, need ) && value.length >= need;
		} );
	};
	const out: Segment[] = [];
	for ( const part of text.split( /([\p{L}\p{M}\p{N}]+)/u ) ) {
		if ( ! part ) {
			continue;
		}
		const bold = matches( part );
		const last = out[ out.length - 1 ];
		if ( last && last.bold === bold ) {
			last.text += part;
		} else {
			out.push( { text: part, bold } );
		}
	}
	return out;
}
