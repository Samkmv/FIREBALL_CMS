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
const scratch = mkdtempSync(path.join(temp, 'block-editor-'));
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
        const response = await send('script.evaluate', {expression: '(' + expression.toString() + ')()', awaitPromise: true, target: {context}});
        assert.equal(response.type, 'success', JSON.stringify(response.exceptionDetails));
        return response.result.value;
    };

    const page = path.join(scratch, 'editor.html');
    writeFileSync(page, execFileSync(php, ['-n', path.join(tests, 'block_editor_fixture.php')]));
    await send('browsingContext.setViewport', {context, viewport: {width: 1440, height: 900}});
    await send('browsingContext.navigate', {context, url: pathToFileURL(page).href, wait: 'complete'});

    const editing = await evaluate(() => {
        const editor = document.querySelector('#post-editor').__fireballEditor2;
        const api = window.FireballEditor2;
        const check = (condition, message) => { if (!condition) throw new Error(message); };
        const rich = () => editor.state.blocks.find(block => block.id === 'intro').data.html;
        check(editor.state.blocks.length === 3, 'Saved snapshot is loaded');
        const detached = document.createElement('template');
        detached.innerHTML = rich();
        editor.ui.searchInput.value = 'cat';
        editor.ui.searchInput.dispatchEvent(new Event('input', {bubbles: true}));
        editor.ui.replaceInput.value = '$& <kitten>';
        editor.root.querySelector('[data-editor-replace-one]').click();
        detached.innerHTML = rich();
        check(detached.content.querySelector('a').getAttribute('href') === '/cat', 'A link destination survives a replacement');
        check(detached.content.querySelector('a').textContent === '$& <kitten>', 'The replacement is literal text');
        check(detached.content.querySelector('b').textContent === 'cat', 'One replacement changes only one occurrence');
        editor.ui.replaceInput.value = 'dog';
        editor.root.querySelector('[data-editor-replace-all]').click();
        detached.innerHTML = rich();
        check(detached.content.textContent === '$& <kitten> dog dog', 'All remaining matches, including inline spans, are replaced');
        check(detached.content.querySelector('b').textContent === 'dog', 'Formatting stays on the replaced word');
        editor.undo();
        check(rich().includes('<b>cat</b>'), 'Replace can be undone');
        editor.redo();
        check(rich().includes('<b>dog</b>'), 'Replace can be redone');

        editor.selectBlock('list', null, true);
        const initialItems = editor.activeBlock().data.items.slice();
        const style = editor.root.querySelector('[data-editor-block-style]');
        check(style.value === 'bulletList', 'The toolbar shows the active block type');
        style.value = 'orderedList';
        style.dispatchEvent(new Event('change', {bubbles: true}));
        check(JSON.stringify(editor.activeBlock().data.items) === JSON.stringify(initialItems), 'Changing list type keeps all text and formatting');
        editor.root.querySelector('[data-editor-convert="checklist"]').click();
        check(editor.activeBlock().data.items[1].text === 'Второй пункт', 'The checklist keeps separate items');
        editor.convertActiveBlock('h3');
        check(editor.activeBlock().data.html === initialItems.join('<br>'), 'A heading keeps long formatted text');
        editor.selectBlock('gallery', null, true);
        check(style.disabled && editor.root.querySelector('[data-editor-convert="quote"]').disabled, 'Text formatting cannot overwrite media');
        editor.convertActiveBlock('text');
        check(editor.activeBlock().type === 'gallery', 'Media type is preserved');

        const added = editor.addBlock('text', 'gallery', {html: 'Сохраняемый текст'});
        editor.moveBlock(added.id, -1);
        editor.confirmRemoveBlocks([added.id]);
        editor.root.querySelector('[data-editor-delete-confirm]').click();
        check(!editor.state.blocks.some(block => block.id === added.id), 'A deleted block is removed');
        editor.undo();
        const snapshot = api.importer.extractSnapshot(editor.textarea.value, api);
        check(snapshot.blocks[2].id === added.id && snapshot.blocks[2].data.html === 'Сохраняемый текст', 'Insertion, move and undo survive serialization');

        const table = editor.addBlock('table', '', {rows: [['One'], ['Two'], ['Three']]});
        const rows = editor.ui.inspector.querySelector('[data-editor-setting="table.rows"]');
        rows.value = '1';
        rows.dispatchEvent(new Event('input', {bubbles: true}));
        check(table.data.rows[2][0] === 'Three', 'An intermediate row count does not remove any cells');
        rows.value = '10';
        rows.dispatchEvent(new Event('change', {bubbles: true}));
        check(table.data.rows.length === 10 && table.data.rows[2][0] === 'Three', 'The committed size keeps the original rows');
        editor.undo();
        check(editor.activeBlock().data.rows.length === 3, 'A table resize is a single undo step');

        const original = editor.textarea.value;
        editor.textarea.value = '<p>Нужный текст</p><template data-fb-editor-state="2">e30=</template>';
        check(editor.readInitialState().blocks[0].data.html === 'Нужный текст', 'A malformed snapshot falls back to the available HTML');
        editor.textarea.value = original;
        window.clearTimeout(editor.autosaveTimer);
        return 'editing verified';
    });
    assert.equal(editing, 'editing verified');

    await send('browsingContext.setViewport', {context, viewport: {width: 390, height: 844}});
    const saved = await evaluate(async () => {
        const post = document.querySelector('#post-editor').__fireballEditor2;
        const kb = document.querySelector('#kb-editor').__fireballEditor2;
        const check = (condition, message) => { if (!condition) throw new Error(message); };
        const pointer = (name, id = 5) => new PointerEvent(name, {bubbles: true, pointerId: id, pointerType: 'touch'});
        const originalHit = document.elementFromPoint;
        const before = post.state.blocks.map(block => block.id).join(',');
        const target = post.ui.canvas.querySelector('[data-block-id="list"]');
        const source = post.ui.canvas.querySelector('[data-block-id="intro"]');
        const handle = source.querySelector('[data-editor-drag-handle]');
        handle.setPointerCapture = () => {};
        document.elementFromPoint = () => target;
        handle.dispatchEvent(pointer('pointerdown'));
        handle.dispatchEvent(pointer('pointermove', 8));
        check(!target.matches('.is-drag-target-after, .is-drag-target-before'), 'A second touch does not change the drop target');
        handle.dispatchEvent(pointer('pointermove'));
        handle.dispatchEvent(pointer('pointercancel'));
        check(!post.pointerDrag && !document.querySelector('.fb-editor2-block--ghost'), 'Cancel removes the drag ghost');
        check(post.state.blocks.map(block => block.id).join(',') === before, 'Cancelled touch does not reorder');
        handle.dispatchEvent(pointer('pointerdown'));
        handle.dispatchEvent(pointer('pointermove'));
        document.elementFromPoint = () => document.body;
        handle.dispatchEvent(pointer('pointerup'));
        check(post.state.blocks.map(block => block.id).join(',') === before, 'Release outside the editor does not reorder');
        document.elementFromPoint = originalHit;

        const form = post.form;
        const applied = [];
        const notices = [];
        window.alert = (message) => notices.push(message);
        form.addEventListener('submit', event => {
            if (!event.defaultPrevented) applied.push(new FormData(form).get('is_published'));
            event.preventDefault();
        });
        let finishUpload;
        window.fetch = () => new Promise(resolve => { finishUpload = resolve; });
        const upload = post.uploadGalleryLocalImages('gallery', [new File(['fixture'], 'picture.png', {type: 'image/png'})]);
        post.selectBlock('list', null, true);
        form.requestSubmit(form.querySelector('[data-editor-submit="publish"]'));
        check(notices.length === 1 && applied.length === 0, 'Publishing waits for the gallery upload');
        finishUpload({ok: true, json: async () => ({status: 'success', url: '/uploads/fixture.png'})});
        await upload;
        check(post.activeId === 'list' && post.state.blocks.find(block => block.id === 'gallery').data.items.length === 1, 'The completed upload does not switch the active block');
        window.clearTimeout(post.autosaveTimer);
        form.requestSubmit(form.querySelector('[data-editor-submit="publish"]'));
        form.requestSubmit(form.querySelector('[data-editor-submit="draft"]'));
        check(applied.join(',') === '1,0', 'The submission uses the actual publish or draft button');

        const slug = kb.form.elements.namedItem('slug');
        const checkbox = kb.form.elements.namedItem('is_published');
        slug.value = 'changed-guide';
        slug.dispatchEvent(new Event('input', {bubbles: true}));
        checkbox.checked = false;
        checkbox.dispatchEvent(new Event('change', {bubbles: true}));
        check(post.localStorageKey() !== kb.localStorageKey(), 'Knowledge base and post draft keys are distinct for the same ID');
        window.dispatchEvent(new PageTransitionEvent('pagehide'));
        const stored = JSON.parse(localStorage.getItem(kb.localStorageKey()));
        check(stored.fields.slug === 'changed-guide' && stored.fields.is_published === false, 'Navigation saves standalone form settings');
        check(!('needCSRFToken' in JSON.parse(localStorage.getItem(post.localStorageKey())).fields), 'Draft storage excludes the form token');
        slug.value = 'guide';
        checkbox.checked = true;
        kb.restoreLocalDraft();
        check(kb.ui.recoveryDialog.open, 'A draft with only settings changed is recoverable');
        kb.root.querySelector('[data-editor-recovery-restore]').click();
        check(slug.value === 'changed-guide' && !checkbox.checked, 'Recovery restores text fields and switch values');
        kb.setMode('structure');
        check(kb.root.dataset.editorMode === 'structure' && !kb.editorCommands().some(command => command.id === 'publish'), 'Standalone editor commands match the available UI');
        let standaloneSubmit = false;
        kb.form.addEventListener('submit', event => { standaloneSubmit = true; event.preventDefault(); });
        kb.editorCommands().find(command => command.id === 'save').run();
        check(standaloneSubmit, 'The standalone Save command submits the form');
        window.clearTimeout(kb.localSaveTimer);

        let finishAutosave;
        window.fetch = (url, options) => {
            check(url === '/fixture/autosave' && options.body.get('content').includes('data-fb-editor-state'), 'Autosave sends the current serialized document');
            return new Promise(resolve => { finishAutosave = resolve; });
        };
        post.markDirty();
        const autosave = post.autosave(true);
        form.requestSubmit(form.querySelector('[data-editor-submit="publish"]'));
        check(applied.length === 2, 'Publishing waits for the in-flight autosave');
        finishAutosave({ok: true, json: async () => ({status: 'success', id: 42, edit_url: '/fixture/edit/42'})});
        await autosave;
        check(form.elements.namedItem('autosave_post_id').value === '42' && applied.join(',') === '1,0,1',
            'The final publish uses the autosaved ID and the original submit button');
        return 'saving verified';
    });
    assert.equal(saved, 'saving verified');
    console.log('PASS Firefox: block editing, search, conversion, touch cancellation, media upload, submission and draft recovery.');
} finally {
    socket?.close();
    if (browser.pid && browser.exitCode === null && browser.signalCode === null) browser.kill();
    await exited;
    rmSync(scratch, {recursive: true, force: true});
}
