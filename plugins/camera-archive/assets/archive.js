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
})();
