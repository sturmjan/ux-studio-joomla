/** SEO: overview, bulk editor of titles and descriptions, robots.txt and the settings. */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { ExternalLink, RefreshCw, Trash2 } from 'lucide-react';
import { api, queryClient, type ModuleInfo } from '../../app/api';
import { createT } from '../../app/i18n';
import { SettingsPanel } from '../../app/SettingsForm';
import { Loading, TabPanel, Tabs, confirm, pushToast } from '../../app/ui';
import { Bulk } from './Bulk';

const { t } = createT( 'seo' );

export interface Status {
	output: boolean;
	sitemapEnabled: boolean;
	sitemapUrl: string;
	rewrite: boolean;
	physicalSitemap: boolean;
	subfolder: boolean;
	gd: boolean;
	font: string;
	imageTemplate: string;
	facebook: boolean;
	indexnow: boolean;
	queue: number;
	siteUrl: string;
	siteName: string;
	separator: string;
}

interface Robots {
	content: string;
	block: string;
	sitemap: string;
	subfolder: boolean;
}

const failed = ( e: unknown ): void => void pushToast( 'error', e instanceof Error ? e.message : String( e ) );

function Overview( { status }: { status: Status } ): JSX.Element {
	const clear = useMutation( {
		mutationFn: () => api.post( 'seo/sitemap/clear' ),
		onSuccess: () => pushToast( 'success', t( 'Sitemap cache cleared.' ) ),
		onError: failed,
	} );
	return (
		<>
			{ ! status.output && <div className="uxs-notice">{ t( 'SEO output is off: the public site is not changed. Switch it on in the Settings tab.' ) }</div> }
			{ ! status.rewrite && <div className="uxs-notice">{ t( 'URL rewriting is off, so the sitemap has an address through index.php. It works, only it is longer.' ) }</div> }
			{ status.physicalSitemap && <div className="uxs-notice">{ t( 'There is a sitemap.xml file in the site root. It is served instead of the redirect to this sitemap.' ) }</div> }
			{ status.subfolder && <div className="uxs-notice">{ t( 'Joomla runs in a subfolder. Search engines read only the robots.txt in the root of the domain.' ) }</div> }
			{ status.output && status.sitemapEnabled && (
				<p>
					<strong>{ t( 'Sitemap' ) }:</strong>{ ' ' }
					<a href={ status.sitemapUrl } target="_blank" rel="noreferrer">{ status.sitemapUrl } <ExternalLink size={ 14 } /></a>{ ' ' }
					<button type="button" className="uxs-btn uxs-btn--small" onClick={ () => clear.mutate() }><Trash2 size={ 14 } /> { t( 'Clear cache' ) }</button>
				</p>
			) }
			<ul>
				<li>{ t( 'Sharing images' ) }: { status.imageTemplate || t( 'off' ) }{ status.gd ? '' : ` (${ t( 'GD is missing on this server' ) })` }</li>
				<li>{ t( 'Font for the images' ) }: { status.font || t( 'none found, only the cropped layout works' ) }</li>
				<li>Facebook: { status.facebook ? t( 'keys are set' ) : t( 'keys are not set' ) }</li>
				<li>IndexNow: { status.indexnow ? t( 'on' ) : t( 'off' ) }</li>
				<li>{ t( 'Waiting to be processed' ) }: { status.queue }</li>
			</ul>
		</>
	);
}

function RobotsTab(): JSX.Element {
	const robots = useQuery( { queryKey: [ 'seo', 'robots' ], queryFn: () => api.get< Robots >( 'seo/robots' ) } );
	const [ draft, setDraft ] = useState< string | null >( null );
	const save = useMutation( {
		mutationFn: ( rules: string ) => api.post< Robots >( 'seo/robots', { rules } ),
		onSuccess: ( data ) => {
			queryClient.setQueryData( [ 'seo', 'robots' ], data );
			setDraft( null );
			pushToast( 'success', t( 'robots.txt saved. The previous file was backed up.' ) );
		},
		onError: failed,
	} );
	if ( ! robots.data ) {
		return robots.error ? <div className="uxs-notice">{ robots.error.message }</div> : <Loading />;
	}
	const rules = draft ?? robots.data.block;
	return (
		<>
			<p className="uxs-muted">{ t( 'Only the marked block at the end of robots.txt is changed, the rest of the file stays as it is.' ) }</p>
			<textarea className="uxs-input" rows={ 8 } style={ { width: '100%', fontFamily: 'monospace' } } value={ rules } aria-label="robots.txt" onChange={ ( e ) => setDraft( e.target.value ) } />
			<div className="uxs-form__actions">
				<button type="button" className="uxs-btn" onClick={ () => setDraft( `${ rules.trim() }\nSitemap: ${ robots.data.sitemap }`.trim() ) }>
					{ t( 'Add the sitemap line' ) }
				</button>
				<button
					type="button"
					className="uxs-btn uxs-btn--primary"
					disabled={ save.isPending }
					onClick={ () => void confirm( { title: t( 'Save robots.txt?' ), message: t( 'Wrong rules can hide the whole site from search engines.' ) } ).then( ( ok ) => ok && save.mutate( rules ) ) }
				>
					{ t( 'Save' ) }
				</button>
			</div>
			<h3>{ t( 'Current file' ) }</h3>
			<pre style={ { whiteSpace: 'pre-wrap' } }>{ robots.data.content }</pre>
		</>
	);
}

export default function SeoPage( { module }: { module: ModuleInfo } ): JSX.Element {
	const [ tab, setTab ] = useState( 'overview' );
	const status = useQuery( { queryKey: [ 'seo', 'status' ], queryFn: () => api.get< Status >( 'seo/status' ) } );
	return (
		<>
			<Tabs
				label="SEO"
				active={ tab }
				onChange={ ( id ) => {
					setTab( id );
					if ( id === 'overview' ) {
						void queryClient.invalidateQueries( { queryKey: [ 'seo', 'status' ] } );
					}
				} }
				items={ [
					{ id: 'overview', label: t( 'Overview' ) },
					{ id: 'bulk', label: t( 'Bulk editor' ) },
					{ id: 'robots', label: 'robots.txt' },
					{ id: 'settings', label: t( 'Settings' ) },
				] }
			/>
			<TabPanel id={ tab }>
				{ tab === 'settings' && <SettingsPanel moduleId={ module.id } /> }
				{ tab === 'robots' && <RobotsTab /> }
				{ ( tab === 'overview' || tab === 'bulk' ) && ! status.data && ( status.error ? <div className="uxs-notice">{ status.error.message } <RefreshCw size={ 14 } /></div> : <Loading /> ) }
				{ tab === 'overview' && status.data && <Overview status={ status.data } /> }
				{ tab === 'bulk' && status.data && <Bulk status={ status.data } /> }
			</TabPanel>
		</>
	);
}
