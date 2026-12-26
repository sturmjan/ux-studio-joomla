// Approximate width of text in the Arial-like font of search results, for use without a canvas.

const GROUPS: [ string, number ][] = [
	[ "ijlíì'|", 0.23 ],
	[ ' .,:;!ftIÍ[]/\\t', 0.28 ],
	[ 'r()-"ŕř', 0.34 ],
	[ 'cksvxyzJčšžýć', 0.5 ],
	[ 'FTZŤŽ', 0.61 ],
	[ 'ABEKPSVXYÁÉŠÝ&', 0.67 ],
	[ 'CDHNRUwČĎŇŘÚŮ', 0.72 ],
	[ 'GOQÓÔ', 0.78 ],
	[ 'mM%', 0.85 ],
	[ 'W@', 0.95 ],
];

const TABLE = new Map<string, number>();
for ( const [ chars, width ] of GROUPS ) {
	for ( const c of chars ) {
		TABLE.set( c, width );
	}
}

export const TITLE_FONT_SIZE = 20;
export const DESCRIPTION_FONT_SIZE = 14;
export const TITLE_MAX_WIDTH = 580;
export const DESCRIPTION_MAX_WIDTH = 920;

export function textWidth( text: string, fontSize: number ): number {
	let total = 0;
	for ( const c of text ) {
		total += TABLE.get( c ) ?? 0.556;
	}
	return Math.round( total * fontSize );
}
