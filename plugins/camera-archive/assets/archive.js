(() => {
    const video = document.querySelector('.camera-archive [data-archive-player]');
    if (!video) return;
    const error = document.querySelector('.camera-archive [data-archive-error]');
    const showError = () => { error.hidden = false; };

    if (typeof window.FirePlayer !== 'function') {
        video.addEventListener('error', showError);
        return;
    }
    const player = new window.FirePlayer(video, {
        media: 'video',
        mode: 'vod',
        protocol: 'file',
        preload: 'none',
        startupTimeout: 120000,
        autoplay: false,
        rememberPosition: false
    });
    player.on('error', showError);
    player.ready.catch(() => {});
})();
