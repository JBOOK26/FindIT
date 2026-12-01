for (const field of document.querySelectorAll('[data-photo-field]')) {
    const input = field.querySelector('input[type="file"]');
    const preview = field.querySelector('[data-photo-preview]');
    const selection = field.querySelector('[data-photo-selection]');
    const clear = field.querySelector('[data-photo-clear]');
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
    let previewUrl;

    function updatePreview() {
        preview.hidden = true;
        preview.removeAttribute('src');
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = undefined;

        const file = input.files[0];
        clear.hidden = !file;
        selection.textContent = file ? file.name : '';
        if (!file) return;
        if (file.size === 0 || file.size > 5 * 1024 * 1024) {
            selection.textContent += ' — Choose a non-empty photo up to 5 MiB.';
            return;
        }
        if (file.type && !allowedTypes.includes(file.type)) {
            selection.textContent += ' — Choose a JPEG, PNG, or WebP photo.';
            return;
        }

        previewUrl = URL.createObjectURL(file);
        preview.src = previewUrl;
    }

    preview.addEventListener('load', () => {
        preview.hidden = false;
        selection.textContent = input.files[0]?.name || '';
    });
    preview.addEventListener('error', () => {
        if (!previewUrl || !input.files[0]) return;
        preview.hidden = true;
        selection.textContent = input.files[0].name + ' — Preview unavailable.';
    });
    input.addEventListener('change', updatePreview);
    clear.addEventListener('click', () => {
        input.value = '';
        updatePreview();
        input.focus();
    });
    updatePreview();
}
