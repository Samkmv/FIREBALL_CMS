(() => {
    const page = document.querySelector('.camera-archive');
    const video = page?.querySelector('video');
    if (!video) return;

    const error = page.querySelector('[data-archive-error]');
    const speed = page.querySelector('[data-archive-speed]');
    const select = speed.querySelector('select');
    const showError = () => {
        error.hidden = false;
        speed.hidden = true;
    };
    video.addEventListener('error', showError);
    if (video.error) {
        showError();
        return;
    }

    speed.hidden = false;
    select.addEventListener('change', () => {
        video.playbackRate = Number(select.value);
    });
    video.addEventListener('ratechange', () => {
        select.value = String(video.playbackRate);
    });
})();
