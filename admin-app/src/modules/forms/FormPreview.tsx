/**
 * Live preview next to the fields. The document is rendered by the same PHP renderer as the public form (POST
 * forms/preview, from the unsaved form) and runs in a frame with `allow-scripts` only: no same origin, so it can not
 * reach the administration, and no form submission.
 */
import { useEffect, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api } from '../../app/api';
import { createT } from '../../app/i18n';
import type { FormField, FormSettings } from './types';

const { t } = createT( 'forms' );

export function FormPreview( { fields, settings }: { fields: FormField[]; settings: FormSettings } ): JSX.Element {
	const [ narrow, setNarrow ] = useState( false );
	const snapshot = JSON.stringify( { fields, settings } );
	const [ settled, setSettled ] = useState( snapshot );
	useEffect( () => {
		const timer = window.setTimeout( () => setSettled( snapshot ), 500 );
		return () => window.clearTimeout( timer );
	}, [ snapshot ] );

	const preview = useQuery( {
		queryKey: [ 'forms', 'preview', settled ],
		queryFn: () => api.post< { document: string } >( 'forms/preview', JSON.parse( settled ) as unknown ),
		placeholderData: keepPreviousData,
		staleTime: 0,
		gcTime: 30_000,
		enabled: fields.length > 0,
	} );
	const stale = fields.length > 0 && ( snapshot !== settled || preview.isFetching );

	return (
		<aside className="uxs-fb-preview" aria-label={ t( 'Live preview' ) }>
			<div className="uxs-fb-preview__bar">
				<strong>{ t( 'Live preview' ) }</strong>
				<span className="uxs-muted" role="status">
					{ stale ? t( 'Updating…' ) : '' }
				</span>
				<button type="button" className="uxs-btn uxs-btn--small" aria-pressed={ narrow } onClick={ () => setNarrow( ! narrow ) }>
					{ t( 'Phone width' ) }
				</button>
			</div>
			{ preview.isError ? <p role="alert">{ preview.error.message }</p> : null }
			{ fields.length === 0 ? (
				<p className="uxs-muted">{ t( 'Add a field to see the preview.' ) }</p>
			) : preview.data ? (
				// A new element per document: changing srcdoc of a live frame would add browser history entries.
				<iframe key={ preview.dataUpdatedAt } title={ t( 'Live preview' ) } sandbox="allow-scripts" srcDoc={ preview.data.document } className={ narrow ? 'is-narrow' : '' } />
			) : null }
			<p className="uxs-muted">{ t( 'Nothing is sent from the preview. The styles of your template are not applied here.' ) }</p>
		</aside>
	);
}
