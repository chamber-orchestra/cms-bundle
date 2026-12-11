// Browser regression of the list forms (see README.md). Exit code 1 when any check fails. Run through run.sh (chromium comes from the node container).
import puppeteer from 'puppeteer-core';

const base = process.env.CMS_BROWSER_URL ?? 'http://cms-browser:8099';
const failures = [];
const check = (ok, what) => { console.log(`${ok ? 'ok  ' : 'FAIL'} ${what}`); if (!ok) failures.push(what); };
const getJson = async (p) => (await fetch(base + p)).json();

const browser = await puppeteer.launch({executablePath: process.env.CHROMIUM ?? '/usr/bin/chromium-browser', args: ['--no-sandbox', '--disable-gpu']});
const open = async (js = true) => {
    await getJson('/reset');
    const page = await browser.newPage();
    await page.setJavaScriptEnabled(js);
    await page.goto(base + '/articles', {waitUntil: 'networkidle0'});
    return page;
};
const clickAndWait = async (page, selector) => {
    await Promise.all([page.waitForNavigation({waitUntil: 'networkidle0'}), page.click(selector)]);
};
const errs = (page) => page.evaluate(() => window.__errs ?? []);
const toggleIcon = (page) => page.$eval('form[action$="/toggle"] i', (i) => i.className);

try {
    for (const js of [true, false]) {
        const mode = js ? 'JS' : 'no JS';
        // 1. toggle
        let page = await open(js);
        const before = await toggleIcon(page);
        await clickAndWait(page, 'form[action$="/toggle"] button');
        let state = await getJson('/state');
        check(state.hits.filter((h) => h.startsWith('toggle')).length === 1, `${mode}: toggle reached the server exactly once`);
        const icon = await toggleIcon(page);
        check(icon !== before && icon.includes('eye-slash') === Boolean(state.rows[0].enabled), `${mode}: toggle icon matches the stored state`);
        if (js) check((await errs(page)).length === 0, `${mode}: no page errors after toggle (${JSON.stringify(await errs(page))})`);
        await page.close();
        // 2. copy
        page = await open(js);
        await clickAndWait(page, 'form[action$="/copy"] button');
        state = await getJson('/state');
        check(state.hits.filter((h) => h.startsWith('copy')).length === 1 && state.rows.length === 2, `${mode}: copy made exactly one more row`);
        check((await page.$$('form[action$="/toggle"]')).length === 2, `${mode}: the list shows both rows`);
        if (js) check((await errs(page)).length === 0, `${mode}: no page errors after copy (${JSON.stringify(await errs(page))})`);
        await page.close();
        // 3. a wrong token is refused and nothing changes
        page = await open(js);
        await page.$eval('form[action$="/copy"] [name=_token]', (i) => { i.value = 'wrong'; });
        const [answer] = await Promise.all([page.waitForNavigation({waitUntil: 'networkidle0'}), page.click('form[action$="/copy"] button')]);
        state = await getJson('/state');
        check(answer?.status() === 403 && state.rows.length === 1, `${mode}: wrong token gives 403 and changes nothing (status ${answer?.status()})`);
        await page.close();
    }
} finally {
    await browser.close();
}
if (failures.length) { console.error(`${failures.length} check(s) failed`); process.exit(1); }
console.log('browser regression passed');
