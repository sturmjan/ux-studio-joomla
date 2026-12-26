import { parseHtml, type ParsedContent } from './html';
import { fold, language } from './stem';
import { createMatcher, type Matcher, type Token } from './text';
import { WORDS } from './words';
import type {
	AnalysisResult, AnalyzeOptions, AnalyzerInput, Grade, GroupId, GroupResult, KeywordReport, ObjectType, Params,
	Status, TestId, TestResult,
} from './types';

interface Definition {
	group: GroupId;
	max: number;
	types: ObjectType[];
}

const ALL: ObjectType[] = [ 'post', 'page', 'product', 'term', 'user' ];
const def = ( group: GroupId, max: number, types: ObjectType[] = ALL ): Definition => ( { group, max, types } );

/** Which tests run for which object type, and their weight. */
export const TESTS: Record<TestId, Definition> = {
	keyword_in_title: def( 'basic', 15 ),
	keyword_in_description: def( 'basic', 6 ),
	keyword_in_url: def( 'basic', 5 ),
	keyword_in_first_content: def( 'basic', 5 ),
	keyword_in_content: def( 'basic', 5 ),
	content_length: def( 'basic', 8 ),
	keyword_in_subheadings: def( 'additional', 3, [ 'post', 'page', 'product', 'term' ] ),
	keyword_in_image_alt: def( 'additional', 3, [ 'post', 'page', 'product' ] ),
	keyword_density: def( 'additional', 6, [ 'post', 'page', 'product', 'term' ] ),
	secondary_keywords: def( 'additional', 3 ),
	keyword_unique: def( 'additional', 4 ),
	url_length: def( 'additional', 4 ),
	internal_links: def( 'additional', 5, [ 'post', 'page', 'product', 'term' ] ),
	external_links: def( 'additional', 4, [ 'post', 'page' ] ),
	external_dofollow: def( 'additional', 2, [ 'post', 'page' ] ),
	title_keyword_start: def( 'title', 4 ),
	title_sentiment: def( 'title', 2, [ 'post' ] ),
	title_power_word: def( 'title', 2, [ 'post' ] ),
	title_number: def( 'title', 2, [ 'post' ] ),
	toc: def( 'readability', 3, [ 'post', 'page' ] ),
	short_paragraphs: def( 'readability', 3 ),
	media: def( 'readability', 4, [ 'post', 'page', 'product', 'term' ] ),
	product_schema: def( 'product', 5, [ 'product' ] ),
	reviews_enabled: def( 'product', 3, [ 'product' ] ),
};

const LENGTH: Record<ObjectType, { good: number; ok: number }> = {
	post: { good: 900, ok: 400 },
	page: { good: 500, ok: 200 },
	product: { good: 200, ok: 80 },
	term: { good: 150, ok: 50 },
	user: { good: 80, ok: 30 },
};

const PARAGRAPH_LIMIT = 120;
const TOC_FROM_WORDS = 600;

export function gradeOf( score: number ): Grade {
	return score >= 80 ? 'good' : score >= 50 ? 'ok' : 'bad';
}

function host( url: string ): string {
	const m = /^(?:[a-z][a-z0-9+.-]*:)?\/\/(?:[^/?#@]*@)?([^/?#:]*)/i.exec( url.trim() );
	return m ? ( m[ 1 ] as string ).toLowerCase().replace( /^www\./, '' ) : '';
}

/** Path of the URL, readable. A bare slug stays as it is. */
function path( url: string ): string {
	const rest = url.trim().replace( /^(?:[a-z][a-z0-9+.-]*:)?\/\/[^/?#]*/i, '' ).split( /[?#]/ )[ 0 ] as string;
	try {
		return decodeURIComponent( rest );
	} catch {
		return rest;
	}
}

function linkKind( href: string, site: string ): 'internal' | 'external' | 'other' {
	const h = href.trim();
	if ( /^(https?:)?\/\//i.test( h ) ) {
		const target = host( h );
		return site && ( target === site || target.endsWith( '.' + site ) ) ? 'internal' : 'external';
	}
	return /^[a-z][a-z0-9+.-]*:/i.test( h ) ? 'other' : 'internal';
}

interface Outcome {
	status: Status;
	/** Suffix of the message key; the status when left out. */
	variant?: string;
	params?: Params;
	/** Share of `max` for 'ok'. */
	ratio?: number;
}

const yes = ( passed: boolean, params?: Params ): Outcome => ( { status: passed ? 'good' : 'bad', params } );

interface State {
	input: AnalyzerInput;
	options: AnalyzeOptions;
	m: Matcher;
	doc: ParsedContent;
	content: Token[];
	wordCount: number;
	keywords: { text: string; needle: Token[] }[];
	primary: Token[];
}

function titleWords( s: State, list: 'power' | 'positive' | 'negative' ): boolean {
	const known = new Set( s.m.tokens( WORDS[ s.m.lang ][ list ] ).flatMap( ( t ) => t.stems ) );
	return s.m.tokens( s.input.title ).some( ( t ) => t.stems.some( ( stem ) => stem.length > 2 && known.has( stem ) ) );
}

function occurrences( s: State ): { count: number; density: number } {
	// Positions are shared between keywords so that "chata" inside "horská chata" is not counted twice.
	const covered = new Set<number>();
	let count = 0;
	for ( const keyword of [ ...s.keywords ].sort( ( a, b ) => b.needle.length - a.needle.length ) ) {
		for ( const at of s.m.find( s.content, keyword.needle ) ) {
			if ( ! covered.has( at ) ) {
				count++;
				for ( let i = 0; i < keyword.needle.length; i++ ) {
					covered.add( at + i );
				}
			}
		}
	}
	const density = s.wordCount ? Math.round( ( count / s.wordCount ) * 10000 ) / 100 : 0;
	return { count, density };
}

const anyKeyword = ( s: State, text: string ): boolean => s.keywords.some( ( k ) => s.m.has( text, k.needle ) );

const RUN: Record<TestId, ( s: State ) => Outcome> = {
	keyword_in_title: ( s ) => yes( s.m.has( s.input.title, s.primary ) ),
	keyword_in_description: ( s ) => yes( s.m.has( s.input.description, s.primary ) ),
	keyword_in_url: ( s ) => {
		const slug = path( s.input.url );
		if ( s.m.has( slug, s.primary ) ) {
			return { status: 'good' };
		}
		// Keyword written without separators in the slug.
		const joined = s.primary.map( ( t ) => fold( t.word ) ).join( '' );
		if ( joined.length > 3 && fold( slug ).replace( /[^a-z0-9]/g, '' ).includes( joined ) ) {
			return { status: 'good' };
		}
		const parts = s.m.meaning( slug );
		const hit = s.primary.filter( ( k ) => s.m.find( parts, [ k ] ).length ).length;
		return { status: s.primary.length > 1 && hit * 2 >= s.primary.length ? 'ok' : 'bad' };
	},
	keyword_in_first_content: ( s ) => {
		const size = Math.max( Math.ceil( s.content.length * 0.1 ), 30 ) + s.primary.length - 1;
		return yes( s.m.find( s.content.slice( 0, size ), s.primary ).length > 0 );
	},
	keyword_in_content: ( s ) => yes( s.m.find( s.content, s.primary ).length > 0 ),
	content_length: ( s ) => {
		const limit = s.options.contentLength?.[ s.input.type ] ?? LENGTH[ s.input.type ];
		const status: Status = s.wordCount >= limit.good ? 'good' : s.wordCount >= limit.ok ? 'ok' : 'bad';
		return { status, params: { count: s.wordCount, target: limit.good } };
	},
	keyword_in_subheadings: ( s ) => {
		if ( ! s.doc.subheadings.length ) {
			// Short texts do not need subheadings.
			return s.wordCount < 300 ? { status: 'na', variant: 'none' } : { status: 'bad', variant: 'none' };
		}
		return yes( s.doc.subheadings.some( ( h ) => anyKeyword( s, h ) ) );
	},
	keyword_in_image_alt: ( s ) => {
		const images = [ ...s.doc.images, ...( s.input.images ?? [] ) ];
		if ( ! images.length ) {
			return { status: 'na' };
		}
		return yes( images.some( ( img ) => anyKeyword( s, img.alt ?? '' ) ) );
	},
	keyword_density: ( s ) => {
		if ( ! s.wordCount ) {
			return { status: 'na' };
		}
		const { count, density } = occurrences( s );
		const params = { count, density };
		// In a short text two mentions are natural even though the percentage is high.
		if ( count >= 1 && count <= 2 && s.wordCount < 150 ) {
			return { status: 'good', params };
		}
		if ( density > 3.5 ) {
			return { status: 'bad', variant: 'high', params };
		}
		if ( density < 0.3 ) {
			return { status: 'bad', variant: 'low', params };
		}
		return { status: density >= 0.5 && density <= 2.5 ? 'good' : 'ok', params };
	},
	secondary_keywords: ( s ) => {
		const others = s.keywords.slice( 1 );
		if ( ! others.length ) {
			return { status: 'na' };
		}
		const missing = others.filter( ( k ) => ! s.m.find( s.content, k.needle ).length ).length;
		return { status: missing === 0 ? 'good' : missing < others.length ? 'ok' : 'bad', params: { missing, total: others.length } };
	},
	keyword_unique: ( s ) => ( s.input.keywordUsedElsewhere === undefined ? { status: 'na' } : yes( ! s.input.keywordUsedElsewhere ) ),
	url_length: ( s ) => {
		const length = [ ...s.input.url.trim() ].length;
		if ( ! length ) {
			return { status: 'na' };
		}
		return { status: length <= 75 ? 'good' : length <= 100 ? 'ok' : 'bad', params: { length } };
	},
	internal_links: ( s ) => {
		const site = host( s.input.siteUrl ?? s.input.url );
		const count = s.doc.links.filter( ( l ) => linkKind( l.href, site ) === 'internal' ).length;
		return yes( count > 0, { count } );
	},
	external_links: ( s ) => {
		const site = host( s.input.siteUrl ?? s.input.url );
		const count = s.doc.links.filter( ( l ) => linkKind( l.href, site ) === 'external' ).length;
		return yes( count > 0, { count } );
	},
	external_dofollow: ( s ) => {
		const site = host( s.input.siteUrl ?? s.input.url );
		const external = s.doc.links.filter( ( l ) => linkKind( l.href, site ) === 'external' );
		if ( ! external.length ) {
			return { status: 'na' };
		}
		return yes( external.some( ( l ) => ! /\b(nofollow|sponsored|ugc)\b/.test( l.rel ) ) );
	},
	title_keyword_start: ( s ) => {
		const tokens = s.m.meaning( s.input.title );
		const at = s.m.find( tokens, s.primary )[ 0 ];
		if ( at === undefined ) {
			return { status: 'bad' };
		}
		return { status: at <= Math.max( 1, Math.floor( tokens.length / 4 ) ) ? 'good' : 'ok' };
	},
	title_sentiment: ( s ) => yes( titleWords( s, 'positive' ) || titleWords( s, 'negative' ) ),
	title_power_word: ( s ) => yes( titleWords( s, 'power' ) ),
	title_number: ( s ) => yes( /\d/.test( s.input.title ) ),
	toc: ( s ) => {
		if ( s.doc.hasToc || s.input.hasToc ) {
			return { status: 'good' };
		}
		return { status: s.wordCount < TOC_FROM_WORDS ? 'na' : 'bad' };
	},
	short_paragraphs: ( s ) => {
		if ( ! s.doc.paragraphs.length ) {
			return { status: 'na' };
		}
		const sizes = s.doc.paragraphs.map( ( p ) => p.split( ' ' ).length );
		const longest = sizes.reduce( ( a, b ) => Math.max( a, b ), 0 );
		const count = sizes.filter( ( n ) => n > PARAGRAPH_LIMIT ).length;
		const params = { count, longest, limit: PARAGRAPH_LIMIT };
		return { status: ! count ? 'good' : longest <= 200 ? 'ok' : 'bad', params };
	},
	media: ( s ) => {
		const images = s.doc.images.length + ( s.input.images?.length ?? 0 );
		const videos = s.doc.videos;
		const enough = s.input.type === 'post' || s.input.type === 'page' ? 2 : 1;
		const status: Status = videos || images >= enough ? 'good' : images ? 'ok' : 'bad';
		return { status, params: { images, videos } };
	},
	product_schema: ( s ) => ( s.input.product?.hasSchema === undefined ? { status: 'na' } : yes( s.input.product.hasSchema ) ),
	reviews_enabled: ( s ) => ( s.input.product?.reviewsEnabled === undefined ? { status: 'na' } : yes( s.input.product.reviewsEnabled ) ),
};

/** Tests that make no sense without a focus keyword. */
const NEEDS_KEYWORD = new Set<TestId>( [
	'keyword_in_title', 'keyword_in_description', 'keyword_in_url', 'keyword_in_first_content', 'keyword_in_content',
	'keyword_in_subheadings', 'keyword_in_image_alt', 'keyword_density', 'keyword_unique', 'title_keyword_start',
] );

export function analyze( input: AnalyzerInput, options: AnalyzeOptions = {} ): AnalysisResult {
	const type: ObjectType = ALL.includes( input.type ) ? input.type : 'post';
	const safe: AnalyzerInput = {
		...input, type, title: input.title ?? '', description: input.description ?? '', url: input.url ?? '', content: input.content ?? '',
	};
	const m = createMatcher( language( input.locale ) );
	const doc = parseHtml( safe.content );
	const all = m.tokens( doc.text );
	const content = m.content( all );
	const seen = new Set<string>();
	const keywords: State['keywords'] = [];
	for ( const raw of input.keywords ?? [] ) {
		const text = String( raw ).trim();
		const needle = m.meaning( text );
		if ( needle.length && ! seen.has( fold( text ) ) ) {
			seen.add( fold( text ) );
			keywords.push( { text, needle } );
		}
	}
	const state: State = {
		input: safe, options, m, doc, content,
		wordCount: all.length,
		keywords,
		primary: keywords[ 0 ]?.needle ?? [],
	};

	const tests: TestResult[] = [];
	for ( const id of Object.keys( TESTS ) as TestId[] ) {
		const definition = TESTS[ id ];
		if ( ! definition.types.includes( type ) || options.disabled?.includes( id ) ) {
			continue;
		}
		const missing = ! keywords.length && NEEDS_KEYWORD.has( id );
		const outcome: Outcome = missing ? { status: 'bad' } : RUN[ id ]( state );
		const max = outcome.status === 'na' ? 0 : definition.max;
		const points = outcome.status === 'good' ? max : outcome.status === 'ok' ? Math.round( max * 0.5 ) : 0;
		tests.push( {
			id, group: definition.group, status: outcome.status, points, max,
			message: missing ? 'common.no_keyword' : id + '.' + ( outcome.variant ?? outcome.status ),
			params: outcome.params ?? {},
		} );
	}

	const ratio = ( list: TestResult[] ): { points: number; max: number; score: number } => {
		const points = list.reduce( ( a, t ) => a + t.points, 0 );
		const max = list.reduce( ( a, t ) => a + t.max, 0 );
		return { points, max, score: max ? Math.round( ( points / max ) * 100 ) : 0 };
	};
	const groups: GroupResult[] = [];
	for ( const id of [ 'basic', 'additional', 'title', 'readability', 'product' ] as GroupId[] ) {
		const list = tests.filter( ( t ) => t.group === id );
		if ( list.length ) {
			const r = ratio( list );
			groups.push( { id, status: r.max ? gradeOf( r.score ) : 'na', points: r.points, max: r.max, tests: list.map( ( t ) => t.id ) } );
		}
	}

	const reports: KeywordReport[] = keywords.map( ( k, i ) => {
		const count = m.find( content, k.needle ).length;
		return {
			keyword: k.text,
			primary: i === 0,
			inTitle: m.has( safe.title, k.needle ),
			inDescription: m.has( safe.description, k.needle ),
			inUrl: m.has( path( safe.url ), k.needle ),
			count,
			density: state.wordCount ? Math.round( ( count / state.wordCount ) * 10000 ) / 100 : 0,
		};
	} );

	const score = ratio( tests ).score;
	return { score, grade: gradeOf( score ), words: state.wordCount, groups, tests, keywords: reports };
}
