import { useId, useState, type KeyboardEvent, type ReactElement } from 'react';
import type { LabelKey } from './labels';
import { BingPreview, GooglePreview, SeznamPreview } from './search';
import { ImageWarnings, usePreview } from './shared';
import {
	cardText, DiscordPreview, FacebookPreview, LinkedInPreview, MessengerPreview, SlackPreview, WhatsAppPreview, XPreview,
} from './social';
import type { NetworkId, PreviewProps, Theme } from './types';

const TABS: { id: NetworkId; label: LabelKey; render: ( props: PreviewProps ) => ReactElement }[] = [
	{ id: 'google-mobile', label: 'google_mobile', render: ( p ) => <GooglePreview { ...p } device="mobile" /> },
	{ id: 'google-desktop', label: 'google_desktop', render: ( p ) => <GooglePreview { ...p } device="desktop" /> },
	{ id: 'seznam', label: 'seznam', render: ( p ) => <SeznamPreview { ...p } /> },
	{ id: 'bing', label: 'bing', render: ( p ) => <BingPreview { ...p } /> },
	{ id: 'facebook', label: 'facebook', render: ( p ) => <FacebookPreview { ...p } /> },
	{ id: 'messenger', label: 'messenger', render: ( p ) => <MessengerPreview { ...p } /> },
	{ id: 'linkedin', label: 'linkedin', render: ( p ) => <LinkedInPreview { ...p } /> },
	{ id: 'x-large', label: 'x_large', render: ( p ) => <XPreview { ...p } card="summary_large_image" /> },
	{ id: 'x-small', label: 'x_small', render: ( p ) => <XPreview { ...p } card="summary" /> },
	{ id: 'whatsapp', label: 'whatsapp', render: ( p ) => <WhatsAppPreview { ...p } /> },
	{ id: 'slack', label: 'slack', render: ( p ) => <SlackPreview { ...p } /> },
	{ id: 'discord', label: 'discord', render: ( p ) => <DiscordPreview { ...p } /> },
];

/** All previews behind tabs, with a light / dark switch and image warnings. */
export function SeoPreviews( props: PreviewProps & { initial?: NetworkId; onThemeChange?: ( theme: Theme ) => void } ) {
	const { labels, theme: initialTheme } = usePreview( props );
	const [ active, setActive ] = useState<NetworkId>( props.initial ?? 'google-mobile' );
	const [ theme, setTheme ] = useState<Theme>( initialTheme );
	const base = useId();
	const at = Math.max( 0, TABS.findIndex( ( t ) => t.id === active ) );
	const tab = TABS[ at ] as ( typeof TABS )[ number ];

	const onKey = ( event: KeyboardEvent<HTMLDivElement> ): void => {
		const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
		const target = event.key === 'Home' ? 0 : event.key === 'End' ? TABS.length - 1 : step ? ( at + step + TABS.length ) % TABS.length : -1;
		if ( target < 0 ) {
			return;
		}
		event.preventDefault();
		setActive( ( TABS[ target ] as ( typeof TABS )[ number ] ).id );
		( event.currentTarget.children[ target ] as HTMLElement | undefined )?.focus();
	};

	return (
		<div className={ `uxsp-root uxsp-${ theme }` }>
			<div className="uxsp-toolbar">
				<div className="uxsp-tabs" role="tablist" aria-label={ labels.previews } onKeyDown={ onKey }>
					{ TABS.map( ( t ) => (
						<button key={ t.id } type="button" role="tab" id={ `${ base }-${ t.id }` } className="uxsp-tab"
							aria-selected={ t.id === tab.id } aria-controls={ `${ base }-panel` } tabIndex={ t.id === tab.id ? 0 : -1 }
							onClick={ () => setActive( t.id ) }>
							{ labels[ t.label ] }
						</button>
					) ) }
				</div>
				<div className="uxsp-theme" role="group" aria-label={ labels.theme }>
					{ ( [ 'light', 'dark' ] as Theme[] ).map( ( value ) => (
						<button key={ value } type="button" className="uxsp-tab" aria-pressed={ theme === value }
							onClick={ () => { setTheme( value ); props.onThemeChange?.( value ); } }>
							{ labels[ value ] }
						</button>
					) ) }
				</div>
			</div>
			<div role="tabpanel" id={ `${ base }-panel` } aria-labelledby={ `${ base }-${ tab.id }` }>
				{ tab.render( { ...props, theme } ) }
				<ImageWarnings image={ cardText( props.data, tab.id ).image } network={ tab.id } labels={ props.labels } />
				<p className="uxsp-note">{ labels.rewrite_note }</p>
			</div>
		</div>
	);
}
