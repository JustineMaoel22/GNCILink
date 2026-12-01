/* Load background video on demand when an autoplay slide becomes active. */
document.querySelectorAll('video[data-on-demand]').forEach(video => {
    const slide = video.closest('.hero-slide');
    const autoplay = video.hasAttribute('data-autoplay-on-active');
    const reducedMotion = autoplay ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    let startingAutomatically = false;
    const active = () => !slide || slide.classList.contains('active') || slide.classList.contains('is-active');
    const play = async () => {
        if (!video.getAttribute('src')) { video.src = video.dataset.src; video.preload = 'metadata'; }
        try { await video.play(); } catch (_) {}
    };
    const syncPlayback = () => {
        if (!active() || document.hidden) video.pause();
        else if (autoplay && !reducedMotion.matches && !startingAutomatically && video.paused) {
            startingAutomatically = true;
            play().finally(() => {
                startingAutomatically = false;
            });
        }
    };
    if (slide) new MutationObserver(syncPlayback).observe(slide, {attributes:true, attributeFilter:['class']});
    document.addEventListener('visibilitychange', syncPlayback);
    syncPlayback();
});
