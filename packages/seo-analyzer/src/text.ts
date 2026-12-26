import { fold, stems, words } from './stem';
import { WORDS } from './words';
import type { Language } from './types';

export interface Token {
	word: string;
	stems: string[];
}

export interface Matcher {
	lang: Language;
	/** All words, stop words included. */
	tokens( text: string ): Token[];
	/** Words that carry meaning (stop words removed). */
	meaning( text: string ): Token[];
	/** The same filter for tokens that are already read. */
	content( all: Token[] ): Token[];
	/** Start positions (in `meaning` tokens) of the phrase. */
	find( haystack: Token[], needle: Token[] ): number[];
	has( text: string, needle: Token[] ): boolean;
}

export function createMatcher( lang: Language ): Matcher {
	// One shared token per distinct word: long texts repeat words a lot.
	const cache = new Map<string, Token & { stop: boolean }>();
	const stop = new Set( words( WORDS[ lang ].stop ).map( fold ) );

	const read = ( word: string ): Token & { stop: boolean } => {
		let found = cache.get( word );
		if ( ! found ) {
			found = { word, stems: stems( word, lang ), stop: stop.has( fold( word ) ) };
			cache.set( word, found );
		}
		return found;
	};

	const tokens = ( text: string ): Token[] => words( text ).map( read );

	const content = ( all: Token[] ): Token[] => {
		const kept = all.filter( ( t ) => ! ( t as Token & { stop: boolean } ).stop );
		return kept.length ? kept : all;
	};

	const meaning = ( text: string ): Token[] => content( tokens( text ) );

	const same = ( a: Token, b: Token ): boolean => a.word === b.word || a.stems.some( ( s ) => b.stems.includes( s ) );

	const find = ( haystack: Token[], needle: Token[] ): number[] => {
		const found: number[] = [];
		const size = needle.length;
		if ( ! size ) {
			return found;
		}
		for ( let i = 0; i + size <= haystack.length; i++ ) {
			let k = 0;
			while ( k < size && same( haystack[ i + k ] as Token, needle[ k ] as Token ) ) {
				k++;
			}
			if ( k === size ) {
				found.push( i );
				i += size - 1;
			}
		}
		return found;
	};

	return { lang, tokens, meaning, content, find, has: ( text, needle ) => find( meaning( text ), needle ).length > 0 };
}
