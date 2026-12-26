(function () {
    const form = document.querySelector('[data-utm-generator]');
    if (!form) return;

    const target = form.querySelector('[data-utm-target]');
    const fields = Array.from(form.querySelectorAll('[data-utm-field]'));
    const result = form.querySelector('[data-utm-result]');
    const output = form.querySelector('[data-utm-url]');
    const status = form.querySelector('[data-utm-status]');
    const names = new Set(fields.map((field) => field.dataset.utmField));

    function showStatus(message, invalid = false) {
        status.textContent = message;
        status.hidden = !message;
        status.classList.toggle('text-danger', invalid);
    }

    function buildLink(input) {
        const url = new URL(input);
        if (!/^https?:\/\//i.test(input) || !['http:', 'https:'].includes(url.protocol) || url.username || url.password) {
            throw new TypeError('Expected an HTTP(S) URL without credentials');
        }

        const existing = url.search.slice(1).split('&').filter((part) => {
            if (!part) return false;
            const name = new URLSearchParams(part).keys().next().value;
            return !names.has((name || '').toLowerCase());
        });
        const campaign = new URLSearchParams();
        fields.forEach((field) => {
            const value = field.value.trim();
            if (value) campaign.set(field.dataset.utmField, value);
        });
        const query = [...existing, campaign.toString()].filter(Boolean).join('&');
        url.search = query ? '?' + query : '';
        return url.href;
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        showStatus('');
        try {
            output.value = buildLink(target.value.trim());
            result.hidden = false;
        } catch (error) {
            result.hidden = true;
            output.value = '';
            showStatus(form.dataset.invalidUrl, true);
            target.focus();
        }
    });

    target.addEventListener('invalid', () => showStatus(form.dataset.invalidUrl, true));

    form.addEventListener('input', (event) => {
        if (event.target === output) return;
        result.hidden = true;
        output.value = '';
        showStatus('');
    });

    form.querySelector('[data-utm-copy]').addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(output.value);
            showStatus(form.dataset.copied);
        } catch (error) {
            output.focus();
            output.select();
            showStatus(form.dataset.copyFailed);
        }
    });
})();
