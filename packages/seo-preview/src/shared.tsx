import type { ReactNode } from 'react';
import { computeCrop, focalPosition, imageWarnings } from './image';
import { format, withDefaults, type Labels } from './labels';
import { defaultMeasure, wrapLines, type Measure } from './measure';
import { highlight } from './highlight';
import { SPECS, type TextSpec } from './specs';
import { safeImageUrl } from './url';
import type { NetworkId, PreviewImage, PreviewProps, Theme } from './types';

export function usePreview( props: PreviewProps ): { labels: Labels; measure: Measure; theme: Theme } {
	return { labels: withDefaults( props.labels ), measure: props.measure ?? defaultMeasure(), theme: props.theme ?? 'light' };
}

export function Frame( { id, name, labels, theme, children }: {
	id: NetworkId; name: string; labels: Labels; theme: Theme; children: ReactNode;
} ) {
	return (
		<figure className={ `uxsp-preview uxsp-${ theme } uxsp-net-${ id }` } aria-label={ format( labels.preview_of, { network: name } ) }>
			<figcaption className="uxsp-caption">{ name }</figcaption>
			<div className="uxsp-canvas">{ children }</div>
		</figure>
	);
}

/** Text broken and truncated by pixel width, one element per line. */
export function Lines( { text, spec, measure, className, empty, keywords }: {
	text: string; spec: TextSpec; measure: Measure; className: string; empty: string; keywords?: string[];
} ) {
	const font = { size: spec.size, bold: spec.bold };
	const value = text.trim();
	let lines = value ? wrapLines( value, spec.width, spec.lines, font, measure ) : [ empty ];
	if ( value && spec.total && measure( value, font ) > spec.total ) {
		// Cap on the whole text first, then wrap what is left.
		const words = wrapLines( value, spec.total, 1, font, measure )[ 0 ] ?? '';
		lines = wrapLines( words, spec.width, spec.lines, font, measure );
	}
	return (
		<div className={ className + ( value ? '' : ' uxsp-empty' ) } style={ { fontSize: spec.size, maxWidth: spec.width } }>
			{ lines.map( ( line, i ) => (
				<span key={ i } className="uxsp-line">
					{ highlight( line, keywords ).map( ( part, j ) => ( part.bold ? <b key={ j }>{ part.text }</b> : part.text ) ) }
					{ i < lines.length - 1 ? ' ' : '' }
				</span>
			) ) }
		</div>
	);
}

/** Image cropped to the ratio around the focal point, or a drawn placeholder. */
export function CroppedImage( { image, ratio, labels, className = '' }: {
	image?: PreviewImage; ratio: number; labels: Labels; className?: string;
} ) {
	const url = safeImageUrl( image?.url );
	const box = { aspectRatio: String( ratio ) };
	if ( ! image || ! url ) {
		return (
			<div className={ `uxsp-image uxsp-placeholder ${ className }` } style={ box } role="img" aria-label={ labels.no_image }>
				<span className="uxsp-shape" aria-hidden="true" />
			</div>
		);
	}
	const { width = 0, height = 0 } = image;
	const crop = computeCrop( width, height, ratio, image.focal );
	const style = crop.width
		? {
			position: 'absolute' as const,
			width: ( width / crop.width ) * 100 + '%',
			height: ( height / crop.height ) * 100 + '%',
			left: ( -crop.x / crop.width ) * 100 + '%',
			top: ( -crop.y / crop.height ) * 100 + '%',
		}
		: { width: '100%', height: '100%', objectFit: 'cover' as const, objectPosition: focalPosition( image.focal ) };
	return (
		<div className={ `uxsp-image ${ className }` } style={ box }>
			<img src={ url } alt={ image.alt || labels.image } style={ style } />
		</div>
	);
}

export function ImageWarnings( { image, network, labels }: { image?: PreviewImage; network: NetworkId; labels?: Partial<Labels> } ) {
	const text = withDefaults( labels );
	const list = imageWarnings( image, SPECS[ network ] );
	return (
		<div role="status" className="uxsp-warnings-region">
			{ list.length > 0 && (
				<ul className="uxsp-warnings" aria-label={ text.warnings }>
					{ list.map( ( w ) => (
						<li key={ w.code }><strong>{ text.warning }</strong> { format( text[ w.label ], w.params ) }</li>
					) ) }
				</ul>
			) }
		</div>
	);
}
