# Social Feed (`instagram-feed`)

Příspěvky z Instagramu, Facebooku, YouTube, TikToku, Pinterestu a LinkedInu na webu, s editorem výpisů a živým náhledem.
Identifikátor modulu zůstává `instagram-feed` (kvůli stávajícím instalacím), název v administraci je „Social Feed“.
Příspěvky se ukládají do databáze a obrázky kopírují na server, takže stránka webu nic ze sítí nenačítá.

## Zdroje

| Síť | Připojení | Obsah |
|---|---|---|
| Instagram | přihlášení přes UX1 Network app (`instagram_broker`) | Graph API s tokenem uloženým šifrovaně na webu |
| Facebook, TikTok, LinkedIn | přihlášení přes `social_broker` | stránka / účet / firemní stránka |
| YouTube, Pinterest | jen veřejná adresa | RSS; YouTube s vlastním klíčem Data API v3 (volitelné) |

Nejvýše 12 zdrojů, 200 příspěvků na zdroj, 50 uložených výpisů. Při plném limitu jde jen obnovit dřív připojený účet.
Úprava uloženého výpisu (`POST feeds/{id}`) vyžaduje `version` z poslední načtené podoby (jinak 409); vynechaný název nebo
část nastavení zůstane, jak je.

**Starší instalace:** účet připojený dřív přes `connection_id` (CA `instagram_api`, `CaSource`) se synchronizuje dál beze změny.
Novým přihlášením se nahradí (staré připojení se v CA zruší) a příspěvky zůstanou, pokud jde o stejný účet.
Značka `{uxstudio_instagram}` a modul bez ID výpisu zobrazují dál jednoduchou mřížku / karusel Instagramu (`Renderer`).
Staré kopie obrázků v `images/uxstudio-instagram/` se dál zobrazují a modul je nikdy nemaže; nové jsou v `media/uxstudio-social/`.

## Zobrazení na webu
- `{uxstudio_social id=1}` (bez `id` nejnovější uložený výpis, bez uložených všechny zdroje), `{uxstudio_instagram id=1}` totéž.
  Na místě lze přepsat `theme`, `limit`, `cols`, `gap`, `show_caption`, `show_likes`, `show_follow`, `include_hashtags`, `exclude_hashtags`.
- Modul `UX1 Studio - Instagram`: parametr „ID uloženého výpisu“ (0 = jednoduchá mřížka podle ostatních polí).
- Vzhled `media/modules/instagram-feed/feed.{css,js}`; proměnné, vlastní CSS a skript výpisu jdou přes WebAssetManager (inline `<style>` / `<script>`),
  v HTML nejsou žádné inline styly ani `on*`. Vlastní JavaScript smí měnit jen `core.admin`.

## Přihlášení (bezpečnost)
1. `POST connect` / `POST sources/connect` (`core.admin`): jednorázový `state` svázaný s uživatelem a relací (15 min), požadavek na broker
   podepsaný `CaClient` (HMAC s nonce).
2. Broker vrátí prohlížeč na veřejnou routu `instagram-feed/return`, která jen ověří tvar parametrů a přesměruje do administrace.
3. `POST oauth/claim` (`core.admin` + CSRF) ověří `state`, spotřebuje ho a jednorázovým ticketem vyzvedne token.

Tokeny jsou v `#__uxstudio_social_sources.tokens` šifrované a žádná odpověď administrace ani veřejná stránka je neobsahuje.
Instagram se obnovuje v posledních 14 dnech platnosti, TikTok a LinkedIn přes `social_broker` `refresh`; vše jen během synchronizace pod zámkem.

## Data a migrace
1, 2: tabulky příspěvků a stavu; 3: sloupce `source_key`, `title`, `embed_url`, `view_count`, `duration`, delší adresy, unikát `(source_key, instagram_id)`;
4: `#__uxstudio_social_sources`; 5: `#__uxstudio_social_feeds`. Před doběhnutím migrací veřejná stránka funguje (jen Instagram) a plánovač synchronizaci přeskočí.

## Plánovač
`instagram-feed.sync` (hodinová, respektuje interval). Zdroj, který selže, si nechá obsah a ostatní pokračují. Jeden společný rozpočet
stahování obrázků (40 na běh, 8 MB na soubor, 400 MB celkem); plné úložiště hlásí administrace.
Výsledek `partial` (některý zdroj selhal) respektuje interval, `incomplete` (na některé nezbyl čas) a `error` (selhalo vše)
se zkusí znovu za hodinu. Nejdřív jdou zdroje nejdéle nesynchronizované.

## Co musí umět UX1 Network app
- Větev `feature/joomla-sites` (párování typu `joomla`; `main` dnes přijímá jen `wordpress` a `generic`).
- Brokery: `instagram_broker` (v `main`), `social_broker` (jen větev `feature/social-broker`, vč. migrací a klíčů aplikací).
- Adresa webu registrovaná v CA musí mít stejné schéma, hostitele i port jako adresa návratu.

## Rozdíly proti WordPress verzi
- Chybí režim „vlastní Meta aplikace“ (přihlášení jde jen přes UX1 Network app).
- Videa Instagramu se nestahují; přehrávají se jen při vypnutém ukládání obrázků, jinak popup ukáže obrázek a odkaz.
- Obrázky nejsou v knihovně médií.

## Testy
- `php tests/e2e/social-feed-units.php` (čisté části bez Joomly a sítě).
- `node tests/e2e/social-feed.mjs [j5|j6|all]`: brokery simuluje lokální server, sítě náhrada třídy `Net` (`tests/e2e/mocks/social-net.php`,
  načtená dočasným `defines.php` testovacího webu). Potřebuje spárovaný konektor a prázdný Social Feed.

**Neověřeno:** skutečné přihlášení a skutečné odpovědi Mety, TikToku, LinkedInu, YouTube a Pinterestu (vše simulované).
