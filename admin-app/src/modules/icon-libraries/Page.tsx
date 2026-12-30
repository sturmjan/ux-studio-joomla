/** Icons: the wizard (what the site already loads, what to load) and the icons the site uses. */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Check, Copy, Plus, RefreshCw, Trash2 } from 'lucide-react';
import './icon-libraries.css';
import { api, queryClient, type ModuleInfo } from '../../app/api';
import { createT, intlLocale } from '../../app/i18n';
import { Loading, TabPanel, Tabs, confirm, pushToast } from '../../app/ui';

const { t } = createT( 'icon-libraries' );

type Mode = '' | 'icons' | 'full';
type Source = '' | 'local' | 'cdn';

interface Library {
	id: string;
	label: string;
	license: string;
	attribution: string;
	full_kb: number | null;
}

interface Found {
	versions: string[];
	sources: string[];
}

interface State {
	libraries: Library[];
	icons: { ref: string; svg: string }[];
	max: number;
	scan: { time: number; pages: { url: string; ok: boolean }[]; found: Record< string, Found > } | null;
	choices: { done: boolean; libs: Record< string, { source: Source } > };
	can_admin: boolean;
}

interface SearchResult {
	total: number;
	items: { ref: string; name: string; library: string; url: string }[];
}

const KEY = [ 'icon-libraries', 'state' ];
const refresh = (): void => void queryClient.invalidateQueries( { queryKey: KEY } );

function errorToast( e: unknown ): void {
	pushToast( 'error', e instanceof Error ? e.message : String( e ) );
}

/** "template:cassiopeia" and friends in words. */
function sourceName( source: string ): string {
	const [ kind = '', name ] = source.split( ':' );
	const words: Record< string, string > = {
		template: t( 'template' ),
		extension: t( 'extension' ),
		cache: t( 'merged file of a cache extension' ),
		inline: t( 'code inside the page' ),
		core: 'Joomla',
		site: t( 'this website' ),
	};
	return `${ words[ kind ] ?? kind }${ name ? ` ${ name }` : '' }`;
}

function Setup( { state }: { state: State } ): JSX.Element {
	const found = state.scan?.found ?? {};
	const [ modes, setModes ] = useState< Record< string, Mode > >( {} );
	const [ sources, setSources ] = useState< Record< string, Source > >( {} );
	const [ progress, setProgress ] = useState( '' );

	// Stored answers; a library the site already loads stays unanswered until the administrator decides.
	useEffect( () => {
		const nextModes: Record< string, Mode > = {};
		const nextSources: Record< string, Source > = {};
		for ( const { id } of state.libraries ) {
			const stored = state.choices.libs[ id ];
			if ( stored ) {
				nextModes[ id ] = 'full';
				nextSources[ id ] = stored.source;
			} else {
				nextModes[ id ] = state.choices.done || ! found[ id ] ? 'icons' : '';
			}
		}
		setModes( nextModes );
		setSources( nextSources );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ state.choices, state.scan?.time ] );

	const scan = useMutation( {
		// One page per request: slow sites would not fit into a single one.
		mutationFn: async () => {
			for ( let i = 0; i < 10; i++ ) {
				const step = await api.post< { done: boolean; checked: number; total: number } >( 'icon-libraries/scan', { restart: i === 0 } );
				setProgress( t( 'Checked {a} of {b} pages…', { a: step.checked, b: step.total } ) );
				if ( step.done ) {
					return;
				}
			}
		},
		onSettled: () => setProgress( '' ),
		onSuccess: refresh,
		onError: errorToast,
	} );
	// The analysis runs by itself the first time the module is opened.
	const started = useRef( false );
	useEffect( () => {
		if ( ! state.scan && ! started.current ) {
			started.current = true;
			scan.mutate();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ state.scan ] );

	const full = state.libraries.filter( ( l ) => modes[ l.id ] === 'full' );
	const unanswered = state.libraries.some( ( l ) => ! modes[ l.id ] || ( modes[ l.id ] === 'full' && ! sources[ l.id ] ) );
	const save = useMutation( {
		mutationFn: () =>
			api.post( 'icon-libraries/wizard', {
				libs: Object.fromEntries( full.map( ( l ) => [ l.id, { source: sources[ l.id ] } ] ) ),
				// Choosing "load ours too" for a library that is already there is the confirmation.
				confirmed: full.filter( ( l ) => found[ l.id ] ).map( ( l ) => l.id ),
			} ),
		onSuccess: () => {
			refresh();
			pushToast( 'success', t( 'The choice was saved.' ) );
		},
		onError: errorToast,
	} );

	if ( ! state.scan ) {
		return (
			<>
				<p>{ t( 'Looking for icon libraries your website already loads…' ) }</p>
				<p role="status">{ progress }</p>
				{ scan.isError ? (
					<button type="button" className="uxs-btn" onClick={ () => scan.mutate() }>
						{ t( 'Scan again' ) }
					</button>
				) : (
					<Loading />
				) }
			</>
		);
	}

	const failed = state.scan.pages.filter( ( p ) => ! p.ok );

	return (
		<>
			<p>
				{ t( 'Checked {n} pages ({time}). Content shown only to signed-in users or added by scripts cannot be seen.', {
					n: state.scan.pages.length - failed.length,
					time: new Date( state.scan.time * 1000 ).toLocaleString( intlLocale() ),
				} ) }{ ' ' }
				<button type="button" className="uxs-btn uxs-btn--small" disabled={ scan.isPending } onClick={ () => scan.mutate() }>
					<RefreshCw size={ 14 } aria-hidden="true" /> { t( 'Scan again' ) }
				</button>
			</p>
			{ progress ? <p role="status">{ progress }</p> : null }
			{ failed.length ? (
				<p role="alert">
					<span className="uxs-badge is-warning">{ t( 'These pages could not be read:' ) }</span> { failed.map( ( p ) => p.url ).join( ', ' ) }
				</p>
			) : null }
			{ failed.length === state.scan.pages.length ? (
				<p role="alert">{ t( 'No page of the website could be read, so it is not known what it already loads. Whole libraries cannot be turned on until a check succeeds.' ) }</p>
			) : null }

			{ state.libraries.map( ( lib ) => {
				const hit = found[ lib.id ];
				const mode = modes[ lib.id ] ?? '';
				const pick = ( value: Mode ): void => setModes( { ...modes, [ lib.id ]: value } );
				const from = ( value: Source ): void => setSources( { ...sources, [ lib.id ]: value } );
				return (
					<fieldset key={ lib.id } className="uxs-icons-lib" disabled={ ! state.can_admin }>
						<legend>
							<strong>{ lib.label }</strong> <small>({ lib.license })</small>{ ' ' }
							{ hit ? (
								<span className="uxs-badge is-success">
									{ t( 'Already loaded' ) }
									{ hit.versions.length ? ` ${ hit.versions.join( ', ' ) }` : '' }: { hit.sources.map( sourceName ).join( ', ' ) }
								</span>
							) : null }
						</legend>
						<label>
							<input type="radio" name={ `mode-${ lib.id }` } checked={ mode === 'icons' } onChange={ () => pick( 'icons' ) } />
							{ hit
								? t( 'Do not load it again. Use what the website has; icons I insert are drawn directly into the page. (recommended)' )
								: t( 'Only the icons I choose, drawn directly into the page: no extra files. (recommended)' ) }
						</label>
						{ lib.attribution ? <p className="uxs-form__help">{ t( 'Credit required on your website: {text}', { text: lib.attribution } ) }</p> : null }
						{ lib.full_kb !== null ? (
							<label>
								<input type="radio" name={ `mode-${ lib.id }` } checked={ mode === 'full' } onChange={ () => pick( 'full' ) } />
								{ hit
									? t( 'Load it a second time anyway: the whole library, up to {kb} kB of files.', { kb: lib.full_kb } )
									: t( 'Load the whole library (needed for icon classes written in the template or content), up to {kb} kB of files.', { kb: lib.full_kb } ) }
							</label>
						) : null }
						{ mode === 'full' ? (
							<div className="uxs-icons-sub">
								<label>
									<input type="radio" name={ `source-${ lib.id }` } checked={ sources[ lib.id ] === 'local' } onChange={ () => from( 'local' ) } />
									{ t( 'From this website (recommended: no third party sees your visitors)' ) }
								</label>
								<label>
									<input type="radio" name={ `source-${ lib.id }` } checked={ sources[ lib.id ] === 'cdn' } onChange={ () => from( 'cdn' ) } />
									{ t( 'From the jsDelivr CDN (visitor IP addresses go to a third party; mention it in your privacy policy)' ) }
								</label>
							</div>
						) : null }
					</fieldset>
				);
			} ) }

			{ state.can_admin ? (
				<button type="button" className="uxs-btn uxs-btn--primary" disabled={ unanswered || save.isPending } onClick={ () => save.mutate() }>
					{ t( 'Save the choice' ) }
				</button>
			) : (
				<p className="uxs-form__help">{ t( 'Only a Super User can change what the website loads.' ) }</p>
			) }
			{ unanswered ? <p className="uxs-form__help">{ t( 'Answer every library marked as already loaded, and choose the source for whole libraries.' ) }</p> : null }
		</>
	);
}

/** Monochrome preview of a catalogue file. */
function Preview( { url }: { url: string } ): JSX.Element {
	const mask = `url("${ url }") center / contain no-repeat`;
	return <span aria-hidden="true" className="uxs-icons-preview" style={ { mask, WebkitMask: mask } } />;
}

function Icons( { state }: { state: State } ): JSX.Element {
	const [ input, setInput ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ library, setLibrary ] = useState( '' );
	const [ limit, setLimit ] = useState( 0 );

	useEffect( () => {
		const timer = window.setTimeout( () => {
			setQuery( input.trim() );
			setLimit( 0 );
		}, 250 );
		return () => window.clearTimeout( timer );
	}, [ input ] );

	const search = useQuery( {
		queryKey: [ 'icon-libraries', 'search', query, library, limit ],
		queryFn: () => api.get< SearchResult >( 'icon-libraries/search', { q: query, library, offset: limit } ),
		enabled: query.length > 1,
	} );
	const add = useMutation( {
		mutationFn: ( ref: string ) => api.post( 'icon-libraries/icon/add', { ref } ),
		onSuccess: () => {
			refresh();
			pushToast( 'success', t( 'Icon added.' ) );
		},
		onError: errorToast,
	} );
	const remove = useMutation( { mutationFn: ( ref: string ) => api.post( 'icon-libraries/icon/delete', { ref } ), onSuccess: refresh, onError: errorToast } );
	const have = new Set( state.icons.map( ( i ) => i.ref ) );

	const copy = ( ref: string ): void => {
		void navigator.clipboard.writeText( `{uxsicon ${ ref }}` ).then( () => pushToast( 'success', t( 'Shortcode copied.' ) ) );
	};

	return (
		<>
			<h2>{ t( 'Icons on this website ({a} of {b})', { a: state.icons.length, b: state.max } ) }</h2>
			{ ! state.icons.length ? <p>{ t( 'No icons yet. Find one below.' ) }</p> : null }
			{ state.libraries
				.filter( ( l ) => l.attribution && state.icons.some( ( i ) => i.ref.startsWith( 'fa-' ) ) )
				.map( ( l ) => (
					<p key={ l.id } className="uxs-form__help">
						{ t( 'Credit required on your website: {text}', { text: l.attribution } ) }
					</p>
				) ) }
			<div className="uxs-icons-grid">
				{ state.icons.map( ( icon ) => (
					<div key={ icon.ref } className="uxs-icons-tile">
						{ /* Markup from the server, rebuilt there by the strict SVG sanitizer. */ }
						<span dangerouslySetInnerHTML={ { __html: icon.svg } } />
						<code>{ icon.ref }</code>
						<span className="uxs-actions">
							<button type="button" className="uxs-btn uxs-btn--small" aria-label={ t( 'Copy shortcode' ) } onClick={ () => copy( icon.ref ) }>
								<Copy size={ 14 } aria-hidden="true" />
							</button>
							<button
								type="button"
								className="uxs-btn uxs-btn--small uxs-btn--danger"
								aria-label={ t( 'Remove icon' ) }
								onClick={ () =>
									void confirm( { message: t( 'Remove this icon? Places that use it will show nothing.' ), confirmLabel: t( 'Remove icon' ), danger: true } ).then( ( ok ) => ok && remove.mutate( icon.ref ) )
								}
							>
								<Trash2 size={ 14 } aria-hidden="true" />
							</button>
						</span>
					</div>
				) ) }
			</div>
			<p className="uxs-form__help">{ t( 'In content: {code}. In a template: {php}', { code: '{uxsicon lucide:house size=24 color=#2563eb label="Home"}', php: "\\Ux1\\UxStudio\\Modules\\IconLibraries\\Icons::render('lucide:house')" } ) }</p>

			<h2>{ t( 'Find an icon' ) }</h2>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-3)' } }>
				<input type="search" className="uxs-input" value={ input } maxLength={ 80 } onChange={ ( e ) => setInput( e.target.value ) } placeholder={ t( 'Search, for example: house, phone, facebook' ) } aria-label={ t( 'Search' ) } />
				<select
					className="uxs-input"
					value={ library }
					onChange={ ( e ) => {
						setLibrary( e.target.value );
						setLimit( 0 );
					} }
					aria-label={ t( 'Library' ) }
				>
					<option value="">{ t( 'All libraries' ) }</option>
					{ state.libraries.map( ( l ) => (
						<option key={ l.id } value={ l.id }>
							{ l.label }
						</option>
					) ) }
				</select>
			</div>
			<p className="uxs-form__help">{ t( 'Previews load from the jsDelivr CDN. Your visitors get only the icons you choose, from your own website.' ) }</p>
			{ search.error ? <p role="alert">{ search.error.message }</p> : null }
			{ search.isFetching ? <Loading /> : null }
			{ search.data && search.data.total === 0 ? <p>{ t( 'Nothing found.' ) }</p> : null }
			<div className="uxs-icons-grid">
				{ search.data?.items.map( ( item ) => (
					<button key={ item.ref } type="button" className="uxs-icons-tile" disabled={ have.has( item.ref ) || add.isPending } onClick={ () => add.mutate( item.ref ) }>
						<Preview url={ item.url } />
						<span>{ item.name }</span>
						<small>{ state.libraries.find( ( l ) => l.id === item.library )?.label }</small>
						{ have.has( item.ref ) ? <Check size={ 14 } aria-hidden="true" /> : <Plus size={ 14 } aria-hidden="true" /> }
					</button>
				) ) }
			</div>
			{ search.data && search.data.total > 60 ? (
				<div className="uxs-actions" style={ { marginTop: 'var(--uxs-sp-3)' } }>
					<button type="button" className="uxs-btn" disabled={ limit === 0 } onClick={ () => setLimit( limit - 60 ) }>
						{ t( 'Previous' ) }
					</button>
					<span>{ t( '{a} to {b} of {n}', { a: limit + 1, b: limit + search.data.items.length, n: search.data.total } ) }</span>
					<button type="button" className="uxs-btn" disabled={ limit + 60 >= search.data.total } onClick={ () => setLimit( limit + 60 ) }>
						{ t( 'Next' ) }
					</button>
				</div>
			) : null }
		</>
	);
}

export default function Page( { module }: { module: ModuleInfo } ): JSX.Element {
	const [ tab, setTab ] = useState( 'setup' );
	const state = useQuery( { queryKey: KEY, queryFn: () => api.get< State >( 'icon-libraries/state' ), staleTime: 0 } );

	return (
		<>
			<Tabs
				label={ module.name }
				active={ tab }
				onChange={ setTab }
				items={ [
					{ id: 'setup', label: t( 'Libraries' ) },
					{ id: 'icons', label: t( 'My icons' ) },
				] }
			/>
			{ state.error ? <p role="alert">{ state.error.message }</p> : null }
			{ ! state.data && ! state.error ? <Loading /> : null }
			{ state.data ? <TabPanel id={ tab }>{ tab === 'setup' ? <Setup state={ state.data } /> : <Icons state={ state.data } /> }</TabPanel> : null }
		</>
	);
}
