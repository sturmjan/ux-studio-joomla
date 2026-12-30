/**
 * Undo/redo of the form editor, free of React. The history lives in the browser only; nothing is sent to the server
 * until "Save".
 */

/** Edits of the same property closer together than this are one undo step (typing). */
export const COALESCE_MS = 1000;
export const HISTORY_LIMIT = 100;

export interface History< T > {
	past: T[];
	present: T;
	future: T[];
	/** What the last change edited (null = it never merges with the next one) and when. */
	lastKey: string | null;
	lastAt: number;
}

export function createHistory< T >( present: T ): History< T > {
	return { past: [], present, future: [], lastKey: null, lastAt: 0 };
}

export function pushState< T >( history: History< T >, next: T, key: string | null, now: number ): History< T > {
	if ( sameValue( next, history.present ) ) {
		return history;
	}
	const merge = key !== null && key === history.lastKey && now - history.lastAt < COALESCE_MS && history.past.length > 0;
	return {
		past: merge ? history.past : [ ...history.past, history.present ].slice( -HISTORY_LIMIT ),
		present: next,
		future: [],
		lastKey: key,
		lastAt: now,
	};
}

export function undoState< T >( history: History< T > ): History< T > {
	const previous = history.past[ history.past.length - 1 ];
	if ( previous === undefined ) {
		return history;
	}
	return { past: history.past.slice( 0, -1 ), present: previous, future: [ history.present, ...history.future ], lastKey: null, lastAt: 0 };
}

export function redoState< T >( history: History< T > ): History< T > {
	const [ next, ...rest ] = history.future;
	if ( next === undefined ) {
		return history;
	}
	return { past: [ ...history.past, history.present ], present: next, future: rest, lastKey: null, lastAt: 0 };
}

/**
 * The merge key of a change: the path of the only text or number that differs. Switches, added or removed items and
 * changes of several values are steps of their own (null).
 */
export function changeKey( before: unknown, after: unknown, path = '' ): string | null {
	if ( typeof after === 'string' || typeof after === 'number' ) {
		return path;
	}
	if ( typeof before !== 'object' || typeof after !== 'object' || before === null || after === null ) {
		return null;
	}
	const left = before as Record< string, unknown >;
	const right = after as Record< string, unknown >;
	const keys = Array.from( new Set( [ ...Object.keys( left ), ...Object.keys( right ) ] ) );
	const changed = keys.filter( ( k ) => ! sameValue( left[ k ], right[ k ] ) );
	const [ only ] = changed;
	if ( changed.length !== 1 || only === undefined || ( Array.isArray( after ) && ( before as unknown[] ).length !== after.length ) ) {
		return null;
	}
	return changeKey( left[ only ], right[ only ], `${ path }.${ only }` );
}

/** Equality of JSON-like values; the order of object keys and keys set to undefined do not matter. */
export function sameValue( a: unknown, b: unknown ): boolean {
	if ( a === b ) {
		return true;
	}
	if ( typeof a !== 'object' || typeof b !== 'object' || a === null || b === null || Array.isArray( a ) !== Array.isArray( b ) ) {
		return false;
	}
	const left = a as Record< string, unknown >;
	const right = b as Record< string, unknown >;
	return Array.from( new Set( [ ...Object.keys( left ), ...Object.keys( right ) ] ) ).every( ( key ) => sameValue( left[ key ], right[ key ] ) );
}

export interface ShortcutEvent {
	key: string;
	ctrlKey: boolean;
	metaKey: boolean;
	shiftKey: boolean;
	altKey: boolean;
}

/** Ctrl/Cmd+Z = undo, Ctrl/Cmd+Y and Ctrl/Cmd+Shift+Z = redo. AltGr (Ctrl+Alt) types a character, not a shortcut. */
export function shortcutFor( event: ShortcutEvent ): 'undo' | 'redo' | null {
	if ( event.altKey || ! ( event.ctrlKey || event.metaKey ) ) {
		return null;
	}
	const key = event.key.toLowerCase();
	if ( key === 'z' ) {
		return event.shiftKey ? 'redo' : 'undo';
	}
	return key === 'y' && ! event.shiftKey ? 'redo' : null;
}
