/* Load background video on demand, or when an autoplay slide becomes active. */
document.querySelectorAll('video[data-on-demand]').forEach(video => {
    const button = document.createElement('button');
    button.type = 'button'; button.className = 'media-play-control';
    button.textContent = 'Play background video';
    (video.closest('.hero-page') || video.closest('.hero-slide') || video.parentElement).append(button);
    const slide = video.closest('.hero-slide');
    const autoplay = video.hasAttribute('data-autoplay-on-active');
    const reducedMotion = autoplay ? window.matchMedia('(prefers-reduced-motion: reduce)') : null;
    let manuallyPaused = false;
    let startingAutomatically = false;
    let startedManually = false;
    const active = () => !slide || slide.classList.contains('active') || slide.classList.contains('is-active');
    const update = () => {
        button.hidden = !active() || startingAutomatically || (autoplay && !video.paused && !startedManually);
        button.textContent = video.paused ? 'Play background video' : 'Pause background video';
        button.setAttribute('aria-pressed', String(!video.paused));
    };
    const play = async () => {
        if (!video.getAttribute('src')) { video.src = video.dataset.src; video.preload = 'metadata'; }
        try { await video.play(); } catch (error) {
            if (error.name !== 'AbortError') update();
        }
    };
    const syncPlayback = () => {
        if (!active() || document.hidden) video.pause();
        else if (autoplay && !reducedMotion.matches && !manuallyPaused && !startingAutomatically && video.paused) {
            startedManually = false;
            startingAutomatically = true;
            play().finally(() => {
                startingAutomatically = false;
                update();
            });
        }
        update();
    };
    button.addEventListener('click', () => {
        manuallyPaused = !video.paused;
        if (manuallyPaused) video.pause();
        else {
            startedManually = true;
            play();
        }
    });
    ['play', 'pause', 'ended'].forEach(event => video.addEventListener(event, update));
    if (slide) new MutationObserver(syncPlayback).observe(slide, {attributes:true, attributeFilter:['class']});
    document.addEventListener('visibilitychange', syncPlayback);
    syncPlayback();
});
