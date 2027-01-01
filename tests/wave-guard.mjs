// Live test of the wave protection on a local Joomla: node tests/wave-guard.mjs [j5|j6]
// Visitors are faked with X-Forwarded-For from 127.0.0.1 as a trusted proxy.
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const site = process.argv[2] || 'j5';
const env = Object.fromEntries(readFileSync('.env.local', 'utf8').split(/\r?\n/).filter((l) => l.includes('=')).map((l) => [l.slice(0, l.indexOf('=')).trim(), l.slice(l.indexOf('=') + 1).trim()]));
const base = env[`${site.toUpperCase()}_URL`].replace(/\/$/, '') + '/';
const api = (...args) => {
	const out = execFileSync('node', ['bin/jadmin.mjs', site, ...args], { encoding: 'utf8' });
	return JSON.parse(out.slice(out.indexOf('{'))).data;
};
const save = (v) => api('POST', 'core/settings/bot-throttle', JSON.stringify(v));
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/148.0.0.0 Safari/537.36';
const net = 20 + Math.floor(Math.random() * 60);
const get = async (n, path = '', headers = {}) => {
	const r = await fetch(base + path, { redirect: 'manual', headers: { 'User-Agent': UA, 'X-Forwarded-For': `45.${net}.${n >> 8}.${n & 255}`, ...headers } });
	return { status: r.status, mark: r.headers.get('x-uxs-botthrottle'), body: await r.text(), cache: r.headers.get('cache-control') };
};
let failed = 0;
const check = (name, ok) => { failed += ok ? 0 : 1; console.log(`${ok ? 'ok  ' : 'FAIL'} ${name}`); };

const before = api('GET', 'core/settings/bot-throttle').values;
const restore = Object.fromEntries(['ip_source', 'trusted_proxies', 'wave_mode', 'wave_threshold', 'wave_minutes', 'wave_skip_paths', 'notify_ban'].filter((k) => k in before).map((k) => [k, before[k]]));
try {
	save({ ip_source: 'xff', trusted_proxies: '127.0.0.1\n::1', wave_mode: 'off', notify_ban: false });
	check('off: no challenge', (await get(1)).status === 200);

	save({ wave_mode: 'always', wave_skip_paths: new URL(base).pathname + 'skip-me' });
	const first = await get(2);
	check('always: challenge', first.status === 503 && first.mark === 'challenge' && /no-store/.test(first.cache));
	const cookie = 'uxs_pass=' + JSON.parse(first.body.match(/var v=("[^"]*")/)[1]).split('').reverse().join('');
	check('pass cookie lets in', (await get(2, '', { Cookie: cookie })).status === 200);
	check('cookie bound to User-Agent', (await get(2, '', { Cookie: cookie, 'User-Agent': UA + ' x' })).status === 503);
	check('feed passes', (await get(3, 'index.php?format=feed&type=rss')).mark !== 'challenge');
	check('task request passes', (await get(3, 'index.php?option=com_users&task=x')).mark !== 'challenge');
	for (const q of ['?type=rss', '?task=x', '?format=raw', '?format=print&tmpl=component']) {
		check(`appended ${q} is checked`, (await get(3, q)).mark === 'challenge');
	}
	check('skip path passes', (await get(3, 'skip-me')).mark !== 'challenge');
	check('local visitor passes', (await fetch(base, { headers: { 'User-Agent': UA } })).status === 200);
	check('fake Googlebot is checked', (await get(4, '', { 'User-Agent': 'Mozilla/5.0 (compatible; Googlebot/2.1)', 'X-Forwarded-For': '8.8.8.8' })).status === 503);
	check('link preview passes', (await get(5, '', { 'User-Agent': 'facebookexternalhit/1.1' })).status === 200);

	save({ wave_mode: 'auto', wave_threshold: 5, wave_minutes: 1 });
	const codes = [];
	for (let i = 100; i < 110; i++) codes.push((await get(i)).status);
	console.log('     auto codes:', codes.join(' '));
	check('auto: quiet traffic passes', codes.slice(0, 3).every((c) => c === 200));
	check('auto: wave switches the check on', codes.slice(-3).every((c) => c === 503));
	check('auto: pass cookie still works', (await get(120, '', { Cookie: cookie })).status === 200);
} finally {
	save({ wave_mode: 'off', wave_skip_paths: '', wave_threshold: 30, wave_minutes: 15, ...restore });
}
process.exit(failed ? 1 : 0);
