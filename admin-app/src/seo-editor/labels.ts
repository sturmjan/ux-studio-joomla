/** Czech texts of the analysis panel; keys are the English source texts. */
import analyzer from './cs-analyzer.json';
import type { Labels } from '../../../packages/seo-preview/src';

const own: Record< string, string > = {
	'SEO analysis': 'SEO analýza',
	'Score': 'Skóre',
	'Search result and social previews': 'Náhledy ve vyhledávání a na sítích',
	'Suggested titles': 'Návrhy titulků',
	'Suggested descriptions': 'Návrhy popisů',
	'Use': 'Použít',
	'Title': 'Titulek',
	'Description': 'Popis',
	'{width} of {max} px': '{width} z {max} px',
	'Nothing to suggest yet. Write some content first.': 'Zatím není co navrhnout. Nejdřív napište obsah.',
	'The panel reads what is in the form. Nothing is sent anywhere.': 'Panel čte to, co je ve formuláři. Nic se nikam neodesílá.',
};

export const czechPreviewLabels: Labels = {
	previews: 'Náhledy odkazu', google_desktop: 'Google, počítač', google_mobile: 'Google, mobil', seznam: 'Seznam', bing: 'Bing',
	facebook: 'Facebook', messenger: 'Messenger', linkedin: 'LinkedIn', x_small: 'X, malá karta', x_large: 'X, velká karta',
	whatsapp: 'WhatsApp', slack: 'Slack', discord: 'Discord', preview_of: 'Náhled: {network}', light: 'Světlý', dark: 'Tmavý',
	theme: 'Vzhled náhledu', no_title: 'Bez titulku', no_description: 'Bez popisu', no_image: 'Bez obrázku', image: 'Obrázek náhledu',
	rewrite_note: 'Vyhledávače i sítě si mohou titulek a popis upravit.', rating: 'Hodnocení {value} z {best}', reviews: 'Recenze: {count}',
	in_stock: 'Skladem', out_of_stock: 'Není skladem', preorder: 'Předobjednávka', faq: 'Časté otázky', events: 'Akce', recipe: 'Recept',
	warnings: 'Upozornění k obrázku', warning: 'Pozor:', warn_missing: 'Pro tento náhled chybí obrázek.',
	warn_small: 'Obrázek je malý: {width} × {height} px. Doporučeno alespoň {minWidth} × {minHeight} px.',
	warn_ratio: 'Obrázek nemá poměr {ratio} a ořízne se.', warn_heavy: 'Obrázek má {size} kB. Ideálně méně než 300 kB.',
	warn_too_large: 'Obrázek má {size} kB a síť ho může odmítnout.', warn_unknown_size: 'Rozměr obrázku není známý, nešel zkontrolovat.',
};

export function translator( lang: string ): ( text: string, params?: Record< string, string | number > ) => string {
	const dict: Record< string, string > = lang === 'cs' ? { ...( analyzer as Record< string, string > ), ...own } : {};
	return ( text, params = {} ) => ( dict[ text ] ?? text ).replace( /\{(\w+)\}/g, ( all, key: string ) => ( key in params ? String( params[ key ] ) : all ) );
}
