/** Starting points of a new feed (port of the WordPress editor). */
import { createT } from '../../app/i18n';
import { ArrowRight } from 'lucide-react';
import type { CSSProperties } from 'react';
import type { FeedConfig } from './FeedBuilder';

const { t } = createT( 'instagram-feed' );

export interface Template {
	key: string;
	group: string;
	name: string;
	/** Drawing of the template. */
	shape: 'grid' | 'carousel' | 'wall' | 'list' | 'rows' | 'one' | 'page' | 'column' | 'channel';
	/** Network the feed is limited to; none means all connected sources. */
	network?: string;
	patch: Partial< FeedConfig >;
}

const COMBINED = t( 'All sources together' );

export const TEMPLATES: Template[] = [
	{ key: 'carousel', group: COMBINED, name: t( 'Carousel' ), shape: 'carousel', patch: {} },
	{ key: 'grid', group: COMBINED, name: t( 'Grid' ), shape: 'grid', patch: { theme: 'grid', post_style: 'overlay', header: 'none', load_more: true } },
	{ key: 'wall', group: COMBINED, name: t( 'Social wall' ), shape: 'wall', patch: { theme: 'masonry', post_style: 'post', header: 'none', tabs: 'sources', load_more: true, aspect: 'original' } },

	{ key: 'fb-medium', group: 'Facebook', network: 'facebook', name: t( 'Page box' ), shape: 'page', patch: { theme: 'list', post_style: 'post', header: 'cover', tabs: 'views', max_width: 500, height: 720, color_scheme: 'outline', accent: '#2563eb' } },
	{ key: 'fb-small', group: 'Facebook', network: 'facebook', name: t( 'Small box' ), shape: 'column', patch: { theme: 'list', post_style: 'post', header: 'cover', max_width: 340, height: 560, color_scheme: 'outline', accent: '#2563eb', gap_px: 10, caption_length: 90 } },
	{ key: 'fb-large', group: 'Facebook', network: 'facebook', name: t( 'Large box' ), shape: 'channel', patch: { theme: 'masonry', post_style: 'post', header: 'cover', height: 900, color_scheme: 'outline', accent: '#2563eb', cols_mode: 'auto' } },
	{ key: 'fb-posts', group: 'Facebook', network: 'facebook', name: t( 'Post column' ), shape: 'list', patch: { theme: 'list', post_style: 'post', header: 'none', load_more: true, item_limit: 5, color_scheme: 'outline', accent: '#2563eb' } },
	{ key: 'fb-wide', group: 'Facebook', network: 'facebook', name: t( 'Full-width posts' ), shape: 'wall', patch: { theme: 'masonry', post_style: 'post', header: 'none', load_more: true, color_scheme: 'outline', accent: '#2563eb' } },
	{ key: 'fb-videos', group: 'Facebook', network: 'facebook', name: t( 'Video list' ), shape: 'rows', patch: { theme: 'list', post_style: 'video', header: 'none', media_types: 'VIDEO', load_more: true, item_limit: 6, color_scheme: 'transparent', accent: '#2563eb' } },

	{ key: 'yt-channel', group: 'YouTube', network: 'youtube', name: t( 'Channel' ), shape: 'channel', patch: { theme: 'carousel', post_style: 'video', header: 'cover', follow_text: '', color_scheme: 'transparent', accent: '#e62117', dots: true, cols_mobile: 1 } },
	{ key: 'yt-grid', group: 'YouTube', network: 'youtube', name: t( 'Video wall' ), shape: 'grid', patch: { theme: 'grid', post_style: 'clean', header: 'none', aspect: 'original', gap_px: 4, radius: 4, item_limit: 15, cols_mode: 'manual', cols_desktop: 5, cols_tablet: 3, cols_mobile: 2 } },
	{ key: 'yt-single', group: 'YouTube', network: 'youtube', name: t( 'Latest video' ), shape: 'one', patch: { theme: 'single', post_style: 'video', header: 'none', show_caption: false, accent: '#e62117' } },
	{ key: 'yt-subscribe', group: 'YouTube', network: 'youtube', name: t( 'Subscribe box' ), shape: 'page', patch: { theme: 'carousel', post_style: 'clean', header: 'cover', max_width: 420, item_limit: 6, cols_mode: 'manual', cols_desktop: 2, cols_tablet: 2, cols_mobile: 2, aspect: 'original', accent: '#e62117', color_scheme: 'outline' } },
	{ key: 'yt-gallery', group: 'YouTube', network: 'youtube', name: t( 'Gallery with descriptions' ), shape: 'wall', patch: { theme: 'grid', post_style: 'video', header: 'none', load_more: true, item_limit: 6, cols_mode: 'manual', cols_desktop: 3, cols_tablet: 2, cols_mobile: 1, accent: '#e62117', color_scheme: 'transparent' } },
	{ key: 'yt-playlists', group: 'YouTube', network: 'youtube', name: t( 'Playlists' ), shape: 'carousel', patch: { theme: 'carousel', post_style: 'video', header: 'none', tabs: 'sources', show_caption: false, accent: '#e62117', color_scheme: 'transparent' } },
	{ key: 'yt-list', group: 'YouTube', network: 'youtube', name: t( 'Video list' ), shape: 'rows', patch: { theme: 'list', post_style: 'video', header: 'none', load_more: true, item_limit: 4, accent: '#e62117', color_scheme: 'transparent' } },
	{ key: 'yt-dark', group: 'YouTube', network: 'youtube', name: t( 'Dark channel' ), shape: 'channel', patch: { theme: 'carousel', post_style: 'video', header: 'cover', color_scheme: 'dark', accent: '#e62117', dots: true } },

	{ key: 'pin-wall', group: 'Pinterest', network: 'pinterest', name: t( 'Pin board' ), shape: 'wall', patch: { theme: 'masonry', post_style: 'overlay', header: 'profile', aspect: 'original', load_more: true, accent: '#e60023' } },
	{ key: 'tt-grid', group: 'TikTok', network: 'tiktok', name: t( 'Short videos' ), shape: 'carousel', patch: { theme: 'carousel', post_style: 'overlay', header: 'profile', aspect: 'portrait', accent: '#111111' } },
	{ key: 'li-posts', group: 'LinkedIn', network: 'linkedin', name: t( 'Company news' ), shape: 'list', patch: { theme: 'masonry', post_style: 'post', header: 'profile', load_more: true, color_scheme: 'outline', accent: '#0a66c2' } },
];

/** Left column of the editor while a starting point is being chosen; the preview stands beside it. */
export function TemplatePicker( { value, onChange, onDone }: { value: string; onChange: ( key: string ) => void; onDone: () => void } ): JSX.Element {
	const groups = Array.from( new Set( TEMPLATES.map( ( t ) => t.group ) ) );

	return (
		<div className="uxs-igb__picker">
			<div className="uxs-igb__picker-list">
				<h2>{ t( 'Choose a template to start with' ) }</h2>
				{ groups.map( ( group ) => (
					<section key={ group }>
						<h3>{ group }</h3>
						<div className="uxs-igb__templates">
							{ TEMPLATES.filter( ( t ) => t.group === group ).map( ( t ) => (
								<button type="button" key={ t.key } aria-pressed={ value === t.key } onClick={ () => onChange( t.key ) }>
									<span className={ `uxs-igb__shape is-${ t.shape }` } style={ { '--igb-accent': t.patch.accent ?? '#2271b1' } as CSSProperties } aria-hidden="true">
										<i /><i /><i /><i /><i /><i /><i />
									</span>
									<span>{ t.name }</span>
								</button>
							) ) }
						</div>
					</section>
				) ) }
			</div>
			<button type="button" className="uxs-btn uxs-btn--primary uxs-igb__picker-done" onClick={ onDone }>
				{ t( 'Continue' ) } <ArrowRight size={ 16 } />
			</button>
		</div>
	);
}
