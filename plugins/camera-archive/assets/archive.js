(() => {
    const archive = document.querySelector('.camera-archive');
    const video = archive?.querySelector('[data-archive-player]');
    if (!video) return;
    const error = archive.querySelector('[data-archive-error]');
    const showError = () => { error.hidden = false; };

    if (typeof window.FirePlayer !== 'function') {
        video.addEventListener('error', showError);
        return;
    }
    const player = new window.FirePlayer(video, {
        media: 'video',
        mode: 'vod',
        protocol: 'file',
        probe: false,
        preload: 'none',
        startupTimeout: 120000,
        autoplay: false,
        rememberPosition: false
    });
    player.on('error', showError);
    player.ready.catch(() => {});

    const form = archive.querySelector('[data-archive-picker]');
    const picker = form.querySelector('select');
    const heading = archive.querySelector('#camera-archive-playing');
    const download = archive.querySelector('[data-archive-download]');
    const markers = new Map(Array.from(archive.querySelectorAll('[data-archive-clip]'), link => [link.dataset.archiveClip, link]));
    let current = picker.value;

    const openClip = (id) => {
        picker.value = id;
        const option = picker.selectedOptions[0];
        if (!option?.dataset.playUrl) return;
        error.hidden = true;
        markers.get(current)?.classList.remove('is-current');
        markers.get(id)?.classList.add('is-current');
        heading.textContent = option.textContent;
        if (download) {
            const url = option.dataset.downloadUrl;
            download.hidden = !url;
            if (url) download.href = url;
            else download.removeAttribute('href');
        }
        current = id;
        const page = new URL(window.location.href);
        page.search = new URLSearchParams(new FormData(form)).toString();
        window.history.replaceState(window.history.state, '', page);
        player.load(option.dataset.playUrl, { autoplay: true }).catch(() => {
            if (current === id) showError();
        });
    };

    form.addEventListener('submit', event => {
        event.preventDefault();
        openClip(picker.value);
    });
    for (const [id, link] of markers) {
        link.addEventListener('click', event => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            openClip(id);
        });
    }

    const exportForm = archive.querySelector('[data-archive-export]');
    if (!exportForm) return;
    const submit = exportForm.querySelector('button[type="submit"]');
    const play = exportForm.querySelector('[data-export-play]');
    const save = exportForm.querySelector('[data-export-download]');
    const status = exportForm.querySelector('[data-export-status]');
    exportForm.hidden = false;

    const setExportState = (state) => {
        status.textContent = exportForm.dataset[state];
        play.hidden = state !== 'ready';
        if (save) save.hidden = state !== 'ready';
        submit.disabled = state === 'preparing';
    };
    const getState = async (url, options) => {
        const response = await fetch(url, { ...options, cache: 'no-store', headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('Archive export request failed');
        const { state } = await response.json();
        return state;
    };
    const poll = async () => {
        try {
            const state = await getState(exportForm.dataset.statusUrl);
            if (state === 'preparing') {
                window.setTimeout(poll, 3000);
                return;
            }
            setExportState(state === 'ready' ? state : 'failed');
        } catch {
            setExportState('failed');
        }
    };
    exportForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        setExportState('preparing');
        try {
            const state = await getState(exportForm.action, { method: 'POST', body: new FormData(exportForm) });
            if (state === 'preparing') window.setTimeout(poll, 3000);
            else setExportState(['ready', 'busy'].includes(state) ? state : 'failed');
        } catch {
            setExportState('failed');
        }
    });
    play.addEventListener('click', () => {
        error.hidden = true;
        if (download) download.hidden = true;
        markers.get(current)?.classList.remove('is-current');
        current = null;
        heading.textContent = exportForm.dataset.title;
        player.load(exportForm.dataset.playUrl, { autoplay: true }).catch(() => {
            if (current === null) showError();
        });
    });
})();
