// Browser E2E for the builder wizard, undo/redo, live preview, rating / NPS / slider, closing and statistics:
// node tests/e2e/forms-parity.mjs [j5|j6]
// Uses article 1 (its intro text is replaced and put back) and deletes the form it creates.
import { execFileSync } from 'node:child_process';
import { launch, context, adminLogin, openStudio, shot, checker, sitesFromArgv } from './lib.mjs';

const ROOT = new URL('../..', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1');
const MYSQL = 'D:/xampp/mysql/bin/mysql.exe';
const sql = (site, q) => execFileSync(MYSQL, ['-uroot', '--default-character-set=utf8mb4', '-N', '-B', '-r', site.db, '-e', q], { encoding: 'utf8' }).trim();
const jadmin = (site, ...args) => JSON.parse(execFileSync('node', [`${ROOT}bin/jadmin.mjs`, site.key, ...args], { encoding: 'utf8' }).replace(/^[^{]*/, '')).data;
const hex = (s) => `0x${Buffer.from(s, 'utf8').toString('hex') || '00'}`;

const site = sitesFromArgv()[0];
const c = checker(site.key);
const browser = await launch();
const admin = await context(browser, { ignore: [/ 403 /, /status of 403/] });
// A headless browser is a bot for the statistics, so the visitor introduces itself as an ordinary one.
const userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';
const anon = await context(browser, { userAgent, ignore: [/HTTP 403 .*forms%2Fsubmit|HTTP 403 .*forms\/submit/, /status of 403/] });
const intro = sql(site, 'SELECT introtext FROM jos_content WHERE id=1');
let formId = 0;
try {
	const page = await adminLogin(admin.ctx, site);
	page.setDefaultTimeout(60000);
	await openStudio(page, site, '#/module?id=forms');
	const root = page.locator('#uxs-root');

	// Wizard -> feedback template.
	await root.getByRole('button', { name: /^(New form|Nový formulář)$/ }).click();
	await root.getByRole('button', { name: /^(Feedback|Zpětná vazba)/ }).click();
	const name = root.locator('.uxs-form input[type=text]').first();
	await root.locator('.uxs-table tbody tr').nth(2).waitFor();
	c.ok((await root.locator('.uxs-table tbody tr').count()) === 3, 'template prefills rating, NPS and message');

	// Add a slider, undo, redo.
	const typeSelect = root.locator('.uxs-actions select[aria-label]').first();
	await typeSelect.selectOption('slider');
	await root.getByRole('button', { name: /^(Add field|Přidat pole)$/ }).click();
	await page.getByRole('dialog').getByRole('button', { name: /^(Apply|Použít)$/ }).click();
	const rows = () => root.locator('.uxs-table tbody tr').count();
	c.ok((await rows()) === 4, 'slider field added');
	await root.getByRole('button', { name: /^(Undo|Zpět)$/ }).click();
	c.ok((await rows()) === 3, 'undo button removes it');
	await root.getByRole('button', { name: /^(Redo|Znovu)$/ }).click();
	c.ok((await rows()) === 4, 'redo button brings it back');
	await root.locator('.uxs-pagehead, h1, h2').first().click();
	await page.keyboard.press('Control+z');
	c.ok((await rows()) === 3, 'Ctrl+Z undoes');
	await page.keyboard.press('Control+y');
	c.ok((await rows()) === 4, 'Ctrl+Y redoes');

	// Live preview renders the unsaved fields in the sandboxed frame.
	const frame = page.frameLocator('#uxs-root .uxs-fb-preview iframe');
	await frame.locator('.uxs-form__slider input[type=range]').waitFor();
	c.ok((await frame.locator('.uxs-form__star').count()) === 5 && (await frame.locator('.uxs-form__score').count()) === 11, 'preview shows 5 stars and 11 NPS choices');
	await frame.locator('input[type=range]').fill('70');
	c.ok((await frame.locator('[data-uxs-output]').innerText()) === '70', 'preview runs the public script (slider value)');
	await shot(page, `parity-editor-${site.key}`);

	await name.fill('PARITY feedback');
	await root.getByRole('tab', { name: /^(E-mails|E-maily)$/ }).click();
	await root.locator('[role=tabpanel] input[type=checkbox]').first().uncheck();
	await root.getByRole('tab', { name: /^(Spam protection|Ochrana proti spamu)$/ }).click();
	await root.locator('[role=tabpanel] input[type=number]').fill('0');
	await root.getByRole('tab', { name: /^(Closing|Uzavření)$/ }).click();
	await root.locator('[role=tabpanel] input[type=number]').fill('1');
	await root.locator('[role=tabpanel] textarea').fill('PARITY closed <b>now</b>');
	await root.getByRole('button', { name: /^(Save|Uložit)$/ }).click();
	await root.getByRole('tab', { name: /^(Statistics|Statistiky)$/ }).waitFor();
	formId = Number(sql(site, "SELECT MAX(id) FROM jos_uxstudio_forms_forms WHERE title='PARITY feedback'"));
	c.ok(formId > 0, `form saved (id ${formId})`);
	c.ok(await root.getByRole('button', { name: /^(Undo|Zpět)$/ }).isEnabled(), 'history survives the save');

	// The visitor.
	sql(site, `UPDATE jos_content SET introtext=${hex(`<p>{uxsform ${formId}}</p>`)} WHERE id=1`);
	const url = `${site.url}/index.php?option=com_content&view=article&id=1&catid=2`;
	const visitor = await anon.ctx.newPage();
	visitor.setDefaultTimeout(60000);
	// Popups of other modules on the test site may cover the form.
	for (const sel of ['.uxs-exit__backdrop', '.uxs-popup__backdrop']) {
		await visitor.addLocatorHandler(visitor.locator(sel), async () => {
			await visitor.locator('[data-uxs-close]').first().click({ force: true }).catch(() => {});
			await visitor.keyboard.press('Escape').catch(() => {});
		});
	}
	const viewed = visitor.waitForResponse((r) => r.url().includes('forms/hit'));
	await visitor.goto(url);
	await viewed;
	const form = visitor.locator(`form[data-form-id="${formId}"]`).first();
	c.ok((await form.getAttribute('method')) === 'post', 'form never submits into the address (method=post)');
	const started = visitor.waitForResponse((r) => r.url().includes('forms/hit'));
	await form.locator('.uxs-form__star').nth(3).click();
	await started;
	await form.locator('.uxs-form__score').nth(9).click();
	await form.locator('input[type=range]').fill('35');
	await shot(visitor, `parity-public-${site.key}`);
	const meta = { ts: await form.getAttribute('data-ts'), endpoint: await form.getAttribute('data-endpoint') };
	await form.locator('.uxs-form__submit').click();
	await form.locator('.uxs-form__status.is-success').waitFor();
	const data = JSON.parse(sql(site, `SELECT data FROM jos_uxstudio_forms_submissions WHERE form_id=${formId}`));
	c.ok(data.rating === '4' && data.nps === '9' && data.slider === '35', `answers stored: ${JSON.stringify(data)}`);

	const post = async (fields) => {
		const res = await visitor.request.post(new URL(meta.endpoint, site.url).href, { data: { form_id: formId, ts: meta.ts, fields }, headers: { Origin: 'http://localhost' }, failOnStatusCode: false, timeout: 60000 });
		return { status: res.status(), body: await res.json() };
	};
	const full = await post({ rating: '5' });
	c.ok(full.status === 403 && full.body.error.code === 'closed', `direct POST over the limit is refused (${full.status} ${full.body.error?.code})`);
	await visitor.reload();
	const closed = visitor.locator('.uxs-form-closed');
	c.ok((await closed.innerText()) === 'PARITY closed <b>now</b>', 'limit reached: own message shown as plain text');

	// Server side validation of the scale fields.
	const f = jadmin(site, 'GET', `forms/form/${formId}`).form;
	// A slider range that cannot work is refused, not silently replaced.
	for (const patch of [{ min: 10, max: 5 }, { min: 0, max: 10, step: 0 }, { min: 0, max: 10, step: 20 }]) {
		const fields = f.fields.map((x) => (x.type === 'slider' ? { ...x, ...patch } : x));
		execFileSync('node', [`${ROOT}bin/jadmin.mjs`, site.key, 'POST', `forms/form/${formId}`, JSON.stringify({ ...f, fields }), '--expect', '422'], { stdio: 'pipe' });
		c.ok(true, `slider range ${JSON.stringify(patch)} is refused`);
	}
	// The maximum of an old answer stays when the field gets more stars later.
	const submissionId = Number(sql(site, `SELECT id FROM jos_uxstudio_forms_submissions WHERE form_id=${formId}`));
	jadmin(site, 'POST', `forms/form/${formId}`, JSON.stringify({ ...f, fields: f.fields.map((x) => (x.type === 'rating' ? { ...x, max: 10 } : x)) }));
	const old = jadmin(site, 'GET', `forms/submission/${submissionId}`).submission;
	c.ok(old.scale.rating === 5 && old.data.rating === '4' && !('_scale' in old.data), `old answer keeps its maximum: ${JSON.stringify(old.scale)}`);
	const archive = await admin.ctx.newPage();
	await openStudio(archive, site, '#/module?id=forms');
	await archive.locator('#uxs-root').getByRole('tab', { name: /^(Submissions|Odpovědi)$/ }).click();
	await archive.locator('#uxs-root .uxs-table tbody tr', { hasText: 'PARITY feedback' }).first().getByRole('button', { name: /^(Open|Otevřít)$/ }).click();
	const detail = archive.getByRole('dialog');
	await detail.getByText('4 / 5').waitFor();
	c.ok((await detail.getByText('4 / 10').count()) === 0, 'detail shows 4 / 5');
	await archive.close();
	const save = (patch) => jadmin(site, 'POST', `forms/form/${formId}`, JSON.stringify({ ...f, settings: { ...f.settings, ...patch } }));
	save({ closing: { opens_on: '', closes_on: '', limit: null, message: '' } });
	for (const [label, fields] of [['rating 6', { rating: '6' }], ['rating 0', { rating: '0' }], ['NPS 11', { rating: '1', nps: '11' }], ['slider 101', { rating: '1', slider: '101' }], ['slider off step', { rating: '1', slider: '1.5' }], ['rating as list', { rating: ['1'] }]]) {
		const r = await post(fields);
		c.ok(r.status === 200 && r.body.data.sent === false, `${label} is rejected`);
	}

	// Missing statistics table (package updated, migration not run yet): the response is still accepted.
	sql(site, 'RENAME TABLE jos_uxstudio_forms_stats TO jos_uxstudio_forms_stats_bak');
	try {
		const r = await post({ rating: '3' });
		c.ok(r.status === 200 && r.body.data.sent === true, `submit without the statistics table: ${r.status}`);
		const hit = await visitor.request.post(new URL(meta.endpoint.replace(/submit/, 'hit'), site.url).href, { data: { id: formId, e: 'view' }, headers: { Origin: 'http://localhost', 'User-Agent': userAgent }, failOnStatusCode: false, timeout: 60000 });
		c.ok(hit.status() === 200, `hit without the statistics table: ${hit.status()}`);
	} finally {
		sql(site, 'RENAME TABLE jos_uxstudio_forms_stats_bak TO jos_uxstudio_forms_stats');
	}
	sql(site, `DELETE FROM jos_uxstudio_forms_submissions WHERE form_id=${formId} AND id<>${submissionId}`);

	// Closing by date.
	save({ closing: { opens_on: '', closes_on: '2020-01-01', limit: null, message: '' } });
	const ended = await post({ rating: '5' });
	c.ok(ended.status === 403, 'past closing date refuses the POST');
	await visitor.reload();
	c.ok((await closed.count()) === 1 && (await visitor.locator(`form[data-form-id="${formId}"]`).count()) === 0, `past closing date hides the form (${await closed.innerText()})`);
	save({ closing: { opens_on: '2099-01-01', closes_on: '', limit: null, message: '' } });
	c.ok((await post({ rating: '5' })).status === 403, 'future opening date refuses the POST');

	// Statistics: this visitor viewed once, started once, sent once.
	const stats = jadmin(site, 'GET', `forms/form/${formId}/statistics`);
	c.ok(stats.totals.views >= 1 && stats.totals.starts >= 1 && stats.totals.submissions === 1, `statistics totals ${JSON.stringify(stats.totals)}`);
	await root.getByRole('tab', { name: /^(Statistics|Statistiky)$/ }).click();
	await root.locator('.uxs-fb-chart').first().waitFor();
	const tip = await root.locator('.uxs-fb-chart span[title]').last().getAttribute('title');
	c.ok(!/\d:\d{2}(?!\d)[^:]*:/.test(tip ?? ''), `day label has no time: ${tip}`);
	await shot(page, `parity-stats-${site.key}`);

	// A single attached file (the WordPress edition lost such submissions), and addresses in attributes.
	const fileForm = jadmin(site, 'POST', `forms/form/${formId}`, JSON.stringify({
		...f,
		fields: [
			{ key: 'doc', type: 'file', label: 'Doc', accept: ['txt'], max_size_mb: 1, required: true },
			{ key: 'mail', type: 'email', label: 'Mail', placeholder: 'jmeno@example.com', default_value: 'a@example.com' },
		],
		settings: { ...f.settings, closing: { opens_on: '', closes_on: '', limit: null, message: '' } },
	})).form;
	c.ok(fileForm.fields.length === 2, 'file form saved');
	await visitor.reload();
	c.ok((await form.locator('input[type=email]').getAttribute('placeholder')) === 'jmeno@example.com' && (await form.locator('input[type=email]').inputValue()) === 'a@example.com', 'e-mail cloaking leaves the form attributes alone');
	await form.locator('input[type=file]').setInputFiles({ name: 'one.txt', mimeType: 'text/plain', buffer: Buffer.from('single attachment') });
	await form.locator('.uxs-form__submit').click();
	await form.locator('.uxs-form__status.is-success').waitFor();
	c.ok(/one\.txt/.test(sql(site, `SELECT files FROM jos_uxstudio_forms_submissions WHERE form_id=${formId} ORDER BY id DESC LIMIT 1`)), 'single attachment is stored');
} catch (e) {
	c.ok(false, `scenario crashed: ${e.message.slice(0, 600)}`);
} finally {
	sql(site, `UPDATE jos_content SET introtext=${hex(intro)} WHERE id=1`);
	if (formId) {
		jadmin(site, 'POST', `forms/form/${formId}/delete`);
	}
	await browser.close();
}
process.exitCode = c.done([...admin.issues, ...anon.issues]) ? 1 : 0;
