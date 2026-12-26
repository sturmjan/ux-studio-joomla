// Rule-based title and description variants. Only text from the input and fixed neutral phrases is used:
// no prices, ratings or dates that were not passed in.
import { parseHtml } from './html';
import {
	DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH, TITLE_FONT_SIZE, TITLE_MAX_WIDTH, textWidth,
} from './measure';
import { fold, language } from './stem';
import { createMatcher, type Matcher, type Token } from './text';
import { WORDS } from './words';
import type { Language, SuggestInput, Suggestion } from './types';

interface Phrases {
	question: string;
	guide: string;
	more: string;
	/** Forms for 1, 2-4 and 5+ items. */
	tips: [ string, string, string ];
}

const PHRASES: Record<Language, Phrases> = {
	cs: {
		question: '{kw}: co potřebujete vědět?', guide: '{kw}: přehledný průvodce', more: 'Zjistěte více.',
		tips: [ '{n} tip', '{n} tipy', '{n} tipů' ],
	},
	sk: {
		question: '{kw}: čo potrebujete vedieť?', guide: '{kw}: prehľadný sprievodca', more: 'Zistite viac.',
		tips: [ '{n} tip', '{n} tipy', '{n} tipov' ],
	},
	en: {
		question: '{kw}: what do you need to know?', guide: '{kw}: a clear guide', more: 'Learn more.',
		tips: [ '{n} tip', '{n} tips', '{n} tips' ],
	},
};

const clean = ( value: string | undefined ): string => ( value ?? '' ).replace( /\s+/g, ' ' ).trim();
const capital = ( value: string ): string => value.charAt( 0 ).toUpperCase() + value.slice( 1 );

/** Cuts at a word boundary so that the text fits the width. */
function fit( text: string, size: number, max: number, ellipsis = '' ): string {
	if ( textWidth( text, size ) <= max ) {
		return text;
	}
	const parts = text.split( ' ' );
	while ( parts.length > 1 ) {
		parts.pop();
		const cut = parts.join( ' ' ).replace( /[\s,;:|.\-–—(]+$/, '' );
		if ( textWidth( cut + ellipsis, size ) <= max ) {
			return cut + ellipsis;
		}
	}
	return '';
}

function widthScore( width: number, max: number ): number {
	if ( width > max ) {
		return 0;
	}
	const share = width / max;
	return share >= 0.7 ? 40 : Math.round( ( share / 0.7 ) * 40 );
}

function titleScore( text: string, keyword: Token[], m: Matcher ): number {
	let score = widthScore( textWidth( text, TITLE_FONT_SIZE ), TITLE_MAX_WIDTH );
	const tokens = m.meaning( text );
	const at = m.find( tokens, keyword )[ 0 ];
	if ( at !== undefined ) {
		score += at <= 1 ? 45 : 35;
	}
	const strong = new Set( m.tokens( WORDS[ m.lang ].power + ' ' + WORDS[ m.lang ].positive ).flatMap( ( t ) => t.stems ) );
	if ( tokens.some( ( t ) => t.stems.some( ( s ) => s.length > 2 && strong.has( s ) ) ) ) {
		score += 8;
	}
	if ( /\d/.test( text ) ) {
		score += 7;
	}
	return Math.min( 100, score );
}

function collect( list: [ string, string ][], size: number, score: ( text: string ) => number ): Suggestion[] {
	const seen = new Set<string>();
	const out: Suggestion[] = [];
	for ( const [ raw, reason ] of list ) {
		const text = clean( raw );
		const key = fold( text );
		if ( text && ! seen.has( key ) ) {
			seen.add( key );
			out.push( { text, reason: 'suggest.reason.' + reason, width: textWidth( text, size ), score: score( text ) } );
		}
	}
	return out.sort( ( a, b ) => b.score - a.score );
}

export function suggestTitles( input: SuggestInput ): Suggestion[] {
	const lang = language( input.locale );
	const m = createMatcher( lang );
	const phrases = PHRASES[ lang ];
	const title = clean( input.title );
	const keyword = clean( input.keyword );
	const site = clean( input.siteName );
	const location = clean( input.location );
	const sep = ' ' + ( clean( input.separator ) || '|' ) + ' ';
	const needle = m.meaning( keyword );
	const type = input.type ?? 'post';
	const has = ( text: string, part: string ): boolean => fold( text ).includes( fold( part ) );
	const list: [ string, string ][] = [];

	// The title with the keyword at its start.
	let lead = title;
	if ( keyword ) {
		const at = m.find( m.meaning( title ), needle )[ 0 ];
		lead = at === 0 ? title : title ? capital( keyword ) + ': ' + title : capital( keyword );
	}
	list.push( [ title, 'current' ] );
	if ( keyword ) {
		list.push( [ lead, 'keyword_first' ] );
	}
	const base = lead || title;
	if ( base && site && ! has( base, site ) ) {
		list.push( [ base + sep + site, 'title_site' ] );
		if ( keyword ) {
			list.push( [ capital( keyword ) + sep + site, 'keyword_site' ] );
		}
	}
	const year = input.year;
	if ( base && year && Number.isInteger( year ) && ! base.includes( String( year ) ) ) {
		list.push( [ base + ' (' + year + ')', 'year' ] );
	}
	if ( base && location && ! m.has( base, m.meaning( location ) ) ) {
		list.push( [ base + sep + location, 'location' ] );
	}
	if ( keyword && ( type === 'post' || type === 'page' ) ) {
		list.push( [ phrases.question.replace( '{kw}', capital( keyword ) ), 'question' ] );
		if ( type === 'post' ) {
			list.push( [ phrases.guide.replace( '{kw}', capital( keyword ) ), 'power' ] );
		}
	}
	const n = input.itemCount;
	if ( keyword && n && Number.isInteger( n ) && n > 0 ) {
		const form = n === 1 ? 0 : n <= 4 ? 1 : 2;
		list.push( [ capital( keyword ) + ': ' + phrases.tips[ form ].replace( '{n}', String( n ) ), 'number' ] );
	}
	for ( const [ text ] of [ ...list ] ) {
		if ( textWidth( text, TITLE_FONT_SIZE ) > TITLE_MAX_WIDTH ) {
			list.push( [ fit( text, TITLE_FONT_SIZE, TITLE_MAX_WIDTH ), 'shortened' ] );
		}
	}
	return collect( list, TITLE_FONT_SIZE, ( text ) => titleScore( text, needle, m ) );
}

function sentences( text: string ): string[] {
	const out: string[] = [];
	for ( const block of text.split( '\n' ) ) {
		// A sentence ends with . ! ? followed by a capital letter, so "5. 12." and "např. u" stay together.
		for ( const s of block.split( /(?<=[.!?])\s+(?=\p{Lu})/u ) ) {
			const value = clean( s );
			if ( value.split( ' ' ).length >= 4 ) {
				out.push( /[.!?]$/.test( value ) ? value : value + '.' );
			}
		}
		if ( out.length > 200 ) {
			break;
		}
	}
	return out;
}

/** Joins following sentences while they fit; a single long one is cut. */
function pack( list: string[], from: number, max: number ): string {
	let text = '';
	for ( let i = from; i < list.length; i++ ) {
		const next = text ? text + ' ' + list[ i ] : ( list[ i ] as string );
		if ( textWidth( next, DESCRIPTION_FONT_SIZE ) > max ) {
			break;
		}
		text = next;
	}
	return text || fit( list[ from ] ?? '', DESCRIPTION_FONT_SIZE, max, '...' );
}

export function suggestDescriptions( input: SuggestInput ): Suggestion[] {
	const lang = language( input.locale );
	const m = createMatcher( lang );
	const keyword = clean( input.keyword );
	const needle = m.meaning( keyword );
	const doc = parseHtml( input.content ?? '' );
	const body = sentences( doc.paragraphs.join( '\n' ) );
	const excerpt = sentences( parseHtml( input.excerpt ?? '' ).text );
	const max = DESCRIPTION_MAX_WIDTH;
	const list: [ string, string ][] = [];

	if ( excerpt.length ) {
		list.push( [ pack( excerpt, 0, max ), 'excerpt' ] );
	}
	if ( body.length ) {
		list.push( [ pack( body, 0, max ), 'intro' ] );
		const hit = keyword ? body.findIndex( ( s ) => m.has( s, needle ) ) : -1;
		if ( hit >= 0 ) {
			list.push( [ pack( body, hit, max ), 'keyword_sentence' ] );
		}
	}
	const source = excerpt.length ? excerpt : body;
	if ( source.length ) {
		if ( keyword && ! m.has( pack( source, 0, max ), needle ) ) {
			const prefix = capital( keyword ) + ': ';
			const rest = pack( source, 0, max - textWidth( prefix, DESCRIPTION_FONT_SIZE ) );
			if ( rest ) {
				list.push( [ prefix + rest, 'keyword_lead' ] );
			}
		}
		const more = PHRASES[ lang ].more;
		const room = max - textWidth( ' ' + more, DESCRIPTION_FONT_SIZE );
		const start = pack( source, 0, room );
		if ( start ) {
			list.push( [ start + ' ' + more, 'call_to_action' ] );
		}
	}

	return collect( list, DESCRIPTION_FONT_SIZE, ( text ) => {
		let score = widthScore( textWidth( text, DESCRIPTION_FONT_SIZE ), max ) + 20;
		if ( needle.length && m.has( text, needle ) ) {
			score += 35;
		}
		if ( /[.!?]$/.test( text ) && ! text.endsWith( '...' ) ) {
			score += 5;
		}
		return Math.min( 100, score );
	} );
}
