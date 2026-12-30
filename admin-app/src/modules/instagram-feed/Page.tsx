/**
 * Social Feed (module instagram-feed): connected sources, cached posts, saved feeds with their editor and the settings.
 */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Camera, Eye, EyeOff, Pencil, Plus, RefreshCw, Trash2, Unplug } from 'lucide-react';
import { api, ApiError, queryClient, type ModuleInfo } from '../../app/api';
import { createT, formatDate } from '../../app/i18n';
import { navigate } from '../../app/route';
import { SettingsPanel } from '../../app/SettingsForm';
import { DataTable, Loading, TabPanel, Tabs, confirm, pushToast, type Column } from '../../app/ui';
import { DEFAULT_CONFIG, FeedBuilder, THEMES, type FeedConfig } from './FeedBuilder';
import { NETWORKS, OtherSources, useSources } from './sources';

interface Status {
	ca: { availability: 'ok' | 'connector_missing' | 'not_paired' };
	connection: {
		id: number;
		connected: boolean;
		mode: '' | 'broker' | 'legacy';
		expires_at: number;
		username: string;
		name: string;
		account_type: string;
		followers_count: number | null;
		media_count: number | null;
		connected_at: string;
		lost: boolean;
	};
	cache: {
		posts: number;
		hidden: number;
		local_images: number;
		full: boolean;
		last_sync: { at: string; status: string; message: string };
	};
	has_sources: boolean;
	youtube_key: boolean;
	can_admin: boolean;
	tag: string;
	image_dir: string;
	store_images: boolean;
}

interface SyncResult {
	fetched: number;
	new: number;
	updated: number;
	images: number;
	removed: number;
	skipped: number;
	errors: { source: string; message: string }[];
}

type Post = {
	id: number;
	instagram_id: string;
	media_type: string;
	permalink: string;
	caption: string;
	media_timestamp: string | null;
	is_hidden: boolean;
	source_key: string;
	image_url: string;
	local: boolean;
};

interface PostPage {
	items: Post[];
	total: number;
	page: number;
	pages: number;
}

const { t, tn } = createT( 'instagram-feed' );
const PER_PAGE = 24;

type Feed = {
	id: number;
	name: string;
	created_at: string;
	version: string;
	config: FeedConfig;
};

function typeLabel( type: string ): string {
	const labels: Record< string, string > = { IMAGE: t( 'Photo' ), VIDEO: t( 'Video' ), CAROUSEL_ALBUM: t( 'Album' ), TEXT: t( 'Text' ) };
	return labels[ type ] ?? type;
}

function useSync(): { run: () => void; pending: boolean } {
	const refresh = (): void => void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
	const sync = useMutation( {
		mutationFn: () => api.post< SyncResult >( 'instagram-feed/sync' ),
		onSuccess: ( r ) => {
			pushToast( 'success', t( '{new} new, {updated} updated, {removed} removed, {images} images stored.', { new: r.new, updated: r.updated, removed: r.removed, images: r.images } ) );
			for ( const error of r.errors ) {
				pushToast( 'error', `${ error.source }: ${ error.message }` );
			}
			refresh();
		},
		onError: ( e: Error ) => {
			pushToast( 'error', e.message );
			refresh();
		},
	} );
	return { run: () => sync.mutate(), pending: sync.isPending };
}

function SourcesTab( { status }: { status: Status } ): JSX.Element {
	const refresh = (): void => void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );

	const connect = useMutation( {
		mutationFn: () => api.post< { auth_url: string } >( 'instagram-feed/connect' ),
		onSuccess: ( r ) => {
			window.location.href = r.auth_url;
		},
		onError: ( e: Error ) => pushToast( 'error', e.message ),
	} );
	const sync = useSync();
	const disconnect = useMutation( {
		mutationFn: () => api.post( 'instagram-feed/disconnect' ),
		onSuccess: () => {
			pushToast( 'success', t( 'The account was disconnected and the cached posts were deleted.' ) );
			void queryClient.invalidateQueries( { queryKey: [ 'settings', 'instagram-feed' ] } );
			refresh();
		},
		onError: ( e: Error ) => pushToast( 'error', e.message ),
	} );

	const caOk = status.ca.availability === 'ok';
	const c = status.connection;
	const last = status.cache.last_sync;

	return (
		<>
			{ ! caOk ? (
				<div className="uxs-notice" role="status">
					{ status.ca.availability === 'connector_missing'
						? t( 'UX1 Network app module is switched off, so no account can be connected. Posts that are already stored are still shown on the site.' )
						: t( 'This site is not connected to UX1 Network app, so no account can be connected. Posts that are already stored are still shown on the site.' ) }{ ' ' }
					<button type="button" className="uxs-btn uxs-btn--small" onClick={ () => navigate( 'module', { id: 'ca-connector' } ) }>
						{ t( 'Open UX1 Network app' ) }
					</button>
				</div>
			) : null }

			{ c.lost ? (
				<div className="uxs-notice uxs-notice--error" role="alert">
					{ t( 'The Instagram access was revoked or has expired. Connect the account again.' ) }
				</div>
			) : null }

			<h3 className="uxs-section-title">Instagram</h3>
			{ c.connected ? (
				<p>
					<strong>{ c.username ? `@${ c.username }` : t( 'Connection #{id}', { id: c.id } ) }</strong>
					{ c.account_type ? <span className="uxs-muted"> · { c.account_type }</span> : null }
					{ c.followers_count !== null ? <span className="uxs-muted"> · { tn( '{n} follower', '{n} followers', c.followers_count ) }</span> : null }
					{ c.mode === 'legacy' ? <span className="uxs-muted"> · { t( 'connected the earlier way (reconnect to use the new sign-in)' ) }</span> : null }
					{ c.connected_at ? <span className="uxs-muted"> · { t( 'connected {when}', { when: formatDate( c.connected_at ) } ) }</span> : null }
				</p>
			) : (
				<p className="uxs-muted">{ t( 'No Instagram account is connected yet. Sign in with a business or creator account through UX1 Network app; no Meta app of your own is needed.' ) }</p>
			) }
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-5)' } }>
				{ status.can_admin ? (
					<button type="button" className="uxs-btn uxs-btn--primary" disabled={ ! caOk || connect.isPending } onClick={ () => connect.mutate() }>
						<Camera size={ 14 } aria-hidden="true" /> { c.connected ? t( 'Reconnect Instagram' ) : t( 'Connect Instagram' ) }
					</button>
				) : null }
				{ c.connected && status.can_admin ? (
					<button
						type="button"
						className="uxs-btn uxs-btn--danger"
						disabled={ disconnect.isPending }
						onClick={ () =>
							void confirm( {
								message: t( 'Disconnect the Instagram account? Its cached posts and images are deleted and the site forgets the access. Image copies made by earlier versions in images/uxstudio-instagram stay.' ),
								danger: true,
								confirmLabel: t( 'Disconnect' ),
							} ).then( ( ok ) => ok && disconnect.mutate() )
						}
					>
						<Unplug size={ 14 } aria-hidden="true" /> { t( 'Disconnect' ) }
					</button>
				) : null }
			</div>

			<OtherSources caActive={ caOk } canAdmin={ status.can_admin } />

			<h3 className="uxs-section-title">{ t( 'Synchronisation' ) }</h3>
			<div className="uxs-actions">
				<button type="button" className="uxs-btn" disabled={ ! status.has_sources || sync.pending } onClick={ sync.run }>
					<RefreshCw size={ 14 } aria-hidden="true" /> { sync.pending ? t( 'Synchronising…' ) : t( 'Synchronise now' ) }
				</button>
			</div>
			<div className="uxs-cards">
				<div className="uxs-card">
					<span className="uxs-card__label">{ t( 'Posts stored' ) }</span>
					<span className="uxs-card__num">{ status.cache.posts }</span>
				</div>
				<div className="uxs-card">
					<span className="uxs-card__label">{ t( 'Hidden from the site' ) }</span>
					<span className="uxs-card__num">{ status.cache.hidden }</span>
				</div>
				<div className="uxs-card">
					<span className="uxs-card__label">{ t( 'Images on this server' ) }</span>
					<span className="uxs-card__num">{ status.cache.local_images }</span>
				</div>
			</div>
			{ status.cache.full ? (
				<div className="uxs-notice uxs-notice--error" role="alert">
					{ t( 'The image cache is full, so new images are not stored. Remove a source to free space.' ) }
				</div>
			) : null }
			<p className="uxs-muted">
				{ last.at
					? t( 'Last synchronisation: {when} ({result}).', { when: formatDate( last.at ), result: last.status !== 'error' ? last.message : last.message || t( 'failed' ) } )
					: t( 'Not synchronised yet.' ) }
			</p>

			<h3 className="uxs-section-title">{ t( 'Show the feed on the site' ) }</h3>
			<p className="uxs-form__help">
				{ t( 'Create a feed on the Feeds tab and put {tag} into an article or a Custom module, or enter the feed ID in the module "UX1 Studio - Instagram".', { tag: '{uxstudio_social id=1}' } ) }
			</p>
			<p className="uxs-form__help">
				{ t( 'Without a saved feed, {tag} and the module show the simple Instagram grid set up in the settings. The tag accepts layout (grid, carousel), count, columns, columns_tablet, columns_mobile, gap, show_caption, show_likes, show_follow and hashtags.', { tag: status.tag } ) }
			</p>
			<p className="uxs-form__help">
				{ status.store_images
					? t( 'The images are copied to {dir} and the feeds are served from this site, so visitors never contact the networks. A post whose image could not be downloaded is not shown.', { dir: status.image_dir } )
					: t( 'Storing images is switched off: the browsers of visitors load the pictures straight from the networks (their IP address goes to them and the links expire after a few days). Switch "Store images on this server" on in the settings.' ) }
			</p>
		</>
	);
}

function PostsTab(): JSX.Element {
	const [ page, setPage ] = useState( 1 );
	const sources = useSources();
	const list = useQuery( {
		queryKey: [ 'instagram-feed', 'media', page ],
		queryFn: () => api.get< PostPage >( 'instagram-feed/media', { page, per_page: PER_PAGE } ),
	} );
	const toggle = useMutation( {
		mutationFn: ( id: number ) => api.post( `instagram-feed/media/${ id }/toggle-hidden` ),
		onSuccess: () => void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } ),
		onError: ( e: Error ) => pushToast( 'error', e.message ),
	} );

	const columns: Column< Post >[] = [
		{
			key: 'image',
			header: '',
			render: ( p ) =>
				p.image_url ? (
					<img src={ p.image_url } alt="" width={ 56 } height={ 56 } loading="lazy" referrerPolicy="no-referrer" style={ { objectFit: 'cover', borderRadius: 4, display: 'block' } } />
				) : (
					<span className="uxs-muted">-</span>
				),
		},
		{
			key: 'caption',
			header: t( 'Caption' ),
			render: ( p ) => {
				const text = p.caption.length > 120 ? `${ p.caption.slice( 0, 120 ) }…` : p.caption;
				return p.permalink ? (
					<a href={ p.permalink } target="_blank" rel="noopener noreferrer">
						{ text || t( 'Open the post' ) }
					</a>
				) : (
					text
				);
			},
		},
		{ key: 'source_key', header: t( 'Source' ), render: ( p ) => sources.data?.find( ( s ) => s.key === p.source_key )?.label ?? NETWORKS[ p.source_key.split( '-' )[ 0 ] ?? '' ] ?? p.source_key },
		{ key: 'media_type', header: t( 'Type' ), render: ( p ) => typeLabel( p.media_type ) },
		{ key: 'media_timestamp', header: t( 'Date' ), render: ( p ) => ( p.media_timestamp ? formatDate( p.media_timestamp ) : '' ) },
		{
			key: 'is_hidden',
			header: t( 'Shown' ),
			render: ( p ) => <span className={ `uxs-badge ${ p.is_hidden ? '' : 'is-success' }` }>{ p.is_hidden ? t( 'Hidden' ) : t( 'Yes' ) }</span>,
		},
		{
			key: 'actions',
			header: '',
			render: ( p ) => (
				<button type="button" className="uxs-btn uxs-btn--small" disabled={ toggle.isPending } onClick={ () => toggle.mutate( p.id ) } aria-label={ p.is_hidden ? t( 'Show post' ) : t( 'Hide post' ) } title={ p.is_hidden ? t( 'Show post' ) : t( 'Hide post' ) }>
					{ p.is_hidden ? <Eye size={ 14 } aria-hidden="true" /> : <EyeOff size={ 14 } aria-hidden="true" /> }
				</button>
			),
		},
	];

	const data = list.data;

	return (
		<>
			{ list.isLoading ? <Loading /> : null }
			{ list.error ? <p role="alert">{ list.error.message }</p> : null }
			{ data ? (
				<>
					<p className="uxs-muted uxs-list-toolbar__count">{ tn( '{n} post', '{n} posts', data.total ) }</p>
					<DataTable columns={ columns } rows={ data.items } rowKey={ ( p ) => p.id } page={ page } pages={ data.pages } onPage={ setPage } empty={ t( 'No posts stored yet. Connect an account and press "Synchronise now".' ) } />
				</>
			) : null }
		</>
	);
}

function FeedsTab( { canAdmin }: { canAdmin: boolean } ): JSX.Element {
	const [ editing, setEditing ] = useState< Feed | 'new' | null >( null );
	// A new feed becomes an existing one after its first save; the editor stays open.
	const [ editorKey, setEditorKey ] = useState( 0 );
	const feeds = useQuery( { queryKey: [ 'instagram-feed', 'feeds' ], queryFn: () => api.get< { items: Feed[] } >( 'instagram-feed/feeds' ) } );
	const refresh = (): void => void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed', 'feeds' ] } );

	const save = useMutation( {
		mutationFn: ( v: { id: number | null; version: string; name: string; config: FeedConfig } ) =>
			api.post< Feed >( v.id ? `instagram-feed/feeds/${ v.id }` : 'instagram-feed/feeds', { name: v.name, config: v.config, version: v.version } ),
		onSuccess: ( feed ) => {
			setEditing( feed );
			pushToast( 'success', t( 'Feed saved.' ) );
			refresh();
		},
		onError: ( e: Error, v ) => {
			pushToast( 'error', e.message );
			if ( e instanceof ApiError && e.status === 409 && v.id ) {
				// The editor keeps what is written in it; only the version moves on, so that saving again overwrites.
				void api.get< { items: Feed[] } >( 'instagram-feed/feeds' ).then( ( r ) => {
					const current = r.items.find( ( f ) => f.id === v.id );
					if ( current ) {
						setEditing( current );
					}
					refresh();
				} );
			}
		},
	} );
	const remove = useMutation( {
		mutationFn: ( id: number ) => api.post( `instagram-feed/feeds/${ id }/delete` ),
		onSuccess: refresh,
		onError: ( e: Error ) => pushToast( 'error', e.message ),
	} );
	const open = ( feed: Feed | 'new' ): void => {
		save.reset();
		setEditorKey( ( k ) => k + 1 );
		setEditing( feed );
	};

	if ( ! feeds.data ) {
		return feeds.error ? <p role="alert">{ feeds.error.message }</p> : <Loading />;
	}
	if ( editing ) {
		const feed = editing === 'new' ? null : editing;
		return (
			<FeedBuilder
				key={ editorKey }
				feedId={ feed?.id ?? null }
				initialName={ feed?.name ?? '' }
				initialConfig={ feed?.config ?? DEFAULT_CONFIG }
				canAddSources={ canAdmin }
				pending={ save.isPending }
				error={ save.error }
				onCancel={ () => setEditing( null ) }
				onSubmit={ ( name, config ) => save.mutate( { id: feed?.id ?? null, version: feed?.version ?? '', name, config } ) }
			/>
		);
	}

	const columns: Column< Feed >[] = [
		{ key: 'name', header: t( 'Name' ), render: ( f ) => f.name || `#${ f.id }` },
		{ key: 'theme', header: t( 'Layout' ), render: ( f ) => THEMES[ f.config.theme ] ?? f.config.theme },
		{ key: 'tag', header: t( 'Tag' ), render: ( f ) => <code>{ `{uxstudio_social id=${ f.id }}` }</code> },
		{
			key: 'actions',
			header: '',
			render: ( f ) => (
				<span className="uxs-actions">
					<button type="button" className="uxs-btn uxs-btn--small" onClick={ () => open( f ) }>
						<Pencil size={ 14 } aria-hidden="true" /> { t( 'Edit' ) }
					</button>
					<button
						type="button"
						className="uxs-btn uxs-btn--small uxs-btn--danger"
						aria-label={ t( 'Delete feed {name}', { name: f.name } ) }
						title={ t( 'Delete feed {name}', { name: f.name } ) }
						onClick={ () => void confirm( { message: t( 'Delete this feed? Places that show it stay empty.' ), danger: true, confirmLabel: t( 'Delete' ) } ).then( ( ok ) => ok && remove.mutate( f.id ) ) }
					>
						<Trash2 size={ 14 } aria-hidden="true" />
					</button>
				</span>
			),
		},
	];

	return (
		<>
			<div className="uxs-actions">
				<button type="button" className="uxs-btn uxs-btn--primary" onClick={ () => open( 'new' ) }>
					<Plus size={ 14 } aria-hidden="true" /> { t( 'New feed' ) }
				</button>
			</div>
			<DataTable columns={ columns } rows={ feeds.data.items } rowKey={ ( f ) => f.id } page={ 1 } pages={ 1 } onPage={ () => undefined } empty={ t( 'No feeds yet. Create one and put its tag into an article.' ) } />
		</>
	);
}

export default function Page( { module }: { module: ModuleInfo } ): JSX.Element {
	const [ tab, setTab ] = useState( 'sources' );
	const status = useQuery( { queryKey: [ 'instagram-feed', 'status' ], queryFn: () => api.get< Status >( 'instagram-feed/status' ) } );

	// Back from a sign-in: ?uxs_oauth_state=...&uxs_oauth_ticket=... (or uxs_oauth_error). The values work once.
	const claimed = useRef( false );
	useEffect( () => {
		const url = new URL( window.location.href );
		const state = url.searchParams.get( 'uxs_oauth_state' );
		if ( ! state || claimed.current ) {
			return;
		}
		claimed.current = true;
		const ticket = url.searchParams.get( 'uxs_oauth_ticket' ) ?? '';
		const error = url.searchParams.get( 'uxs_oauth_error' ) ?? '';
		for ( const name of [ 'uxs_oauth_state', 'uxs_oauth_ticket', 'uxs_oauth_error' ] ) {
			url.searchParams.delete( name );
		}
		window.history.replaceState( null, '', url.toString() );
		void api
			.post< { network: string; accounts: number; over_limit: number } >( 'instagram-feed/oauth/claim', { state, ticket, error } )
			.then( async ( r ) => {
				pushToast( 'success', t( '{network} is connected. Downloading the posts…', { network: NETWORKS[ r.network ] ?? r.network } ) );
				if ( r.over_limit > 0 ) {
					pushToast( 'error', t( '{n} accounts were not added: the limit of connected sources is reached.', { n: r.over_limit } ) );
				}
				await api.post( 'instagram-feed/sync' );
			} )
			.catch( ( e: Error ) => pushToast( 'error', e.message ) )
			.finally( () => {
				void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
			} );
	}, [] );

	return (
		<>
			<Tabs
				label={ module.name }
				active={ tab }
				onChange={ setTab }
				items={ [
					{ id: 'sources', label: t( 'Sources' ) },
					{ id: 'posts', label: t( 'Posts' ) },
					{ id: 'feeds', label: t( 'Feeds' ) },
					{ id: 'settings', label: t( 'Settings' ) },
				] }
			/>
			{ tab === 'sources' ? (
				<TabPanel id="sources">
					{ status.isLoading ? <Loading /> : null }
					{ status.error ? <p role="alert">{ status.error.message }</p> : null }
					{ status.data ? <SourcesTab status={ status.data } /> : null }
				</TabPanel>
			) : null }
			{ tab === 'posts' ? (
				<TabPanel id="posts">
					<PostsTab />
				</TabPanel>
			) : null }
			{ tab === 'feeds' ? (
				<TabPanel id="feeds">
					<FeedsTab canAdmin={ !! status.data?.can_admin } />
				</TabPanel>
			) : null }
			{ tab === 'settings' ? (
				<TabPanel id="settings">
					<SettingsPanel moduleId={ module.id } />
				</TabPanel>
			) : null }
		</>
	);
}
