/**
 * Analysis, suggestions and previews under the "SEO" tab of the Joomla edit forms. Reads the values straight from the
 * form (Joomla's own title, page title and description fields included) and writes accepted suggestions back into them.
 */
import { useEffect, useMemo, useState } from 'react';
import {
	analyze, messages, suggestDescriptions, suggestTitles, textWidth,
	DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH, TITLE_FONT_SIZE, TITLE_MAX_WIDTH, type Suggestion,
} from '../../../packages/seo-analyzer/src';
import { SeoPreviews } from '../../../packages/seo-preview/src';
import { czechPreviewLabels, translator } from './labels';
import { plain, replaceVariables, shorten } from './logic';

export interface Boot {
	type: 'article' | 'category' | 'menu';
	locale: string;
	siteName: string;
	siteUrl: string;
	url: string;
	vars: Record< string, string >;
	template: { title: string; description: string };
	separator: string;
	image: string;
	title: string;
	description: string;
	messages: 'cs' | 'en';
}

interface Editor {
	getValue: () => string;
}

interface EditorApi {
	JoomlaEditor: { get: ( id: string ) => Editor | false | null | undefined };
}

/** Joomla publishes its editor registry only as a module of the page's import map. */
let editorApi: EditorApi | null = null;
const EDITOR_API = 'editor-api';
void ( import( /* @vite-ignore */ EDITOR_API ) as Promise< EditorApi > ).then( ( m ) => ( editorApi = m ) ).catch( () => undefined );

/** Form control ids per object type: Joomla's own fields. */
const FIELDS = {
	article: { name: 'jform_title', title: 'jform_attribs_article_page_title', description: 'jform_metadesc', content: 'jform_articletext' },
	category: { name: 'jform_title', title: 'jform_uxsseo_title', description: 'jform_metadesc', content: 'jform_description' },
	menu: { name: 'jform_title', title: 'jform_params_page_title', description: 'jform_params_menu_meta_description', content: '' },
} as const;

function control( id: string ): HTMLInputElement | HTMLTextAreaElement | null {
	const el = document.getElementById( id );
	return el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement ? el : null;
}

const value = ( id: string ): string => control( id )?.value ?? '';

function content( id: string ): string {
	if ( ! id ) {
		return '';
	}
	try {
		const editor = editorApi?.JoomlaEditor.get( id );
		return editor ? editor.getValue() : value( id );
	} catch {
		return value( id );
	}
}

interface Form {
	name: string;
	title: string;
	description: string;
	content: string;
	keywords: string;
	ogTitle: string;
	ogDescription: string;
}

function read( type: Boot[ 'type' ] ): Form {
	const f = FIELDS[ type ];
	return {
		name: value( f.name ),
		title: value( f.title ),
		description: value( f.description ),
		content: content( f.content ),
		keywords: value( 'jform_uxsseo_keywords' ),
		ogTitle: value( 'jform_uxsseo_og_title' ),
		ogDescription: value( 'jform_uxsseo_og_description' ),
	};
}

function write( id: string, text: string ): void {
	const el = control( id );
	if ( el ) {
		el.value = text;
		el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}
}

export function Panel( { boot }: { boot: Boot } ): JSX.Element {
	const [ form, setForm ] = useState< Form >( () => read( boot.type ) );
	const t = useMemo( () => translator( boot.messages ), [ boot.messages ] );

	// The rich text editor gives no events through a common API, so the form is looked at once a second.
	useEffect( () => {
		const timer = window.setInterval( () => {
			setForm( ( old ) => {
				const next = read( boot.type );
				return JSON.stringify( next ) === JSON.stringify( old ) ? old : next;
			} );
		}, 1000 );
		return () => window.clearInterval( timer );
	}, [ boot.type ] );

	const text = plain( form.content );
	const values: Record< string, string > = {
		...boot.vars,
		title: boot.type === 'menu' ? boot.vars.title || form.name : form.name,
		excerpt: text ? shorten( text ) : boot.vars.excerpt ?? '',
		term: boot.type === 'category' ? form.name : boot.vars.term ?? '',
		term_description: boot.type === 'category' ? shorten( text ) : '',
	};
	const resolve = ( template: string ): string => replaceVariables( template, values, boot.separator );
	const title = resolve( form.title || boot.template.title );
	const description = resolve( form.description || boot.template.description );
	const keywords = form.keywords.split( ',' ).map( ( k ) => k.trim() ).filter( Boolean );

	const result = analyze( {
		type: boot.type === 'article' ? 'post' : boot.type === 'category' ? 'term' : 'page',
		locale: boot.locale.replace( '-', '_' ),
		title, description, url: boot.url, content: form.content, keywords, siteUrl: boot.siteUrl,
		images: boot.image ? [ { src: boot.image } ] : [],
	} );

	// The analyzer's score is saved with the form, for the list in the bulk editor.
	useEffect( () => {
		const score = document.getElementById( 'jform_uxsseo_score' ) as HTMLInputElement | null;
		if ( score ) {
			score.value = String( result.score );
		}
	}, [ result.score ] );

	const input = {
		title: form.name, keyword: keywords[ 0 ], content: form.content, locale: boot.locale.replace( '-', '_' ),
		siteName: boot.siteName, separator: boot.separator, year: new Date().getFullYear(),
	};
	const titles = form.name ? suggestTitles( input ).slice( 0, 5 ) : [];
	const descriptions = text ? suggestDescriptions( input ).slice( 0, 4 ) : [];

	const meter = ( current: string, size: number, max: number ): JSX.Element => {
		const width = Math.round( textWidth( current, size ) );
		return <span className={ width > max ? 'uxse-over' : 'uxse-muted' }>{ t( '{width} of {max} px', { width, max } ) }</span>;
	};
	const suggestions = ( heading: string, list: Suggestion[], field: string ): JSX.Element => (
		<details>
			<summary>{ t( heading ) }</summary>
			{ list.length === 0 ? <p className="uxse-muted">{ t( 'Nothing to suggest yet. Write some content first.' ) }</p> : (
				<ul className="uxse-list">
					{ list.map( ( s ) => (
						<li key={ s.text }>
							<button type="button" className="btn btn-sm btn-secondary" onClick={ () => write( field, s.text ) }>{ t( 'Use' ) }</button>
							<span>{ s.text } <small className="uxse-muted">{ t( messages[ s.reason ] ?? s.reason ) }</small></span>
						</li>
					) ) }
				</ul>
			) }
		</details>
	);

	return (
		<div className="uxse">
			<h3>{ t( 'SEO analysis' ) } <span className={ `uxse-score uxse-${ result.grade }` }>{ t( 'Score' ) } { result.score }</span></h3>
			<p className="uxse-muted">{ t( 'The panel reads what is in the form. Nothing is sent anywhere.' ) }</p>
			<p><strong>{ t( 'Title' ) }:</strong> { title } { meter( title, TITLE_FONT_SIZE, TITLE_MAX_WIDTH ) }</p>
			<p><strong>{ t( 'Description' ) }:</strong> { description } { meter( description, DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH ) }</p>
			{ suggestions( 'Suggested titles', titles, FIELDS[ boot.type ].title ) }
			{ suggestions( 'Suggested descriptions', descriptions, FIELDS[ boot.type ].description ) }
			{ result.groups.filter( ( g ) => g.tests.length > 0 && g.id !== 'product' ).map( ( group ) => (
				<details key={ group.id } open={ group.id === 'basic' }>
					<summary><span className={ `uxse-dot uxse-${ group.status }` } /> { t( messages[ `group.${ group.id }` ] ?? group.id ) }</summary>
					<ul className="uxse-tests">
						{ result.tests.filter( ( test ) => test.group === group.id && test.status !== 'na' ).map( ( test ) => (
							<li key={ test.id }><span className={ `uxse-dot uxse-${ test.status }` } /> { t( messages[ test.message ] ?? test.message, test.params ) }</li>
						) ) }
					</ul>
				</details>
			) ) }
			<h4>{ t( 'Search result and social previews' ) }</h4>
			<SeoPreviews
				labels={ boot.messages === 'cs' ? czechPreviewLabels : undefined }
				data={ {
					title, description, url: boot.url, siteName: boot.siteName, keywords,
					image: boot.image ? { url: boot.image } : undefined,
					social: { title: form.ogTitle ? resolve( form.ogTitle ) : title, description: form.ogDescription ? resolve( form.ogDescription ) : description },
				} }
			/>
		</div>
	);
}
