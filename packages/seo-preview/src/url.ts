/** Only addresses that cannot run code are put into src attributes. */
export function safeImageUrl( url: string | undefined ): string {
	const value = ( url ?? '' ).trim();
	if ( ! value || /[\u0000-\u001f]/.test( value ) ) {
		return '';
	}
	if ( /^[a-z][a-z0-9+.-]*:/i.test( value ) ) {
		return /^(https?:|blob:|data:image\/(png|jpe?g|gif|webp|avif)[;,])/i.test( value ) ? value : '';
	}
	return value;
}

export function hostname( url: string ): string {
	const rest = url.trim().replace( /^(?:[a-z][a-z0-9+.-]*:)?\/\//i, '' ).split( /[/?#]/ )[ 0 ] ?? '';
	return ( rest.split( '@' ).pop() ?? '' ).replace( /:\d+$/, '' ).toLowerCase();
}

/** Path below the host: given breadcrumb names, otherwise decoded URL segments. */
export function crumbs( url: string, names?: string[] ): string[] {
	if ( names?.length ) {
		return names;
	}
	const path = url.trim().replace( /^(?:[a-z][a-z0-9+.-]*:)?\/\/[^/?#]*/i, '' ).split( /[?#]/ )[ 0 ] ?? '';
	return path.split( '/' ).filter( Boolean ).map( ( part ) => {
		try {
			return decodeURIComponent( part );
		} catch {
			return part;
		}
	} );
}
