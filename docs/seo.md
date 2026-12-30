# Modul `seo`

Joomla edice SEO modulu (část J1 až J4 z plánu WordPress edice). PHP je psané nativně pro Joomlu 5/6, analyzér a živé náhledy
jsou sdílené balíčky `packages/seo-analyzer` a `packages/seo-preview` převzaté z WordPress edice (`ORIGIN.md`).

## Zapnutí

1. UX1 Studio > Moduly > SEO zapnout (vznikne tabulka `#__uxstudio_seo_meta` a úloha Scheduleru).
2. SEO > Nastavení > Obecné > **SEO výstup na webu**. Dokud je vypnutý, veřejný web se nemění; záložka SEO v editoru
   a hromadný editor fungují i tak.
3. Volitelně: šablona obrázku pro sdílení (Sítě, vyžaduje GD s FreeType a písmo), IndexNow, klíče Facebooku,
   atributy externích odkazů a doplnění altů (Odkazy a obrázky), údaje o firmě (drobečky a schema).
4. SEO > robots.txt > přidat řádek se sitemapou a uložit (vyžaduje `core.admin`).

## Co dělá

- **Data:** titulek stránky, meta popis a robots jsou nativní pole Joomly. Modul ukládá jen to, pro co Joomla pole nemá
  (klíčová slova, canonical, texty a obrázky pro sítě, rozšířené robots, titulek kategorie).
- **Hlavička:** titulek a popis ze šablon s proměnnými, robots, canonical, Open Graph, X, ověřovací kódy (na titulní straně).
- **Editor článků, kategorií a položek menu:** záložka „SEO (UX1 Studio)“ s analýzou, návrhy a náhledy. Ukládá se
  s formulářem, jen když uživatel smí objekt upravit.
- **Sitemapy:** `sitemap_index.xml` a části po článcích, kategoriích a položkách menu, obrázky a hreflang podle asociací.
  Bez přepisování URL `index.php?uxs_sitemap=<soubor>`. Vynechá nepublikované, neveřejné, noindex, s cizím canonical
  a (při noindex prázdných kategorií) prázdné kategorie.
- **Autor obsahu** se ve výchozím stavu nezveřejňuje (jako WP 0.41.0): článek ve schématu uvádí organizaci nebo osobu webu, meta
  `author` se netiskne, nejsou štítky „Written by“ a markdown kopie pro AI autora neuvádějí. Zapíná se v Titulky a indexace.
  Autor ručně zapsaný v metadatech článku zůstává. Se zapnutým jádrovým `plg_system_schemaorg` tiskne schéma článku Joomla a
  autora v něm řídí ona.
- **IndexNow, robots.txt** (jen označený blok, se zálohou v `administrator/logs`).
- **Schema:** jeden graf JSON-LD. Co už tiskne Joomla (`plg_system_schemaorg`, drobečková navigace), se neopakuje.
- **Obrázky pro sdílení** 1200×630 v `images/uxstudio-seo/og/` a **obnova náhledu**: po změně se úloha Scheduleru postará
  o obrázek, smaže page cache Joomly, zavolá Facebook (jen s vlastními klíči) a IndexNow. Staré soubory se mažou po 30 dnech.
- **Hromadný editor:** titulek, popis, klíčová slova, noindex, stav obnovy. Zápis vyžaduje oprávnění upravit objekt.

## Výkon

Veřejná stránka dělá navíc dva dotazy: nastavení modulu (čte ho jádro) a jeden řádek zobrazeného objektu. Žádné JS,
žádné odchozí požadavky a žádné generování obrázků při zobrazení.

## Známá omezení

- Proměnné (`%sep%`, `%sitename%`) zapsané do nativního pole Joomly se nahradí jen při zapnutém výstupu. Po vypnutí
  modulu je Joomla zobrazí doslova. Při uložení s vypnutým výstupem na to administrace upozorní.
- Joomla v podsložce: vyhledávače čtou jen `robots.txt` v kořeni domény.
- Instagram, WhatsApp, LinkedIn, X a další sítě se k obnově náhledu vynutit nedají.
- Zrušení publikace se hlásí IndexNow jen u stránek, které už fronta dříve zpracovala.
- Chybí oproti WordPress edici: AI návrhy (edice zatím nemá AI vrstvu), statistiky, kontrola duplicit titulků
  a klíčových slov napříč webem, migrace z jiných SEO rozšíření.

## Test

`tests/e2e/seo.mjs` mění nastavení, data článku a `robots.txt`, proto běží jen proti jednorázovému webu:

```
SEO_E2E_URL=http://localhost/<web> SEO_E2E_DB=<db> JOOMLA_ADMIN_USER=.. JOOMLA_ADMIN_PASSWORD=.. \
SEO_E2E_LIMITED_USER=<uživatel skupiny Manager se stejným heslem> node tests/e2e/seo.mjs
```
