# Modul maps (Mapy)

Port WP modulu `Modules/Maps`. Kód: `packages/lib_uxstudio/src/Modules/Maps/`, obrazovky `admin-app/src/modules/maps/`,
frontendový Joomla modul `packages/mod_uxstudio_map/`, assety `packages/lib_uxstudio/media/modules/maps/`
(`maps.js`, `maps.css`, `vendor/leaflet/` = Leaflet 1.9.4, BSD-2-Clause, licence přiložena).

## Co modul dělá

- Editor map se živým Leaflet náhledem: špendlík klikem do mapy nebo z hledání adresy, **přetahování špendlíků**, u špendlíku
  název, text bubliny, odkaz, barva, souřadnice. Max 200 špendlíků.
- Poskytovatelé: OpenStreetMap, Mapy.com, Mapbox, Google Maps. Bez klíče se použije OpenStreetMap. Volby: styl, výška, zoom,
  přizpůsobení špendlíkům nebo uložený pohled, zoom kolečkem, odkaz „Trasa“, **načtení až po kliknutí**.
- Vložení: `{uxsmap 3}`, `{uxsmap id=3 height=300}` v obsahu, nebo modul „UX1 Studio - Map“.
- Z modulu Otevírací doba lze založit mapu z poboček (jen souřadnice a texty, **klíče odtud se nepoužívají**, jsou serverové).
- Hledání adres: Mapy.com, jinak Google (jen se serverovým klíčem), jinak Nominatim. Jen pro administraci, s limitem 20 dotazů za 30 s.

## Klíče

V nastavení modulu (uložené šifrovaně). Klíče Mapy.com, Mapbox a Google Maps jsou **prohlížečové**: skončí v adrese dlaždic nebo
skriptu na webu, proto je u poskytovatele omezte na doménu. Mapbox přijme jen veřejný token `pk.`. Samostatný **serverový klíč
Google** (Geocoding API, omezení na IP) se do prohlížeče nikdy neposílá. Při klíči Google modul doplní Google hosty do CSP.

## Data a práva

Tabulka `#__uxstudio_maps`. Úpravy `core.manage`, mazání `core.admin`. Úprava posílá `modified`, se kterým editor začal; při
souběžné změně server vrátí 409. Neplatný špendlík, více než 200 špendlíků nebo požadavek bez dat jsou chyba 422. Text bubliny prochází `Core\InlineHtml`.

## Proti WordPress verzi chybí

Import z Mapsteru, blok Gutenbergu, widget Elementoru a staré zkratky (všechno je vázané na WordPress).
