# @ux1/seo-preview

Live previews of search results and social link cards. React 18+ is the only dependency. Nothing is sent anywhere
and no HTML from the data is inserted into the page.

```tsx
import { SeoPreviews } from '.../packages/seo-preview/src';
import '.../packages/seo-preview/src/styles.css';

<SeoPreviews data={ data } labels={ translatedLabels } theme="light" initial="google-mobile" />
```

## Data

`PreviewData`: `title`, `description`, `url` (required), `siteName`, `faviconUrl`, `breadcrumbs[]`, `date` (formatted),
`keywords[]` (bold in search results), `image { url, width, height, bytes, focal: [x, y], alt }`,
`rich { rating, product, faq, recipe, event }` (Google only), `social { title, description, image }`,
`x { title, description, image, card }`. Variables in templates must be replaced before passing the values.

## Components

All take `{ data, labels?, measure?, theme? }`:
`GooglePreview` (`device`), `SeznamPreview`, `BingPreview`, `FacebookPreview`, `MessengerPreview`, `LinkedInPreview`,
`XPreview` (`card`), `WhatsAppPreview`, `SlackPreview`, `DiscordPreview`.

- `SeoPreviews`: tabs (arrow keys, Home, End), light/dark switch (`onThemeChange`), image warnings, rewrite note.
- `ImageWarnings { image, network, labels? }`: missing, small, wrong ratio, over 300 KB, too large, unknown size.
  The size in bytes and pixels has to come from the caller.
- `CroppedImage { image, ratio, labels }`: crop around the focal point, the original is not changed.

## Helpers

`truncate`, `wrapLines`, `canvasMeasure`, `tableMeasure`, `computeCrop`, `focalPosition`, `imageWarnings`, `cardText`,
`highlight`, `safeImageUrl`, `hostname`, `crumbs`, `SPECS` (widths, lines and image rules per network),
`defaultLabels`, `format`.

`measure( text, { size, bold } ) => width` is injectable. The default uses a canvas in the browser and a width table
elsewhere.

## Look

The pictures are neutral mock-ups without logos or brand assets. Widths and layouts are approximations. Every class
starts with `uxsp-`. The tabs use the `--uxs-*` tokens when present.

Tests: `node tests/seo-preview.mjs` (Node 22.15+, needs `react`, `react-dom`, `@babel/core` and its React and
TypeScript presets). Types: `npx tsc -p packages/seo-preview`.
