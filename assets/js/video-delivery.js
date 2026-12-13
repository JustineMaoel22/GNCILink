/* Load background video on demand when an autoplay slide becomes active. */
document.querySelectorAll('video[data-on-demand]').forEach(video => {
    const slide = video.closest('.hero-slide');
    const observeTarget = video.closest('.hero-slideshow') || slide || video;
    const autoplay = video.hasAttribute('data-autoplay-on-active');
    const reducedMotion = autoplay ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    const initialRect = observeTarget.getBoundingClientRect();
    let inView = !('IntersectionObserver' in window)
        || (initialRect.bottom > 0 && initialRect.top < (window.innerHeight || document.documentElement.clientHeight));
    let startingAutomatically = false;
    let pendingSync = false;
    const active = () => !slide || slide.classList.contains('active') || slide.classList.contains('is-active');
    const shouldPlay = () => active() && inView && !document.hidden;
    const play = async () => {
        if (!video.getAttribute('src') && video.dataset.src) {
            video.src = video.dataset.src;
            video.preload = 'metadata';
        }
        video.muted = true;
        try { await video.play(); } catch (_) {}
    };
    const syncPlayback = () => {
        if (!shouldPlay()) {
            pendingSync = false;
            video.pause();
        } else if (autoplay && !reducedMotion.matches && video.paused) {
            if (startingAutomatically) {
                pendingSync = true;
                return;
            }
            startingAutomatically = true;
            pendingSync = false;
            play().finally(() => {
                startingAutomatically = false;
                if (!shouldPlay()) {
                    video.pause();
                } else if (pendingSync && video.paused) {
                    pendingSync = false;
                    syncPlayback();
                }
            });
        }
    };
    if ('IntersectionObserver' in window) {
        new IntersectionObserver(entries => {
            entries.forEach(entry => {
                inView = !!entry.isIntersecting;
            });
            syncPlayback();
        }, { threshold: 0 }).observe(observeTarget);
    }
    if (slide) new MutationObserver(syncPlayback).observe(slide, {attributes:true, attributeFilter:['class']});
    document.addEventListener('visibilitychange', syncPlayback);
    syncPlayback();
});
