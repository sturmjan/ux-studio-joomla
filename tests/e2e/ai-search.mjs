// Browser E2E for the AI Search module and mod_uxstudio_search:
//   node tests/e2e/ai-search.mjs [j5|j6|all] [--headed]
// Creates visible and hidden articles (ai-search-fixture.php), checks the public endpoint, the tags, the Joomla module,
// Smart Search replacement, caching and languages, then deletes its data and restores module state, settings and plugins.
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs';
import { launch, context, sitesFromArgv, shot, checker } from './lib.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const MYSQL = 'D:/xampp/mysql/bin/mysql.exe';
const PHP = 'D:/xampp/php/php.exe';
const sql = (site, q) => execFileSync(MYSQL, ['-uroot', '--default-character-set=utf8mb4', '-N', '-B', site.db, '-e', q], { encoding: 'utf8' }).trim();
const fixture = (site, action) => execFileSync(PHP, [`${ROOT}/tests/e2e/ai-search-fixture.php`, `D:/xampp/htdocs/${site.db}`, action], { encoding: 'utf8' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function api(site, method, route, body) {
	const args = [`${ROOT}/bin/jadmin.mjs`, site.key, method, route];
	if (body !== undefined) args.push(JSON.stringify(body));
	const out = execFileSync(process.execPath, args, { encoding: 'utf8', cwd: ROOT });
	return JSON.parse(out.slice(out.indexOf('{')));
}

// Rate limit buckets, the short cache of found ids and the time budget.
const resetLimit = (site) => sql(site, "DELETE FROM jos_uxstudio_ratelimit; DELETE FROM jos_uxstudio_store WHERE module='ai-search'");
const endpoint = (site, route, params) => `${site.url}/index.php?option=com_uxstudio&task=public.dispatch&format=json&route=ai-search/${route}&${new URLSearchParams(params)}`;
async function call(site, route, params) {
	const res = await fetch(endpoint(site, route, params));
	const text = await res.text();
	let json = null;
	try {
		json = JSON.parse(text);
	} catch {}
	return { status: res.status, json, text, html: json?.data?.html ?? '', retry: res.headers.get('retry-after') };
}
const titles = (html) => [...html.matchAll(/uxs-(?:suggest|item)__title">(.*?)<\/(?:span><span class="uxs-suggest__meta|a><\/h3)/g)].map((m) => m[1].replace(/<a [^>]*>|<\/?mark>/g, ''));

async function endpoints(site, c) {
	resetLimit(site);
	const found = await call(site, 'search', { q: 'fialkomat' });
	const names = titles(found.html);
	c.ok(found.status === 200 && ['Fialkomat overview uxsais', 'Pumps', 'Fialkomat cesky'].every((t) => names.includes(t)) && names.length === 4, `only the visible articles are found (${names.join(' | ')})`);
	c.ok(!/<img src=x|<script>alert/.test(found.html) && found.html.includes('&lt;img src=x'), 'titles and text are escaped');
	c.ok(!/tajemstvi/.test(found.html), 'no hidden title leaks');
	c.ok(titles(found.html).indexOf('Pumps') === 3, 'title matches rank before text matches');

	const none = (await call(site, 'search', { q: 'neexistujici' })).html.replaceAll('neexistujici', 'X');
	const leaked = [];
	for (const q of [...Array.from({ length: 10 }, (_, i) => `tajemstvi${i + 1}`), 'skrytatrida', 'skrytykomentar', 'skrytaadresa', 'skrytyobsah', 'skrytapozice', 'skrytyclen']) {
		resetLimit(site);
		const r = await call(site, 'search', { q });
		if (r.html.replaceAll(q, 'X') !== none) leaked.push(q);
	}
	c.ok(leaked.length === 0, `hidden words answer exactly like unknown ones (${leaked.join(',')})`);

	resetLimit(site);
	c.ok(titles((await call(site, 'search', { q: 'bezky' })).html).includes('Půjčovna běžek'), 'search without diacritics and with another ending');
	for (const q of ['%%', '__', "' OR 'x'='x", '\\\\', '") UNION SELECT password FROM jos_users --', '+-><()~*"@']) {
		const r = await call(site, 'search', { q });
		c.ok(r.status === 200 && titles(r.html).length === 0 && !/SQL|mysqli|password\b.*\$2y/i.test(r.text), `operators are literal: ${q}`);
	}
	const long = await call(site, 'search', { q: 'fialkomat ' + 'x'.repeat(3000) });
	c.ok(long.status === 200 && long.html.length < 20000, 'an oversized query is cut');
	const arr = await fetch(endpoint(site, 'search', {}) + 'q[]=fialkomat&page[]=1&type[]=2&layout[]=x');
	c.ok(arr.status === 200 && (await arr.json()).data.html.includes('uxs-results__hint'), 'array parameters are ignored');
	const suggest = await call(site, 'suggest', { q: 'f' });
	c.ok(suggest.json.data.html === '' && suggest.json.data.count === 0, 'one letter suggests nothing');

	resetLimit(site);
	let last;
	for (let i = 0; i < 31; i++) last = await call(site, 'search', { q: 'fialkomat' });
	c.ok(last.status === 429 && Number(last.retry) > 0, 'the 31st search in a minute gets 429 with Retry-After');
	const page = await (await fetch(`${site.url}/index.php/uxsais-results?q=fialkomat`)).text();
	c.ok(page.includes('Too many searches') && !page.includes('uxs-item__title'), 'the server rendered page shares the limit');
	resetLimit(site);
}

async function front(browser, site, menu, c) {
	resetLimit(site);
	// Playwright's init script cannot run in a sandboxed frame some other module of the test site creates: not a page error.
	const { ctx, issues } = await context(browser, { ignore: [/Blocked script execution in 'about:blank'/] });
	// Popups left on the test site by other work must not cover the page.
	await ctx.addInitScript(() => document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('.uxs-popup').forEach((el) => el.remove())));
	const page = await ctx.newPage();
	await page.goto(`${site.url}/index.php/uxsais-results?q=fialkomat`);
	const results = page.locator('[data-uxs-results]');
	const header = page.locator('.uxs-search--command');
	c.ok((await results.count()) === 1 && (await results.locator('.uxs-item').count()) === 4, 'results block lists the articles');
	c.ok((await results.locator('input[name=q]').inputValue()) === 'fialkomat' && (await header.locator('input[name=q]').inputValue()) === '', 'only the results block takes ?q=');
	c.ok((await page.locator('pre', { hasText: '{uxssearch}' }).count()) === 1 && (await page.locator('a[title="{uxssearch}"]').count()) === 1, 'tags in <pre> and attributes stay as written');
	c.ok((await page.locator('meta[name=robots]').getAttribute('content')).includes('noindex'), 'result pages are noindex');
	await shot(page, `ais-${site.key}-results-cards`);

	await results.locator('[data-type]', { hasText: 'Uxsais Second' }).click();
	await page.waitForFunction(() => document.querySelectorAll('.uxs-item').length === 1);
	c.ok(page.url().includes('type='), 'category filter works and is kept in the address');
	await results.locator('input[name=q]').fill('bezky');
	await results.locator('.uxs-item__title', { hasText: 'Půjčovna' }).waitFor();
	c.ok(page.url().includes('q=bezky') && !page.url().includes('type='), 'typing updates the results and the address');

	const input = header.locator('input[name=q]');
	await input.click();
	await input.pressSequentially('fialk', { delay: 40 });
	await header.locator('.uxs-suggest__item').first().waitFor();
	c.ok((await header.locator('.uxs-suggest__item').count()) === 4, 'header field suggests');
	c.ok(page.url().includes('q=bezky'), 'typing in the header field leaves the results page alone');
	await shot(page, `ais-${site.key}-suggest`);
	await input.press('ArrowDown');
	await Promise.all([page.waitForURL(/uxsais-czech|article/), input.press('Enter')]);
	c.ok((await page.title()).includes('Fialkomat'), 'keyboard opens a suggestion ' + page.url() + ' / ' + (await page.title()));

	await page.goto(`${site.url}/`);
	await page.locator('.uxs-search--command input[name=q]').fill('pumps');
	await Promise.all([page.waitForURL(/q=pumps/), page.locator('.uxs-search--command input[name=q]').press('Enter')]);
	c.ok(page.url().includes('uxsais-results') && (await page.locator('.uxs-item').count()) === 1, 'submitting goes to the results page');
	await page.locator('body').click({ position: { x: 5, y: 5 } });
	await page.keyboard.press('Control+k');
	c.ok(await page.locator('.uxs-search--command input[name=q]').evaluate((el) => el === document.activeElement), 'Ctrl+K focuses the command field');

	await page.goto(`${site.url}/index.php/uxsais-designs?q=fialkomat`);
	c.ok((await page.locator('.uxs-search--pill input').getAttribute('placeholder')) === 'Najdi & uvidis', 'tag attributes apply');
	c.ok((await page.locator('.uxs-search--pill input').inputValue()) === '', 'a plain field ignores ?q=');
	c.ok((await page.locator('.uxs-popular .uxs-chip').count()) === 2, 'hero shows popular searches');
	await page.locator('.uxs-search--overlay [data-uxs-open]').click();
	c.ok(await page.locator('.uxs-overlay').isVisible(), 'overlay opens');
	await shot(page, `ais-${site.key}-designs`);
	await page.keyboard.press('Escape');
	c.ok(!(await page.locator('.uxs-overlay').isVisible()), 'Escape closes the overlay');

	await page.setViewportSize({ width: 390, height: 800 });
	await page.goto(`${site.url}/index.php/uxsais-results?q=fialkomat`);
	c.ok(await page.evaluate(() => [...document.querySelectorAll('.uxs-results')].every((el) => el.getBoundingClientRect().right <= window.innerWidth)), 'no overflow on a phone');
	await shot(page, `ais-${site.key}-mobile`);

	// Smart Search replacement, and "show more".
	await page.goto(`${site.url}/index.php?option=com_finder&view=search&q=fialkomat`);
	c.ok(page.url().includes('uxsais-results') && page.url().includes('q=fialkomat'), 'Smart Search is redirected to the results page');
	api(site, 'POST', 'core/settings/ai-search', { per_page: 3 });
	await page.goto(`${site.url}/index.php/uxsais-results?q=fialkomat`);
	c.ok((await page.locator('.uxs-item').count()) === 3, 'per page applies');
	await page.locator('[data-uxs-more]').click();
	await page.waitForFunction(() => document.querySelectorAll('.uxs-item').length === 4);
	c.ok((await page.locator('[data-uxs-more]').count()) === 0, 'show more loads the rest');

	// Without a chosen results page the results block still searches on its own page.
	api(site, 'POST', 'core/settings/ai-search', { results_menu_id: '', replace_finder: false });
	await page.goto(`${site.url}/index.php/uxsais-results`);
	const own = page.locator('[data-uxs-results] input[name=q]');
	await own.fill('pumps');
	await Promise.all([page.waitForEvent('load'), own.press('Enter')]);
	c.ok(page.url().includes('uxsais-results') && (await page.locator('.uxs-item').count()) === 1, 'results block submits to its own page ' + page.url() + ' items ' + (await page.locator('.uxs-item').count()));
	await ctx.close();
	return issues;
}

async function cacheAndLanguages(site, c) {
	const config = `D:/xampp/htdocs/${site.db}/configuration.php`;
	const original = fs.readFileSync(config);
	const mode = fs.statSync(config).mode;
	resetLimit(site);
	try {
		fs.chmodSync(config, 0o644);
		fs.writeFileSync(config, original.toString().replace(/\$caching = [^;]+;/, '$caching = 2;'));
		await sleep(2500);
		const get = async (q) => (await fetch(`${site.url}/index.php/uxsais-results?q=${q}`)).text();
		await get('fialkomat');
		const second = await get('bezky');
		c.ok(second.includes('Půjčovna') && !second.includes('uxsais-body'), 'Joomla caching does not serve another search');
	} finally {
		fs.writeFileSync(config, original);
		fs.chmodSync(config, mode);
		await sleep(2500);
	}

	const published = sql(site, "SELECT published FROM jos_languages WHERE lang_code='cs-CZ'");
	const filter = sql(site, "SELECT enabled FROM jos_extensions WHERE type='plugin' AND folder='system' AND element='languagefilter'");
	try {
		if (published === '') sql(site, "INSERT INTO jos_languages (asset_id, lang_code, title, title_native, sef, image, description, metadesc, sitename, published, access, ordering) VALUES (0, 'cs-CZ', 'Czech uxsais', 'Cestina', 'cs', 'cs_cz', '', '', '', 1, 1, 99)");
		else sql(site, "UPDATE jos_languages SET published=1 WHERE lang_code='cs-CZ'");
		sql(site, "UPDATE jos_extensions SET enabled=1 WHERE type='plugin' AND folder='system' AND element='languagefilter'");
		execFileSync(PHP, [`D:/xampp/htdocs/${site.db}/cli/joomla.php`, 'cache:clean'], { stdio: 'ignore' });
	} catch {}
	try {
		resetLimit(site);
		const en = await call(site, 'search', { q: 'fialkomat', uxslang: 'en-GB' });
		const cs = await call(site, 'search', { q: 'fialkomat', uxslang: 'cs-CZ' });
		c.ok(en.status === 200 && !titles(en.html).includes('Fialkomat cesky') && titles(en.html).length === 3, `multilingual: another language is left out (${en.status})`);
		c.ok(titles(cs.html).includes('Fialkomat cesky') && cs.html.includes('Počet výsledků'), 'multilingual: the requested language with its texts');
		const links = (html) => [...html.matchAll(/<a href="([^"]+)"/g)].map((x) => x[1]);
		c.ok(links(cs.html).length > 0 && links(cs.html).every((h) => h.includes('/cs/')) && links(en.html).every((h) => h.includes('/en/')), `multilingual: links in the requested language (${links(cs.html)[0]})`);
		const csSuggest = await call(site, 'suggest', { q: 'fialkomat', uxslang: 'cs-CZ' });
		c.ok(/class="uxs-suggest__all" role="option" href="[^"]*\/cs\//.test(csSuggest.html), 'multilingual: the results link too');
		const bogus = await call(site, 'search', { q: 'fialkomat', uxslang: '../../x' });
		c.ok(bogus.status === 200 && !titles(bogus.html).includes('Fialkomat cesky'), 'an unknown language falls back');
	} finally {
		sql(site, `UPDATE jos_extensions SET enabled=${Number(filter)} WHERE type='plugin' AND folder='system' AND element='languagefilter'`);
		if (published === '') sql(site, "DELETE FROM jos_languages WHERE lang_code='cs-CZ' AND title='Czech uxsais'");
		else sql(site, `UPDATE jos_languages SET published=${Number(published)} WHERE lang_code='cs-CZ'`);
	}
}

/** Findings of the review: plugins, hidden text in the order, caches, budget, robots. */
async function review(site, menu, c) {
	const pageUrl = `${site.url}/index.php/uxsais-results`;
	const get = async (query) => (await fetch(`${pageUrl}?${query}`)).text();
	const block = (html) => html.slice(html.indexOf('class="uxs-results '), html.indexOf('{uxssearch}'));

	// 1: a query or a title must not be run by content plugins.
	resetLimit(site);
	const injected = block(await get(`q=${encodeURIComponent('{loadmodule mod_login} x@example.com [y]')}`));
	c.ok(injected.length > 0 && !/mod-login|name="password"|<joomla-hidden-mail/.test(injected) && injected.includes('&#123;loadmodule mod_login&#125;') && injected.includes('x&#64;example.com'), 'content plugins leave the query alone');
	const titled = block(await get('q=plugintitul'));
	c.ok(titled.includes('&#123;loadmodule mod_login&#125;') && !/mod-login|name="password"/.test(titled), 'content plugins leave titles alone');

	// 2: q of any request switches the cache off (HEAD goes the same way as GET).
	resetLimit(site);
	c.ok((await fetch(`${pageUrl}?q=fialkomat`, { method: 'HEAD' })).status === 200, 'HEAD with q works');

	// 4: hidden text must not move an article up.
	const order = titles((await call(site, 'search', { q: 'poradnik tajneslovo' })).html);
	c.ok(order.join('|') === 'Novejsi clanek|Starsi clanek', `ties are ordered by date, not by hidden text (${order.join('|')})`);

	// 5: budget spent => a message instead of a search; cached searches still answer.
	resetLimit(site);
	await call(site, 'search', { q: 'fialkomat' });
	const minute = Math.floor(Date.now() / 60000);
	for (const m of [minute, minute + 1]) {
		sql(site, `REPLACE INTO jos_uxstudio_store (module, k, v, expires_at) VALUES ('ai-search', 'ms:${m}', '999999', UNIX_TIMESTAMP() + 120)`);
	}
	const busy = await call(site, 'search', { q: 'pumps' });
	c.ok(busy.html.includes('Too many searches'), 'over the time budget a new search is refused');
	c.ok(titles((await call(site, 'search', { q: 'fialkomat' })).html).length === 4, 'a cached search still answers');
	// A cached search must not bring back an article that was hidden meanwhile.
	sql(site, "UPDATE jos_content SET state=0 WHERE alias='uxsais-body'");
	c.ok(titles((await call(site, 'search', { q: 'fialkomat' })).html).length === 3, 'cached ids are checked for visibility again');
	sql(site, "UPDATE jos_content SET state=1 WHERE alias='uxsais-body'");
	resetLimit(site);

	// 7: the robots value of the menu item must not win.
	sql(site, `UPDATE jos_menu SET params='{"robots":"index, follow"}' WHERE id=${menu}`);
	c.ok((await get('q=fialkomat')).match(/name="robots" content="([^"]*)"/)?.[1] === 'noindex, follow', 'noindex beats the menu item');
	sql(site, `UPDATE jos_menu SET params='{}' WHERE id=${menu}`);

	// 3: Page Cache keeps other pages, never a search (nor its limit message).
	const state = sql(site, "SELECT enabled FROM jos_extensions WHERE type='plugin' AND folder='system' AND element='cache'");
	const title = sql(site, "SELECT title FROM jos_content WHERE alias='uxsais-designs'");
	try {
		sql(site, "UPDATE jos_extensions SET enabled=1 WHERE type='plugin' AND folder='system' AND element='cache'");
		execFileSync(PHP, [`D:/xampp/htdocs/${site.db}/cli/joomla.php`, 'cache:clean'], { stdio: 'ignore' });
	} catch {}
	try {
		const designs = async () => (await fetch(`${site.url}/index.php/uxsais-designs`)).text();
		await designs();
		sql(site, "UPDATE jos_content SET title='Uxsais changed' WHERE alias='uxsais-designs'");
		c.ok(!(await designs()).includes('Uxsais changed'), 'page cache is on for ordinary pages');
		sql(site, `REPLACE INTO jos_uxstudio_store (module, k, v, expires_at) VALUES ('ai-search', 'ms:${Math.floor(Date.now() / 60000)}', '999999', UNIX_TIMESTAMP() + 120), ('ai-search', 'ms:${Math.floor(Date.now() / 60000) + 1}', '999999', UNIX_TIMESTAMP() + 120)`);
		c.ok((await get('q=bezky')).includes('Too many searches'), 'the page shows the busy message');
		resetLimit(site);
		c.ok((await get('q=bezky')).includes('Půjčovna'), 'and the page cache has not kept it');
	} finally {
		sql(site, `UPDATE jos_extensions SET enabled=${Number(state)} WHERE type='plugin' AND folder='system' AND element='cache'`);
		sql(site, `UPDATE jos_content SET title='${title}' WHERE alias='uxsais-designs'`);
		fs.rmSync(`D:/xampp/htdocs/${site.db}/cache/page`, { recursive: true, force: true });
		resetLimit(site);
	}
}

const browser = await launch();
let bad = 0;
for (const site of sitesFromArgv()) {
	const c = checker(site.key);
	const state = sql(site, "SELECT enabled FROM jos_uxstudio_modules WHERE id='ai-search'");
	const settings = sql(site, "SELECT HEX(data) FROM jos_uxstudio_settings WHERE module='ai-search'");
	let issues = [];
	try {
		sql(site, "DELETE FROM jos_uxstudio_settings WHERE module='ai-search'");
		api(site, 'POST', 'core/modules/ai-search', { enabled: true });
		const { menu } = JSON.parse(fixture(site, 'setup'));
		api(site, 'POST', 'core/settings/ai-search', { results_menu_id: String(menu), replace_finder: true, popular_searches: 'fialkomat, bezky' });
		await endpoints(site, c);
		await review(site, menu, c);
		issues = await front(browser, site, menu, c);
		await cacheAndLanguages(site, c);
		api(site, 'POST', 'core/modules/ai-search', { enabled: false });
		c.ok((await call(site, 'search', { q: 'fialkomat' })).status === 404, 'switched off: the endpoint is gone');
		c.ok(!(await (await fetch(`${site.url}/`)).text()).includes('uxs-search'), 'switched off: the Joomla module renders nothing');
	} catch (e) {
		c.ok(false, e.stack);
	} finally {
		fixture(site, 'cleanup');
		sql(site, "DELETE FROM jos_uxstudio_settings WHERE module='ai-search'");
		if (settings) sql(site, `INSERT INTO jos_uxstudio_settings (module, data, updated_at) VALUES ('ai-search', UNHEX('${settings}'), UTC_TIMESTAMP())`);
		if (state === '1') api(site, 'POST', 'core/modules/ai-search', { enabled: true });
		else {
			api(site, 'POST', 'core/modules/ai-search', { enabled: false });
			if (state === '') sql(site, "DELETE FROM jos_uxstudio_modules WHERE id='ai-search'");
		}
		resetLimit(site);
	}
	bad += c.done(issues);
}
await browser.close();
process.exit(bad ? 1 : 0);
