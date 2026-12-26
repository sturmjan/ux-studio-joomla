import type { Labels } from './labels';
import type { Measure } from './measure';

export type Theme = 'light' | 'dark';

export type NetworkId =
	| 'google-desktop' | 'google-mobile' | 'seznam' | 'bing' | 'facebook' | 'messenger' | 'linkedin' | 'x-small'
	| 'x-large' | 'whatsapp' | 'slack' | 'discord';

export interface PreviewImage {
	url: string;
	/** Natural size in pixels, when known. */
	width?: number;
	height?: number;
	/** File size. */
	bytes?: number;
	/** 0..1 from the left and from the top. Default centre. */
	focal?: [ number, number ];
	alt?: string;
}

export interface RichResult {
	rating?: { value: number; count?: number; best?: number };
	/** `price` is shown as given, format it for the locale first. */
	product?: { price?: string; availability?: 'in_stock' | 'out_of_stock' | 'preorder' };
	faq?: { question: string; answer?: string }[];
	recipe?: { time?: string; calories?: string };
	event?: { name: string; date?: string; place?: string }[];
}

export interface CardText {
	title?: string;
	description?: string;
	image?: PreviewImage;
}

export interface PreviewData {
	title: string;
	description: string;
	url: string;
	siteName?: string;
	faviconUrl?: string;
	/** Breadcrumb names without the site itself. Taken from the URL when missing. */
	breadcrumbs?: string[];
	/** Already formatted for the locale. */
	date?: string;
	/** Words shown in bold in search results. */
	keywords?: string[];
	image?: PreviewImage;
	rich?: RichResult;
	/** Social texts and image; missing values fall back to the fields above. */
	social?: CardText;
	/** X card; missing values fall back to `social`. */
	x?: CardText & { card?: 'summary' | 'summary_large_image' };
}

export interface PreviewProps {
	data: PreviewData;
	labels?: Partial<Labels>;
	/** Pixel width of a text. Default: canvas in the browser, a width table elsewhere. */
	measure?: Measure;
	theme?: Theme;
}
