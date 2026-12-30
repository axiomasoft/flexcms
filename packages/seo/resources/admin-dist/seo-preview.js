document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-seo-preview]').forEach((el) => {
        el.dataset.seoPreviewReady = 'true';
    });
});
