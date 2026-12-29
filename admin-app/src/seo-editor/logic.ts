/** Pure helpers of the editor panel: the same variable and tidy rules as the PHP side, for text that is being typed. */

export function replaceVariables( template: string, values: Record< string, string >, separator: string ): string {
	let empty = false;
	const held: string[] = [];
	let out = template.replace( /(%%?)([a-zA-Z][a-zA-Z0-9_]*)(?:\(((?:(?!\)%).)*)\))?\1/g, ( _all, _mark, name: string ) => {
		const key = name.toLowerCase();
		if ( key === 'sep' ) {
			return separator;
		}
		const value = ( values[ key ] ?? '' ).trim();
		if ( value === '' ) {
			empty = true;
			return '';
		}
		held.push( value );
		return `\u0002${ held.length - 1 }\u0003`;
	} );
	if ( empty ) {
		const set = ( '-|–—·•»«~*/:' + separator ).replace( /[-\\\]^]/g, '\\$&' );
		out = out.replace( /\s+/g, ' ' )
			.replace( new RegExp( `(^| )([${ set }])(?: [${ set }])+(?= |$)`, 'g' ), '$1$2' )
			.trim()
			.replace( new RegExp( `^[${ set }](?= |$)|(^| )[${ set }]$`, 'g' ), '' );
	}
	return out.replace( /\s+/g, ' ' ).trim().replace( /\u0002(\d+)\u0003/g, ( _all, i: string ) => held[ Number( i ) ] ?? '' );
}

export function plain( html: string ): string {
	const doc = new DOMParser().parseFromString( html.replace( /<\/(p|h[1-6]|li|div)>|<br\s*\/?>/gi, ' ' ), 'text/html' );
	doc.querySelectorAll( 'script,style' ).forEach( ( el ) => el.remove() );
	return ( doc.body.textContent ?? '' ).replace( /\{[a-z][a-z0-9_]*(\s[^{}]*)?\}/gi, ' ' ).replace( /\s+/g, ' ' ).trim();
}

export function shorten( text: string, max = 155 ): string {
	if ( text.length <= max ) {
		return text;
	}
	const cut = text.slice( 0, max );
	const space = cut.lastIndexOf( ' ' );
	return cut.slice( 0, space > max / 2 ? space : max ).replace( /[ ,;:.-]+$/, '' ) + '…';
}
