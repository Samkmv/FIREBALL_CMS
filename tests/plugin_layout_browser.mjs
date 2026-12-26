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
const scratch = mkdtempSync(path.join(temp, 'plugin-layout-'));
const profile = path.join(scratch, 'profile');
mkdirSync(profile);
writeFileSync(path.join(profile, 'user.js'), [
    'user_pref("browser.startup.homepage_override.mstone", "ignore");',
    'user_pref("browser.startup.page", 0);',
    'user_pref("browser.shell.checkDefaultBrowser", false);',
    'user_pref("network.captive-portal-service.enabled", false);',
    'user_pref("network.connectivity-service.enabled", false);',
    'user_pref("toolkit.telemetry.reportingpolicy.firstRun", false);',
].join('\n'));

const browser = spawn(firefox, [
    '--headless', '--no-remote', '--profile', profile, '--remote-debugging-port', '0', 'about:blank',
], {stdio: ['ignore', 'pipe', 'pipe'], env: {...process.env, TMPDIR: scratch}});
const exited = new Promise(resolve => browser.once('close', resolve));
let socket;

try {
    const url = await new Promise((resolve, reject) => {
        let output = '';
        const timer = setTimeout(() => reject(new Error('Firefox did not start BiDi.\n' + output)), 15000);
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
        browser.once('exit', code => { clearTimeout(timer); reject(new Error('Firefox exited (' + code + ').\n' + output)); });
    });

    socket = new WebSocket(url + '/session');
    await once(socket, 'open');
    let id = 0;
    const pending = new Map();
    socket.addEventListener('message', ({data}) => {
        const response = JSON.parse(data);
        const reply = pending.get(response.id);
        if (reply) {
            pending.delete(response.id);
            reply(response);
        }
    });
    const send = (method, params = {}) => new Promise((resolve, reject) => {
        const current = ++id;
        const timer = setTimeout(() => {
            pending.delete(current);
            reject(new Error('BiDi timeout: ' + method));
        }, 12000);
        pending.set(current, response => {
            clearTimeout(timer);
            if (response.type === 'error') reject(new Error(method + ': ' + response.message));
            else resolve(response.result);
        });
        socket.send(JSON.stringify({id: current, method, params}));
    });
    await send('session.new', {capabilities: {alwaysMatch: {acceptInsecureCerts: false}}});
    const {context} = await send('browsingContext.create', {type: 'tab'});
    const evaluate = async expression => {
        const response = await send('script.evaluate', {expression, awaitPromise: true, target: {context}});
        assert.equal(response.type, 'success', JSON.stringify(response.exceptionDetails));
        return response.result.value;
    };

    const widths = [320, 375, 390, 576, 767, 768, 820, 834, 991, 992, 1024, 1199, 1200, 1440, 1920, 2560];
    let checked = 0;
    for (const screen of ['plugins', 'plugin_catalog']) {
        for (const locale of ['ru', 'en', 'de', 'zh-cn']) {
            const page = path.join(scratch, screen + '-' + locale + '.html');
            writeFileSync(page, execFileSync(php, ['-n', path.join(tests, 'plugin_layout_fixture.php'), locale, screen]));
            await send('browsingContext.navigate', {context, url: pathToFileURL(page).href, wait: 'complete'});
            for (const theme of ['dark', 'light']) {
                for (const width of widths) {
                    await send('browsingContext.setViewport', {context, viewport: {width, height: 900}});
                    const failure = await evaluate(`(async () => {
                        document.documentElement.dataset.bsTheme = '${theme}';
                        document.documentElement.style.fontSize = '${locale === 'de' ? '125%' : '100%'}';
                        for (const details of document.querySelectorAll('.fb-plugin-details')) details.open = true;
                        await document.fonts.ready;
                        const heading = document.querySelector('.fb-page-heading').getBoundingClientRect();
                        const header = document.querySelector('.fb-page-header').getBoundingClientRect();
                        const title = document.querySelector('.fb-page-title');
                        const actions = document.querySelectorAll('.fb-page-actions .btn');
                        if (innerWidth !== ${width} || !getComputedStyle(document.documentElement).getPropertyValue('--fb-space-4')) return 'Incorrect fixture viewport or CSS';
                        if (actions.length !== ${screen === 'plugins' ? 4 : 2}) return 'Missing header actions';
                        if (title.scrollWidth > title.clientWidth + 1) return 'Title overflows';
                        for (const action of actions) {
                            const bounds = action.getBoundingClientRect();
                            if (bounds.left < header.left - 1 || bounds.right > header.right + 1) {
                                return 'Header action overflows: ' + action.textContent.trim() + ' (' + bounds.right + ' > ' + header.right + ')';
                            }
                            if (bounds.left < heading.right - 1 && bounds.right > heading.left + 1
                                && bounds.top < heading.bottom - 1 && bounds.bottom > heading.top + 1) return 'Header action overlaps title';
                        }
                        for (const element of document.querySelectorAll('.fb-plugin-card-heading h2, .fb-plugin-card-heading code, .fb-plugin-version-strip strong, .fb-plugin-update-state, .fb-plugin-card-actions .btn, .fb-plugin-details-body')) {
                            if (element.scrollWidth > element.clientWidth + 1) return 'Card overflow: ' + element.className + ' ' + element.textContent.trim();
                        }
                        const cards = [...document.querySelectorAll('.fb-plugin-card')];
                        const close = (a, b) => Math.abs(a - b) <= 1;
                        for (const [index, card] of cards.entries()) {
                            const cardBounds = card.getBoundingClientRect();
                            const footer = card.querySelector('.fb-plugin-card-actions').getBoundingClientRect();
                            const buttons = [...card.querySelectorAll('.fb-plugin-card-actions .btn')].map(button => button.getBoundingClientRect());
                            if (buttons.some(button => button.height < 43 || button.left < footer.left - 1 || button.right > footer.right + 1)) return 'Card button size or alignment: ' + card.id + ' ' + JSON.stringify(buttons);
                            if (buttons.length === 1 && !close(buttons[0].width, footer.width)) return 'Single action does not fill the footer';
                            for (const [position, button] of buttons.entries()) {
                                for (const other of buttons.slice(position + 1)) {
                                    if (close(button.top, other.top) && (!close(button.height, other.height) || !close(button.width, other.width))) return 'Actions in the same row have different sizes';
                                }
                            }
                            if (cardBounds.width < 29 * parseFloat(getComputedStyle(document.documentElement).fontSize) && buttons.some(button => !close(button.width, footer.width))) return 'Actions do not stack on a narrow card';
                            if ('${screen}' === 'plugins') {
                                for (const other of cards.slice(index + 1)) {
                                    const otherBounds = other.getBoundingClientRect();
                                    if (close(cardBounds.top, otherBounds.top) && !close(footer.bottom, other.querySelector('.fb-plugin-card-actions').getBoundingClientRect().bottom)) return 'Neighboring card actions have different baselines';
                                }
                            }
                        }
                        if (document.documentElement.scrollWidth > innerWidth + 1) {
                            const protruding = [...document.querySelectorAll('main *')].filter(element => {
                                const bounds = element.getBoundingClientRect();
                                return bounds.width && (bounds.left < -1 || bounds.right > innerWidth + 1);
                            });
                            return 'Horizontal page overflow: ' + protruding.slice(0, 4).map(element => element.className).join(', ');
                        }
                        return '';
                    })()`);
                    assert.equal(failure, '', [screen, locale, theme, width].join(' / ') + ': ' + failure);
                    checked++;
                }
            }
        }
    }
    console.log(`PASS ${checked} Firefox layouts from 320 to 2560 px, 4 languages, 2 themes and enlarged text.`);
} finally {
    socket?.close();
    if (browser.pid && browser.exitCode === null && browser.signalCode === null) browser.kill();
    await exited;
    rmSync(scratch, {recursive: true, force: true});
}
