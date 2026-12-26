import type { NetworkSpec } from './specs';
import type { LabelKey } from './labels';
import type { PreviewImage } from './types';

export interface Crop {
	x: number;
	y: number;
	width: number;
	height: number;
}

const unit = ( n: number | undefined ): number => ( typeof n === 'number' && Number.isFinite( n ) ? Math.min( 1, Math.max( 0, n ) ) : 0.5 );

/** Largest rectangle of the ratio, centred on the focal point as far as the image allows. */
export function computeCrop( width: number, height: number, ratio: number, focal?: [ number, number ] ): Crop {
	if ( ! ( width > 0 && height > 0 && ratio > 0 ) ) {
		return { x: 0, y: 0, width: 0, height: 0 };
	}
	const w = Math.min( width, height * ratio );
	const h = w / ratio;
	const place = ( center: number, size: number, full: number ): number => Math.min( full - size, Math.max( 0, center * full - size / 2 ) );
	return { x: place( unit( focal?.[ 0 ] ), w, width ), y: place( unit( focal?.[ 1 ] ), h, height ), width: w, height: h };
}

export function focalPosition( focal?: [ number, number ] ): string {
	return unit( focal?.[ 0 ] ) * 100 + '% ' + unit( focal?.[ 1 ] ) * 100 + '%';
}

export interface ImageWarning {
	code: 'missing' | 'small' | 'ratio' | 'heavy' | 'too_large' | 'unknown_size';
	label: LabelKey;
	params: Record<string, string | number>;
}

export function imageWarnings( image: PreviewImage | undefined, spec: NetworkSpec ): ImageWarning[] {
	const target = spec.image;
	if ( ! target ) {
		return [];
	}
	const warn = ( code: ImageWarning['code'], params: ImageWarning['params'] = {} ): ImageWarning =>
		( { code, label: `warn_${ code }`, params } );
	if ( ! image?.url ) {
		return [ warn( 'missing' ) ];
	}
	const out: ImageWarning[] = [];
	const { width, height, bytes } = image;
	if ( width && height ) {
		if ( width < target.minWidth || height < target.minHeight ) {
			out.push( warn( 'small', { width, height, minWidth: target.minWidth, minHeight: target.minHeight } ) );
		}
		if ( Math.abs( width / height - target.ratio ) / target.ratio > 0.05 ) {
			out.push( warn( 'ratio', { ratio: target.ratioLabel } ) );
		}
	} else {
		out.push( warn( 'unknown_size' ) );
	}
	if ( bytes && bytes > target.maxBytes ) {
		out.push( warn( 'too_large', { size: Math.round( bytes / 1024 ) } ) );
	} else if ( bytes && bytes > 300 * 1024 ) {
		out.push( warn( 'heavy', { size: Math.round( bytes / 1024 ) } ) );
	}
	return out;
}
