// Browser E2E for the module `seo` against a DISPOSABLE site: it changes settings, article data and robots.txt.
// Run: SEO_E2E_URL=http://localhost/<site> SEO_E2E_DB=<db> JOOMLA_ADMIN_USER=.. JOOMLA_ADMIN_PASSWORD=.. \
//      SEO_E2E_LIMITED_USER=<user in group Manager, same password> node tests/e2e/seo.mjs [--headed]
// The site needs the module enabled, output_enabled and og_template on, sef_rewrite on and one public article with id 1.
import { execFileSync } from 'node:child_process';
import { launch, context, adminLogin, openStudio, shot, checker } from './lib.mjs';

const { SEO_E2E_URL: URL_, SEO_E2E_DB: DB, SEO_E2E_LIMITED_USER: LIMITED } = process.env;
if (!URL_ || !DB || /joomla[56]$/.test(URL_) || /^joomla[56]$/.test(DB)) {
	console.error('Set SEO_E2E_URL and SEO_E2E_DB to a disposable site (not the shared joomla5/joomla6).');
	process.exit(2);
}
const site = { key: 'seo', db: DB, url: URL_.replace(/\/$/, '') };
const sql = (q) => execFileSync('D:/xampp/mysql/bin/mysql.exe', ['-uroot', '--default-character-set=utf8mb4', '-N', '-B', DB, '-e', q], { encoding: 'utf8' }).trim();
const c = checker('seo');
const browser = await launch();
const PHP_ERROR = /(Fatal error|Warning|Notice|Deprecated)<\/b>:|Fatal error:|Uncaught /;

// ---- Public pages and files ----------------------------------------------------------------------------------------
const { ctx: anon, issues } = await context(browser);
const tools = await anon.newPage();
const get = async (path) => {
	const r = await anon.request.get(path.startsWith('http') ? path : `${site.url}/${path}`, { failOnStatusCode: false, maxRedirects: 0 });
	return { status: r.status(), type: r.headers()['content-type'] ?? '', body: await r.text() };
};
const count = (body, re) => (body.match(re) ?? []).length;
const xml = (text) => tools.evaluate((s) => {
	const doc = new DOMParser().parseFromString(s, 'application/xml');
	return { valid: !doc.querySelector('parsererror'), locs: [...doc.getElementsByTagName('loc')].map((e) => e.textContent) };
}, text);

const index = await get('sitemap_index.xml');
const parsed = await xml(index.body);
c.ok(index.status === 200 && /xml/.test(index.type) && parsed.valid && parsed.locs.length >= 3, `sitemap index is valid XML with ${parsed.locs.length} parts`);
const pages = [];
for (const loc of parsed.locs) {
	const part = await get(loc);
	const p = await xml(part.body);
	c.ok(part.status === 200 && p.valid && p.locs.length > 0, `${loc.split('/').pop()} is valid XML (${p.locs.length} addresses)`);
	if (!/menu-sitemap/.test(loc)) pages.push(...p.locs.filter((u) => !/\.(jpe?g|png|gif|webp)$/i.test(u)));
}
c.ok((await get('article-sitemap999.xml')).status === 404, 'a part without content is 404');

for (const url of [`${site.url}/`, ...pages.slice(0, 3)]) {
	const r = await get(url);
	const name = url.replace(site.url, '') || '/';
	c.ok(r.status === 200 && !PHP_ERROR.test(r.body), `${name}: 200 without PHP errors`);
	c.ok(count(r.body, /<title>/g) === 1 && count(r.body, /name="robots"/g) === 1 && count(r.body, /rel="canonical"/g) === 1, `${name}: one title, robots and canonical`);
	c.ok(count(r.body, /property="og:title"/g) === 1 && count(r.body, /name="twitter:card"/g) === 1, `${name}: Open Graph and X once`);
	const graphs = [...r.body.matchAll(/<script[^>]*application\/ld\+json[^>]*>([\s\S]*?)<\/script>/g)].map((m) => m[1]);
	let ok = true;
	for (const g of graphs) {
		try { JSON.parse(g); } catch { ok = false; }
	}
	c.ok(ok && /class="uxstudio-schema"/.test(r.body), `${name}: JSON-LD parses (${graphs.length} blocks)`);
}
const image = (await get(pages[0])).body.match(/property="og:image" content="([^"]+)"/)?.[1] ?? '';
const file = image ? await anon.request.get(image) : null;
c.ok(!!file && file.status() === 200 && file.headers()['content-type'] === 'image/jpeg' && /uxstudio-seo\/og\//.test(image), 'generated sharing image is served');

// ---- Access ----------------------------------------------------------------------------------------------------------
const API = `${site.url}/administrator/index.php?option=com_uxstudio&task=api.dispatch&format=json&route=`;
const guest = await anon.request.post(`${API}seo/items/article/1`, { data: { description: 'x' }, failOnStatusCode: false });
c.ok(!(await guest.text()).includes('"ok":true'), 'anonymous write is refused');
issues.length = 0;

async function api(page, method, route, body, token = true) {
	return page.evaluate(async ([method, route, body, token]) => {
		const o = window.Joomla.getOptions('uxstudio');
		const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
		if (token) headers['X-CSRF-Token'] = o.csrf;
		const r = await fetch(`${o.apiUrl}&route=${route}`, { method, headers, body: body ? JSON.stringify(body) : undefined });
		return { status: r.status, text: await r.text() };
	}, [method, route, body, token]);
}

const { ctx: admin, issues: adminIssues } = await context(browser, { ignore: [/HTTP (403|422) .*api\.dispatch/, /Failed to load resource.*\b(403|422)\b/] });
const page = await adminLogin(admin, site);
await openStudio(page, site, '#/module?id=seo');
c.ok((await api(page, 'POST', 'seo/items/article/1', { description: 'x' }, false)).status === 403, 'write without a token is 403');
c.ok((await api(page, 'POST', 'seo/items/article/999999', { description: 'x' })).status === 403, 'write of a missing object is 403');
const me = sql(`SELECT id FROM jos_users WHERE username='${LIMITED ?? ''}'`);
if (me) {
	sql(`UPDATE jos_content SET checked_out=${Number(me)}, checked_out_time=NOW() WHERE id=1`);
	c.ok((await api(page, 'POST', 'seo/items/article/1', { description: 'x' })).status === 403, 'write of an item somebody else edits is 403');
	sql('UPDATE jos_content SET checked_out=NULL, checked_out_time=NULL WHERE id=1');
}

// ---- Editor tab ------------------------------------------------------------------------------------------------------
for (const [type, url, cancel] of [
	['article', 'option=com_content&task=article.edit&id=1', 'option=com_content&task=article.cancel'],
	['category', 'option=com_categories&task=category.edit&id=2&extension=com_content', 'option=com_categories&task=category.cancel&extension=com_content'],
	['menu', 'option=com_menus&task=item.edit&id=101', 'option=com_menus&task=item.cancel'],
]) {
	await page.goto(`${site.url}/administrator/index.php?${url}`);
	const keywords = `horské chalupy ${type}`;
	await page.locator('#uxsseo-panel .uxse-score').waitFor({ state: 'attached' });
	await page.locator('joomla-tab button[role=tab]', { hasText: 'SEO' }).first().click();
	await page.locator('#jform_uxsseo_keywords').fill(keywords);
	await page.locator('#jform_uxsseo_og_title').fill(`Sdílený titulek ${type}`);
	await page.waitForTimeout(1500);
	await shot(page, `seo-editor-${type}`);
	c.ok(await page.locator('#uxsseo-panel .uxse-tests li').count() > 3, `${type}: the panel analyses the form`);
	// A full reload: the message area may already hold other notices.
	await Promise.all([page.waitForEvent('load'), page.locator('.button-apply').first().click()]);
	await page.locator('#jform_uxsseo_keywords').waitFor({ state: 'attached' });
	c.ok((await page.locator('#jform_uxsseo_keywords').inputValue()) === keywords, `${type}: the tab is saved and loaded back`);
	await page.goto(`${site.url}/administrator/index.php?${cancel}`);
}

// ---- Bulk editor, robots.txt ------------------------------------------------------------------------------------------
await openStudio(page, site, '#/module?id=seo');
await shot(page, 'seo-overview');
await page.getByRole('tab', { name: 'Bulk editor' }).click();
const row = page.locator('#uxs-root tbody tr', { hasText: 'UXS Forms test' });
const description = `Popis z hromadného editoru ${Date.now()}.`;
await row.getByLabel('Description').fill(description);
await row.getByRole('button', { name: 'Suggest' }).click();
await shot(page, 'seo-bulk');
await Promise.all([
	page.waitForResponse((r) => r.url().includes('seo/items/article/1')),
	row.getByRole('button', { name: 'Save' }).click(),
]);
c.ok(sql('SELECT metadesc FROM jos_content WHERE id=1') === description, 'bulk editor writes Joomla\'s own meta description');
c.ok((await get(pages[0])).body.includes(`name="description" content="${description}"`), 'the new description is on the public page');

const robots = await api(page, 'POST', 'seo/robots', { rules: `Sitemap: ${site.url}/sitemap_index.xml` });
c.ok(robots.status === 200 && /BEGIN UX1 Studio SEO/.test((await get('robots.txt')).body), 'robots.txt gets the marked block');
c.ok((await api(page, 'POST', 'seo/robots', { rules: '<?php' })).status === 422, 'an unknown robots.txt line is refused');
await page.getByRole('tab', { name: 'Settings' }).click();
await page.waitForLoadState('networkidle');
await shot(page, 'seo-settings');

if (LIMITED) {
	const { ctx: low } = await context(browser);
	process.env.JOOMLA_ADMIN_USER = LIMITED;
	const other = await adminLogin(low, site);
	await other.goto(`${site.url}/administrator/index.php?option=com_uxstudio`);
	if (await other.locator('#uxs-root').count()) {
		c.ok((await api(other, 'POST', 'seo/robots', { rules: '' })).status === 403, 'Manager cannot write robots.txt');
	} else {
		c.ok(true, 'Manager has no access to UX1 Studio at all');
	}
}

await browser.close();
process.exit(c.done([...issues, ...adminIssues]) ? 1 : 0);
