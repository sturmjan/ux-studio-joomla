/** "New form": name it, start blank or from a template. Nothing is stored until the editor saves. */
import { useState } from 'react';
import { ArrowLeft, FilePlus2, LayoutTemplate } from 'lucide-react';
import { createT } from '../../app/i18n';
import { templates } from './templates';
import type { FormField, FormSettings } from './types';

const { t } = createT( 'forms' );

export interface NewForm {
	title: string;
	fields: FormField[];
	settings: Partial< FormSettings >;
}

export function NewFormWizard( { onCreate, onBack }: { onCreate: ( form: NewForm ) => void; onBack: () => void } ): JSX.Element {
	const [ title, setTitle ] = useState( '' );
	const create = ( fallback: string, fields: FormField[], settings: Partial< FormSettings > ): void => onCreate( { title: title.trim() || fallback, fields, settings } );

	return (
		<section>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<button type="button" className="uxs-btn" onClick={ onBack }>
					<ArrowLeft size={ 14 } aria-hidden="true" /> { t( 'Back to forms' ) }
				</button>
			</div>
			<div className="uxs-form uxs-form--grid" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<div className="uxs-form__row">
					<label htmlFor="uxs-new-form-title">{ t( 'Form name' ) }</label>
					<input id="uxs-new-form-title" type="text" value={ title } maxLength={ 190 } placeholder={ t( 'e.g. Contact form' ) } onChange={ ( e ) => setTitle( e.target.value ) } />
					<p className="uxs-form__help">{ t( 'Then choose how to start. Without a name the name of the template is used.' ) }</p>
				</div>
			</div>
			<div className="uxs-cards">
				<button type="button" className="uxs-card uxs-fb-start" onClick={ () => create( t( 'New form' ), [], {} ) }>
					<FilePlus2 size={ 18 } aria-hidden="true" />
					<strong>{ t( 'Blank form' ) }</strong>
					<span className="uxs-muted">{ t( 'Start from scratch and add the fields yourself.' ) }</span>
				</button>
				{ templates().map( ( tpl ) => (
					<button key={ tpl.id } type="button" className="uxs-card uxs-fb-start" onClick={ () => create( tpl.title, tpl.fields, tpl.settings ) }>
						<LayoutTemplate size={ 18 } aria-hidden="true" />
						<strong>{ tpl.title }</strong>
						<span className="uxs-muted">{ tpl.description }</span>
					</button>
				) ) }
			</div>
		</section>
	);
}
