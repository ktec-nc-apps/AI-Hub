/**
 * The list of apps in the admin settings (templates/tools.php and js/tools.js in a browser, the
 * server played by this file): what was typed into a row and not saved yet stays when the list
 * is loaded again, which saving the default model or adding an app does.
 *
 * Run: node tests/tools_page_test.mjs          (AIHUB_JS=/path/to/old/tools.js tests that one)
 */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { chromium } from '/root/editbase-tests/pw.mjs';

const root = fileURLToPath(new URL('..', import.meta.url));
let bad = 0;
const check = (name, ok, got = '') => { console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (ok ? '' : '  (' + JSON.stringify(got) + ')')); if (!ok) bad++; };
const html = execFileSync('php', ['-r', `namespace OCP { class Util { static function __callStatic($n, $a) {} } }
namespace { function p($s) { echo htmlspecialchars($s); } $l = new class { function t($s) { return $s; } }; include ${JSON.stringify(root + 'templates/tools.php')}; }`]).toString();

const perms = { read: true, search: true, create: true, update: true, delete: true, admin: false };
let model = 'old-model';
let slow = null; // what a save waits for
const apps = { one: { prompt: '' }, two: { prompt: 'kept on the server' } };
const list = () => Object.entries(apps).map(([id, a]) => ({ id, label: id, installed: true, connected: true, fixed: false, ready: true, scenarios: [], own: { provider: '', mode: '', model: '' }, gets: { provider: 'claude', mode: 'api', model }, prompt: a.prompt, perms }));
const answer = async (path, body) => {
  if (path === '/tools/apps') return { apps: list() };
  if (path === '/tools/app') { apps[body.app].prompt = body.prompt.trim(); await slow; return { app: list().find((a) => a.id === body.app) }; }
  if (path === '/tools/app/add') { apps[body.app] = { prompt: '' }; return {}; }
  if (path === '/tools/defaults') { if (body) model = body.model; return { provider: 'claude', model, effort: '', known: ['old-model', 'new-model'], prompt: 'common', promptMax: 8000 }; }
  if (path === '/tools/common-prompt') { await slow; return { prompt: body.prompt.trim() }; }
  return { apps: [], available: false };
};

const browser = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args: ['--no-sandbox'] });
const page = await browser.newPage();
await page.route('**/*', async (route) => {
  const u = new URL(route.request().url());
  if (u.pathname === '/') return route.fulfill({ contentType: 'text/html', body: `<!DOCTYPE html><script>var OC = { requestToken: 'x', generateUrl: (p) => p };</script><script src="/tools.js"></script>${html}` });
  if (u.pathname === '/tools.js') return route.fulfill({ contentType: 'text/javascript', body: readFileSync(process.env.AIHUB_JS || root + 'js/tools.js', 'utf8') });
  if (!u.pathname.startsWith('/apps/ai_hub')) return route.fulfill({ status: 404, body: '' });
  const out = await answer(u.pathname.slice('/apps/ai_hub'.length), route.request().postDataJSON());
  return route.fulfill({ contentType: 'application/json', body: JSON.stringify(out) });
});
await page.goto('http://aihub.test/');
await page.waitForSelector('tr[data-app=two]');
const area = (id) => page.locator(`tr[data-app-prompt=${id}] textarea`);
const gets = (id) => page.locator(`tr[data-app=${id}] .tb-app-gets`).textContent();
const saveModel = async (name) => {
  await page.selectOption('#tb-def-model', name);
  const again = page.waitForResponse('**/tools/apps');
  await page.click('#tb-def-save');
  await again;
  await page.waitForFunction((m) => document.querySelector('tr[data-app=two] .tb-app-gets').textContent.includes(m), name);
};

await page.locator('tr[data-app-prompt=one] summary').click();
await area('one').fill('A long text about how to answer');
await page.locator('tr[data-app-prompt=one] input[type=checkbox]').nth(4).uncheck();
await page.selectOption('tr[data-app=one] .tb-app-provider', 'gemini');
await saveModel('new-model');
check('the default model saved: a prompt typed for an app and not saved yet is still there', await area('one').inputValue() === 'A long text about how to answer', await area('one').inputValue());
check('...with the box unticked and the AI chosen in the row', !(await page.locator('tr[data-app-prompt=one] input[type=checkbox]').nth(4).isChecked()) && await page.locator('tr[data-app=one] .tb-app-provider').inputValue() === 'gemini');
check('...and the row says what the app gets now', (await gets('one')).includes('new-model'), await gets('one'));

apps.two.prompt = 'changed in another window';
await page.fill('#tb-add-app-id', 'three');
await page.click('#tb-add-app');
await page.waitForSelector('tr[data-app=three]');
check('an app added: the same', await area('one').inputValue() === 'A long text about how to answer', await area('one').inputValue());
check('a row nobody touched shows what the server has', await area('two').inputValue() === 'changed in another window', await area('two').inputValue());

await page.locator('tr[data-app=one] .tb-app-save').click();
await page.waitForFunction(() => document.getElementById('tb-apps-result').textContent === 'Saved.');
check('saving the row sends all of it', apps.one.prompt === 'A long text about how to answer', apps.one);
apps.one.prompt = 'from the server';
await saveModel('old-model');
check('...and from then on it shows what the server has again', await area('one').inputValue() === 'from the server', await area('one').inputValue());

// typed on while the save is under way
for (const [name, box, save] of [['an app\'s prompt', area('one'), page.locator('tr[data-app=one] .tb-app-save')], ['the prompt for every app', page.locator('#tb-common-prompt'), page.locator('#tb-common-save')]]) {
  let go; slow = new Promise((r) => { go = r; });
  if (!(await box.isVisible())) await page.locator('tr[data-app-prompt=one] summary').click();
  await box.fill('first');
  await save.click();
  await box.fill('first and second');
  go(); slow = null;
  await save.and(page.locator(':enabled')).waitFor();
  check(`${name}: what is typed while it is being saved stays`, await box.inputValue() === 'first and second', await box.inputValue());
}
await browser.close();
console.log(bad ? `\n${bad} FAILED` : '\nALL PASS');
process.exit(bad ? 1 : 0);
