import assert from 'node:assert/strict';
import {execFileSync, spawn} from 'node:child_process';
import {once} from 'node:events';
import {mkdirSync, mkdtempSync, rmSync, writeFileSync} from 'node:fs';
import path from 'node:path';
import {fileURLToPath, pathToFileURL} from 'node:url';

const tests = path.dirname(fileURLToPath(import.meta.url));
const php = process.argv[2] ?? 'php';
const firefox = process.argv[3] ?? 'firefox';
const temp = path.join(tests, '.tmp');
mkdirSync(temp, {recursive: true});
const scratch = mkdtempSync(path.join(temp, 'utm-browser-'));
const profile = path.join(scratch, 'profile');
mkdirSync(profile);
writeFileSync(path.join(profile, 'user.js'), [
    'user_pref("browser.startup.homepage_override.mstone", "ignore");',
    'user_pref("network.captive-portal-service.enabled", false);',
    'user_pref("toolkit.telemetry.reportingpolicy.firstRun", false);',
].join('\n'));

const browser = spawn(firefox, [
    '--headless', '--no-remote', '--profile', profile, '--remote-debugging-port', '0', 'about:blank'
], {stdio: ['ignore', 'pipe', 'pipe'], env: {...process.env, TMPDIR: scratch}});
const exited = new Promise(resolve => browser.once('close', resolve));
let socket;
try {
    const url = await new Promise((resolve, reject) => {
        let output = '';
        const timer = setTimeout(() => reject(new Error('Firefox BiDi unavailable: ' + output)), 15000);
        const consume = chunk => {
            output += chunk;
            const match = output.match(/WebDriver BiDi listening on (ws:\/\/[^\s]+)/);
            if (match) {
                clearTimeout(timer);
                resolve(match[1]);
            }
        };
        browser.stdout.on('data', consume);
        browser.stderr.on('data', consume);
        browser.once('error', error => { clearTimeout(timer); reject(error); });
    });
    socket = new WebSocket(url + '/session');
    await once(socket, 'open');

    let id = 0;
    const pending = new Map();
    const errors = [];
    socket.addEventListener('message', ({data}) => {
        const message = JSON.parse(data);
        if (message.method === 'log.entryAdded' && message.params.level === 'error') {
            errors.push(message.params.text);
        }
        if (pending.has(message.id)) {
            pending.get(message.id)(message);
            pending.delete(message.id);
        }
    });
    const send = async (method, params = {}) => new Promise((resolve, reject) => {
        const current = ++id;
        const timer = setTimeout(() => reject(new Error('BiDi timeout: ' + method)), 10000);
        pending.set(current, message => {
            clearTimeout(timer);
            if (message.type === 'error') reject(new Error(method + ': ' + message.message));
            else resolve(message.result);
        });
        socket.send(JSON.stringify({id: current, method, params}));
    });

    await send('session.new', {capabilities: {alwaysMatch: {acceptInsecureCerts: false}}});
    await send('session.subscribe', {events: ['log.entryAdded']});
    const {context} = await send('browsingContext.create', {type: 'tab'});
    const evaluate = async expression => {
        const answer = await send('script.evaluate', {expression, awaitPromise: true, target: {context}});
        assert.equal(answer.type, 'success', JSON.stringify(answer.exceptionDetails));
        return answer.result.value;
    };
    const navigate = async (locale, layout, historyTotal = 1) => {
        const output = execFileSync(php, ['-n', path.join(tests, 'utm_analytics_fixture.php'), locale, layout, String(historyTotal)]);
        const file = path.join(scratch, layout + '-' + locale + '-' + historyTotal + '.html');
        writeFileSync(file, output);
        await send('browsingContext.navigate', {context, url: pathToFileURL(file).href, wait: 'complete'});
    };

    let layouts = 0;
    for (const locale of ['ru', 'en', 'de', 'zh-cn']) {
        for (const layout of ['report', 'dashboard']) {
            await navigate(locale, layout);
            for (const theme of ['dark', 'light']) {
                for (const width of [320, 390, 820, 1200, 1440]) {
                    await send('browsingContext.setViewport', {context, viewport: {width, height: 900}});
                    const checked = await evaluate(`(async () => {
                        document.documentElement.dataset.bsTheme = '${theme}';
                        await document.fonts.ready;
                        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                        const chart = Chart.getChart(document.querySelector('[data-analytics-chart=utm] canvas'));
                        if (!chart || chart.data.datasets.length !== 2 || chart.data.datasets[0].data[1] !== 0) return 'Invalid series';
                        if (!chart.options.plugins.legend.display) return 'Missing legend';
                        if (innerWidth !== ${width} || document.documentElement.scrollWidth > innerWidth + 1) {
                            const protruding = [...document.querySelectorAll('main *')].filter(element => {
                                const bounds = element.getBoundingClientRect();
                                return bounds.width && bounds.right > innerWidth + 1;
                            });
                            return 'Horizontal overflow: ' + [innerWidth, document.documentElement.scrollWidth,
                                ...protruding.slice(0, 8).map(element => {
                                    const bounds = element.getBoundingClientRect();
                                    return element.tagName + '.' + element.className + '(' + element.textContent.trim().slice(0, 40) +
                                        ', ' + Math.round(bounds.left) + ':' + Math.round(bounds.right) + ', ' +
                                        element.closest('section, form')?.id + ')';
                                })].join('/');
                        }
                        if (document.querySelector('[onerror]')) return 'Injected HTML';
                        const history = document.querySelector('#utm-history');
                        if (history) {
                            const wrapper = history.querySelector('.fb-utm-history-scroll');
                            if (history.querySelector('.admin-pagination-nav') || !history.querySelector('.admin-table-info')) return 'Single page footer';
                            if (innerWidth >= 1200) {
                                const table = wrapper.querySelector('table');
                                const page = table.rows[1].cells[1];
                                if (getComputedStyle(wrapper).overflowY !== 'hidden' || wrapper.scrollHeight > wrapper.clientHeight + 1
                                    || wrapper.scrollWidth > wrapper.clientWidth + 1) return 'Unnecessary scrolling in history';
                                if (table.rows[0].cells[1].offsetWidth <= table.rows[0].cells[0].offsetWidth) return 'Page column too narrow';
                                if (page.querySelectorAll('a').length !== 1 || page.textContent.split('/catalog/').length !== 2) return 'Repeated landing page';
                            } else if (getComputedStyle(wrapper).display !== 'none'
                                || history.querySelector('.admin-mobile-table-card__title').textContent.split('/catalog/').length !== 2) {
                                return 'Mobile history card';
                            }
                        }
                        return '';
                    })()`);
                    assert.equal(checked, '', [layout, locale, theme, width].join('/'));
                    layouts++;
                }
            }
        }
    }

    await navigate('ru', 'dashboard');
    assert.equal(await evaluate(`(() => {
        const select = document.querySelector('[data-utm-range]');
        select.value = '30';
        select.dispatchEvent(new Event('change'));
        const source = document.querySelector('[data-utm-sources]').textContent;
        const link = document.querySelector('[data-utm-details]').href;
        if (!source.includes('Search') || !source.includes('50') || !link.includes('period=30')) return '30-day source';
        if (document.querySelector('[data-utm-metric="views"]').textContent !== '24') return '30-day metric';
        select.value = '90';
        select.dispatchEvent(new Event('change'));
        if (document.querySelector('[data-utm-sources-empty]').hidden) return '90-day empty sources';
        return document.querySelector('[data-utm-metric="sessions"]').textContent;
    })()`), '9');

    await navigate('ru', 'report');
    assert.equal(await evaluate(`(async () => {
        const form = document.querySelector('[data-utm-generator]');
        const target = form.querySelector('[data-utm-target]');
        const output = form.querySelector('[data-utm-url]');
        const inputs = [...form.querySelectorAll('[data-utm-target], [data-utm-field]')];
        if (inputs.length !== 7 || inputs.some(input => !document.getElementById(input.getAttribute('aria-describedby'))?.textContent.trim())) {
            return 'Missing field help';
        }
        if (inputs.some(input => !input.placeholder || input.value)) return 'Examples must leave fields empty';
        target.value = 'https://example.test/путь?a=%20&a=2&UTM_SOURCE=old&utm_medium=old&%75tm_source=another#section';
        form.querySelector('[data-utm-field="utm_source"]').value = 'Телеграм';
        form.querySelector('[data-utm-field="utm_id"]').value = '42';
        form.requestSubmit();
        const url = new URL(output.value);
        if (url.hash !== '#section' || !url.search.includes('a=%20&a=2') ||
            url.searchParams.get('utm_source') !== 'Телеграм' || url.searchParams.has('utm_medium') ||
            url.searchParams.has('UTM_SOURCE') || url.searchParams.getAll('utm_source').length !== 1 ||
            url.searchParams.get('utm_id') !== '42') return 'Invalid generation';
        let copied;
        Object.defineProperty(navigator, 'clipboard', {value: {writeText: async value => { copied = value; }}});
        form.querySelector('[data-utm-copy]').click();
        await Promise.resolve();
        if (copied !== output.value) return 'Clipboard mismatch';
        target.value = 'ftp://example.test/';
        form.requestSubmit();
        return form.querySelector('[data-utm-result]').hidden ? 'ok' : 'Invalid protocol accepted';
    })()`), 'ok');

    await navigate('ru', 'report', 21);
    assert.equal(await evaluate(`(() => {
        const history = document.querySelector('#utm-history');
        const wrapper = history.querySelector('.fb-utm-history-scroll');
        const table = wrapper.querySelector('table');
        const page = table.rows[2].cells[1];
        if (table.tBodies[0].rows.length !== 20) return 'Missing page of visits';
        if (wrapper.scrollHeight > wrapper.clientHeight + 1) return 'Nested vertical scrolling';
        if (!page.textContent.includes('/next-page-1') || !page.querySelector('a').textContent.startsWith('/catalog/')) return 'Distinct landing page lost';
        const pagination = history.querySelector('.admin-pagination-nav');
        return pagination?.querySelector('a[href*="history_page=2"]')?.hash === '#utm-history' ? 'ok' : 'Missing next page';
    })()`), 'ok');

    await navigate('ru', 'tracker');
    assert.equal(await evaluate(`(async () => {
        for (let attempt = 0; attempt < 30 && !window.trackerPayload; attempt++) {
            await new Promise(resolve => setTimeout(resolve, 10));
        }
        return [window.trackerCalls, trackerPayload.utm_source, trackerPayload.utm_medium,
            trackerPayload.utm_campaign, trackerPayload.utm_content, trackerPayload.utm_term, trackerPayload.utm_id].join('/');
    })()`), '1/telegram/social/summer/banner/query/42');
    assert.deepEqual(errors, [], 'Browser emitted JS errors');
    console.log(`PASS: ${layouts} layouts, light/dark, chart periods, generator/copy, XSS and one tracker call.`);
} finally {
    socket?.close();
    if (browser.pid && browser.exitCode === null && browser.signalCode === null) browser.kill();
    await exited;
    rmSync(scratch, {recursive: true, force: true});
}
