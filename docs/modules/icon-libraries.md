# Modul icon-libraries (Ikony)

Port WP modulu `Modules/IconLibraries`. Kód: `packages/lib_uxstudio/src/Modules/IconLibraries/`, obrazovky
`admin-app/src/modules/icon-libraries/`, styl `packages/lib_uxstudio/media/modules/icon-libraries/icons.css`.

## Co modul dělá

- Výchozí stav: web nenačítá žádnou knihovnu. Vybrané ikony (max 300) se stáhnou z jsDelivr, ověří kontrolním součtem,
  vyčistí (`Core\SvgSanitizer`), uloží do `#__uxstudio_icons` a vypisují se jako inline SVG.
- Vložení: `{uxsicon lucide:house size=24 color=#000000 label="Domů" class=x}` v obsahu, v šabloně
  `\Ux1\UxStudio\Modules\IconLibraries\Icons::render('lucide:house', ['size' => 24])`. Ručně napsanou zkratku modul
  doplní o ikonu při uložení obsahu (jen uživatel s právem nahrávat média).
- Průvodce: projde úvodní stránku, dvě položky menu a nejnovější článek a řekne, které knihovny už web načítá (šablona,
  rozšíření, cache). Celou knihovnu lze načíst z webu (`media/uxstudio-icons/`) nebo z CDN (se SRI); duplicitní načtení
  chce výslovné potvrzení. Týdenní úloha Scheduleru zdvojení hlídá.
- Průvodce a mazání ikon jen `core.admin`.

## Licence

Do repa se dávají jen názvy a kontrolní součty (`data/*.json`), žádné ikony. Licenci každé knihovny ukazuje obrazovka.
**Font Awesome Free je CC BY 4.0** a čištění SVG odstraní licenční komentář, uveďte proto atribuci na webu.

## Proti WordPress verzi chybí

Výběr ikony přímo v editoru článku (chtěl by plugin editors-xtd), blok a widget pro Gutenberg a Elementor.
