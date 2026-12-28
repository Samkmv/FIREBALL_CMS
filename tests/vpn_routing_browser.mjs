import assert from 'node:assert/strict';
import {writeFile} from 'node:fs/promises';
import {setTimeout as delay} from 'node:timers/promises';
import {pathToFileURL} from 'node:url';
import {resolve} from 'node:path';

const [port, pagePath, outputPath] = process.argv.slice(2);
const webSocket = new WebSocket(`ws://127.0.0.1:${port}/session`);
await new Promise((ok, fail) => {
    webSocket.addEventListener('open', ok, {once: true});
    webSocket.addEventListener('error', fail, {once: true});
});
const tickets = new Map();
let id = 0;
webSocket.addEventListener('message', ({data}) => {
    const message = JSON.parse(data);
    const ticket = tickets.get(message.id);
    if (!ticket) return;
    tickets.delete(message.id);
    if (message.type === 'error') ticket.reject(new Error(message.message));
    else ticket.resolve(message.result);
});
const send = (method, params) => new Promise((resolveReply, reject) => {
    tickets.set(++id, {resolve: resolveReply, reject});
    webSocket.send(JSON.stringify({id, method, params}));
});

let context;
try {
    await send('session.new', {capabilities: {alwaysMatch: {acceptInsecureCerts: false}}});
    ({context} = await send('browsingContext.create', {type: 'tab'}));
    for (const width of [320, 390, 1024, 1440]) {
        await send('browsingContext.setViewport', {context, viewport: {width, height: 900}});
        await send('browsingContext.navigate', {context, url: pathToFileURL(resolve(pagePath)).href, wait: 'complete'});
        await delay(50);
        const result = await send('script.evaluate', {
            target: {context},
            expression: `(() => {
                const form = document.querySelector('[data-vpn-route-editor]');
                const list = form.querySelector('[data-vpn-route-rules]');
                form.querySelector('[data-vpn-route-add]').click();
                const added = list.lastElementChild;
                added.querySelector('[name$="[ports]"]').value = '443';
                added.querySelector('[data-vpn-route-action="up"]').click();
                list.firstElementChild.querySelector('[data-vpn-route-action="remove"]').click();
                const keys = [...new FormData(form)].filter(([name]) => name.endsWith('[ports]')).map(([,value]) => value);
                return JSON.stringify({keys, rules: list.children.length, width: document.documentElement.scrollWidth,
                    viewport: window.innerWidth, focusInRules: list.contains(document.activeElement)});
            })()`,
            awaitPromise: false,
        });
        const state = JSON.parse(result.result.value);
        assert.equal(state.rules, 2, 'The template adds a rule and the remove button detaches a row');
        assert.deepEqual(state.keys, ['443', ''], 'Form data follows the reordered rules');
        assert.equal(state.focusInRules, true, 'Focus remains in the list after removal');
        assert.ok(state.width <= width + 1, `Horizontal overflow at ${width}: ${state.width}`);
        if (width === 390 && outputPath) {
            await send('script.evaluate', {target: {context}, expression: 'window.scrollTo(0, 0)', awaitPromise: false});
            const {data} = await send('browsingContext.captureScreenshot', {context});
            await writeFile(outputPath, Buffer.from(data, 'base64'));
        }
        console.log(`PASS routing editor at ${width} px`);
    }
} finally {
    if (context) await send('browsingContext.close', {context}).catch(() => {});
    await send('session.end', {}).catch(() => {});
    webSocket.close();
}
