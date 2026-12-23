// Real recovery template and script; all panel/queue responses are isolated fixtures.
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.FIREBALL_PLAYWRIGHT_MODULE || 'playwright');
const root = path.resolve(__dirname, '../../..');
const php = process.env.FIREBALL_PHP || 'php';
const artifacts = path.join(root, 'tests', 'artifacts', 'vpn-recovery-resume');
const fixture = unchecked => {
    const html = execFileSync(php, [path.join(__dirname, 'server_recovery_fixture.php'), ...(unchecked ? ['--unchecked'] : [])], {encoding: 'utf8'});
    assert(!/Warning:|Fatal error:/i.test(html), 'The recovery view emitted a PHP diagnostic');
    return html;
};
(async () => {
    const browser = await chromium.launch({headless: true});
    try {
        fs.mkdirSync(artifacts, {recursive: true});
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        let unchecked = true;
        let rejectApply = false;
        let rejectRetry = false;
        let batchMode = false;
        let cancelled = false;
        let manualSteps = 0;
        const runId = 'a'.repeat(32);
        let requests = [];
        await page.route('https://vpn.test/**', async route => {
            const url = new URL(route.request().url());
            if (url.pathname.startsWith('/assets/')) return route.fulfill({path: path.join(root, 'public', url.pathname)});
            if (url.pathname.endsWith('/preview')) {
                const body = route.request().postData();
                assert(body.includes('name="needCSRFToken"\r\n\r\nfixture'));
                assert(body.includes('name="mapping[10]"\r\n\r\n20'));
                assert(body.includes('name="batch_size"'));
                return route.fulfill({contentType: 'application/json', json: {
                    confirmation: 'preview-confirmation', subscription_count: 2, moving: 1,
                    rows: [{source: 'Прежнее подключение', destination: 'Новая панель', plan_count: 2}],
                }});
            }
            if (url.pathname.endsWith('/apply')) {
                assert(route.request().postData().includes('name="confirmation"\r\n\r\npreview-confirmation'));
                return route.fulfill({status: rejectApply ? 422 : 200,
                    json: rejectApply ? {error: 'Проверьте панель'} : {
                        operation_ids: ['one', 'two'], ...(batchMode ? {queued: true, run_id: runId} : {}),
                    }});
            }
            if (url.pathname.endsWith('/progress')) {
                assert.equal(url.searchParams.get('run'), runId);
                return route.fulfill({json: {operations: [
                    {operation_id:'one', status:'completed', status_label:'Выполнено', processed_count:1, total_count:1,
                        subscription_ids:[11], recovery_results:{11:{status:'completed', status_label:'Выполнено'}}},
                    {operation_id:'two', status:cancelled ? 'cancelled' : manualSteps >= 2 ? 'completed' : 'pending',
                        status_label:cancelled ? 'Отменено' : manualSteps >= 2 ? 'Выполнено' : 'В очереди',
                        processed_count:manualSteps >= 2 ? 1 : 0, total_count:1, subscription_ids:[12]},
                ]}});
            }
            if (url.pathname.endsWith('/stop')) {
                const body = route.request().postData();
                assert(body.includes('name="needCSRFToken"\r\n\r\nfixture') && body.includes(runId));
                cancelled = true;
                return route.fulfill({json: {cancelled: 1}});
            }
            if (url.pathname.endsWith('/process')) {
                const body = route.request().postData();
                const id = /name="operation_id"\r\n\r\n([^\r]+)/.exec(body)[1];
                const retry = body.includes('name="retry"\r\n\r\n1');
                assert(body.includes('name="needCSRFToken"\r\n\r\nfixture'), 'CSRF must accompany every mutation');
                if (batchMode) {
                    assert.equal(id, 'two', 'Only the existing waiting package should be processed');
                    assert(body.includes('name="continue"\r\n\r\n1'));
                    manualSteps++;
                    return route.fulfill({json: {status: manualSteps >= 2 ? 'completed' : 'pending'}});
                }
                requests.push({id, retry});
                if (rejectRetry) return route.fulfill({status: 502, contentType: 'application/json', body: JSON.stringify({error: 'Связь прервана'})});
                const failed = id === 'two' && !retry;
                return route.fulfill({contentType: 'application/json', body: JSON.stringify({subscription_id: id === 'one' ? 11 : 12, status: failed ? 'retry' : 'completed', status_label: failed ? 'Требует повтора' : 'Выполнено', last_error: failed ? 'Панель недоступна' : ''})});
            }
            return route.fulfill({contentType: 'text/html', body: fixture(unchecked)});
        });
        for (const width of [1440, 390]) {
            await page.setViewportSize({width, height: 1000});
            unchecked = true;
            batchMode = false;
            cancelled = false;
            manualSteps = 0;
            await page.goto('https://vpn.test/admin/plugins/vpn-manager-v2/servers/1/recovery');
            await page.addScriptTag({path: path.join(root, 'plugins/vpn-manager-v2/assets/vpn-manager-v2.js')});
            const apply = page.locator('[data-vpn-recovery-apply] button[type="submit"]');
            const preview = page.locator('[data-vpn-recovery-preview-button]');
            assert(await apply.isDisabled(), 'Restoration cannot start before panel inspection');
            assert(await preview.isDisabled());
            const mapping = page.locator('select[name^="mapping["]');
            assert(await mapping.isDisabled());
            unchecked = false;
            await page.reload();
            await page.addScriptTag({path: path.join(root, 'plugins/vpn-manager-v2/assets/vpn-manager-v2.js')});
            assert.equal(await mapping.inputValue(), '20', 'Unique matching replacement is suggested');
            assert(await apply.isDisabled());
            await preview.click();
            const panel = page.locator('[data-vpn-recovery-preview]');
            await panel.waitFor();
            assert((await panel.textContent()).includes('Прежнее подключение → Новая панель'));
            assert(await apply.isEnabled());
            await mapping.dispatchEvent('change');
            assert(await apply.isDisabled(), 'Changing the mapping invalidates approval');
            await preview.click();
            await panel.waitFor();
            assert(await page.locator('#vpn-panel-backups').isVisible());
            await page.screenshot({path: path.join(artifacts, 'recovery-' + width + '.png'), fullPage: true});
            rejectApply = true;
            await apply.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-progress]').textContent === 'Проверьте панель');
            assert(await apply.isDisabled(), 'Approval cannot be reused after an unsuccessful request');
            rejectApply = false; requests = [];
            await preview.click();
            await panel.waitFor();
            await apply.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-progress]').textContent.includes('Готово: 1.'));
            assert.deepEqual(requests, [{id: 'one', retry: false}, {id: 'two', retry: false}], 'Each subscription is processed sequentially');
            for (const text of await page.locator('[data-vpn-recovery-status="12"]').allTextContents()) assert.equal(text, 'Требует повтора', 'Desktop and mobile results both update');
            const retry = page.locator('[data-vpn-recovery-resume][data-retry="1"] button');
            assert(await retry.isEnabled());
            rejectRetry = true;
            await retry.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-progress]').textContent.includes('Готово: 0.'));
            assert(await retry.isEnabled(), 'Network failure must not disable retry permanently');
            rejectRetry = false; requests = [];
            await retry.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-progress]').textContent.includes('Готово: 1. Требуют внимания: 0.'));
            assert.deepEqual(requests, [{id: 'two', retry: true}], 'Retry only failed subscriptions');
            for (const text of await page.locator('[data-vpn-recovery-status="12"]').allTextContents()) assert.equal(text, 'Выполнено');
            assert(await retry.isDisabled());
            batchMode = true; requests = [];
            await preview.click();
            await panel.waitFor();
            await page.locator('[name="batch_size"]').selectOption('25');
            assert(await apply.isDisabled(), 'Changing the batch size invalidates approval');
            await preview.click();
            await panel.waitFor();
            await apply.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-progress]').textContent.includes('1 из 2'));
            assert.deepEqual(requests, [], 'A page reading batch progress must not trigger panel writes');
            assert.equal(manualSteps, 0);
            const summary = page.locator('[data-vpn-recovery-progress]');
            assert((await summary.textContent()).includes('в очереди 1, выполняется 0'));
            await page.screenshot({path: path.join(artifacts, 'queue-' + width + '.png'), fullPage: true});
            const resume = page.locator('[data-vpn-recovery-resume][data-retry="0"] button');
            await resume.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-progress]').textContent.includes('2 из 2'));
            assert.equal(manualSteps, 2, 'Manual continuation must process every slice without cron');
            assert(await resume.isHidden());
            manualSteps = 0;
            await preview.click();
            await panel.waitFor();
            await apply.click();
            const stop = page.locator('[data-vpn-recovery-stop] button');
            await stop.waitFor();
            await stop.click();
            await page.waitForFunction(() => document.querySelector('[data-vpn-recovery-status="12"]').textContent === 'Отменено');
            assert(await stop.isHidden());
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Workflow fits the viewport');
        }
        assert.deepEqual(errors, []);
        console.log('PASS recovery UI at 1440/390px: preview invalidation, legacy processing, scoped retries, background progress, cancellation and mobile status updates');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
