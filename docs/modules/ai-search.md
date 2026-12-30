# Modul ai-search (AI vyhledávání)

Port WP modulu `Modules/AiSearch`. Kód: `packages/lib_uxstudio/src/Modules/AiSearch/`, frontendový Joomla modul
`packages/mod_uxstudio_search/`, assety `packages/lib_uxstudio/media/modules/ai-search/`. Obrazovka je generický formulář nastavení.

## Co znamená „AI“

Nic, co by volalo AI. WP modul také žádnou AI službu nevolá: hledá klíčová slova v indexu modulu AI asistent a na stránce
výsledků umí nabídnout jeho chat. Joomla edice AI asistenta nemá, takže tu není index ani chat. Zůstává hledání podle
klíčových slov (bez stopslov, s kmeny slov, bez diakritiky) a vlastními synonymy. Žádná odpověď od AI, žádné kredity.
Název je kvůli shodě s WP; popis modulu to říká.

## Co modul dělá

- `{uxssearch design=pill placeholder="…"}` (pole s našeptávačem), `{uxssearchresults layout=cards}` (pole a výsledky),
  modul „UX1 Studio - Vyhledávání“ (pole nebo výsledky). Vzhledy classic, minimal, pill, command, overlay, hero; rozložení list, cards, compact.
- Výsledky: filtr podle kategorie, „Zobrazit další“, živé hledání při psaní, poslední a častá hledání, Ctrl+K a „/“.
- Stránka výsledků = položka menu vybraná v nastavení (stránku si vytvořte: článek se značkou, nebo modul v režimu Výsledky).
  Bez ní pole odesílají do Inteligentního hledání (com_finder). Volitelně přesměrování Inteligentního hledání na tuto stránku.
- `?q=` čte jen blok výsledků; ostatní pole (např. v záhlaví) zůstávají prázdná. Stránka s dotazem je `noindex`.

## Co se prohledává a co ne

Jen články (`#__content`): titulek, úvodní a hlavní text. Přímé dotazy, ne index com_finder. Podmínky viditelnosti jsou v SQL a platí
pro nepřihlášeného bez ohledu na to, kdo je přihlášen: publikováno, v termínu, přístup článku i všech nadřazených kategorií,
publikované všechny nadřazené kategorie, na vícejazyčném webu jazyk `*` nebo jazyk stránky. SQL vidí uložené HTML, proto se každý
kandidát ověří proti viditelnému textu: slovo jen v komentáři, atributu, značce pluginu nebo v omezeném bloku
(`{restrict}…{/restrict}`, `[members]…[/members]` apod.) není shoda a nic neprozradí. Jiný způsob omezení obsahu modul nepozná.
Neprohledávají se vlastní pole, štítky, metadata, kategorie, kontakty ani obsah jiných komponent.

## Meze

- Nejvýš 40 výsledků (pak „40+“), dotaz 100 znaků, 6 klíčových slov, 16 kmenů.
- Posuzuje se nejvýš 200 kandidátů podle pořadí. Na velkém webu může slovo, které se často vyskytuje v HTML značkách
  (např. „class“), vytlačit starší shody v textu.
- Z úvodního textu se čte prvních 30 000 znaků, z hlavního 60 000.
- Veřejné routy `GET ai-search/suggest` (60 za minutu) a `GET ai-search/search` (30 za minutu) na návštěvníka, IPv6 po /64.
  Vykreslení stránky výsledků na serveru se počítá do limitu hledání.
- Když je v adrese `q`, vypne se pro požadavek cache Joomly (cache pohledů a modulů parametr nezná).
- Stránka výsledků je jedna pro všechny jazyky (podle vybrané položky menu).

Modul nemá vlastní tabulky ani migrace.

## Proti WordPress verzi chybí

Předání chatu AI asistenta (a jeho nastavení), produkty WooCommerce (cena, vlastnosti), blok Gutenbergu, automatické založení
stránky výsledků a výměna vyhledávacích formulářů šablony (místo toho přesměrování Inteligentního hledání).

## Testy

`php tests/e2e/ai-search-units.php`, `node tests/e2e/ai-search.mjs [j5|j6|all]` (data si založí a smaže `ai-search-fixture.php`).
