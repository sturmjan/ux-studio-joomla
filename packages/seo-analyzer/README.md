# @ux1/seo-analyzer

SEO content analysis and title/description suggestions without AI. Pure TypeScript: no DOM, no dependencies.
Languages: Czech, Slovak, English.

## analyze( input, options? )

```ts
import { analyze, messages } from '.../packages/seo-analyzer/src';

const result = analyze( {
	type: 'post',                       // post | page | product | term | user
	locale: 'cs_CZ',
	title, description, url, content,   // content is HTML (rendered or raw post content)
	keywords: [ 'horské chalupy' ],     // first is primary
	siteUrl: 'https://example.com',     // internal vs external links
	images: [ { src, alt } ],           // images outside of the HTML
	keywordUsedElsewhere: false,        // leave out when unknown
	hasToc: false,
	product: { hasSchema: true, reviewsEnabled: true },
} );
```

Result: `{ score, grade: 'good'|'ok'|'bad', words, groups, tests, keywords }`.

- `tests[]`: `{ id, group, status: 'good'|'ok'|'bad'|'na', points, max, message, params }`. `message` is a key of
  `messages` (English text with `{placeholders}` filled from `params`). `na` has `max` 0 and does not count.
- `groups[]`: `basic`, `additional`, `title`, `readability`, `product` with points, max, status and test ids.
- `keywords[]`: per keyword `inTitle`, `inDescription`, `inUrl`, `count`, `density`.
- `score` is `points / max` of the tests that ran; `good` from 80, `ok` from 50.

Options: `disabled: TestId[]`, `contentLength: { post: { good, ok }, ... }`.

`TESTS` (exported) says which test runs for which type and its weight.

## suggestTitles( input ), suggestDescriptions( input )

Input: `{ title, keyword?, content?, excerpt?, locale?, type?, siteName?, separator?, location?, year?, itemCount? }`.
Returns `{ text, reason, width, score }[]` sorted by score; `reason` is a key of `messages`, `width` is in pixels
(estimate, title 20 px up to 580, description 14 px up to 920).

Nothing is invented: a year, a place or a number of items appears only when passed in. Descriptions are built from
sentences of the excerpt and content, plus the keyword and a neutral "Learn more". Without content or excerpt
there are no description suggestions.

## Other exports

`parseHtml`, `decodeEntities`, `createMatcher`, `stems`, `words`, `fold`, `language`, `textWidth` and the width
constants, `gradeOf`, all types.

## Fixtures and tests

`fixtures/*.json` (`{ description, input, options?, expect: { testId: status }, minScore?, maxScore? }`) are meant to be
run by every edition. Here: `node tests/seo-analyzer.mjs` (Node 22.15+). Types: `npx tsc -p packages/seo-analyzer`.

Imports have no file extension, so use a bundler, or the resolve hook in `tests/helpers/seo-ts.mjs` for plain Node.
