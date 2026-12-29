// English defaults. Translations: docs/i18n/cs-pkg-seo-analyzer.json.

export const defaultLabels = {
	previews: 'Link previews',
	google_desktop: 'Google, computer',
	google_mobile: 'Google, mobile',
	seznam: 'Seznam',
	bing: 'Bing',
	facebook: 'Facebook',
	messenger: 'Messenger',
	linkedin: 'LinkedIn',
	x_small: 'X, small card',
	x_large: 'X, large card',
	whatsapp: 'WhatsApp',
	slack: 'Slack',
	discord: 'Discord',
	preview_of: 'Preview: {network}',
	light: 'Light',
	dark: 'Dark',
	theme: 'Preview theme',
	no_title: 'No title',
	no_description: 'No description',
	no_image: 'No image',
	image: 'Preview image',
	rewrite_note: 'Search engines and networks may change the title and description.',
	rating: 'Rating {value} of {best}',
	reviews: 'Reviews: {count}',
	in_stock: 'In stock',
	out_of_stock: 'Out of stock',
	preorder: 'Pre-order',
	faq: 'Frequently asked questions',
	events: 'Events',
	recipe: 'Recipe',
	warnings: 'Image warnings',
	warning: 'Warning:',
	warn_missing: 'There is no image for this preview.',
	warn_small: 'The image is small: {width} × {height} px. Recommended is at least {minWidth} × {minHeight} px.',
	warn_ratio: 'The image does not have the ratio {ratio} and will be cropped.',
	warn_heavy: 'The image has {size} KB. Aim for less than 300 KB.',
	warn_too_large: 'The image has {size} KB and the network may refuse it.',
	warn_unknown_size: 'The image size is unknown, so it could not be checked.',
};

export type LabelKey = keyof typeof defaultLabels;
export type Labels = Record<LabelKey, string>;

export function format( text: string, params: Record<string, string | number> = {} ): string {
	return text.replace( /\{(\w+)\}/g, ( all: string, name: string ) => ( name in params ? String( params[ name ] ) : all ) );
}

export function withDefaults( labels?: Partial<Labels> ): Labels {
	return { ...defaultLabels, ...labels };
}
