// Word lists written for this project. Forms are matched through the stemmer, so one form per word is enough.
import type { Language } from './types';

export interface WordList {
	/** Ignored inside a keyword phrase. */
	stop: string;
	positive: string;
	negative: string;
	power: string;
}

export const WORDS: Record<Language, WordList> = {
	cs: {
		stop: 'a i o u k s v z ke ve se si na do od po za pro při nad pod před bez mezi nebo či že co jak je jsou to ten ta',
		positive: 'nejlepší skvělý krásný úžasný oblíbený snadný jednoduchý pohodlný výhodný spolehlivý ověřený kvalitní příjemný rychlý bezpečný úspěšný radost výhoda doporučujeme ideální perfektní útulný klidný nádherný zábavný lepší dobrý',
		negative: 'nejhorší špatný chyba problém riziko pozor varování nebezpečný drahý pomalý složitý zklamání ztráta podvod past mýtus selhání strach škoda hrozba nikdy vyhněte horší potíže',
		power: 'nejlepší kompletní průvodce návod tipy zdarma ověřený praktický přehledný jednoduše rychle snadno nový exkluzivní tajemství zaručeně konečně podrobný srovnání přehled ušetřete objevte zjistěte vyzkoušejte akce sleva novinka originální',
	},
	sk: {
		stop: 'a i o u k s v z ku vo so sa si na do od po za pre pri nad pod pred bez medzi alebo či že čo ako je sú to ten tá',
		positive: 'najlepší skvelý krásny úžasný obľúbený ľahký jednoduchý pohodlný výhodný spoľahlivý overený kvalitný príjemný rýchly bezpečný úspešný radosť výhoda odporúčame ideálny dokonalý útulný pokojný nádherný zábavný lepší dobrý',
		negative: 'najhorší zlý chyba problém riziko pozor varovanie nebezpečný drahý pomalý zložitý sklamanie strata podvod pasca mýtus zlyhanie strach škoda hrozba nikdy vyhnite horší ťažkosti',
		power: 'najlepší kompletný sprievodca návod tipy zadarmo overený praktický prehľadný jednoducho rýchlo ľahko nový exkluzívny tajomstvo zaručene konečne podrobný porovnanie prehľad ušetrite objavte zistite vyskúšajte akcia zľava novinka originálny',
	},
	en: {
		stop: 'a an the and or of in on at to for with by from is are be your our my',
		positive: 'best great beautiful amazing favorite easy simple comfortable reliable proven quality pleasant fast safe successful joy benefit recommended ideal perfect cozy quiet stunning fun better good love',
		negative: 'worst bad mistake problem risk warning beware dangerous expensive slow complicated disappointing loss scam trap myth failure fear damage threat never avoid worse trouble',
		power: 'best complete guide ultimate free proven practical essential simple quick easy new exclusive secret guaranteed finally detailed comparison checklist save discover learn try deal discount original',
	},
};
