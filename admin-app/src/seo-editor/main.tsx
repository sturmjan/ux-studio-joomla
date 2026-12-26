import { createRoot } from 'react-dom/client';
import { Panel, type Boot } from './Panel';
import '../../../packages/seo-preview/src/styles.css';
import './editor.css';

interface JoomlaOptions {
	getOptions: ( key: string ) => unknown;
}

function start(): void {
	const boot = ( window as unknown as { Joomla?: JoomlaOptions } ).Joomla?.getOptions( 'uxsseo' ) as Boot | undefined;
	// Our fieldset is rendered by the edit layout; the panel goes right under it.
	const anchor = document.getElementById( 'jform_uxsseo_keywords' );
	const host = anchor?.closest( 'joomla-tab-element, .tab-pane' ) ?? anchor?.closest( 'fieldset' )?.parentElement;
	if ( ! boot || ! host || document.getElementById( 'uxsseo-panel' ) ) {
		return;
	}
	const node = document.createElement( 'div' );
	node.id = 'uxsseo-panel';
	host.appendChild( node );
	createRoot( node ).render( <Panel boot={ boot } /> );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', start );
} else {
	start();
}
