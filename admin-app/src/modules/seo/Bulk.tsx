/** Titles and descriptions of many items at once, with the analyzer's widths and suggestions. Saved row by row. */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import {
	suggestDescriptions, suggestTitles, textWidth,
	DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH, TITLE_FONT_SIZE, TITLE_MAX_WIDTH,
} from '../../../../packages/seo-analyzer/src';
import { api, options, queryClient } from '../../app/api';
import { createT } from '../../app/i18n';
import { Loading, pushToast } from '../../app/ui';
import type { Status } from './Page';

const { t } = createT( 'seo' );

type ObjectType = 'article' | 'category' | 'menu';

interface Item {
	id: number;
	name: string;
	title: string;
	description: string;
	resolvedTitle: string;
	resolvedDescription: string;
	noindex: boolean;
	keywords: string;
	content: string;
	url: string;
	public: boolean;
	canEdit: boolean;
	refresh: { facebook?: { ok: boolean; message: string }; indexnow?: { ok: boolean; message: string } } | null;
}

interface List {
	items: Item[];
	total: number;
	page: number;
	pages: number;
}

const failed = ( e: unknown ): void => void pushToast( 'error', e instanceof Error ? e.message : String( e ) );

function Width( { text, size, max }: { text: string; size: number; max: number } ): JSX.Element {
	const width = Math.round( textWidth( text, size ) );
	return <small className={ width > max ? '' : 'uxs-muted' } style={ width > max ? { color: 'var(--uxs-danger)' } : undefined }>{ width } / { max } px</small>;
}

function Row( { type, item, status, reload }: { type: ObjectType; item: Item; status: Status; reload: () => void } ): JSX.Element {
	const [ title, setTitle ] = useState( item.title );
	const [ description, setDescription ] = useState( item.description );
	const [ keywords, setKeywords ] = useState( item.keywords );
	const [ noindex, setNoindex ] = useState( item.noindex );
	const dirty = title !== item.title || description !== item.description || keywords !== item.keywords || noindex !== item.noindex;
	const save = useMutation( {
		mutationFn: () => api.post( `seo/items/${ type }/${ item.id }`, { title, description, keywords, ...( noindex !== item.noindex ? { noindex } : {} ) } ),
		onSuccess: () => {
			pushToast( 'success', t( 'Saved.' ) );
			reload();
		},
		onError: failed,
	} );
	const refresh = useMutation( {
		mutationFn: () => api.post< { state: string } >( 'seo/refresh', { type, id: item.id } ),
		onSuccess: () => {
			pushToast( 'success', t( 'Preview refreshed.' ) );
			reload();
		},
		onError: failed,
	} );
	const input = {
		title: item.name, keyword: keywords.split( ',' )[ 0 ]?.trim() || undefined, content: item.content,
		locale: options().locale.replace( '-', '_' ), siteName: status.siteName, separator: status.separator, year: new Date().getFullYear(),
	};
	const [ open, setOpen ] = useState( false );
	const shownTitle = title && ! title.includes( '%' ) ? title : item.resolvedTitle;
	const shownDescription = description && ! description.includes( '%' ) ? description : item.resolvedDescription;
	const literal = ! status.output && /%[a-z_]+(\([^)]*\))?%/i.test( `${ title } ${ description }` );
	const suggestions = ( heading: string, list: { text: string }[], use: ( text: string ) => void ): JSX.Element | null => list.length === 0 ? null : (
		<div className="uxs-seo-suggest">
			<strong>{ heading }</strong>
			{ list.map( ( s ) => <button key={ s.text } type="button" className="uxs-btn uxs-btn--small" onClick={ () => use( s.text ) }>{ s.text }</button> ) }
		</div>
	);

	return (
		<tr>
			<td className="uxs-seo-item">
				<a href={ item.url } target="_blank" rel="noreferrer">{ item.name }</a>
				{ ! item.public && <div className="uxs-muted">{ t( 'not public' ) }</div> }
				{ item.refresh?.facebook && <div className="uxs-muted">Facebook: { item.refresh.facebook.ok ? 'OK' : item.refresh.facebook.message }</div> }
				{ item.refresh?.indexnow && <div className="uxs-muted">IndexNow: { item.refresh.indexnow.message }</div> }
			</td>
			<td>
				<div className="uxs-seo-fields">
					<div>
						<input type="text" className="uxs-input" value={ title } placeholder={ item.resolvedTitle } aria-label={ t( 'SEO title' ) } disabled={ ! item.canEdit } onChange={ ( e ) => setTitle( e.target.value ) } />
						<Width text={ shownTitle } size={ TITLE_FONT_SIZE } max={ TITLE_MAX_WIDTH } />
					</div>
					<div>
						<textarea className="uxs-input" rows={ 3 } value={ description } placeholder={ item.resolvedDescription } aria-label={ t( 'Description' ) } disabled={ ! item.canEdit } onChange={ ( e ) => setDescription( e.target.value ) } />
						<Width text={ shownDescription } size={ DESCRIPTION_FONT_SIZE } max={ DESCRIPTION_MAX_WIDTH } />
					</div>
					<input type="text" className="uxs-input" value={ keywords } placeholder={ t( 'Focus keywords' ) } aria-label={ t( 'Focus keywords' ) } disabled={ ! item.canEdit } onChange={ ( e ) => setKeywords( e.target.value ) } />
					{ literal && <div className="uxs-inline-warning" role="alert">{ t( 'SEO output is off, so Joomla shows variables such as %sep% literally. Write the text without variables or switch the output on.' ) }</div> }
					<div className="uxs-actions">
						<label className="uxs-seo-check"><input type="checkbox" checked={ noindex } disabled={ ! item.canEdit } onChange={ ( e ) => setNoindex( e.target.checked ) } /> noindex</label>
						<button type="button" className="uxs-btn uxs-btn--small uxs-btn--primary" disabled={ ! dirty || ! item.canEdit || save.isPending } onClick={ () => save.mutate() }>{ t( 'Save' ) }</button>
						<button type="button" className="uxs-btn uxs-btn--small" aria-expanded={ open } disabled={ ! item.canEdit } onClick={ () => setOpen( ! open ) }>{ t( 'Suggest' ) }</button>
						<button type="button" className="uxs-btn uxs-btn--small" disabled={ ! item.canEdit || ! status.output || refresh.isPending } onClick={ () => refresh.mutate() }>{ t( 'Refresh preview' ) }</button>
					</div>
					{ open && (
						<>
							{ suggestions( t( 'Suggested titles' ), suggestTitles( input ).slice( 0, 4 ), setTitle ) }
							{ suggestions( t( 'Suggested descriptions' ), suggestDescriptions( input ).slice( 0, 3 ), setDescription ) }
						</>
					) }
				</div>
			</td>
		</tr>
	);
}

export function Bulk( { status }: { status: Status } ): JSX.Element {
	const [ type, setType ] = useState< ObjectType >( 'article' );
	const [ search, setSearch ] = useState( '' );
	const [ missing, setMissing ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const list = useQuery( {
		queryKey: [ 'seo', 'items', type, search, missing, page ],
		queryFn: () => api.get< List >( 'seo/items', { type, search, page, filter: missing ? 'missing' : undefined } ),
	} );
	const reload = (): void => void queryClient.invalidateQueries( { queryKey: [ 'seo', 'items' ] } );
	const all = useMutation( {
		mutationFn: async () => {
			let after = 0;
			let queued = 0;
			// In batches of 100; the scheduler does the work afterwards.
			for ( let i = 0; i < 50; i++ ) {
				const result = await api.post< { queued: number; next: number } >( 'seo/refresh-all', { type, after } );
				queued += result.queued;
				after = result.next;
				if ( ! after ) {
					break;
				}
			}
			return queued;
		},
		onSuccess: ( queued ) => pushToast( 'success', t( 'Queued: {n}', { n: queued } ) ),
		onError: failed,
	} );

	return (
		<>
			<div className="uxs-actions uxs-list-toolbar">
				<select value={ type } aria-label={ t( 'Content type' ) } onChange={ ( e ) => { setType( e.target.value as ObjectType ); setPage( 1 ); } }>
					<option value="article">{ t( 'Articles' ) }</option>
					<option value="category">{ t( 'Categories' ) }</option>
					<option value="menu">{ t( 'Menu items' ) }</option>
				</select>
				<input type="search" className="uxs-input" value={ search } placeholder={ t( 'Search' ) } aria-label={ t( 'Search' ) } onChange={ ( e ) => { setSearch( e.target.value ); setPage( 1 ); } } />
				<label className="uxs-seo-check"><input type="checkbox" checked={ missing } onChange={ ( e ) => { setMissing( e.target.checked ); setPage( 1 ); } } /> { t( 'Without a description' ) }</label>
				<button type="button" className="uxs-btn" disabled={ ! status.output || all.isPending } onClick={ () => all.mutate() }>{ t( 'Prepare sharing images' ) }</button>
			</div>
			{ ! list.data ? ( list.error ? <div className="uxs-notice">{ list.error.message }</div> : <Loading /> ) : (
				<>
					<div className="uxs-table-wrap">
						<table className="uxs-table uxs-seo-bulk">
							<thead><tr><th>{ t( 'Item' ) }</th><th>{ t( 'Title and description' ) }</th></tr></thead>
							<tbody>
								{ list.data.items.map( ( item ) => <Row key={ `${ type }-${ item.id }-${ item.title }-${ item.description }-${ item.keywords }-${ item.noindex }` } type={ type } item={ item } status={ status } reload={ reload } /> ) }
								{ list.data.items.length === 0 && <tr><td className="is-empty" colSpan={ 2 }>{ t( 'Nothing found.' ) }</td></tr> }
							</tbody>
						</table>
					</div>
					{ list.data.pages > 1 && (
						<div className="uxs-pager">
							<button type="button" className="uxs-btn uxs-btn--small" disabled={ page <= 1 } onClick={ () => setPage( page - 1 ) }>{ t( 'Previous' ) }</button>
							<span>{ t( 'Page {page} of {pages}', { page, pages: list.data.pages } ) }</span>
							<button type="button" className="uxs-btn uxs-btn--small" disabled={ page >= list.data.pages } onClick={ () => setPage( page + 1 ) }>{ t( 'Next' ) }</button>
						</div>
					) }
				</>
			) }
		</>
	);
}
