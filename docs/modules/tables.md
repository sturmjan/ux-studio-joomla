# Modul tables (Tabulky)

Port WP modulu `Modules/Tables`. Kód: `packages/lib_uxstudio/src/Modules/Tables/`, obrazovky `admin-app/src/modules/tables/`,
frontendový Joomla modul `packages/mod_uxstudio_table/`, assety `packages/lib_uxstudio/media/modules/tables/`.

## Co modul dělá

- Mřížkový editor: vložení bloku buněk z Excelu nebo Tabulek Google, vkládání, mazání a přesouvání řádků a sloupců, šipky
  a Enter, import CSV (čárka, středník, tabulátor) a export CSV s ochranou proti vzorcům.
- Volby: záhlaví, zápatí, pruhy, zvýraznění, chování na mobilu (posun, karty, nic), řazení, hledání, stránkování, popisek,
  CSS třída. Duplikace tabulky.
- Vložení: `{uxstable 3}` v obsahu, nebo modul „UX1 Studio - Table“.

## Data a bezpečnost

Tabulka `#__uxstudio_tables`. Limity: 500 řádků, 50 sloupců, 20 000 znaků v buňce, 4 MB na tabulku. HTML buněk čistí server
(`Core\InlineHtml`: odkazy, zalomení, tučné, kurzíva, span, obrázky). Úpravy `core.manage`, mazání `core.admin`.
Souběžná úprava vrací 409, požadavek bez buněk 422. CSV se čte v UTF-8, UTF-16 i Windows-1250.

## Proti WordPress verzi chybí

Import z TablePressu, blok Gutenbergu a widget Elementoru.
