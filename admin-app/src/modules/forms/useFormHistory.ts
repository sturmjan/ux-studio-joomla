/** The edited (unsaved) form with undo/redo and its keyboard shortcuts. */
import { useCallback, useEffect, useState } from 'react';
import { changeKey, createHistory, pushState, redoState, sameValue, shortcutFor, undoState, type History } from './history';
import type { FormDef } from './types';

interface State {
	history: History< FormDef >;
	saved: FormDef;
}

export interface FormHistory {
	draft: FormDef | null;
	dirty: boolean;
	canUndo: boolean;
	canRedo: boolean;
	change: ( next: FormDef ) => void;
	undo: () => void;
	redo: () => void;
	/** After a save: `sent` went to the server, `stored` is what it kept. */
	markSaved: ( sent: FormDef, stored: FormDef ) => void;
}

/** A place where the browser has its own undo of typed text. */
function isTypingTarget( target: EventTarget | null ): boolean {
	if ( target instanceof HTMLInputElement ) {
		return ! [ 'checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file' ].includes( target.type );
	}
	return target instanceof HTMLTextAreaElement || ( target instanceof HTMLElement && target.isContentEditable );
}

/**
 * @param server  the stored form (or the blank one of a new form)
 * @param initial applied on top of `server` once, as unsaved changes (template of a new form)
 */
export function useFormHistory( server: FormDef | undefined, initial?: Partial< FormDef > ): FormHistory {
	const [ state, setState ] = useState< State | null >( null );

	useEffect( () => {
		if ( ! server ) {
			return;
		}
		setState( ( s ) => {
			// A refetch replaces a clean editor only; unsaved edits and their history stay.
			if ( s && ( ! sameValue( s.history.present, s.saved ) || sameValue( s.saved, server ) ) ) {
				return s;
			}
			return { saved: server, history: createHistory( s ? server : { ...server, ...initial } ) };
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `initial` is read only for the first state.
	}, [ server ] );

	const change = useCallback( ( next: FormDef ) => {
		const now = Date.now();
		setState( ( s ) => ( s ? { ...s, history: pushState( s.history, next, changeKey( s.history.present, next ), now ) } : s ) );
	}, [] );
	const undo = useCallback( () => setState( ( s ) => ( s ? { ...s, history: undoState( s.history ) } : s ) ), [] );
	const redo = useCallback( () => setState( ( s ) => ( s ? { ...s, history: redoState( s.history ) } : s ) ), [] );
	const markSaved = useCallback( ( sent: FormDef, stored: FormDef ) => {
		setState( ( s ) =>
			s
				? {
						saved: stored,
						// Edits made while the request was running stay on screen; they keep the id given by the server.
						history: {
							...s.history,
							present: sameValue( s.history.present, sent ) ? stored : { ...s.history.present, id: stored.id, shortcode: stored.shortcode },
							// Undo must not take a saved new form back to "not created yet".
							past: s.history.past.map( ( f ) => ( { ...f, id: stored.id, shortcode: stored.shortcode } ) ),
							future: s.history.future.map( ( f ) => ( { ...f, id: stored.id, shortcode: stored.shortcode } ) ),
							lastKey: null,
						},
				  }
				: s
		);
	}, [] );

	useEffect( () => {
		const onKey = ( event: KeyboardEvent ): void => {
			const action = shortcutFor( event );
			if ( ! action || event.defaultPrevented || isTypingTarget( event.target ) || document.querySelector( '#uxs-root [role="dialog"], #uxs-root [role="alertdialog"]' ) ) {
				return;
			}
			event.preventDefault();
			( action === 'undo' ? undo : redo )();
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ undo, redo ] );

	return {
		draft: state?.history.present ?? null,
		dirty: state !== null && ! sameValue( state.history.present, state.saved ),
		canUndo: ( state?.history.past.length ?? 0 ) > 0,
		canRedo: ( state?.history.future.length ?? 0 ) > 0,
		change,
		undo,
		redo,
		markSaved,
	};
}
