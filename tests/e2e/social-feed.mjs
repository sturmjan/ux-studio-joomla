// Browser E2E for Social Feed (module instagram-feed):
//   node tests/e2e/social-feed.mjs [j5|j6|all] [--headed]
// Nothing leaves the machine: the brokers of UX1 Network app are a local server started here, the social networks are a
// test double of Net (mocks/social-net.php, loaded by a temporary defines.php of the test site). Needs a paired CA
// connector and a Social Feed without any source or saved feed; everything is removed and restored at the end.
import { execFile, execFileSync } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { launch, context, sitesFromArgv, adminLogin, openStudio, shot, checker } from './lib.mjs';

const ROOT = path.resolve(new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'));
const MYSQL = 'D:/xampp/mysql/bin/mysql.exe';
const PHP = 'D:/xampp/php/php.exe';
const PORT = 8799;
const TAG = 'SF e2e';
const run = promisify(execFile);
const sql = (site, q) => execFileSync(MYSQL, ['-uroot', '--default-character-set=utf8mb4', '-N', '-B', site.db, '-e', q], { encoding: 'utf8' }).trim();
const lostFlag = path.join(os.tmpdir(), 'uxs-social-lost');

async function api(site, method, route, body) {
	const args = [`${ROOT}/bin/jadmin.mjs`, site.key, method, route];
	if (body !== undefined) args.push(JSON.stringify(body));
	let out;
	try {
		out = (await run(process.execPath, args, { cwd: ROOT, encoding: 'utf8' })).stdout;
	} catch (e) {
		out = String(e.stdout ?? '');
	}
	let json = {};
	try {
		json = JSON.parse(out.slice(out.indexOf('{')));
	} catch {}
	return { status: Number(out.match(/^HTTP (\d+)/m)?.[1] ?? 0), ...json };
}

const calls = [];
let deny = false;

function broker() {
	const server = http.createServer((req, res) => {
		const url = new URL(req.url, `http://127.0.0.1:${PORT}`);
		let body = '';
		req.on('data', (c) => (body += c));
		req.on('end', () => {
			const q = url.searchParams;
			let data = {};
			try {
				data = JSON.parse(body || '{}');
			} catch {}
			calls.push({ page: q.get('page'), action: q.get('action'), signed: Boolean(req.headers['x-content-sync-signature']) });
			if (url.pathname === '/auth') {
				const back = new URL(q.get('return'));
				back.searchParams.set('state', q.get('state'));
				if (deny) back.searchParams.set('error', 'access_denied');
				else back.searchParams.set('ticket', 'a1'.repeat(32));
				res.writeHead(302, { Location: back.toString() });
				return res.end();
			}
			const page = q.get('page');
			const action = q.get('action');
			const json = (d, status = 200) => {
				res.writeHead(status, { 'Content-Type': 'application/json' });
				res.end(JSON.stringify(d));
			};
			if (action === 'start' && /^(instagram|social)_broker$/.test(page)) {
				return json({ success: true, auth_url: `http://127.0.0.1:${PORT}/auth?state=${data.state}&return=${encodeURIComponent(data.return_url)}` });
			}
			// The connection of earlier versions (Graph API proxy of UX1 Network app).
			if (page === 'instagram_api') {
				if (action === 'profile') return json({ success: true, data: { profile: { username: 'mock.studio', account_type: 'BUSINESS', media_count: 2 } } });
				if (action === 'media') {
					const item = (id) => ({ id, media_type: 'IMAGE', media_url: `https://cdn.mock.test/legacy${id}.png`, permalink: 'https://www.instagram.com/p/x/', caption: 'Legacy', timestamp: '2026-12-01T10:00:00+0000' });
					return json({ success: true, data: { items: [item('201'), item('202')] } });
				}
				return json({ success: true, data: {} });
			}
			if (page === 'instagram_broker' && action === 'claim') {
				return json({ success: true, access_token: 'mock-ig-token-SECRET', expires_in: 5184000, ig_user_id: '42', username: 'mock.studio', account_type: 'BUSINESS' });
			}
			if (page === 'social_broker' && action === 'claim') {
				return json({ success: true, accounts: [{ id: '555', name: 'Mock Page', access_token: 'mock-fb-token-SECRET' }], expires_in: 0 });
			}
			return json({ success: false, error: 'mock: unknown' }, 404);
		});
	});
	return new Promise((resolve) => server.listen(PORT, '127.0.0.1', () => resolve(server)));
}

async function scenario(browser, site) {
	const c = checker(site.key);
	const docRoot = `D:/xampp/htdocs/${site.db}`;
	const defines = [`${docRoot}/defines.php`, `${docRoot}/administrator/defines.php`];
	const prefix = sql(site, "SHOW TABLES LIKE '%\\\\_uxstudio\\\\_instagram\\\\_meta'").split(/\r?\n/)[0].replace(/uxstudio_instagram_meta$/, '');

	const before = await api(site, 'GET', 'core/settings/ca-connector');
	const caUrl = before.data?.values?.ca_url ?? before.data?.ca_url;
	const status = await api(site, 'GET', 'instagram-feed/status');
	const feeds = await api(site, 'GET', 'instagram-feed/feeds');
	if (!caUrl || status.data?.ca?.availability !== 'ok' || status.data.has_sources || feeds.data.items.length || status.data.cache.posts || defines.some((f) => fs.existsSync(f))) {
		c.ok(false, 'preconditions: paired connector, empty Social Feed, no defines.php');
		return c.done();
	}

	const { ctx, issues } = await context(browser, { ignore: [/HTTP 422 .*instagram-feed/, /HTTP 40[03] .*oauth/, /status of (400|403|404|422|502)/, /instagram\.com|youtube|pinterest|facebook\.com|cdn\.mock/] });
	const server = await broker();
	try {
		for (const f of defines) {
			fs.writeFileSync(f, `<?php\n// TEMPORARY, written by tests/e2e/social-feed.mjs.\nrequire '${ROOT.replaceAll('\\', '/')}/tests/e2e/mocks/social-net.php';\n`);
		}
		await api(site, 'POST', 'core/settings/ca-connector', { ca_url: `http://127.0.0.1:${PORT}/` });
		const page = await adminLogin(ctx, site);
		await openStudio(page, site, '#/module?id=instagram-feed');

		// A refused sign-in.
		deny = true;
		await page.getByRole('button', { name: /Connect Instagram|Připojit Instagram/ }).click();
		await page.getByText(/cancelled|zrušeno/).first().waitFor();
		c.ok((await api(site, 'GET', 'instagram-feed/status')).data.connection.connected === false, 'refused sign-in connects nothing');

		// A site connected by an earlier version keeps synchronising, without signing in again.
		sql(site, `REPLACE INTO ${prefix}uxstudio_instagram_meta (name, value, updated_at) VALUES ('connection_id', '7', UTC_TIMESTAMP())`);
		const old = await api(site, 'POST', 'instagram-feed/sync');
		let legacy = (await api(site, 'GET', 'instagram-feed/status')).data;
		c.ok(old.ok && legacy.connection.mode === 'legacy' && legacy.cache.posts === 2 && legacy.cache.local_images === 2, `earlier connection still synchronises (${legacy.connection.mode}, ${legacy.cache.posts} posts) ${old.error?.message ?? ''}`);

		// Instagram through the broker replaces it.
		deny = false;
		await openStudio(page, site, '#/module?id=instagram-feed');
		await page.getByRole('button', { name: /Connect Instagram|Připojit Instagram/ }).click();
		await page.getByText('@mock.studio').first().waitFor();
		await page.waitForLoadState('networkidle');
		let st = (await api(site, 'GET', 'instagram-feed/status')).data;
		c.ok(st.connection.mode === 'broker' && st.cache.posts === 3 && st.cache.local_images === 3, `Instagram connected, 3 posts with 3 local images (${st.connection.mode}, ${st.cache.posts}, ${st.cache.local_images})`);
		c.ok(!page.url().includes('uxs_oauth'), 'sign-in parameters are removed from the address');
		c.ok(calls.some((x) => x.page === 'instagram_api' && x.action === 'disconnect'), 'the earlier connection is revoked');
		c.ok(calls.every((x) => !/_broker$/.test(x.page ?? '') || x.signed), 'broker requests are signed');

		// The long-lived token is renewed in its last two weeks.
		const soon = Math.floor(Date.now() / 1000) + 5 * 86400;
		sql(site, `UPDATE ${prefix}uxstudio_social_sources SET data = JSON_SET(data, '$.expires_at', ${soon}, '$.refreshed_at', 0) WHERE source_key='instagram'`);
		await api(site, 'POST', 'instagram-feed/sync');
		const renewed = (await api(site, 'GET', 'instagram-feed/status')).data.connection.expires_at;
		c.ok(renewed > soon + 30 * 86400, 'token renewed before it expires');

		// The state works once and only here.
		c.ok((await api(site, 'POST', 'instagram-feed/oauth/claim', { state: 'f'.repeat(32), ticket: 'a1'.repeat(32) })).status === 403, 'unknown state is refused');
		const second = (await api(site, 'POST', 'instagram-feed/connect')).data.auth_url;
		const state = new URL(second).searchParams.get('state');
		c.ok((await page.evaluate(async ([s]) => {
			const o = window.Joomla.getOptions('uxstudio');
			const r = await fetch(`${o.apiUrl}&route=instagram-feed/oauth/claim`, { method: 'POST', headers: { 'X-CSRF-Token': o.csrf, 'Content-Type': 'application/json' }, body: JSON.stringify({ state: s, ticket: 'a1'.repeat(32) }) });
			return r.status;
		}, [state])) === 403, 'a state of another administrator session is refused');

		// Facebook page.
		await page.getByRole('button', { name: 'Facebook', exact: true }).click();
		await page.getByRole('link', { name: 'Mock Page' }).waitFor();
		await page.waitForLoadState('networkidle');

		// Public sources.
		const yt = await api(site, 'POST', 'instagram-feed/sources', { network: 'youtube', address: 'https://www.youtube.com/@mock' });
		c.ok(yt.ok, `YouTube added ${yt.error?.message ?? ''}`);
		const pin = await api(site, 'POST', 'instagram-feed/sources', { network: 'pinterest', address: 'mockuser/board' });
		c.ok(pin.ok, `Pinterest added ${pin.error?.message ?? ''}`);
		c.ok(!(await api(site, 'POST', 'instagram-feed/sources', { network: 'youtube', address: 'youtube.com/channel/UCaaaaaaaaaaaaaaaaaaaaaa' })).ok, 'the same channel by another address is refused');
		c.ok(!(await api(site, 'POST', 'instagram-feed/sources', { network: 'pinterest', address: 'missing' })).ok, 'unreadable source is refused');
		c.ok((await api(site, 'POST', 'instagram-feed/sources', { network: 'youtube', address: 'http://127.0.0.1/x' })).status === 422, 'foreign address is refused');
		const list = await api(site, 'GET', 'instagram-feed/sources');
		c.ok(list.data.items.length === 4, `4 sources listed (${list.data.items.map((s) => s.key).join(', ')})`);
		const leaks = JSON.stringify([list, await api(site, 'GET', 'instagram-feed/status'), await api(site, 'GET', 'core/settings/instagram-feed'), await api(site, 'GET', 'instagram-feed/media')]);
		c.ok(!leaks.includes('SECRET'), 'no token in admin answers');
		c.ok(!sql(site, `SELECT CONCAT(data, tokens) FROM ${prefix}uxstudio_social_sources`).includes('SECRET'), 'tokens are stored encrypted');

		// Editor: template, preview, save.
		await openStudio(page, site, '#/module?id=instagram-feed');
		await page.getByRole('tab', { name: /Feeds|Výpisy/ }).click();
		await page.getByRole('button', { name: /New feed|Nový výpis/ }).click();
		const frame = page.frameLocator('.uxs-igb__stage iframe');
		await frame.locator('.uxstudio-ig__item').first().waitFor();
		await shot(page, `social-templates-${site.key}`);
		await page.getByRole('button', { name: /Social wall|Sociální zeď|Zeď/ }).first().click();
		await page.locator('.uxs-igb__picker-done').click();
		await page.locator('.uxs-igb__bar input').fill(`${TAG} wall`);
		await page.waitForLoadState('networkidle');
		await frame.locator('.uxstudio-ig--masonry .uxstudio-ig__item').first().waitFor();
		const previewed = await frame.locator('.uxstudio-ig__item').count();
		c.ok(previewed === 8, `the preview shows the posts of all sources (${previewed})`);
		await shot(page, `social-editor-${site.key}`);
		await page.getByRole('button', { name: /Save feed|Uložit (feed|výpis)/ }).click();
		await page.locator('.uxs-igb__bar code').waitFor();
		const saved = (await api(site, 'GET', 'instagram-feed/feeds')).data.items;
		c.ok(saved.length === 1 && saved[0].name === `${TAG} wall` && saved[0].config.theme === 'masonry', 'feed saved from the template');
		const id = saved[0]?.id ?? 0;

		// Public page: the tags and the Joomla module.
		const custom = `<p>{uxstudio_social id=${id}}</p><p>{uxstudio_instagram layout=grid count=5}</p><p>{uxstudio_social id=999999}</p>`;
		const moduleRow = (title, name, content, params) => {
			sql(site, `INSERT INTO ${prefix}modules (title, note, content, position, published, module, access, showtitle, params, client_id, language, ordering) VALUES ('${title}', '', '${content}', 'sidebar-right', 1, '${name}', 1, 1, '${params}', 0, '*', 0)`);
			sql(site, `INSERT INTO ${prefix}modules_menu (moduleid, menuid) SELECT MAX(id), 0 FROM ${prefix}modules WHERE title='${title}'`);
		};
		moduleRow(`${TAG} tags`, 'mod_custom', custom, '{"prepare_content":1}');
		moduleRow(`${TAG} module`, 'mod_uxstudio_instagram', '', `{"feed_id":${id},"heading":"E2E heading"}`);

		const visitor = await context(browser, { ignore: [/favicon/] });
		const front = await visitor.ctx.newPage();
		const external = [];
		// Only addresses a feed could ask for: the test sites also run a captcha of another module.
		front.on('request', (r) => /instagram|facebook|fbcdn|youtube|ytimg|pinimg|pinterest|tiktok|linkedin|licdn|cdn\.mock/.test(new URL(r.url()).hostname) && external.push(r.url()));
		await front.goto(`${site.url}/index.php`);
		await front.waitForLoadState('load');
		await front.waitForTimeout(1500);
		const html = await front.content();
		const walls = await front.locator('.uxstudio-ig--masonry').count();
		c.ok(walls === 2, `saved feed shown by tag and module (${walls})`);
		c.ok((await front.locator('.uxs-ig__item').count()) === 3, 'classic tag shows only the 3 Instagram posts');
		c.ok(!/\{uxstudio_(social|instagram)/.test(html), 'no tag left in the page');
		c.ok(!html.includes('SECRET') && !html.includes('access_token'), 'no token in public HTML');
		c.ok((await front.locator('a[href^="javascript:"], [onmouseover]').count()) === 0 && !html.includes('<script>alert(1)'), 'hostile post content is inert');
		c.ok(external.length === 0, `no request leaves the site (${external.slice(0, 3).join(' ')})`);
		await shot(front, `social-front-${site.key}`);
		// A popup another scenario or the administrator set up on the test site would cover the feed.
		await front.evaluate(() => document.querySelectorAll('.uxs-popup').forEach((e) => e.remove()));
		await front.locator('.uxstudio-ig--masonry .uxstudio-ig__tab').nth(1).click();
		await front.locator('.uxstudio-ig--masonry [data-ig-popup]').first().click();
		c.ok((await front.locator('[class*="popup"], dialog').count()) > 0, 'popup opens');
		await front.keyboard.press('Escape');

		// Before the database update ran the public page must still work.
		sql(site, `RENAME TABLE ${prefix}uxstudio_social_sources TO ${prefix}uxstudio_social_sources_off, ${prefix}uxstudio_social_feeds TO ${prefix}uxstudio_social_feeds_off`);
		try {
			const r = await front.goto(`${site.url}/index.php`);
			c.ok(r.status() === 200 && (await front.locator('.uxs-ig__item').count()) === 3, 'public page works without the new tables');
		} finally {
			sql(site, `RENAME TABLE ${prefix}uxstudio_social_sources_off TO ${prefix}uxstudio_social_sources, ${prefix}uxstudio_social_feeds_off TO ${prefix}uxstudio_social_feeds`);
		}
		c.ok(visitor.issues.length === 0, `no errors on the public page ${visitor.issues.slice(0, 3).join(' | ')}`);
		await visitor.ctx.close();

		// A revoked token keeps the cached posts and says so.
		fs.writeFileSync(lostFlag, '1');
		const lost = await api(site, 'POST', 'instagram-feed/sync');
		fs.rmSync(lostFlag);
		st = (await api(site, 'GET', 'instagram-feed/status')).data;
		c.ok(lost.ok && lost.data.errors.length === 1 && st.connection.lost && st.cache.posts === 8, `lost token: posts kept, warning set (${st.cache.posts})`);

		await openStudio(page, site, '#/module?id=instagram-feed');
		await page.reload();
		await page.getByRole('link', { name: 'Mock Page' }).waitFor();
		await shot(page, `social-sources-${site.key}`);

		// Removal.
		for (const source of list.data.items) {
			await api(site, 'POST', source.key === 'instagram' ? 'instagram-feed/disconnect' : `instagram-feed/sources/${source.key}/delete`);
		}
		st = (await api(site, 'GET', 'instagram-feed/status')).data;
		c.ok(!st.has_sources && st.cache.posts === 0, 'removing the sources removes their posts');
		c.ok(fs.readdirSync(`${docRoot}/media/uxstudio-social`).filter((f) => f.startsWith('ig-')).length === 0, 'and their images');
		await api(site, 'POST', `instagram-feed/feeds/${id}/delete`);
	} finally {
		server.close();
		fs.rmSync(lostFlag, { force: true });
		sql(site, `DELETE FROM ${prefix}modules_menu WHERE moduleid IN (SELECT id FROM ${prefix}modules WHERE title LIKE '${TAG}%')`);
		sql(site, `DELETE FROM ${prefix}modules WHERE title LIKE '${TAG}%'`);
		for (const s of (await api(site, 'GET', 'instagram-feed/sources')).data?.items ?? []) {
			await api(site, 'POST', s.key === 'instagram' ? 'instagram-feed/disconnect' : `instagram-feed/sources/${s.key}/delete`);
		}
		for (const f of (await api(site, 'GET', 'instagram-feed/feeds')).data?.items ?? []) {
			await api(site, 'POST', `instagram-feed/feeds/${f.id}/delete`);
		}
		sql(site, `DELETE FROM ${prefix}uxstudio_instagram_meta`);
		await api(site, 'POST', 'core/settings/ca-connector', { ca_url: caUrl });
		for (const f of defines) fs.rmSync(f, { force: true });
		await ctx.close();
	}
	return c.done(issues);
}

const browser = await launch();
let bad = 0;
for (const site of sitesFromArgv()) bad += await scenario(browser, site);
await browser.close();
process.exit(bad ? 1 : 0);
