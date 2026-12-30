/**
 * Maps: list of maps and an editor with a live Leaflet preview where pins are added by clicking the map or searching
 * an address, and moved by dragging.
 */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { ArrowLeft, Copy, Crosshair, MapPin, MapPinPlus, Pencil, Plus, Search, Trash2 } from 'lucide-react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import './maps.css';
import { ApiError, api, queryClient, type ModuleInfo } from '../../app/api';
import { createT } from '../../app/i18n';
import { SettingsPanel } from '../../app/SettingsForm';
import { DataTable, Loading, TabPanel, Tabs, confirm, pushToast, type Column } from '../../app/ui';

const { t, tn } = createT( 'maps' );

type Provider = 'osm' | 'mapy' | 'mapbox' | 'google';

const PROVIDER_NAMES: Record< Provider, string > = { osm: 'OpenStreetMap', mapy: 'Mapy.com', mapbox: 'Mapbox', google: 'Google Maps' };
const PROVIDERS = Object.keys( PROVIDER_NAMES ) as Provider[];
const DEFAULT_COLOR = '#d63638';

interface Marker {
	lat: number;
	lng: number;
	title: string;
	text: string;
	color: string;
	url: string;
}

interface MapConfig {
	provider: Provider | 'default';
	style: string;
	height: number;
	zoom: number;
	center: { lat: number; lng: number };
	fit_markers: boolean;
	scroll_zoom: boolean;
	route_link: boolean;
	click_to_load: boolean;
	markers: Marker[];
}

type MapItem = { id: number; title: string; modified: string; config: MapConfig; shortcode: string };
type Draft = { id: number; title: string; modified: string; config: MapConfig };

interface EditorConfig {
	keys: Record< Provider, string >;
	available: Record< Provider, boolean >;
	styles: Record< Provider, string[] >;
	default_provider: Provider;
	defaults: MapConfig;
	opening_hours: boolean;
	max_markers: number;
}

interface Place {
	lat: number;
	lng: number;
	label: string;
}

type Focus = { lat: number; lng: number; seq: number } | null;

function copy( text: string ): void {
	void navigator.clipboard.writeText( text ).then( () => pushToast( 'success', t( 'Shortcode copied.' ) ) );
}

function errorToast( e: unknown ): void {
	pushToast( 'error', e instanceof Error ? e.message : String( e ) );
}

function pinIcon( color: string, active: boolean ): L.DivIcon {
	const size = active ? 1.2 : 1;
	const fill = /^#[0-9a-f]{6}$/i.test( color ) ? color : DEFAULT_COLOR;
	return L.divIcon( {
		className: 'uxs-maps-pin',
		html: `<svg xmlns="http://www.w3.org/2000/svg" width="${ 30 * size }" height="${ 40 * size }" viewBox="0 0 30 40"><path d="M15 0C6.7 0 0 6.6 0 14.8 0 25.9 15 40 15 40s15-14.1 15-25.2C30 6.6 23.3 0 15 0z" fill="${ fill }"/><circle cx="15" cy="14.5" r="5.5" fill="#fff"/></svg>`,
		iconSize: [ 30 * size, 40 * size ],
		iconAnchor: [ 15 * size, 40 * size ],
	} );
}

/** Coordinates of the preview with the longitude of a repeated world copy brought back to -180..180. */
function place( lat: number, lng: number ): { lat: number; lng: number } {
	const p = L.latLng( lat, lng ).wrap();
	return { lat: Number( p.lat.toFixed( 7 ) ), lng: Number( p.lng.toFixed( 7 ) ) };
}

/** Tile layer of the preview. Google has no Leaflet tiles, OpenStreetMap stands in. */
function tiles( provider: Provider, style: string, keys: Record< Provider, string > ): L.TileLayer {
	if ( provider === 'mapy' && keys.mapy ) {
		return L.tileLayer( `https://api.mapy.com/v1/maptiles/${ encodeURIComponent( style || 'basic' ) }/256/{z}/{x}/{y}?apikey=${ encodeURIComponent( keys.mapy ) }`, {
			maxZoom: 19,
			attribution: '&copy; Seznam.cz a.s.',
		} );
	}
	if ( provider === 'mapbox' && keys.mapbox ) {
		return L.tileLayer( `https://api.mapbox.com/styles/v1/${ style || 'mapbox/streets-v12' }/tiles/512/{z}/{x}/{y}@2x?access_token=${ encodeURIComponent( keys.mapbox ) }`, {
			tileSize: 512,
			zoomOffset: -1,
			maxZoom: 20,
			attribution: '&copy; Mapbox &copy; OpenStreetMap',
		} );
	}
	return L.tileLayer( 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' } );
}

interface PreviewProps {
	ec: EditorConfig;
	provider: Provider;
	style: string;
	config: MapConfig;
	active: number | null;
	addMode: boolean;
	focus: Focus;
	onAdd: ( lat: number, lng: number ) => void;
	onMove: ( index: number, lat: number, lng: number ) => void;
	onSelect: ( index: number ) => void;
	onView: ( view: { lat: number; lng: number; zoom: number } ) => void;
}

function Preview( { ec, provider, style, config, active, addMode, focus, onAdd, onMove, onSelect, onView }: PreviewProps ): JSX.Element {
	const el = useRef< HTMLDivElement >( null );
	const map = useRef< L.Map | null >( null );
	const layer = useRef< L.LayerGroup | null >( null );
	// Latest callbacks for the Leaflet handlers registered once.
	const handlers = useRef( { onAdd, onMove, onSelect, onView, addMode } );
	handlers.current = { onAdd, onMove, onSelect, onView, addMode };

	useEffect( () => {
		if ( ! el.current ) {
			return undefined;
		}
		const m = L.map( el.current, { scrollWheelZoom: true } );
		map.current = m;
		layer.current = L.layerGroup().addTo( m );
		const points = config.markers.map( ( p ) => L.latLng( p.lat, p.lng ) );
		const [ first ] = points;
		if ( config.fit_markers && points.length > 1 ) {
			m.fitBounds( L.latLngBounds( points ), { padding: [ 40, 40 ], maxZoom: 16 } );
		} else if ( config.fit_markers && first ) {
			m.setView( first, config.zoom );
		} else {
			m.setView( [ config.center.lat, config.center.lng ], config.zoom );
		}
		m.on( 'click', ( e: L.LeafletMouseEvent ) => {
			if ( handlers.current.addMode ) {
				handlers.current.onAdd( e.latlng.lat, e.latlng.lng );
			}
		} );
		m.on( 'moveend', () => {
			const c = m.getCenter();
			handlers.current.onView( { lat: c.lat, lng: c.lng, zoom: m.getZoom() } );
		} );
		// Also after the tab with the editor was hidden and shown again.
		const resize = new ResizeObserver( () => m.invalidateSize() );
		resize.observe( el.current );
		return () => {
			resize.disconnect();
			m.remove();
			map.current = null;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- created once, updated below.
	}, [] );

	useEffect( () => {
		if ( ! map.current ) {
			return undefined;
		}
		const current = tiles( provider, style, ec.keys ).addTo( map.current );
		return () => {
			current.remove();
		};
	}, [ provider, style, ec ] );

	useEffect( () => {
		const group = layer.current;
		if ( ! group ) {
			return;
		}
		group.clearLayers();
		config.markers.forEach( ( p, i ) => {
			const marker = L.marker( [ p.lat, p.lng ], { draggable: true, icon: pinIcon( p.color, i === active ), title: p.title, zIndexOffset: i === active ? 1000 : 0 } );
			marker.on( 'dragend', () => {
				const pos = marker.getLatLng();
				handlers.current.onMove( i, pos.lat, pos.lng );
			} );
			marker.on( 'click', () => handlers.current.onSelect( i ) );
			marker.addTo( group );
		} );
	}, [ config.markers, active ] );

	useEffect( () => {
		if ( focus && map.current ) {
			map.current.setView( [ focus.lat, focus.lng ], Math.max( map.current.getZoom(), 15 ) );
		}
	}, [ focus ] );

	useEffect( () => {
		if ( map.current ) {
			map.current.getContainer().style.cursor = addMode ? 'crosshair' : '';
		}
	}, [ addMode ] );

	return <div ref={ el } className="uxs-maps-preview" style={ { height: Math.min( Math.max( config.height, 250 ), 560 ) } } />;
}

function Editor( { initial, ec, onClose }: { initial: Draft; ec: EditorConfig; onClose: () => void } ): JSX.Element {
	const [ draft, setDraft ] = useState< Draft >( initial );
	const [ dirty, setDirty ] = useState( false );
	const [ active, setActive ] = useState< number | null >( initial.config.markers.length ? 0 : null );
	const [ addMode, setAddMode ] = useState( initial.config.markers.length === 0 );
	const [ query, setQuery ] = useState( '' );
	const [ results, setResults ] = useState< Place[] >( [] );
	const [ focus, setFocus ] = useState< Focus >( null );
	const view = useRef( { ...initial.config.center, zoom: initial.config.zoom } );
	const latest = useRef( initial );
	latest.current = draft;

	const cfg = draft.config;
	const provider: Provider = cfg.provider === 'default' || ! ec.available[ cfg.provider ] ? ( cfg.provider === 'default' ? ec.default_provider : 'osm' ) : cfg.provider;
	const styles = ec.styles[ provider ] ?? [];
	const style = provider === cfg.provider && cfg.style ? cfg.style : styles[ 0 ] ?? '';

	const patch = ( change: Partial< MapConfig > ): void => {
		setDraft( ( d ) => ( { ...d, config: { ...d.config, ...change } } ) );
		setDirty( true );
	};
	// Functional update: a drag may report while a field of another pin is being typed.
	const setMarker = ( i: number, change: Partial< Marker > ): void => {
		setDraft( ( d ) => ( { ...d, config: { ...d.config, markers: d.config.markers.map( ( m, n ) => ( n === i ? { ...m, ...change } : m ) ) } } ) );
		setDirty( true );
	};
	const addMarker = ( lat: number, lng: number, title = '' ): void => {
		if ( cfg.markers.length >= ec.max_markers ) {
			setAddMode( false );
			pushToast( 'error', t( 'A map can have at most {n} pins.', { n: ec.max_markers } ) );
			return;
		}
		patch( { markers: [ ...cfg.markers, { ...place( lat, lng ), title, text: '', color: cfg.markers[ cfg.markers.length - 1 ]?.color ?? DEFAULT_COLOR, url: '' } ] } );
		setActive( cfg.markers.length );
		setAddMode( false );
	};

	const save = useMutation( {
		mutationFn: ( sent: Draft ) => api.post< { map: MapItem } >( sent.id ? `maps/map/${ sent.id }` : 'maps/map', { title: sent.title, config: sent.config, modified: sent.modified } ),
		onSuccess: ( { map }, sent ) => {
			// What was typed while the request ran stays and remains unsaved.
			const unchanged = latest.current === sent;
			setDraft( ( d ) => ( unchanged ? { id: map.id, title: map.title, modified: map.modified, config: map.config } : { ...d, id: map.id, modified: map.modified } ) );
			setDirty( ! unchanged );
			void queryClient.invalidateQueries( { queryKey: [ 'maps', 'list' ] } );
			pushToast( 'success', t( 'Map saved.' ) );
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
			const { maps } = await api.get< { maps: MapItem[] } >( 'maps/list' );
			const current = maps.find( ( m ) => m.id === id );
			if ( current ) {
				const next = { ...latest.current, modified: current.modified };
				latest.current = next; // the save response is compared with exactly what was sent
				setDraft( next );
				save.mutate( next );
			}
		} catch ( e ) {
			errorToast( e );
		}
	};
	const search = useMutation( {
		mutationFn: () => api.get< { results: Place[] } >( 'maps/geocode', { q: query.trim() } ),
		onSuccess: ( found ) => {
			setResults( found.results );
			if ( ! found.results.length ) {
				pushToast( 'error', t( 'Nothing found for this address.' ) );
			}
		},
		onError: errorToast,
	} );

	const close = async (): Promise< void > => {
		if ( ! dirty || ( await confirm( { message: t( 'Discard the unsaved changes?' ), confirmLabel: t( 'Discard' ), danger: true } ) ) ) {
			onClose();
		}
	};
	const shortcode = `{uxsmap ${ draft.id }}`;

	return (
		<>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<button type="button" className="uxs-btn" onClick={ () => void close() }>
					<ArrowLeft size={ 14 } aria-hidden="true" /> { t( 'All maps' ) }
				</button>
				<input
					type="text"
					className="uxs-input"
					value={ draft.title }
					maxLength={ 190 }
					placeholder={ t( 'Map name' ) }
					aria-label={ t( 'Map name' ) }
					onChange={ ( e ) => {
						setDraft( ( d ) => ( { ...d, title: e.target.value } ) );
						setDirty( true );
					} }
				/>
				{ draft.id ? (
					<button type="button" className="uxs-btn" onClick={ () => copy( shortcode ) }>
						<Copy size={ 14 } aria-hidden="true" /> <code>{ shortcode }</code>
					</button>
				) : null }
				<button type="button" className="uxs-btn uxs-btn--primary" disabled={ save.isPending } onClick={ () => save.mutate( draft ) }>
					{ t( 'Save map' ) }
				</button>
			</div>

			<div className="uxs-maps-editor">
				<div>
					<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-3)' } }>
						<input
							type="search"
							className="uxs-input"
							value={ query }
							maxLength={ 200 }
							placeholder={ t( 'Search an address…' ) }
							aria-label={ t( 'Search an address…' ) }
							onChange={ ( e ) => setQuery( e.target.value ) }
							onKeyDown={ ( e ) => {
								if ( e.key === 'Enter' && query.trim() ) {
									e.preventDefault();
									search.mutate();
								}
							} }
						/>
						<button type="button" className="uxs-btn" disabled={ ! query.trim() || search.isPending } onClick={ () => search.mutate() }>
							<Search size={ 14 } aria-hidden="true" /> { t( 'Search' ) }
						</button>
						<button type="button" className={ `uxs-btn${ addMode ? ' uxs-btn--primary' : '' }` } aria-pressed={ addMode } disabled={ cfg.markers.length >= ec.max_markers } onClick={ () => setAddMode( ! addMode ) }>
							<MapPinPlus size={ 14 } aria-hidden="true" /> { addMode ? t( 'Click the map…' ) : t( 'Add pin' ) }
						</button>
					</div>
					{ results.length ? (
						<ul className="uxs-maps-list" style={ { marginBottom: 'var(--uxs-sp-3)' } }>
							{ results.map( ( r, i ) => (
								<li key={ `${ r.lat }-${ r.lng }-${ i }` } className="uxs-maps-row">
									<span>{ r.label }</span>
									<button
										type="button"
										className="uxs-btn uxs-btn--small"
										onClick={ () => {
											// The typed query names the place better than the geocoder label.
											addMarker( r.lat, r.lng, query.trim() );
											setFocus( { lat: r.lat, lng: r.lng, seq: Date.now() } );
											setResults( [] );
										} }
									>
										<Plus size={ 12 } aria-hidden="true" /> { t( 'Add as pin' ) }
									</button>
								</li>
							) ) }
						</ul>
					) : null }
					<Preview
						ec={ ec }
						provider={ provider }
						style={ style }
						config={ cfg }
						active={ active }
						addMode={ addMode }
						focus={ focus }
						onAdd={ addMarker }
						onMove={ ( i, lat, lng ) => setMarker( i, place( lat, lng ) ) }
						onSelect={ setActive }
						onView={ ( v ) => {
							view.current = v;
						} }
					/>
					<p className="uxs-form__help">
						{ t( 'Drag a pin to move it. Click a pin to edit its text.' ) }
						{ provider === 'google' ? ` ${ t( 'The preview uses OpenStreetMap; the website draws the map with Google Maps and the same pins.' ) }` : '' }
						{ cfg.provider !== 'default' && ! ec.available[ cfg.provider ] ? ` ${ t( 'This provider has no key yet (Settings tab), the website shows OpenStreetMap until you add one.' ) }` : '' }
					</p>
				</div>

				<div>
					<h3>{ tn( '{n} pin', '{n} pins', cfg.markers.length ) }</h3>
					<p className="uxs-form__help">{ t( '{n} of {max} pins used.', { n: cfg.markers.length, max: ec.max_markers } ) }</p>
					{ ! cfg.markers.length ? <p className="uxs-form__help">{ t( 'Add the first pin by searching an address or clicking the map.' ) }</p> : null }
					<ul className="uxs-maps-list">
						{ cfg.markers.map( ( m, i ) => (
							<li key={ i } className={ i === active ? 'is-active' : '' }>
								<div className="uxs-maps-row">
									<button
										type="button"
										className="uxs-link-btn"
										aria-expanded={ i === active }
										onClick={ () => {
											setActive( i === active ? null : i );
											setFocus( { lat: m.lat, lng: m.lng, seq: Date.now() } );
										} }
									>
										<MapPin size={ 14 } color={ m.color } aria-hidden="true" /> { m.title || t( 'Pin {n}', { n: i + 1 } ) }
									</button>
									<button
										type="button"
										className="uxs-btn uxs-btn--small uxs-btn--danger"
										aria-label={ t( 'Delete pin' ) }
										onClick={ () => {
											patch( { markers: cfg.markers.filter( ( _, n ) => n !== i ) } );
											setActive( null );
										} }
									>
										<Trash2 size={ 14 } aria-hidden="true" />
									</button>
								</div>
								{ i === active ? (
									<div className="uxs-maps-fields">
										<label>
											{ t( 'Title' ) }
											<input type="text" className="uxs-input" maxLength={ 200 } value={ m.title } onChange={ ( e ) => setMarker( i, { title: e.target.value } ) } />
										</label>
										<label>
											{ t( 'Popup text' ) }
											<textarea className="uxs-input" rows={ 4 } maxLength={ 2000 } value={ m.text } onChange={ ( e ) => setMarker( i, { text: e.target.value } ) } />
										</label>
										<label>
											{ t( 'Link (optional)' ) }
											<input type="url" className="uxs-input" maxLength={ 500 } placeholder="https://" value={ m.url } onChange={ ( e ) => setMarker( i, { url: e.target.value } ) } />
										</label>
										<label>
											{ t( 'Colour' ) }
											<input type="color" value={ m.color || DEFAULT_COLOR } onChange={ ( e ) => setMarker( i, { color: e.target.value } ) } />
										</label>
										<label>
											{ t( 'Latitude' ) }
											<input type="number" className="uxs-input" step="any" value={ m.lat } onChange={ ( e ) => setMarker( i, { lat: Number( e.target.value ) } ) } />
										</label>
										<label>
											{ t( 'Longitude' ) }
											<input type="number" className="uxs-input" step="any" value={ m.lng } onChange={ ( e ) => setMarker( i, { lng: Number( e.target.value ) } ) } />
										</label>
									</div>
								) : null }
							</li>
						) ) }
					</ul>

					<h3>{ t( 'Map' ) }</h3>
					<div className="uxs-maps-fields">
						<label>
							{ t( 'Provider' ) }
							<select className="uxs-input" value={ cfg.provider } onChange={ ( e ) => patch( { provider: e.target.value as MapConfig[ 'provider' ], style: '' } ) }>
								<option value="default">{ t( 'Default ({name})', { name: PROVIDER_NAMES[ ec.default_provider ] } ) }</option>
								{ PROVIDERS.map( ( p ) => (
									<option key={ p } value={ p }>
										{ PROVIDER_NAMES[ p ] }
										{ ec.available[ p ] ? '' : ` - ${ t( 'no key' ) }` }
									</option>
								) ) }
							</select>
						</label>
						{ cfg.provider === 'mapbox' ? (
							<label>
								{ t( 'Mapbox style' ) }
								<input type="text" className="uxs-input" list="uxs-maps-mapbox" value={ cfg.style } placeholder={ ec.styles.mapbox[ 0 ] } onChange={ ( e ) => patch( { style: e.target.value } ) } />
								<datalist id="uxs-maps-mapbox">
									{ ec.styles.mapbox.map( ( s ) => (
										<option key={ s } value={ s } />
									) ) }
								</datalist>
							</label>
						) : null }
						{ cfg.provider !== 'default' && cfg.provider !== 'mapbox' && ec.styles[ cfg.provider ].length > 1 ? (
							<label>
								{ t( 'Map style' ) }
								<select className="uxs-input" value={ cfg.style || ec.styles[ cfg.provider ][ 0 ] } onChange={ ( e ) => patch( { style: e.target.value } ) }>
									{ ec.styles[ cfg.provider ].map( ( s ) => (
										<option key={ s } value={ s }>
											{ s }
										</option>
									) ) }
								</select>
							</label>
						) : null }
						<label>
							{ t( 'Height (px)' ) }
							<input type="number" className="uxs-input" min={ 150 } max={ 2000 } value={ cfg.height } onChange={ ( e ) => patch( { height: Number( e.target.value ) } ) } />
						</label>
						<label className="uxs-maps-check">
							<input type="checkbox" checked={ cfg.fit_markers } onChange={ ( e ) => patch( { fit_markers: e.target.checked } ) } />
							{ t( 'Fit the view to all pins' ) }
						</label>
						{ cfg.fit_markers ? (
							<label>
								{ t( 'Zoom for a single pin' ) }
								<input type="number" className="uxs-input" min={ 1 } max={ 20 } value={ cfg.zoom } onChange={ ( e ) => patch( { zoom: Number( e.target.value ) } ) } />
							</label>
						) : (
							<div>
								<button
									type="button"
									className="uxs-btn uxs-btn--small"
									onClick={ () => {
										patch( { center: place( view.current.lat, view.current.lng ), zoom: view.current.zoom } );
										pushToast( 'success', t( 'The current view will be used.' ) );
									} }
								>
									<Crosshair size={ 14 } aria-hidden="true" /> { t( 'Use the current view of the preview' ) }
								</button>
								<p className="uxs-form__help">{ t( 'Centre {lat}, {lng}, zoom {zoom}', { lat: cfg.center.lat.toFixed( 5 ), lng: cfg.center.lng.toFixed( 5 ), zoom: cfg.zoom } ) }</p>
							</div>
						) }
						<label className="uxs-maps-check">
							<input type="checkbox" checked={ cfg.scroll_zoom } onChange={ ( e ) => patch( { scroll_zoom: e.target.checked } ) } />
							{ t( 'Zoom with the mouse wheel' ) }
						</label>
						<label className="uxs-maps-check">
							<input type="checkbox" checked={ cfg.route_link } onChange={ ( e ) => patch( { route_link: e.target.checked } ) } />
							{ t( 'Show "Get directions" in the popup' ) }
						</label>
						<label className="uxs-maps-check">
							<input type="checkbox" checked={ cfg.click_to_load } onChange={ ( e ) => patch( { click_to_load: e.target.checked } ) } />
							{ t( 'Load the map only after a click (no request to the provider before)' ) }
						</label>
					</div>
				</div>
			</div>
		</>
	);
}

function MapsTab(): JSX.Element {
	const [ editing, setEditing ] = useState< Draft | null >( null );
	const ec = useQuery( { queryKey: [ 'maps', 'config' ], queryFn: () => api.get< EditorConfig >( 'maps/config' ), staleTime: 0 } );
	const list = useQuery( { queryKey: [ 'maps', 'list' ], queryFn: () => api.get< { maps: MapItem[] } >( 'maps/list' ), staleTime: 0 } );
	const remove = useMutation( {
		mutationFn: ( id: number ) => api.post( `maps/map/${ id }/delete` ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'maps', 'list' ] } );
			pushToast( 'success', t( 'Map deleted.' ) );
		},
		onError: errorToast,
	} );
	const fromLocations = useMutation( {
		mutationFn: () => api.get< { markers: Array< Pick< Marker, 'lat' | 'lng' | 'title' | 'text' > >; truncated: boolean } >( 'maps/location-markers' ),
		onSuccess: ( { markers, truncated } ) => {
			if ( truncated && ec.data ) {
				pushToast( 'error', t( 'There are more locations than a map can hold. Only the first {n} were added.', { n: ec.data.max_markers } ) );
			}
			if ( ec.data ) {
				setEditing( { id: 0, title: t( 'Our branches' ), modified: '', config: { ...ec.data.defaults, markers: markers.map( ( m ) => ( { ...m, color: DEFAULT_COLOR, url: '' } ) ) } } );
			}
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

	const open = ( m: MapItem ): void => setEditing( { id: m.id, title: m.title, modified: m.modified, config: m.config } );
	const columns: Column< MapItem >[] = [
		{ key: 'title', header: t( 'Name' ), sortable: true, render: ( r ) => <strong>{ r.title }</strong> },
		{ key: 'shortcode', header: t( 'Shortcode' ), render: ( r ) => <code>{ r.shortcode }</code> },
		{ key: 'pins', header: t( 'Pins' ), render: ( r ) => r.config.markers.length },
		{ key: 'provider', header: t( 'Provider' ), render: ( r ) => ( r.config.provider === 'default' ? t( 'Default' ) : PROVIDER_NAMES[ r.config.provider ] ) },
		{
			key: 'actions',
			header: t( 'Actions' ),
			render: ( r ) => (
				<span className="uxs-actions">
					<button type="button" className="uxs-btn uxs-btn--small" onClick={ () => open( r ) }>
						<Pencil size={ 14 } aria-hidden="true" /> { t( 'Edit' ) }
					</button>
					<button type="button" className="uxs-btn uxs-btn--small" aria-label={ t( 'Copy shortcode' ) } onClick={ () => copy( r.shortcode ) }>
						<Copy size={ 14 } aria-hidden="true" />
					</button>
					<button
						type="button"
						className="uxs-btn uxs-btn--small uxs-btn--danger"
						aria-label={ t( 'Delete' ) }
						onClick={ () =>
							void confirm( { message: t( 'Delete the map "{title}"? Pages that use it will show nothing.', { title: r.title } ), confirmLabel: t( 'Delete' ), danger: true } ).then( ( ok ) => ok && remove.mutate( r.id ) )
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
				<button type="button" className="uxs-btn uxs-btn--primary" onClick={ () => setEditing( { id: 0, title: '', modified: '', config: ec.data.defaults } ) }>
					<Plus size={ 14 } aria-hidden="true" /> { t( 'New map' ) }
				</button>
				{ ec.data.opening_hours ? (
					<button type="button" className="uxs-btn" disabled={ fromLocations.isPending } onClick={ () => fromLocations.mutate() }>
						<MapPin size={ 14 } aria-hidden="true" /> { t( 'New map from Opening Hours locations' ) }
					</button>
				) : null }
			</div>
			<DataTable columns={ columns } rows={ list.data.maps } rowKey={ ( r ) => r.id } empty={ t( 'No maps yet. Create one and paste its shortcode into an article.' ) } pageSize={ 20 } />
		</>
	);
}

export default function Page( { module }: { module: ModuleInfo } ): JSX.Element {
	const [ tab, setTab ] = useState( 'maps' );
	const open = ( id: string ): void => {
		setTab( id );
		if ( id === 'maps' ) {
			void queryClient.invalidateQueries( { queryKey: [ 'maps', 'config' ] } ); // keys may have changed
		}
	};
	return (
		<>
			<Tabs
				label={ module.name }
				active={ tab }
				onChange={ open }
				items={ [
					{ id: 'maps', label: t( 'Maps' ) },
					{ id: 'settings', label: t( 'Settings' ) },
				] }
			/>
			{ /* Stays mounted: switching tabs must not throw away an unsaved map. */ }
			<div hidden={ tab !== 'maps' }>
				<TabPanel id="maps">
					<MapsTab />
				</TabPanel>
			</div>
			{ tab === 'maps' ? null : (
				<TabPanel id="settings">
					<SettingsPanel moduleId={ module.id } />
				</TabPanel>
			) }
		</>
	);
}
