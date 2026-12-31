import assert from 'node:assert/strict';
import {writeFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {pathToFileURL} from 'node:url';

const [port, fixtures, artifacts] = process.argv.slice(2);
const socket = new WebSocket(`ws://127.0.0.1:${port}/session`);
await new Promise((ok, fail) => {
    socket.addEventListener('open', ok, {once: true});
    socket.addEventListener('error', fail, {once: true});
});
const pending = new Map();
let next = 0;
socket.addEventListener('message', ({data}) => {
    const reply = JSON.parse(data);
    const call = pending.get(reply.id);
    if (!call) return;
    pending.delete(reply.id);
    if (reply.type === 'error') call.reject(new Error(reply.message));
    else call.resolve(reply.result);
});
socket.addEventListener('close', () => {
    for (const call of pending.values()) call.reject(new Error('Firefox disconnected'));
});
function send(method, params) {
    return new Promise((resolve, reject) => {
        pending.set(++next, {resolve, reject});
        socket.send(JSON.stringify({id: next, method, params}));
    });
}

let context;
const run = async (code) => {
    const reply = await send('script.evaluate', {target: {context},
        expression: `JSON.stringify((() => {${code}})())`, awaitPromise: false});
    assert.equal(reply.type, 'success', JSON.stringify(reply.exceptionDetails));
    return JSON.parse(reply.result.value);
};
async function load(page, theme, fragment = '') {
    const url = pathToFileURL(resolve(fixtures, `${page}-${theme}.html`)).href + fragment;
    await send('browsingContext.navigate', {context, url, wait: 'complete'});
}
async function screenshot(file) {
    if (!artifacts) return;
    await run('window.scrollTo(0, 0); return true;');
    const {data} = await send('browsingContext.captureScreenshot', {context});
    await writeFile(resolve(artifacts, file), Buffer.from(data, 'base64'));
}

async function checkPills(wrapperSelector) {
    const state = await run(`
        const wrapper = document.querySelector(${JSON.stringify(wrapperSelector)});
        const tabs = [...wrapper.querySelectorAll('.nav-link')];
        const fills = tabs.map(tab => getComputedStyle(tab).backgroundColor);
        return {
            visible: wrapper.getClientRects().length > 0,
            borderless: getComputedStyle(wrapper).borderTopWidth === '0px',
            rounded: tabs.every(tab => {
                const style = getComputedStyle(tab);
                return style.borderTopWidth === '0px' && parseFloat(style.borderTopLeftRadius) >= tab.offsetHeight / 2;
            }),
            differentFills: new Set(fills).size === 2,
        };
    `);
    assert.deepEqual(state, {visible: true, borderless: true, rounded: true, differentFills: true});
}

async function checkServerSpacing() {
    const gap = await run(`
        const metrics = document.querySelector('[data-vpn-v2-server-metrics]');
        const list = metrics.previousElementSibling;
        const table = [...list.children].find(element => element.getClientRects().length > 0);
        return metrics.getBoundingClientRect().top - table.getBoundingClientRect().bottom;
    `);
    assert.ok(gap >= 20, `Server metrics are only ${gap}px below the server list`);
}

try {
    await send('session.new', {capabilities: {alwaysMatch: {acceptInsecureCerts: false}}});
    ({context} = await send('browsingContext.create', {type: 'tab'}));
    for (const theme of ['light', 'dark']) {
        for (const width of [320, 390, 768, 1024, 1440, 1600]) {
            await send('browsingContext.setViewport', {context, viewport: {width, height: 1000}});
            for (const page of ['overview', 'directory', 'group', 'inventory', 'settings', 'monitoring']) {
                await load(page, theme);
                const layout = await run(`
                    const visible = (el) => !!el && el.getClientRects().length > 0;
                    return {
                        viewport: innerWidth, actual: document.documentElement.scrollWidth,
                        desktop: visible(document.querySelector('[data-vpn-desktop-nav]')),
                        mobile: visible(document.querySelector('[data-vpn-mobile-nav]')),
                        theme: document.documentElement.dataset.bsTheme,
                        globalBottom: visible(document.querySelector('.fb-mobile-nav')),
                        content: document.querySelector('.fb-vpn-control-content').clientWidth,
                        scrollable: document.querySelector('.fb-vpn-control-content').scrollWidth,
                        foreground: getComputedStyle(document.body).color,
                        escapees: [...document.querySelectorAll('.fb-vpn-control-content *')]
                            .filter(e => e.getBoundingClientRect().right > innerWidth + 1)
                            .slice(-5).map(e => e.className.toString()).join(', '),
                    };
                `);
                assert.ok(layout.actual <= layout.viewport + 1, `${page} ${theme} ${width}: ${layout.actual}px document (${layout.escapees})`);
                assert.ok(layout.scrollable <= layout.content + 1, `${page} ${theme} ${width}: ${layout.scrollable}px content`);
                const foreground = (layout.foreground.match(/\d+/g) || []).slice(0, 3).map(Number);
                assert.ok(theme === 'dark' ? foreground.every(value => value > 150) : foreground.every(value => value < 100),
                    `Wrong foreground for ${theme}: ${layout.foreground}`);
                assert.equal(layout.theme, theme);
                assert.equal(layout.desktop, width >= 1440);
                assert.notEqual(layout.desktop, layout.mobile);
                assert.equal(layout.globalBottom, width < 992);
            }
            await load('overview', theme);
            const summary = await run(`
                const menu = document.querySelector('[data-vpn-mobile-nav]');
                if (menu.getClientRects().length) menu.querySelector('summary').click();
                const nav = menu.open ? menu : document.querySelector('[data-vpn-desktop-nav]');
                const sections = [...menu.querySelectorAll('.fb-vpn-control-nav-section')];
                const openCount = sections.filter(e => e.open).length;
                let mobileNetwork = false;
                let headingsVisible = false;
                if (menu.open) {
                    const navBounds = menu.querySelector('nav').getBoundingClientRect();
                    headingsVisible = sections.every(section => section.querySelector('summary').getBoundingClientRect().bottom <= navBounds.bottom);
                    sections[1].querySelector('summary').click();
                    mobileNetwork = sections[1].querySelector('a').getClientRects().length > 0;
                }
                return {
                    headings: [...nav.querySelectorAll('.fb-vpn-control-nav-heading')].map(e => e.textContent.trim()),
                    hrefs: [...nav.querySelectorAll('a')].map(e => e.getAttribute('href')),
                    mobile: menu.open, openCount, mobileNetwork, headingsVisible,
                    menuHeight: nav.querySelector('nav').clientHeight,
                    expiring: [...document.querySelectorAll('[aria-labelledby="vpn-dashboard-expirations"] li > a')]
                        .map(a => [a.getAttribute('href'), a.textContent.trim()]),
                    online: document.querySelector('[data-vpn-online-value]').textContent.trim(),
                    warning: document.querySelector('[data-vpn-online-hint]').textContent.includes('1'),
                };
            `);
            assert.equal(summary.headings.length, 3);
            assert.equal(summary.openCount, 1);
            if (summary.mobile) {
                assert.equal(summary.mobileNetwork, true);
                assert.equal(summary.headingsVisible, true);
                assert.ok(summary.menuHeight <= 420);
            }
            assert.deepEqual(summary.expiring, [
                ['/admin/plugins/vpn-manager-v2/subscriptions/11', 'Тестовая подписка'],
                ['/admin/plugins/vpn-manager-v2/subscriptions/12', 'Подписка без названия'],
            ]);
            for (const path of ['balancers', 'external-sources', 'native-xray', 'monitoring', 'recovery', 'backups']) {
                assert.ok(summary.hrefs.includes('/admin/plugins/vpn-manager-v2/' + path));
            }
            assert.equal(summary.online, '12');
            assert.equal(summary.warning, true);

            await load('group', theme);
            const operations = await run(`
                const group = document.querySelector('[data-vpn-group-editor]');
                const shown = () => [...group.querySelectorAll('[data-vpn-group-panel]:not([hidden])')].map(e => e.dataset.vpnGroupPanel);
                const select = group.querySelector('[data-vpn-group-select]');
                const change = (el) => el.dispatchEvent(new Event('change', {bubbles:true}));
                const pick = (key) => {
                    if (select.getClientRects().length) { select.value = key; change(select); }
                    else group.querySelector('[data-vpn-group-tab="' + key + '"]').click();
                };
                const initial = shown();
                const tablistVisible = !!group.querySelector('[role="tablist"]').getClientRects().length;
                const pickerExclusive = tablistVisible !== !!select.getClientRects().length;
                const member = group.querySelector('[data-vpn-member-choice]');
                member.value = 'server:3';
                change(member);
                group.querySelector('[data-vpn-member-add]').click();
                const list = group.querySelector('[data-vpn-member-list]');
                list.lastElementChild.querySelector('[data-vpn-member-move="-1"]').click();
                list.lastElementChild.querySelector('[data-vpn-member-remove]').click();
                const members = [...list.children].map(e => e.dataset.vpnMemberKey);
                pick('settings');
                const form = group.querySelector('form[data-vpn-balancer-form]');
                form.elements.name.value = 'Европа — черновик';
                pick('plans');
                group.querySelector('input[name="plans[]"][value="3"]').click();
                pick('routing');
                const roscom = group.querySelector('#vpn-group-routing-panel').textContent.includes('RoscomVPN');
                const policy = group.querySelector('#vpn-group-routing-panel').textContent.includes('leastPing');
                pick('external');
                const hiddenSave = group.querySelector('[data-vpn-group-save]').hidden;
                const fold = group.querySelector('#balancer-external-sources details');
                fold.querySelector('summary').click();
                const externalEndpoints = [...fold.querySelectorAll('form')].map(e => e.getAttribute('action'));
                pick('settings');
                const formData = new FormData(form);
                return {initial, members, roscom, policy, pickerExclusive, hiddenSave, externalEndpoints,
                    savedName: formData.get('name'), assigned: formData.getAll('plans[]'), on: formData.get('is_enabled'),
                    panel: formData.get('ui_panel'), serialized: formData.get('members'), csrf: formData.get('csrf')};
            `);
            assert.deepEqual(operations.initial, ['connections']);
            assert.equal(operations.pickerExclusive, true, 'Show one group navigation control at a time');
            assert.deepEqual(operations.members, ['server:1', 'server:3']);
            assert.equal(operations.savedName, 'Европа — черновик');
            assert.deepEqual(operations.assigned, ['2', '3']);
            assert.equal(operations.on, '1');
            assert.equal(operations.csrf, 'fixture');
            assert.equal(operations.panel, 'settings');
            assert.equal(operations.serialized, 'server:1:2\nserver:3');
            assert.ok(operations.hiddenSave && operations.roscom && operations.policy);
            assert.deepEqual(operations.externalEndpoints, ['/admin/plugins/vpn-manager-v2/balancers/1/external/subscription',
                '/admin/plugins/vpn-manager-v2/balancers/1/external/connection']);
            console.log(`PASS ${theme} at ${width}px`);
        }
    }

    await send('browsingContext.setViewport', {context, viewport: {width: 390, height: 1000}});
    await load('overview-manual', 'dark');
    const manual = await run(`
        const polls = window.vpnFixtureRequests.filter(url => url.includes('/metrics') || url.includes('/online/data'));
        document.querySelector('[data-vpn-v2-refresh-metrics]').click();
        return {saved: polls.length && polls.every(url => url.includes('saved=1')),
            requested: window.vpnFixtureRequests.some(url => url.includes('refresh=1'))};
    `);
    assert.deepEqual(manual, {saved: true, requested: true});
    await load('monitoring', 'dark');
    const monitoring = await run(`
        const details = document.querySelector('#vpn-monitor-17');
        details.open = true;
        const form = details.querySelector('form');
        return {mode: form.elements.mode.value, port: form.elements.socks_port.value,
            action: form.getAttribute('action'), csrf: new FormData(form).get('csrf'),
            fits: document.documentElement.scrollWidth <= innerWidth + 1};
    `);
    assert.deepEqual(monitoring, {mode: 'agent', port: '10880',
        action: '/admin/plugins/vpn-manager-v2/monitoring/17/save', csrf: 'fixture', fits: true});
    await load('edit', 'dark', '#balancer-source-edit');
    const edit = await run(`
        const panel = document.querySelector('#vpn-group-external');
        const editor = document.querySelector('#balancer-source-edit form');
        const formsInForms = document.querySelectorAll('form form').length;
        return {opened: !panel.hidden, preview: editor.getAttribute('action'), fields: [...new FormData(editor).keys()], formsInForms};
    `);
    assert.deepEqual(edit, {opened: true, preview: '/admin/plugins/vpn-manager-v2/balancers/1/external/5/preview',
        fields: ['csrf', 'name', 'source'], formsInForms: 0});
    await load('preview', 'dark', '#balancer-source-edit');
    assert.equal(await run(`return new FormData(document.querySelector('#balancer-source-edit form')).get('nonce');`), 'preview-fixture');
    await load('new', 'dark');
    assert.equal(await run(`return document.querySelector('[data-vpn-group-panel]:not([hidden])').dataset.vpnGroupPanel;`), 'settings');
    await load('inventory', 'dark');
    const inventory = await run(`
        const item = [...document.querySelectorAll('[data-admin-post-actions-dropdown]')].find(e => e.getClientRects().length);
        item.querySelector('button').click();
        return [...item.querySelectorAll('.dropdown-menu.show a')].map(e => e.getAttribute('href'));
    `);
    assert.ok(inventory.includes('/admin/plugins/vpn-manager-v2/balancers/1#balancer-external-sources'));
    assert.ok(inventory.includes('/admin/plugins/vpn-manager-v2/balancers/1?edit_source=5#balancer-source-edit'));

    await load('settings', 'dark', '#vpnXrayTitle');
    assert.equal(await run(`return document.querySelector('#vpnXrayTitle').closest('details').open;`), true);
    await load('settings', 'dark', '#server-health');
    assert.deepEqual(await run(`
        const form = document.querySelector('[data-vpn-v2-settings-form]');
        return {
            groups: form.querySelectorAll('.fb-vpn-settings-group').length,
            healthOpen: form.querySelector('details#server-health').open,
            healthInput: new FormData(form).get('server_check_interval_minutes'),
        };
    `), {groups: 3, healthOpen: true, healthInput: '10'});
    await load('group', 'dark');
    await screenshot('balancer-mobile.png');
    await load('inbounds', 'dark');
    await checkPills('.fb-vpn-area-nav');
    await screenshot('inbounds-mobile-tabs.png');
    await load('servers', 'dark');
    await checkServerSpacing();
    await load('overview', 'dark');
    await run(`document.querySelector('[data-vpn-mobile-nav] > summary').click(); return true;`);
    await screenshot('overview-mobile-navigation.png');
    for (const [width, showCards] of [[1324, true], [1600, false]]) {
        await send('browsingContext.setViewport', {context, viewport: {width, height: 1000}});
        await load('inventory', 'light');
        const presentation = await run(`
            const inventory = document.querySelector('.fb-vpn-source-inventory');
            return ['.admin-mobile-table-cards', '.admin-table-component__scroll'].map(
                selector => inventory.querySelector(selector).getClientRects().length > 0
            );
        `);
        assert.deepEqual(presentation, [showCards, !showCards]);
    }
    await load('group', 'light');
    await checkPills('.fb-vpn-group-navigation');
    await send('browsingContext.setViewport', {context, viewport: {width: 1440, height: 1000}});
    await load('servers', 'light');
    await checkServerSpacing();
    await screenshot('servers-desktop.png');
    await load('overview', 'light');
    await screenshot('overview-desktop.png');
    console.log('PASS deep links, source actions, CSRF, collapsed settings and group creation');
} finally {
    if (context) await send('browsingContext.close', {context}).catch(() => {});
    await send('session.end', {}).catch(() => {});
    socket.close();
}
