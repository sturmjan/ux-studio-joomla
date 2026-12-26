import type { NetworkId } from './types';

export interface TextSpec {
	size: number;
	width: number;
	lines: number;
	bold?: boolean;
	/** Cap over all lines together. */
	total?: number;
}

export interface NetworkSpec {
	title: TextSpec;
	description?: TextSpec;
	image?: { ratio: number; ratioLabel: string; minWidth: number; minHeight: number; maxBytes: number };
}

const MB = 1024 * 1024;
const wide = { ratio: 1.91, ratioLabel: '1.91:1', minWidth: 1200, minHeight: 630, maxBytes: 8 * MB };
const square = { ratio: 1, ratioLabel: '1:1', minWidth: 300, minHeight: 300, maxBytes: 5 * MB };

/** Approximations of what the services show; they change their layouts without notice. */
export const SPECS: Record<NetworkId, NetworkSpec> = {
	'google-desktop': { title: { size: 20, width: 580, lines: 1 }, description: { size: 14, width: 600, lines: 2, total: 920 } },
	'google-mobile': { title: { size: 18, width: 340, lines: 2 }, description: { size: 14, width: 340, lines: 3, total: 700 } },
	seznam: { title: { size: 18, width: 560, lines: 1 }, description: { size: 13, width: 560, lines: 2 } },
	bing: { title: { size: 20, width: 580, lines: 1 }, description: { size: 14, width: 580, lines: 2 } },
	facebook: { title: { size: 16, width: 476, lines: 2, bold: true }, description: { size: 14, width: 476, lines: 1 }, image: wide },
	messenger: { title: { size: 15, width: 276, lines: 2, bold: true }, description: { size: 13, width: 276, lines: 1 }, image: wide },
	linkedin: { title: { size: 14, width: 500, lines: 2, bold: true }, image: { ...wide, minHeight: 627, maxBytes: 5 * MB } },
	'x-small': { title: { size: 15, width: 340, lines: 1 }, description: { size: 15, width: 340, lines: 2 }, image: square },
	'x-large': { title: { size: 13, width: 450, lines: 1 }, image: { ratio: 2, ratioLabel: '2:1', minWidth: 800, minHeight: 400, maxBytes: 5 * MB } },
	whatsapp: { title: { size: 14, width: 240, lines: 2, bold: true }, description: { size: 13, width: 240, lines: 2 }, image: square },
	slack: { title: { size: 15, width: 420, lines: 2, bold: true }, description: { size: 15, width: 420, lines: 3 }, image: wide },
	discord: { title: { size: 16, width: 400, lines: 2, bold: true }, description: { size: 14, width: 400, lines: 4 }, image: wide },
};
