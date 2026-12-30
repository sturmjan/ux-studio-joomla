/** Tables: list and a spreadsheet-like editor (grid of inputs, paste from Excel / Google Sheets, CSV import and export). */
import { memo, useCallback, useRef, useState } from 'react';
import type { ClipboardEvent, KeyboardEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { ArrowDown, ArrowLeft, ArrowRight, ArrowUp, Copy, CopyPlus, Download, Pencil, Plus, Trash2, Upload } from 'lucide-react';
import './tables.css';
import { ApiError, api, queryClient, type ModuleInfo } from '../../app/api';
import { createT } from '../../app/i18n';
import { SettingsPanel } from '../../app/SettingsForm';
import { DataTable, Loading, TabPanel, Tabs, confirm, pushToast, type Column } from '../../app/ui';
import { colName, decodeText, parseCsv, parseDelimited, pasteBlock, toCsv, type Grid } from './grid';

const { t } = createT( 'tables' );

type Responsive = 'scroll' | 'stack' | 'none';

interface TableOptions {
	head: boolean;
	foot: boolean;
	striped: boolean;
	hover: boolean;
	responsive: Responsive;
	sort: boolean;
	search: boolean;
	paginate: boolean;
	page_size: number;
	caption: string;
	caption_position: 'above' | 'below';
	extra_class: string;
}

type Summary = { id: number; title: string; description: string; modified: string; options: TableOptions; rows: number; cols: number; shortcode: string };
type Full = Summary & { cells: Grid };
type Draft = { id: number; title: string; description: string; modified: string; cells: Grid; options: TableOptions };

function toDraft( table: Full ): Draft {
	return { id: table.id, title: table.title, description: table.description, modified: table.modified, cells: table.cells, options: table.options };
}

interface EditorConfig {
	defaults: TableOptions;
	max_rows: number;
	max_cols: number;
}

function copy( text: string ): void {
	void navigator.clipboard.writeText( text ).then( () => pushToast( 'success', t( 'Shortcode copied.' ) ) );
}

function errorToast( e: unknown ): void {
	pushToast( 'error', e instanceof Error ? e.message : String( e ) );
}

function download( filename: string, content: string ): void {
	const url = URL.createObjectURL( new Blob( [ content ], { type: 'text/csv;charset=utf-8' } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	URL.revokeObjectURL( url );
}

/** Grid of a CSV file, or null (with a message) when it is empty or over the limits. */
async function readCsv( file: File, ec: EditorConfig ): Promise< Grid | null > {
	const grid = parseCsv( decodeText( await file.arrayBuffer() ) );
	const width = grid[ 0 ]?.length ?? 0;
	if ( ! grid.length || ! width ) {
		pushToast( 'error', t( 'The file is empty.' ) );
		return null;
	}
	if ( grid.length > ec.max_rows || width > ec.max_cols ) {
		pushToast( 'error', t( 'Too large. The limit is {rows} rows and {cols} columns.', { rows: ec.max_rows, cols: ec.max_cols } ) );
		return null;
	}
	return grid;
}

function CsvInput( { onFile, label }: { onFile: ( file: File ) => void; label: string } ): JSX.Element {
	const ref = useRef< HTMLInputElement >( null );
	return (
		<>
			<button type="button" className="uxs-btn" onClick={ () => ref.current?.click() }>
				<Upload size={ 14 } aria-hidden="true" /> { label }
			</button>
			<input
				ref={ ref }
				type="file"
				accept=".csv,.tsv,.txt,text/csv,text/plain"
				hidden
				onChange={ ( e ) => {
					const file = e.target.files?.[ 0 ];
					e.target.value = '';
					if ( file ) {
						onFile( file );
					}
				} }
			/>
		</>
	);
}

interface RowProps {
	row: string[];
	r: number;
	kind: string;
	activeCol: number;
	onFocusCell: ( r: number, c: number ) => void;
	onChangeCell: ( r: number, c: number, value: string ) => void;
	onPasteCell: ( r: number, c: number, e: ClipboardEvent< HTMLInputElement > ) => void;
	onKeyCell: ( r: number, c: number, e: KeyboardEvent< HTMLInputElement > ) => void;
}

/** One grid row, memoised so that typing re-renders only that row. */
const GridRow = memo( function GridRow( { row, r, kind, activeCol, onFocusCell, onChangeCell, onPasteCell, onKeyCell }: RowProps ): JSX.Element {
	return (
		<tr className={ kind }>
			<th scope="row" className={ activeCol > -1 ? 'is-active' : undefined }>
				{ r + 1 }
			</th>
			{ row.map( ( value, c ) => (
				<td key={ c }>
					<input
						type="text"
						value={ value }
						data-r={ r }
						data-c={ c }
						aria-label={ t( 'Cell {cell}', { cell: `${ colName( c ) }${ r + 1 }` } ) }
						onFocus={ () => onFocusCell( r, c ) }
						onChange={ ( e ) => onChangeCell( r, c, e.target.value ) }
						onPaste={ ( e ) => onPasteCell( r, c, e ) }
						onKeyDown={ ( e ) => onKeyCell( r, c, e ) }
					/>
				</td>
			) ) }
		</tr>
	);
} );

function swap< T >( list: T[], a: number, b: number ): T[] {
	const next = [ ...list ];
	const x = next[ a ];
	const y = next[ b ];
	if ( x !== undefined && y !== undefined ) {
		next[ a ] = y;
		next[ b ] = x;
	}
	return next;
}

function Editor( { initial, ec, onClose }: { initial: Draft; ec: EditorConfig; onClose: () => void } ): JSX.Element {
	const [ draft, setDraft ] = useState< Draft >( initial );
	const [ cursor, setCursor ] = useState( { r: 0, c: 0 } );
	const [ dirty, setDirty ] = useState( false );
	const gridRef = useRef< HTMLDivElement >( null );
	const cellsRef = useRef< Grid >( initial.cells );

	const { max_rows: maxRows, max_cols: maxCols } = ec;
	const rows = draft.cells.length;
	const cols = draft.cells[ 0 ]?.length ?? 0;
	const opt = draft.options;
	cellsRef.current = draft.cells;
	const latest = useRef( initial );
	latest.current = draft;

	const setCells = useCallback( ( update: ( cells: Grid ) => Grid ) => {
		setDraft( ( d ) => ( { ...d, cells: update( d.cells ) } ) );
		setDirty( true );
	}, [] );
	const edit = ( change: Partial< Draft > ): void => {
		setDraft( ( d ) => ( { ...d, ...change } ) );
		setDirty( true );
	};
	const setOptions = ( change: Partial< TableOptions > ): void => edit( { options: { ...opt, ...change } } );

	const focusCell = useCallback( ( r: number, c: number ) => {
		gridRef.current?.querySelector< HTMLInputElement >( `input[data-r="${ r }"][data-c="${ c }"]` )?.focus();
	}, [] );
	const onFocusCell = useCallback( ( r: number, c: number ) => setCursor( ( cur ) => ( cur.r === r && cur.c === c ? cur : { r, c } ) ), [] );
	const onChangeCell = useCallback(
		( r: number, c: number, value: string ) => setCells( ( cells ) => cells.map( ( row, ri ) => ( ri === r ? row.map( ( v, ci ) => ( ci === c ? value : v ) ) : row ) ) ),
		[ setCells ]
	);
	const onPasteCell = useCallback(
		( r: number, c: number, e: ClipboardEvent< HTMLInputElement > ) => {
			const text = e.clipboardData.getData( 'text/plain' );
			if ( ! /[\t\n]/.test( text ) ) {
				return; // One value: the input pastes it itself.
			}
			e.preventDefault();
			const next = pasteBlock( cellsRef.current, parseDelimited( text.replace( /\r?\n$/, '' ), '\t' ), r, c, maxRows, maxCols );
			if ( next === null ) {
				pushToast( 'error', t( 'Too large. The limit is {rows} rows and {cols} columns.', { rows: maxRows, cols: maxCols } ) );
				return;
			}
			setCells( () => next );
			pushToast( 'success', t( 'Pasted into the table.' ) );
		},
		[ setCells, maxRows, maxCols ]
	);
	const onKeyCell = useCallback(
		( r: number, c: number, e: KeyboardEvent< HTMLInputElement > ) => {
			const step = e.key === 'ArrowDown' || ( e.key === 'Enter' && ! e.shiftKey ) ? 1 : e.key === 'ArrowUp' || e.key === 'Enter' ? -1 : 0;
			if ( step ) {
				e.preventDefault();
				focusCell( r + step, c );
			}
		},
		[ focusCell ]
	);

	/* Structure operations act on the focused cell. */
	const addRow = ( after: boolean ): void => {
		if ( rows >= maxRows ) {
			pushToast( 'error', t( 'A table can have at most {n} rows.', { n: maxRows } ) );
			return;
		}
		const at = cursor.r + ( after ? 1 : 0 );
		setCells( ( cells ) => [ ...cells.slice( 0, at ), Array< string >( cols ).fill( '' ), ...cells.slice( at ) ] );
		setCursor( { ...cursor, r: at } );
	};
	const addCol = ( after: boolean ): void => {
		if ( cols >= maxCols ) {
			pushToast( 'error', t( 'A table can have at most {n} columns.', { n: maxCols } ) );
			return;
		}
		const at = cursor.c + ( after ? 1 : 0 );
		setCells( ( cells ) => cells.map( ( row ) => [ ...row.slice( 0, at ), '', ...row.slice( at ) ] ) );
		setCursor( { ...cursor, c: at } );
	};
	const deleteRow = (): void => {
		setCells( ( cells ) => cells.filter( ( _, i ) => i !== cursor.r ) );
		setCursor( { ...cursor, r: Math.min( cursor.r, rows - 2 ) } );
	};
	const deleteCol = (): void => {
		setCells( ( cells ) => cells.map( ( row ) => row.filter( ( _, i ) => i !== cursor.c ) ) );
		setCursor( { ...cursor, c: Math.min( cursor.c, cols - 2 ) } );
	};
	const moveRow = ( dir: -1 | 1 ): void => {
		const to = cursor.r + dir;
		if ( to >= 0 && to < rows ) {
			setCells( ( cells ) => swap( cells, cursor.r, to ) );
			setCursor( { ...cursor, r: to } );
		}
	};
	const moveCol = ( dir: -1 | 1 ): void => {
		const to = cursor.c + dir;
		if ( to >= 0 && to < cols ) {
			setCells( ( cells ) => cells.map( ( row ) => swap( row, cursor.c, to ) ) );
			setCursor( { ...cursor, c: to } );
		}
	};

	const save = useMutation( {
		mutationFn: ( sent: Draft ) =>
			api.post< { table: Full } >( sent.id ? `tables/table/${ sent.id }` : 'tables/table', {
				title: sent.title,
				description: sent.description,
				cells: sent.cells,
				options: sent.options,
				modified: sent.modified,
			} ),
		onSuccess: ( { table }, sent ) => {
			// What was typed while the request ran stays and remains unsaved.
			const unchanged = latest.current === sent;
			setDraft( ( d ) => ( unchanged ? toDraft( table ) : { ...d, id: table.id, modified: table.modified } ) );
			setDirty( ! unchanged );
			void queryClient.invalidateQueries( { queryKey: [ 'tables', 'list' ] } );
			pushToast( 'success', t( 'Table saved.' ) );
		},
		onError: ( e, sent ) => {
			if ( e instanceof ApiError && e.status === 409 ) {
				void overwrite( e.message, sent.id );
			} else {
				errorToast( e );
			}
		},
	} );
	/** Saved elsewhere in the meantime: the work on screen stays, overwriting needs a confirmation. */
	const overwrite = async ( message: string, id: number ): Promise< void > => {
		if ( ! ( await confirm( { message: `${ message } ${ t( 'Overwrite it with what you have here? If not, your work stays on screen.' ) }`, confirmLabel: t( 'Overwrite' ), danger: true } ) ) ) {
			return;
		}
		try {
			const { table } = await api.get< { table: Full } >( `tables/table/${ id }` );
			const next = { ...latest.current, modified: table.modified };
			latest.current = next; // the save response is compared with exactly what was sent
			setDraft( next );
			save.mutate( next );
		} catch ( e ) {
			errorToast( e );
		}
	};
	const close = async (): Promise< void > => {
		if ( ! dirty || ( await confirm( { message: t( 'Discard the unsaved changes?' ), confirmLabel: t( 'Discard' ), danger: true } ) ) ) {
			onClose();
		}
	};
	const shortcode = `{uxstable ${ draft.id }}`;
	const kindOf = ( r: number ): string => ( opt.head && r === 0 && rows > 1 ? 'is-head' : opt.foot && r === rows - 1 && rows > 1 ? 'is-foot' : '' );
	const tool = ( label: string, icon: JSX.Element, onClick: () => void, disabled = false ): JSX.Element => (
		<button type="button" className="uxs-btn uxs-btn--small" aria-label={ label } title={ label } disabled={ disabled } onClick={ onClick }>
			{ icon }
		</button>
	);
	const check = ( key: 'head' | 'foot' | 'striped' | 'hover' | 'sort' | 'search' | 'paginate', label: string, disabled = false ): JSX.Element => (
		<label className="uxs-tables-check">
			<input type="checkbox" checked={ opt[ key ] } disabled={ disabled } onChange={ ( e ) => setOptions( { [ key ]: e.target.checked } ) } />
			{ label }
		</label>
	);

	return (
		<>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<button type="button" className="uxs-btn" onClick={ () => void close() }>
					<ArrowLeft size={ 14 } aria-hidden="true" /> { t( 'All tables' ) }
				</button>
				<input type="text" className="uxs-input" value={ draft.title } maxLength={ 190 } placeholder={ t( 'Table name' ) } aria-label={ t( 'Table name' ) } onChange={ ( e ) => edit( { title: e.target.value } ) } />
				{ draft.id ? (
					<button type="button" className="uxs-btn" onClick={ () => copy( shortcode ) }>
						<Copy size={ 14 } aria-hidden="true" /> <code>{ shortcode }</code>
					</button>
				) : null }
				<button type="button" className="uxs-btn uxs-btn--primary" disabled={ save.isPending } onClick={ () => save.mutate( draft ) }>
					{ t( 'Save table' ) }
				</button>
			</div>

			<div className="uxs-tables-editor">
				<div>
					<div className="uxs-actions" role="toolbar" aria-label={ t( 'Table structure' ) } style={ { marginBottom: 'var(--uxs-sp-3)' } }>
						<span className="uxs-actions">
							<strong>{ t( 'Row {n}', { n: cursor.r + 1 } ) }</strong>
							{ tool( t( 'Insert row above' ), <><Plus size={ 14 } aria-hidden="true" /> { t( 'Above' ) }</>, () => addRow( false ) ) }
							{ tool( t( 'Insert row below' ), <><Plus size={ 14 } aria-hidden="true" /> { t( 'Below' ) }</>, () => addRow( true ) ) }
							{ tool( t( 'Move row up' ), <ArrowUp size={ 14 } aria-hidden="true" />, () => moveRow( -1 ) ) }
							{ tool( t( 'Move row down' ), <ArrowDown size={ 14 } aria-hidden="true" />, () => moveRow( 1 ) ) }
							{ tool( t( 'Delete row' ), <Trash2 size={ 14 } aria-hidden="true" />, deleteRow, rows <= 1 ) }
						</span>
						<span className="uxs-actions">
							<strong>{ t( 'Column {name}', { name: colName( cursor.c ) } ) }</strong>
							{ tool( t( 'Insert column left' ), <><Plus size={ 14 } aria-hidden="true" /> { t( 'Left' ) }</>, () => addCol( false ) ) }
							{ tool( t( 'Insert column right' ), <><Plus size={ 14 } aria-hidden="true" /> { t( 'Right' ) }</>, () => addCol( true ) ) }
							{ tool( t( 'Move column left' ), <ArrowLeft size={ 14 } aria-hidden="true" />, () => moveCol( -1 ) ) }
							{ tool( t( 'Move column right' ), <ArrowRight size={ 14 } aria-hidden="true" />, () => moveCol( 1 ) ) }
							{ tool( t( 'Delete column' ), <Trash2 size={ 14 } aria-hidden="true" />, deleteCol, cols <= 1 ) }
						</span>
						<span className="uxs-actions">
							<CsvInput
								label={ t( 'Import CSV' ) }
								onFile={ ( file ) =>
									void readCsv( file, ec ).then( ( grid ) => {
										if ( grid ) {
											setCells( () => grid );
											setCursor( { r: 0, c: 0 } );
											pushToast( 'success', t( 'Imported. Save the table to keep it.' ) );
										}
									} )
								}
							/>
							<button type="button" className="uxs-btn" onClick={ () => download( `${ draft.title.trim() || 'table' }.csv`, toCsv( draft.cells ) ) }>
								<Download size={ 14 } aria-hidden="true" /> { t( 'Export CSV' ) }
							</button>
						</span>
					</div>
					<p className="uxs-form__help">{ t( 'Copy a block of cells in Excel or Google Sheets, click the first cell and paste. Cells may contain links, line breaks (<br>), bold and italic text and images.' ) }</p>

					<div className="uxs-tables-grid" ref={ gridRef }>
						<table>
							<thead>
								<tr>
									<th aria-hidden="true" />
									{ Array.from( { length: cols }, ( _, c ) => (
										<th key={ c } scope="col" className={ c === cursor.c ? 'is-active' : undefined }>
											{ colName( c ) }
										</th>
									) ) }
								</tr>
							</thead>
							<tbody>
								{ draft.cells.map( ( row, r ) => (
									<GridRow
										key={ r }
										row={ row }
										r={ r }
										kind={ kindOf( r ) }
										activeCol={ r === cursor.r ? cursor.c : -1 }
										onFocusCell={ onFocusCell }
										onChangeCell={ onChangeCell }
										onPasteCell={ onPasteCell }
										onKeyCell={ onKeyCell }
									/>
								) ) }
							</tbody>
						</table>
					</div>
					<p className="uxs-form__help">{ t( '{rows} rows x {cols} columns (limit {maxRows} x {maxCols}).', { rows, cols, maxRows, maxCols } ) }</p>
				</div>

				<div className="uxs-tables-fields">
					<h3>{ t( 'Table options' ) }</h3>
					{ check( 'head', t( 'The first row is a header' ) ) }
					{ check( 'foot', t( 'The last row is a footer' ) ) }
					{ check( 'striped', t( 'Striped rows' ) ) }
					{ check( 'hover', t( 'Highlight the row under the mouse' ) ) }
					<label>
						{ t( 'On narrow screens' ) }
						<select className="uxs-input" value={ opt.responsive } onChange={ ( e ) => setOptions( { responsive: e.target.value as Responsive } ) }>
							<option value="scroll">{ t( 'Scroll sideways' ) }</option>
							<option value="stack">{ t( 'Stack rows as cards' ) }</option>
							<option value="none">{ t( 'Leave as is' ) }</option>
						</select>
					</label>
					{ check( 'sort', t( 'Visitors can sort by a column (needs a header row)' ), ! opt.head ) }
					{ check( 'search', t( 'Show a search box' ) ) }
					{ check( 'paginate', t( 'Split into pages' ) ) }
					{ opt.paginate ? (
						<label>
							{ t( 'Rows per page' ) }
							<input type="number" className="uxs-input" min={ 1 } max={ 200 } value={ opt.page_size } onChange={ ( e ) => setOptions( { page_size: Math.max( 1, Number( e.target.value ) ) } ) } />
						</label>
					) : null }
					<label>
						{ t( 'Caption' ) }
						<input type="text" className="uxs-input" maxLength={ 300 } value={ opt.caption } onChange={ ( e ) => setOptions( { caption: e.target.value } ) } />
					</label>
					{ opt.caption ? (
						<label>
							{ t( 'Caption position' ) }
							<select className="uxs-input" value={ opt.caption_position } onChange={ ( e ) => setOptions( { caption_position: e.target.value === 'below' ? 'below' : 'above' } ) }>
								<option value="above">{ t( 'Above the table' ) }</option>
								<option value="below">{ t( 'Below the table' ) }</option>
							</select>
						</label>
					) : null }
					<label>
						{ t( 'Extra CSS class' ) }
						<input type="text" className="uxs-input" maxLength={ 200 } value={ opt.extra_class } onChange={ ( e ) => setOptions( { extra_class: e.target.value } ) } />
					</label>
					<label>
						{ t( 'Description (internal note)' ) }
						<textarea className="uxs-input" rows={ 3 } maxLength={ 2000 } value={ draft.description } onChange={ ( e ) => edit( { description: e.target.value } ) } />
					</label>
				</div>
			</div>
		</>
	);
}

function TablesTab(): JSX.Element {
	const [ editing, setEditing ] = useState< Draft | null >( null );
	const ec = useQuery( { queryKey: [ 'tables', 'config' ], queryFn: () => api.get< EditorConfig >( 'tables/config' ), staleTime: 0 } );
	const list = useQuery( { queryKey: [ 'tables', 'list' ], queryFn: () => api.get< { tables: Summary[] } >( 'tables/list' ), staleTime: 0 } );
	const refresh = (): void => void queryClient.invalidateQueries( { queryKey: [ 'tables', 'list' ] } );
	const open = useMutation( {
		mutationFn: ( id: number ) => api.get< { table: Full } >( `tables/table/${ id }` ),
		onSuccess: ( { table } ) => setEditing( toDraft( table ) ),
		onError: errorToast,
	} );
	const duplicate = useMutation( {
		mutationFn: ( id: number ) => api.post( `tables/table/${ id }/duplicate` ),
		onSuccess: () => {
			refresh();
			pushToast( 'success', t( 'Table duplicated.' ) );
		},
		onError: errorToast,
	} );
	const remove = useMutation( {
		mutationFn: ( id: number ) => api.post( `tables/table/${ id }/delete` ),
		onSuccess: () => {
			refresh();
			pushToast( 'success', t( 'Table deleted.' ) );
		},
		onError: errorToast,
	} );

	if ( ec.error || list.error ) {
		return <p role="alert">{ ( ec.error ?? list.error )?.message }</p>;
	}
	if ( ! ec.data || ! list.data ) {
		return <Loading />;
	}
	if ( editing ) {
		return <Editor key={ editing.id || 'new' } initial={ editing } ec={ ec.data } onClose={ () => setEditing( null ) } />;
	}

	const { defaults } = ec.data;
	const columns: Column< Summary >[] = [
		{ key: 'title', header: t( 'Name' ), sortable: true, render: ( r ) => <strong>{ r.title }</strong> },
		{ key: 'shortcode', header: t( 'Shortcode' ), render: ( r ) => <code>{ r.shortcode }</code> },
		{ key: 'rows', header: t( 'Size' ), render: ( r ) => `${ r.rows } x ${ r.cols }` },
		{
			key: 'actions',
			header: t( 'Actions' ),
			render: ( r ) => (
				<span className="uxs-actions">
					<button type="button" className="uxs-btn uxs-btn--small" onClick={ () => open.mutate( r.id ) }>
						<Pencil size={ 14 } aria-hidden="true" /> { t( 'Edit' ) }
					</button>
					<button type="button" className="uxs-btn uxs-btn--small" aria-label={ t( 'Copy shortcode' ) } onClick={ () => copy( r.shortcode ) }>
						<Copy size={ 14 } aria-hidden="true" />
					</button>
					<button type="button" className="uxs-btn uxs-btn--small" aria-label={ t( 'Duplicate' ) } onClick={ () => duplicate.mutate( r.id ) }>
						<CopyPlus size={ 14 } aria-hidden="true" />
					</button>
					<button
						type="button"
						className="uxs-btn uxs-btn--small uxs-btn--danger"
						aria-label={ t( 'Delete' ) }
						onClick={ () =>
							void confirm( { message: t( 'Delete the table "{title}"? Pages that use it will show nothing.', { title: r.title } ), confirmLabel: t( 'Delete' ), danger: true } ).then( ( ok ) => ok && remove.mutate( r.id ) )
						}
					>
						<Trash2 size={ 14 } aria-hidden="true" />
					</button>
				</span>
			),
		},
	];

	return (
		<>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<button
					type="button"
					className="uxs-btn uxs-btn--primary"
					onClick={ () => setEditing( { id: 0, title: '', description: '', modified: '', cells: Array.from( { length: 4 }, () => Array< string >( 3 ).fill( '' ) ), options: defaults } ) }
				>
					<Plus size={ 14 } aria-hidden="true" /> { t( 'New table' ) }
				</button>
				<CsvInput
					label={ t( 'New table from CSV' ) }
					onFile={ ( file ) =>
						void readCsv( file, ec.data ).then( ( cells ) => {
							if ( cells ) {
								setEditing( { id: 0, title: file.name.replace( /\.[^.]+$/, '' ), description: '', modified: '', cells, options: defaults } );
							}
						} )
					}
				/>
			</div>
			<DataTable columns={ columns } rows={ list.data.tables } rowKey={ ( r ) => r.id } empty={ t( 'No tables yet. Create one and paste its shortcode into an article.' ) } pageSize={ 20 } />
		</>
	);
}

export default function Page( { module }: { module: ModuleInfo } ): JSX.Element {
	const [ tab, setTab ] = useState( 'tables' );
	return (
		<>
			<Tabs
				label={ module.name }
				active={ tab }
				onChange={ setTab }
				items={ [
					{ id: 'tables', label: t( 'Tables' ) },
					{ id: 'settings', label: t( 'Settings' ) },
				] }
			/>
			{ /* Stays mounted: switching tabs must not throw away an unsaved table. */ }
			<div hidden={ tab !== 'tables' }>
				<TabPanel id="tables">
					<TablesTab />
				</TabPanel>
			</div>
			{ tab === 'tables' ? null : (
				<TabPanel id="settings">
					<SettingsPanel moduleId={ module.id } />
				</TabPanel>
			) }
		</>
	);
}
