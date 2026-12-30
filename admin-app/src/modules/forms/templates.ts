/**
 * Starting points of a new form. They only prefill the unsaved editor; saving goes through the same server
 * validation as any other form.
 */
import { createT } from '../../app/i18n';
import type { FieldType, FormField, FormSettings } from './types';

const { t } = createT( 'forms' );

export interface FormTemplate {
	id: string;
	title: string;
	description: string;
	fields: FormField[];
	settings: Partial< FormSettings >;
}

export function baseField( type: FieldType, key: string, label: string, extra: Partial< FormField > = {} ): FormField {
	return { key, type, label, placeholder: '', help: '', required: false, default_value: '', width: 100, css_class: '', conditions: [], logic: 'all', ...extra };
}

const choices = ( ...labels: string[] ): FormField[ 'options' ] => labels.map( ( label ) => ( { label, value: label } ) );

/** Built on demand so that the texts follow the loaded language. */
export function templates(): FormTemplate[] {
	const name = (): FormField => baseField( 'text', 'name', t( 'Name' ), { required: true, width: 50 } );
	const email = (): FormField => baseField( 'email', 'email', t( 'E-mail' ), { required: true, width: 50 } );
	const phone = (): FormField => baseField( 'tel', 'phone', t( 'Phone' ), { width: 50 } );
	const message = ( label: string, required = true ): FormField => baseField( 'textarea', 'message', label, { required, rows: 5 } );
	const consent = (): FormField => baseField( 'acceptance', 'consent', t( 'I agree to the processing of my personal data' ), { required: true, terms_url: '' } );
	const confirm: Partial< FormSettings > = { confirm_enabled: true, confirm_field: 'email', reply_to_field: 'email' };

	return [
		{ id: 'contact', title: t( 'Contact form' ), description: t( 'Name, e-mail and a message.' ), fields: [ name(), email(), message( t( 'Message' ) ), consent() ], settings: confirm },
		{
			id: 'inquiry',
			title: t( 'Inquiry' ),
			description: t( 'What the visitor is interested in, with a phone number.' ),
			fields: [
				name(),
				email(),
				phone(),
				baseField( 'select', 'topic', t( 'Topic' ), { width: 50, options: choices( t( 'Price quote' ), t( 'Cooperation' ), t( 'Other' ) ) } ),
				message( t( 'Message' ) ),
				consent(),
			],
			settings: confirm,
		},
		{
			id: 'booking',
			title: t( 'Booking' ),
			description: t( 'Date, number of people and contact details.' ),
			fields: [
				name(),
				email(),
				phone(),
				baseField( 'date', 'date', t( 'Date' ), { required: true, width: 50 } ),
				baseField( 'number', 'people', t( 'Number of people' ), { required: true, min: 1, max: 100, default_value: '2' } ),
				message( t( 'Note' ), false ),
				consent(),
			],
			settings: confirm,
		},
		{
			id: 'event',
			title: t( 'Event registration' ),
			description: t( 'Sign-up with a limit of places (set it on the Closing tab).' ),
			fields: [ name(), email(), phone(), baseField( 'number', 'people', t( 'Number of people' ), { required: true, min: 1, max: 10, default_value: '1', width: 50 } ), consent() ],
			settings: confirm,
		},
		{
			id: 'feedback',
			title: t( 'Feedback' ),
			description: t( 'Star rating, recommendation score and a comment.' ),
			fields: [
				baseField( 'rating', 'rating', t( 'How satisfied are you?' ), { required: true, max: 5 } ),
				baseField( 'nps', 'nps', t( 'How likely are you to recommend us?' ), { max: 10, min_label: t( 'Not at all likely' ), max_label: t( 'Extremely likely' ) } ),
				message( t( 'What can we improve?' ), false ),
			],
			settings: {},
		},
	];
}
