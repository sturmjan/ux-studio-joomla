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
const duringFlag = path.join(os.tmpdir(), 'uxs-social-during');
const fbOneFlag = path.join(os.tmpdir(), 'uxs-social-fb-one');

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
let profileFails = false;
let fbAccount = '555';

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
				if (action === 'profile' && profileFails) return json({ success: false, error: 'mock: profile refused' }, 500);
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
				return json({ success: true, accounts: [{ id: fbAccount, name: 'Mock Page', access_token: 'mock-fb-token-SECRET' }], expires_in: 0 });
			}
			return json({ success: false, error: 'mock: unknown' }, 404);
		});
	});
	return new Promise((resolve) => server.listen(PORT, '127.0.0.1', () => resolve(server)));
}

async function scenario(browser, site) {
	const c = checker(site.key);
	calls.length = 0;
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

	const { ctx, issues } = await context(browser, { ignore: [/HTTP (409|422|500|502) .*instagram-feed/, /status of (409|500)/, /HTTP 40[03] .*oauth/, /status of (400|403|404|422|502)/, /instagram\.com|youtube|pinterest|facebook\.com|cdn\.mock/] });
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
		await page.getByRole('button', { name: /connect Instagram|Připojit( znovu)? Instagram|Instagram znovu/i }).click();
		await page.getByText(/cancelled|zrušeno/).first().waitFor();
		c.ok((await api(site, 'GET', 'instagram-feed/status')).data.connection.connected === false, 'refused sign-in connects nothing');

		// A site connected by an earlier version keeps synchronising, without signing in again.
		sql(site, `REPLACE INTO ${prefix}uxstudio_instagram_meta (name, value, updated_at) VALUES ('connection_id', '7', UTC_TIMESTAMP())`);
		const media = `${prefix}uxstudio_instagram_media`;
		await api(site, 'GET', 'instagram-feed/status'); // applies the migrations
		sql(site, `INSERT INTO ${media} (instagram_id, source_key, media_type, media_url, thumbnail_url, permalink, media_timestamp, local_file, synced_at) SELECT CONCAT('text', seq), 'zz-text', 'TEXT', '', '', '', '2027-01-01 00:00:00', '', UTC_TIMESTAMP() FROM seq_1_to_120`);
		profileFails = true;
		const old = await api(site, 'POST', 'instagram-feed/sync');
		profileFails = false;
		let legacy = (await api(site, 'GET', 'instagram-feed/status')).data;
		c.ok(old.ok && legacy.connection.mode === 'legacy' && legacy.cache.posts === 122 && legacy.cache.local_images === 2, `earlier connection synchronises without its profile, text posts do not block the images (${legacy.connection.mode}, ${legacy.cache.posts} posts) ${old.error?.message ?? ''}`);

		sql(site, `DELETE FROM ${media} WHERE source_key = 'zz-text'`);

		// Storing the new token fails: the earlier connection must stay.
		deny = false;
		const sources = `${prefix}uxstudio_social_sources`;
		sql(site, `CREATE TRIGGER sf_e2e_fail BEFORE INSERT ON ${sources} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'e2e: cannot store'`);
		await openStudio(page, site, '#/module?id=instagram-feed');
		const claimed = page.waitForResponse((r) => r.url().includes('oauth%2Fclaim') || r.url().includes('oauth/claim'));
		await page.getByRole('button', { name: /connect Instagram|Připojit( znovu)? Instagram|Instagram znovu/i }).click();
		c.ok(!(await claimed).ok(), 'sign-in fails when the token cannot be stored');
		sql(site, 'DROP TRIGGER sf_e2e_fail');
		c.ok((await api(site, 'GET', 'instagram-feed/status')).data.connection.mode === 'legacy' && !calls.some((x) => x.action === 'disconnect'), 'the earlier connection is neither revoked nor forgotten');

		// Instagram through the broker replaces it.
		await page.goto('about:blank');
		await openStudio(page, site, '#/module?id=instagram-feed');
		await page.getByRole('button', { name: /connect Instagram|Připojit( znovu)? Instagram|Instagram znovu/i }).click();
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

		const version = saved[0]?.version;
		const renamed = await api(site, 'POST', `instagram-feed/feeds/${id}`, { name: `${TAG} renamed`, version });
		c.ok(renamed.ok && renamed.data.config.theme === 'masonry', 'a new name alone keeps the settings');
		const partial = await api(site, 'POST', `instagram-feed/feeds/${id}`, { config: { item_limit: 9 }, version: renamed.data?.version });
		c.ok(partial.ok && partial.data.name === `${TAG} renamed` && partial.data.config.theme === 'masonry' && partial.data.config.item_limit === 9, 'part of the settings alone keeps the name and the rest');
		c.ok((await api(site, 'POST', `instagram-feed/feeds/${id}`, { name: 'x', version })).status === 409, 'an outdated version is refused');
		await page.locator('.uxs-igb__bar input').fill(`${TAG} draft`);
		const isFeeds = (method) => (r) => r.request().method() === method && /instagram-feed(%2F|\/)feeds/.test(r.url());
		const reloaded = page.waitForResponse(isFeeds('GET'));
		await page.getByRole('button', { name: /Save feed|Uložit (feed|výpis)/ }).click();
		await reloaded;
		await page.getByText(/somebody else|někdo jiný/).first().waitFor();
		await page.waitForTimeout(500);
		c.ok((await page.locator('.uxs-igb__bar input').inputValue()) === `${TAG} draft`, 'the editor keeps what was written');
		const stored = page.waitForResponse(isFeeds('POST'));
		await page.getByRole('button', { name: /Save feed|Uložit (feed|výpis)/ }).click();
		await stored;
		c.ok((await api(site, 'GET', 'instagram-feed/feeds')).data.items[0].name === `${TAG} draft`, 'saving again stores the draft');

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

		const count = (where) => Number(sql(site, `SELECT COUNT(*) FROM ${media} WHERE ${where}`));
		const status2 = async () => (await api(site, 'GET', 'instagram-feed/status')).data;
		const cacheDir = `${docRoot}/media/uxstudio-social`;

		// A full image cache is not the posts' fault and is reported.
		const filler = `${cacheDir}/ig-${'0'.repeat(20)}.jpg`;
		const fd = fs.openSync(filler, 'w');
		fs.ftruncateSync(fd, 419430400);
		fs.closeSync(fd);
		sql(site, `UPDATE ${media} SET local_file = ''`);
		await api(site, 'POST', 'instagram-feed/sync');
		c.ok((await status2()).cache.full === true && count('dl_fail > 0') === 0, 'full cache reported, no post counted as failed');
		c.ok(!fs.existsSync(filler), 'files nobody refers to are removed');
		await api(site, 'POST', 'instagram-feed/sync');
		const after = await status2();
		c.ok(after.cache.full === false && after.cache.local_images > 0, 'images are stored again once there is room');

		// The oldest post of a short source is gone once the network stops returning it.
		fs.writeFileSync(fbOneFlag, '1');
		await api(site, 'POST', 'instagram-feed/sync');
		c.ok(count("source_key LIKE 'facebook-%'") === 1, 'a deleted oldest post leaves the cache');
		fs.rmSync(fbOneFlag);
		await api(site, 'POST', 'instagram-feed/sync');

		// The lock belongs to whoever holds it.
		const lockRow = () => sql(site, `SELECT value FROM ${prefix}uxstudio_instagram_meta WHERE name = 'sync_lock'`);
		sql(site, `REPLACE INTO ${prefix}uxstudio_instagram_meta (name, value, updated_at) VALUES ('sync_lock', CONCAT(UNIX_TIMESTAMP(), ':other'), UTC_TIMESTAMP())`);
		c.ok((await api(site, 'POST', 'instagram-feed/sync')).status === 409 && lockRow().endsWith(':other'), 'a running synchronisation is not interrupted');
		sql(site, `DELETE FROM ${prefix}uxstudio_instagram_meta WHERE name = 'sync_lock'`);
		sql(site, `UPDATE ${media} SET local_file = '' WHERE source_key LIKE 'pinterest-%'`);
		fs.writeFileSync(duringFlag, "UPDATE #__uxstudio_instagram_meta SET value = CONCAT(UNIX_TIMESTAMP(), ':successor') WHERE name = 'sync_lock'");
		await api(site, 'POST', 'instagram-feed/sync');
		c.ok(!fs.existsSync(duringFlag) && lockRow().endsWith(':successor'), 'a run that lost its lock leaves the new one alone');
		sql(site, `DELETE FROM ${prefix}uxstudio_instagram_meta WHERE name = 'sync_lock'`);

		// The limit of sources: refused before anything is spent.
		sql(site, `INSERT INTO ${sources} (source_key, network, generation, data, tokens, created_at) SELECT CONCAT('youtube-dummy', seq), 'youtube', 'x', '{}', '', UTC_TIMESTAMP() FROM seq_1_to_8`);
		const brokerCalls = calls.length;
		const tiktok = await api(site, 'POST', 'instagram-feed/sources/connect', { network: 'tiktok' });
		c.ok(tiktok.status === 422 && /12/.test(tiktok.error?.message ?? '') && calls.length === brokerCalls, `sign-in over the limit is refused before it starts (${tiktok.error?.message})`);
		fbAccount = '999';
		const over = await page.evaluate(async () => {
			const o = window.Joomla.getOptions('uxstudio');
			const call = async (route, body) => {
				const r = await fetch(`${o.apiUrl}&route=${route}`, { method: 'POST', headers: { 'X-CSRF-Token': o.csrf, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
				return { status: r.status, json: await r.json() };
			};
			const start = await call('instagram-feed/sources/connect', { network: 'facebook' });
			const state = new URL(start.json.data.auth_url).searchParams.get('state');
			return call('instagram-feed/oauth/claim', { state, ticket: 'a1'.repeat(32) });
		});
		fbAccount = '555';
		c.ok(over.status === 422 && /12/.test(JSON.stringify(over.json)), `a new account over the limit says why (${over.status})`);
		sql(site, `DELETE FROM ${sources} WHERE source_key LIKE 'youtube-dummy%'`);

		// A source disconnected while its images are downloading leaves no file behind.
		const pinKey = list.data.items.find((s) => s.network === 'pinterest').key;
		const pinRow = sql(site, `SELECT local_file FROM ${media} WHERE source_key = '${pinKey}'`);
		sql(site, `UPDATE ${media} SET local_file = '' WHERE source_key = '${pinKey}'`);
		fs.writeFileSync(duringFlag, `DELETE FROM #__uxstudio_social_sources WHERE source_key = '${pinKey}'; DELETE FROM #__uxstudio_instagram_media WHERE source_key = '${pinKey}'`);
		await api(site, 'POST', 'instagram-feed/sync');
		c.ok(!fs.existsSync(duringFlag) && pinRow !== '' && !fs.existsSync(`${cacheDir}/${pinRow}`), 'no image left after a disconnect during the synchronisation');
		c.ok((await api(site, 'POST', 'instagram-feed/sources', { network: 'pinterest', address: 'mockuser/board' })).ok, 'and the source can be added again');

		// A revoked token keeps the cached posts and says so.
		fs.writeFileSync(lostFlag, '1');
		const lost = await api(site, 'POST', 'instagram-feed/sync');
		fs.rmSync(lostFlag);
		c.ok((await status2()).cache.last_sync.status === 'partial', 'one broken source gives a partial result, not a failed one');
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
		for (const f of [lostFlag, duringFlag, fbOneFlag, `${docRoot}/media/uxstudio-social/ig-${'0'.repeat(20)}.jpg`]) fs.rmSync(f, { force: true });
		sql(site, 'DROP TRIGGER IF EXISTS sf_e2e_fail');
		sql(site, `DELETE FROM ${prefix}uxstudio_instagram_media WHERE source_key = 'zz-text'`);
		sql(site, `DELETE FROM ${prefix}uxstudio_social_sources WHERE source_key LIKE 'youtube-dummy%'`);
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
