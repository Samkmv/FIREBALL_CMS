(() => {
    'use strict';

    const recorder = document.querySelector('[data-archive-recorder-form]');
    const dahua = recorder?.querySelector('[data-archive-dahua]');
    if (dahua) {
        const type = recorder.elements.source_type;
        const updateDahua = () => {
            const active = type.value === 'dahua';
            dahua.classList.toggle('d-none', !active);
            dahua.disabled = !active;
            dahua.querySelectorAll('[data-archive-required]').forEach((input) => {
                input.required = active;
            });
        };
        type.addEventListener('change', updateDahua);
        updateDahua();
    }

    const camera = document.querySelector('[data-archive-camera-form]');
    if (camera) {
        const recorderSelect = camera.elements.recorder_id;
        const local = camera.querySelector('[data-archive-local]');
        const updateCamera = () => {
            const selected = recorderSelect.selectedOptions[0]?.dataset ?? {};
            if (local) {
                const needsDirectory = selected.local === '1';
                local.classList.toggle('d-none', !needsDirectory);
                camera.elements.local_archive_id.disabled = !needsDirectory;
                camera.elements.local_archive_id.required = needsDirectory;
            }
            camera.querySelectorAll('[data-archive-address]').forEach((input) => {
                input.placeholder = selected[input.dataset.archiveAddress] ?? '';
            });
        };
        recorderSelect.addEventListener('change', updateCamera);
        updateCamera();
    }
})();
