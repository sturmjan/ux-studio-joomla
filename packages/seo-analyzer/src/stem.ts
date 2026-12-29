// Own light stemmer for Czech, Slovak and English. It does not look for the one true root: it returns a few
// candidate stems and two words match when the candidates meet. Works on text with or without diacritics.
import type { Language } from './types';

export function language( locale?: string ): Language {
	const code = ( locale ?? '' ).slice( 0, 2 ).toLowerCase();
	return code === 'cs' || code === 'sk' ? code : 'en';
}

export function fold( value: string ): string {
	return value.toLowerCase().normalize( 'NFD' ).replace( /\p{M}+/gu, '' );
}

/** Words as written (lower case, diacritics kept). Apostrophes are dropped. */
export function words( value: string ): string[] {
	return value.normalize( 'NFC' ).toLowerCase().replace( /['’]/g, '' ).match( /[\p{L}\p{N}]+/gu ) ?? [];
}

// Case and gender endings without diacritics, written for this project.
const SLAVIC_ENDINGS = [
	'ovych', 'ovymi', 'oveho', 'ovemu', 'atech', 'ovym', 'ovou', 'atum', 'iach', 'ata', 'aty', 'ech', 'ich', 'ych', 'och',
	'ach', 'ami', 'emi', 'imi', 'ymi', 'eho', 'iho', 'emu', 'imu', 'ovi', 'ove', 'ovy', 'ova', 'ovo', 'eti', 'ete',
	'etem', 'iam', 'ou', 'em', 'im', 'ym', 'um', 'am', 'om', 'ov', 'ej', 'mi', 'ho', 'ia', 'ie', 'iu', 'ii',
	'a', 'e', 'i', 'o', 'u', 'y',
];

const VOWELS = 'aeiouy';

function slavicStems( folded: string, raw: string ): string[] {
	const out = new Set<string>( [ folded ] );
	const add = ( stem: string, ending: string ): void => {
		out.add( stem );
		// Softened consonant before e / i: Praha - Praze, ruka - ruce, socha - soše.
		if ( ending === 'e' || ending === 'i' ) {
			const last = stem[ stem.length - 1 ];
			if ( last === 'z' ) {
				out.add( stem.slice( 0, -1 ) + 'h' );
			} else if ( last === 'c' ) {
				out.add( stem.slice( 0, -1 ) + 'k' );
			} else if ( last === 's' ) {
				out.add( stem.slice( 0, -1 ) + 'ch' );
			}
		}
	};
	for ( const ending of SLAVIC_ENDINGS ) {
		if ( folded.length - ending.length >= 3 && folded.endsWith( ending ) ) {
			add( folded.slice( 0, -ending.length ), ending );
		}
	}
	// Moving e: domek - domku, firem - firma, okno - oken.
	for ( const stem of [ ...out ] ) {
		const l = stem.length;
		if ( l >= 4 && stem[ l - 2 ] === 'e' && 'kcnmlr'.includes( stem[ l - 1 ] as string ) && ! VOWELS.includes( stem[ l - 3 ] as string ) ) {
			out.add( stem.slice( 0, -2 ) + stem[ l - 1 ] );
		}
	}
	// Vowel change: dům - domu, kůň - koně.
	if ( raw.includes( 'ů' ) || raw.includes( 'ô' ) ) {
		for ( const stem of [ ...out ] ) {
			const source = raw.includes( 'ů' ) ? 'u' : 'o';
			const at = stem.lastIndexOf( source );
			if ( at >= 0 ) {
				out.add( stem.slice( 0, at ) + 'o' + stem.slice( at + 1 ) );
			}
		}
	}
	return [ ...out ];
}

function englishStems( word: string ): string[] {
	const out = new Set<string>( [ word ] );
	const cut = ( ending: string, add = '' ): void => {
		if ( word.length - ending.length >= 3 && word.endsWith( ending ) ) {
			const stem = word.slice( 0, -ending.length ) + add;
			out.add( stem );
			const l = stem.length;
			if ( ( ending === 'ing' || ending === 'ed' || ending === 'er' ) && l >= 4 && stem[ l - 1 ] === stem[ l - 2 ] ) {
				out.add( stem.slice( 0, -1 ) );
			}
		}
	};
	if ( ! word.endsWith( 'ss' ) ) {
		cut( 's' );
	}
	cut( 'es' );
	cut( 'ies', 'y' );
	cut( 'ing' );
	cut( 'ing', 'e' );
	cut( 'ed' );
	cut( 'ed', 'e' );
	cut( 'er' );
	return [ ...out ];
}

export function stems( word: string, lang: Language ): string[] {
	const folded = fold( word );
	if ( /\d/.test( folded ) || folded.length < 3 ) {
		return [ folded ];
	}
	return lang === 'en' ? englishStems( folded ) : slavicStems( folded, word );
}
