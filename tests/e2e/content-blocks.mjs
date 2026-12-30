// Browser E2E for the Maps, Tables and Icons modules (+ mod_uxstudio_map / mod_uxstudio_table):
//   node tests/e2e/content-blocks.mjs [j5|j6|all] [--headed]
// Builds a table (paste from a spreadsheet, CSV) and a map (click, drag) in the SPA, runs the icon wizard, embeds them by
// shortcode and Joomla module, checks the public page (also with the module tables missing), then deletes what it created
// and puts the modules back the way they were.
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { launch, context, sitesFromArgv, openStudio, shot, checker } from './lib.mjs';

const ROOT = path.resolve(new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'));
const env = Object.fromEntries(
	fs.readFileSync(`${ROOT}/.env.local`, 'utf8').split(/\r?\n/).map((l) => l.match(/^([A-Z0-9_]+)=(.*)$/)).filter(Boolean).map((m) => [m[1], m[2]])
);
const MYSQL = 'D:/xampp/mysql/bin/mysql.exe';
const TAG = 'CBX Blocks';
const MODULES = ['maps', 'tables', 'icon-libraries'];
const sql = (site, q) => execFileSync(MYSQL, ['-uroot', '--default-character-set=utf8mb4', '-N', '-B', site.db, '-e', q], { encoding: 'utf8' }).trim();
const docRoot = (site) => `D:/xampp/htdocs/${site.db}`;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** API call through bin/jadmin.mjs: { status, ok, data, error }. */
function api(site, method, route, body, extra = []) {
	const args = [`${ROOT}/bin/jadmin.mjs`, site.key, method, route];
	if (body !== undefined) args.push(typeof body === 'string' ? body : JSON.stringify(body));
	let out;
	try {
		out = execFileSync(process.execPath, [...args, ...extra], { encoding: 'utf8', cwd: ROOT, stdio: ['ignore', 'pipe', 'pipe'] });
	} catch (e) {
		out = String(e.stdout ?? '');
	}
	const status = Number(out.match(/^HTTP (\d+)/m)?.[1] ?? 0);
	let json = {};
	try {
		json = JSON.parse(out.slice(out.indexOf('{')));
	} catch {}
	return { status, ...json };
}

async function login(ctx, site) {
	const page = await ctx.newPage();
	await page.goto(`${site.url}/administrator/index.php`);
	await page.selectOption('#lang', 'en-GB');
	await page.fill('#mod-login-username', env.JOOMLA_ADMIN_USER);
	await page.fill('#mod-login-password', env.JOOMLA_ADMIN_PASSWORD);
	await Promise.all([page.waitForLoadState('load'), page.click('#btn-login-submit')]);
	if (await page.locator('#mod-login-username').count()) throw new Error(`admin login failed on ${site.key}`);
	return page;
}

const button = (page, name) => page.getByRole('button', { name, exact: true });
const toast = async (page, text) => page.getByText(text).first().waitFor({ timeout: 15000 }).then(() => true, () => false);

async function paste(locator, text) {
	await locator.evaluate((el, value) => {
		const data = new DataTransfer();
		data.setData('text/plain', value);
		el.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
	}, text);
}

async function tables(page, site, c) {
	await openStudio(page, site, '#/module?id=tables');
	await button(page, 'New table').click();
	await page.getByRole('textbox', { name: 'Table name' }).fill(`${TAG} table`);
	const block = 'Fruit\tPrice\tNote\nPear\t20\t<a href="javascript:alert(1)">bad</a><script>alert(2)</script>\nApple\t10\t<strong>fresh</strong>\n=1+1\t30\t<a href="https://example.com/">site</a>';
	await paste(page.getByRole('textbox', { name: 'Cell A1' }), block);
	c.ok((await page.getByRole('textbox', { name: 'Cell A3' }).inputValue()) === 'Apple', 'tables: block pasted from a spreadsheet fills the grid');
	await page.getByRole('textbox', { name: 'Cell A2' }).click();
	await button(page, 'Insert row below').click();
	await button(page, 'Delete row').click();
	await page.getByLabel('Visitors can sort by a column (needs a header row)').check();
	await page.getByLabel('Show a search box').check();
	await button(page, 'Save table').click();
	c.ok(await toast(page, 'Table saved.'), 'tables: saved through the editor');
	const id = Number(sql(site, `SELECT COALESCE(MAX(id),0) FROM jos_uxstudio_tables WHERE title='${TAG} table'`));
	const cells = id ? sql(site, `SELECT cells FROM jos_uxstudio_tables WHERE id=${id}`) : '';
	c.ok(id > 0 && !/javascript:|<script|alert\(2\)/i.test(cells) && cells.includes('<strong>fresh</strong>'), 'tables: cells are sanitized on the server');

	const [download] = await Promise.all([page.waitForEvent('download'), button(page, 'Export CSV').click()]);
	const csv = fs.readFileSync(await download.path(), 'utf8');
	c.ok(csv.includes('Apple') && csv.includes("'=1+1"), 'tables: CSV export with the formula guard');
	await shot(page, `cbx-${site.key}-table-editor`);

	await button(page, 'All tables').click();
	await page.locator('#uxs-root input[type=file]').setInputFiles({ name: `${TAG} import.csv`, mimeType: 'text/csv', buffer: Buffer.from('﻿a;b\r\n"x;y";2\r\n', 'utf8') });
	await page.getByRole('textbox', { name: 'Cell A2' }).waitFor();
	c.ok((await page.getByRole('textbox', { name: 'Cell A2' }).inputValue()) === 'x;y', 'tables: new table from a CSV file (semicolon, quotes, BOM)');
	await button(page, 'Save table').click();
	await toast(page, 'Table saved.');
	await button(page, 'All tables').click();
	const row = page.locator('#uxs-root table tbody tr', { hasText: `${TAG} import` }).first();
	await row.getByRole('button', { name: 'Duplicate' }).click();
	c.ok(await toast(page, 'Table duplicated.'), 'tables: duplicate');
	await page.locator('#uxs-root table tbody tr', { hasText: `${TAG} import` }).first().getByRole('button', { name: 'Delete' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click();
	c.ok(await toast(page, 'Table deleted.'), 'tables: delete with confirmation');

	const big = api(site, 'POST', 'tables/table', { title: `${TAG} big`, cells: Array.from({ length: 501 }, () => ['x']) });
	c.ok(big.status === 422, `tables: 501 rows are refused (${big.status})`);
	c.ok(api(site, 'POST', 'tables/table', { title: `${TAG} nocsrf`, cells: [['x']] }, ['--no-csrf']).status === 403, 'tables: POST without the CSRF token is refused');
	return id;
}

async function maps(page, site, c) {
	await openStudio(page, site, '#/module?id=maps');
	await button(page, 'New map').click();
	await page.getByRole('textbox', { name: 'Map name' }).fill(`${TAG} map`);
	const preview = page.locator('.uxs-maps-preview');
	await preview.locator('.leaflet-pane').first().waitFor({ state: 'attached' });
	await sleep(500);
	await preview.click({ position: { x: 200, y: 200 } });
	const marker = preview.locator('.leaflet-marker-icon').first();
	await marker.waitFor();
	await page.getByLabel('Title', { exact: true }).fill('Our shop <script>alert(1)</script>');
	await page.getByLabel('Popup text').fill('Open daily\n<img src=x onerror=alert(1)>');
	await page.getByLabel('Link (optional)').fill('javascript:alert(1)');
	const latitude = page.getByLabel('Latitude');
	const before = await latitude.inputValue();
	const box = await marker.boundingBox();
	await page.mouse.move(box.x + box.width / 2, box.y + 10);
	await page.mouse.down();
	await page.mouse.move(box.x + 90, box.y + 80, { steps: 8 });
	await page.mouse.up();
	await sleep(300);
	const after = await latitude.inputValue();
	c.ok(before !== after, `maps: pin moved by dragging (${before} -> ${after})`);
	await button(page, 'Save map').click();
	c.ok(await toast(page, 'Map saved.'), 'maps: saved through the editor');
	await shot(page, `cbx-${site.key}-map-editor`);
	const id = Number(sql(site, `SELECT COALESCE(MAX(id),0) FROM jos_uxstudio_maps WHERE title='${TAG} map'`));
	const config = id ? sql(site, `SELECT config FROM jos_uxstudio_maps WHERE id=${id}`) : '';
	c.ok(id > 0 && !/<script|onerror|javascript:/i.test(config), `maps: stored config is sanitized (${config.slice(0, 160)})`);

	const geo = api(site, 'GET', 'maps/geocode?q=' + encodeURIComponent('Staroměstské náměstí, Praha'));
	c.ok(geo.status === 200 && geo.data?.results?.length > 0, `maps: address search (${geo.status}, ${geo.data?.results?.length ?? 0} results)`);
	c.ok(api(site, 'POST', 'maps/map', { title: `${TAG} nocsrf`, config: {} }, ['--no-csrf']).status === 403, 'maps: POST without the CSRF token is refused');
	return id;
}

async function icons(page, site, c) {
	await openStudio(page, site, '#/module?id=icon-libraries');
	const save = button(page, 'Save the choice');
	await save.waitFor({ timeout: 60000 });
	const unanswered = page.locator('.uxs-icons-lib');
	for (let i = 0; i < (await unanswered.count()); i++) {
		const set = unanswered.nth(i);
		if (!(await set.locator('input[type=radio]:checked').count())) await set.locator('input[type=radio]').first().check();
	}
	await save.click();
	c.ok(await toast(page, 'The choice was saved.'), 'icons: wizard saved (icons only)');
	await shot(page, `cbx-${site.key}-icons-wizard`);
	await page.getByRole('tab', { name: 'My icons', exact: true }).click();
	await page.getByRole('searchbox', { name: 'Search' }).fill('house');
	const tile = page.locator('button.uxs-icons-tile', { hasText: 'Lucide' }).first();
	await tile.waitFor({ timeout: 20000 });
	await tile.click();
	c.ok(await toast(page, 'Icon added.'), 'icons: icon downloaded and added from the search');
	await page.locator('div.uxs-icons-tile svg').first().waitFor({ timeout: 10000 }).catch(() => {});
	c.ok((await page.locator('div.uxs-icons-tile svg').count()) > 0, 'icons: stored icon shown inline');
	await shot(page, `cbx-${site.key}-icons-mine`);
	c.ok(api(site, 'POST', 'icon-libraries/icon/add', { ref: 'lucide:house' }).status === 200, 'icons: adding the same icon again is harmless');
	c.ok(api(site, 'POST', 'icon-libraries/icon/add', { ref: 'lucide:../../etc' }).status >= 400, 'icons: an unknown reference is refused');
	return sql(site, "SELECT ref FROM jos_uxstudio_icons WHERE ref LIKE 'lucide:%house%' LIMIT 1");
}

async function createArticle(page, site, html) {
	for (let attempt = 0; attempt < 3; attempt++) {
		await page.goto(`${site.url}/administrator/index.php?option=com_content&task=article.add`);
		if (await page.locator('#jform_title').waitFor({ timeout: 12000 }).then(() => true, () => false)) break;
	}
	await page.fill('#jform_title', `${TAG} article`);
	await page.waitForFunction(() => window.tinymce?.get('jform_articletext')?.initialized, null, { timeout: 20000 });
	await page.evaluate((h) => window.tinymce.get('jform_articletext').setContent(h), html);
	await page.locator('#toolbar-apply button, button.button-apply').first().click();
	await page.waitForLoadState('load');
	await page.locator('#toolbar-cancel button, button.button-cancel').first().click();
	await page.waitForLoadState('load');
	const id = Number(sql(site, `SELECT COALESCE(MAX(id),0) FROM jos_content WHERE title='${TAG} article'`));
	if (id) sql(site, `UPDATE jos_content SET state=1 WHERE id=${id}`);
	return id;
}

async function createModule(page, site, type, param, value) {
	await page.goto(`${site.url}/administrator/index.php?option=com_modules&view=select&client_id=0`);
	await page.getByText(type, { exact: true }).first().click();
	await page.waitForLoadState('load');
	await page.fill('#jform_title', `${TAG} module ${param}`);
	await page.selectOption(`#jform_params_${param}`, String(value));
	await page.locator('#toolbar-apply button, button.button-apply').first().click();
	await page.waitForLoadState('load');
	const id = Number(sql(site, `SELECT COALESCE(MAX(id),0) FROM jos_modules WHERE title='${TAG} module ${param}'`));
	if (id) {
		sql(site, `UPDATE jos_modules SET position='sidebar-right', published=1 WHERE id=${id}`);
		sql(site, `INSERT IGNORE INTO jos_modules_menu (moduleid, menuid) VALUES (${id}, 0)`);
	}
	await page.locator('#toolbar-cancel button, button.button-cancel').first().click();
	await page.waitForLoadState('load');
	return id;
}

async function frontend(anon, admin, site, c, ids) {
	const html = `<p>Intro before.</p><p>{uxstable ${ids.table}}</p><p>{uxsmap ${ids.map} height=320}</p><p>Icon {uxsicon ${ids.icon} size=32 color=#ff0000 label="Home"} inline.</p><p>{uxstable 99999}{uxsmap 99999}</p><p>Outro after.</p>`;
	const article = await createArticle(admin, site, html);
	c.ok(article > 0, `front: article with the shortcodes created (${article})`);
	c.ok((await createModule(admin, site, 'UX1 Studio - Map', 'map_id', ids.map)) > 0, 'front: map module created in com_modules');
	c.ok((await createModule(admin, site, 'UX1 Studio - Table', 'table_id', ids.table)) > 0, 'front: table module created in com_modules');

	const url = `${site.url}/index.php?option=com_content&view=article&id=${article}&catid=2`;
	const page = await anon.newPage();
	// Popups of other modules on the shared test site may cover the page.
	for (const sel of ['.uxs-exit__backdrop', '.uxs-popup__backdrop']) {
		await page.addLocatorHandler(page.locator(sel), async () => {
			await page.locator('[data-uxs-close]').first().click({ force: true }).catch(() => {});
			await page.keyboard.press('Escape').catch(() => {});
		});
	}
	await page.goto(url);
	await page.waitForLoadState('networkidle').catch(() => {});
	const body = await page.content();
	c.ok(body.includes('Intro before.') && body.includes('Outro after.') && !/\{uxs(table|map|icon)/.test(body), 'front: shortcodes replaced, unknown ids print nothing');
	c.ok((await page.locator('table', { hasText: 'Fruit' }).count()) === 2, 'front: table in the article and in the module');
	await page.locator('.uxs-map').first().scrollIntoViewIfNeeded();
	await page.locator('.uxs-map .leaflet-marker-icon').first().waitFor({ timeout: 15000 }).catch(() => {});
	c.ok((await page.locator('.uxs-map.leaflet-container').count()) === 2, 'front: both maps (shortcode and module) started');
	const height = await page.locator('.uxs-map').evaluateAll((els) => els.map((e) => e.offsetHeight));
	c.ok(height.includes(320), `front: height=320 applied (${height})`);
	await page.locator('.uxs-map .leaflet-marker-icon').first().click();
	const popup = await page.locator('.leaflet-popup-content').first().innerHTML().catch(() => '');
	c.ok(popup.includes('Our shop') && !/<script|onerror|javascript:/i.test(popup), `front: safe popup (${popup.slice(0, 120)})`);
	const svg = page.locator('svg[aria-label="Home"], [aria-label="Home"] svg').first();
	c.ok((await svg.count()) > 0 && Math.round((await svg.boundingBox())?.width ?? 0) === 32, 'front: inline SVG icon with size and label');
	c.ok((await page.locator('link[data-uxs-icons], script[data-uxs-icons]').count()) === 0, 'front: no icon library is loaded with "icons only"');

	const first = page.locator('table', { hasText: 'Fruit' }).first();
	await first.locator('thead th').first().locator('button').click().catch(() => first.locator('thead th').first().click());
	const sorted = await first.locator('tbody tr td:first-child').allInnerTexts();
	c.ok(sorted.indexOf('Apple') > -1 && sorted.indexOf('Apple') < sorted.indexOf('Pear'), `front: sorting (${sorted})`);
	const search = page.locator('input[type=search][placeholder], .uxs-table input[type=search]').first();
	await search.fill('pear');
	await sleep(400);
	c.ok((await first.locator('tbody tr:visible').count()) === 1, 'front: search filters the rows');
	await search.fill('');
	await shot(page, `cbx-${site.key}-front`);
	await page.setViewportSize({ width: 390, height: 800 });
	await sleep(400);
	c.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), 'front: no sideways scroll of the page on a phone');
	await shot(page, `cbx-${site.key}-front-mobile`);

	// Whole library from this website: files are copied, verified and linked; then back to none.
	const wizard = api(site, 'POST', 'icon-libraries/wizard', { libs: { bootstrap: { source: 'local' } }, confirmed: ['bootstrap'] });
	c.ok(wizard.status === 200, `icons: whole library installed locally (${wizard.status} ${wizard.error?.message ?? ''})`);
	await page.goto(url);
	const href = await page.locator('link[data-uxs-icons]').first().getAttribute('href').catch(() => null);
	const css = href ? await page.request.get(new URL(href, url).toString()) : null;
	c.ok(Boolean(href) && href.includes('media/uxstudio-icons') && css?.status() === 200, `front: local library stylesheet linked (${href})`);
	c.ok(api(site, 'POST', 'icon-libraries/wizard', { libs: {}, confirmed: [] }).status === 200, 'icons: library switched off again');

	// A public page must survive an enabled module whose table is not there yet.
	const names = ['maps', 'tables', 'icons'].map((n) => `jos_uxstudio_${n}`);
	try {
		sql(site, `RENAME TABLE ${names.map((n) => `${n} TO ${n}_cbx`).join(', ')}`);
		const response = await page.goto(url);
		const text = await page.content();
		c.ok(response.status() === 200 && text.includes('Outro after.') && !/Fatal error|SQLSTATE|doesn't exist/i.test(text), 'front: page renders with the module tables missing');
	} finally {
		sql(site, `RENAME TABLE ${names.map((n) => `${n}_cbx TO ${n}`).join(', ')}`);
	}
	await page.close();
}

function cleanup(site, state) {
	sql(site, `DELETE FROM jos_modules_menu WHERE moduleid IN (SELECT id FROM jos_modules WHERE title LIKE '${TAG} module%')`);
	sql(site, `DELETE FROM jos_modules WHERE title LIKE '${TAG} module%'`);
	for (const id of sql(site, `SELECT id FROM jos_content WHERE title LIKE '${TAG} article%'`).split(/\r?\n/).filter(Boolean)) {
		sql(site, `DELETE FROM jos_workflow_associations WHERE item_id=${id} AND extension='com_content.article'`);
		sql(site, `DELETE FROM jos_assets WHERE name='com_content.article.${id}'`);
		sql(site, `DELETE FROM jos_content WHERE id=${id}`);
	}
	sql(site, `DELETE FROM jos_ucm_content WHERE core_title LIKE '${TAG} %'`);
	sql(site, `DELETE FROM jos_history WHERE version_note='' AND version_data LIKE '%${TAG} %'`);
	sql(site, `DELETE FROM jos_uxstudio_tables WHERE title LIKE '%${TAG}%'`);
	sql(site, `DELETE FROM jos_uxstudio_maps WHERE title LIKE '${TAG}%'`);
	if (state.freshIcons) {
		sql(site, 'DELETE FROM jos_uxstudio_icons');
		sql(site, "DELETE FROM jos_uxstudio_store WHERE module='icon-libraries'");
		fs.rmSync(`${docRoot(site)}/media/uxstudio-icons`, { recursive: true, force: true });
	}
	for (const [id, enabled] of Object.entries(state.modules)) api(site, 'POST', `core/modules/${id}`, { enabled });
}

async function runSite(browser, site) {
	const c = checker(site.key);
	const list = api(site, 'GET', 'core/modules').data ?? [];
	const state = { modules: Object.fromEntries(list.filter((m) => MODULES.includes(m.id)).map((m) => [m.id, m.enabled])) };
	for (const id of MODULES) api(site, 'POST', `core/modules/${id}`, { enabled: true });
	for (const id of MODULES) api(site, 'GET', id === 'icon-libraries' ? 'icon-libraries/state' : `${id}/list`); // runs the migrations
	// Icons and their wizard answers are only deleted when the site had none before this run.
	state.freshIcons = sql(site, 'SELECT COUNT(*) FROM jos_uxstudio_icons') === '0' && !fs.existsSync(`${docRoot(site)}/media/uxstudio-icons`);

	// Map tiles come from outside; a slow or refused tile is not a failure of this code.
	const ignore = [/tile\.openstreetmap\.org/, /cdn\.jsdelivr\.net/];
	const admin = await context(browser, { ignore, acceptDownloads: true });
	const anon = await context(browser, { ignore });
	try {
		const page = await login(admin.ctx, site);
		const ids = {};
		ids.table = await tables(page, site, c);
		ids.map = await maps(page, site, c);
		ids.icon = await icons(page, site, c);
		await frontend(anon.ctx, page, site, c, ids);
	} catch (e) {
		c.ok(false, `scenario crashed: ${String(e.stack ?? e).slice(0, 700)}`);
		for (const [i, pg] of [...admin.ctx.pages(), ...anon.ctx.pages()].entries()) await shot(pg, `cbx-${site.key}-crash-${i}`).catch(() => {});
	} finally {
		try {
			cleanup(site, state);
		} catch (e) {
			c.ok(false, `cleanup: ${e.message.slice(0, 300)}`);
		}
		await admin.ctx.close();
		await anon.ctx.close();
	}
	return c.done([...admin.issues, ...anon.issues]);
}

const browser = await launch();
let bad = 0;
for (const site of sitesFromArgv()) bad += await runSite(browser, site);
await browser.close();
process.exit(bad ? 1 : 0);
