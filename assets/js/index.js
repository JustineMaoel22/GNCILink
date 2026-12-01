document.addEventListener('DOMContentLoaded', function () {

    /* ── Slideshow (supports any number of admin-managed slides) ── */
    const slideshow = document.querySelector('.hero-slideshow');

    if (slideshow) {
        const slides  = document.querySelectorAll('.hero-slide');
        const dots    = document.querySelectorAll('.hero-dots span');
        const prevBtn = document.getElementById('slide-prev');
        const nextBtn = document.getElementById('slide-next');

        let current   = 0;
        let autoTimer = null;
        const INTERVAL = 10000;  // 10 seconds
        const TOTAL    = slides.length;

        // Any slide may contain its own <video>; look it up per-slide rather
        // than assuming a single fixed hero video.
        function videoIn(slideEl) {
            return slideEl.querySelector('.hero-slide-video');
        }

        function clearAuto() {
            if (autoTimer !== null) {
                clearTimeout(autoTimer);
                autoTimer = null;
            }
        }

        function scheduleNext() {
            clearAuto();
            if (TOTAL <= 1) return; // nothing to rotate to

            const activeVideo = videoIn(slides[current]);
            if (activeVideo) {
                // Let the video play all the way to `ended` before advancing.
                // Keep a fallback timer only in case playback never starts
                // (e.g., prefers-reduced-motion, blocked autoplay, or load error).
                if (!activeVideo.paused && !activeVideo.ended) return;
                autoTimer = setTimeout(() => {
                    if (slides[current] && videoIn(slides[current]) === activeVideo
                        && (activeVideo.paused && activeVideo.currentTime === 0 || activeVideo.ended)) {
                        goTo(current + 1);
                    }
                }, INTERVAL);
                return;
            }

            autoTimer = setTimeout(() => goTo(current + 1), INTERVAL);
        }

        function goTo(index) {
            const prev  = current;
            current     = (index + TOTAL) % TOTAL;
            if (current === prev) return;

            clearAuto();

            const leaving  = slides[prev];
            const entering = slides[current];

            const leavingVideo = videoIn(leaving);
            if (leavingVideo) leavingVideo.pause();

            const enteringVideo = videoIn(entering);
            if (enteringVideo) {
                if (TOTAL > 1) enteringVideo.loop = false;
                try {
                    if (enteringVideo.readyState > 0 || enteringVideo.currentTime > 0) {
                        enteringVideo.currentTime = 0;
                    }
                } catch (_) {}
            }

            leaving.classList.remove('active');
            entering.classList.add('active');

            if (dots.length) {
                dots.forEach(d => d.classList.remove('active'));
                if (dots[current]) dots[current].classList.add('active');
            }

            if (enteringVideo && !enteringVideo.hasAttribute('data-on-demand')) {
                enteringVideo.play().catch(() => {});
            }

            scheduleNext();
        }

        function resetAuto() {
            scheduleNext();
        }

        if (TOTAL > 1) {
            slides.forEach(function (slideEl) {
                const video = videoIn(slideEl);
                if (!video) return;
                // Disable looping when rotating between multiple slides so
                // the video fires `ended` when it finishes.
                video.loop = false;
                video.removeAttribute('loop');
                video.addEventListener('playing', function () {
                    if (slides[current] === slideEl) clearAuto();
                });
                video.addEventListener('ended', function () {
                    if (slides[current] === slideEl) goTo(current + 1);
                });
                video.addEventListener('error', function () {
                    if (slides[current] === slideEl) scheduleNext();
                });
            });
        }

        if (prevBtn) {
            prevBtn.addEventListener('click', function () {
                goTo(current - 1);
                resetAuto();
            });
        }
        if (nextBtn) {
            nextBtn.addEventListener('click', function () {
                goTo(current + 1);
                resetAuto();
            });
        }

        dots.forEach(function (dot) {
            dot.addEventListener('click', function () {
                const target = parseInt(dot.dataset.target, 10);
                if (target !== current) {
                    goTo(target);
                    resetAuto();
                }
            });
        });

        if (TOTAL > 1) {
            let touchStartX = 0;
            slideshow.addEventListener('touchstart', e => { touchStartX = e.touches[0].clientX; }, { passive: true });
            slideshow.addEventListener('touchend', e => {
                const dx = e.changedTouches[0].clientX - touchStartX;
                if (Math.abs(dx) > 50) {
                    dx < 0 ? goTo(current + 1) : goTo(current - 1);
                    resetAuto();
                }
            });
        }

        if (slides.length) {
            const firstVideo = videoIn(slides[0]);
            if (firstVideo && !firstVideo.hasAttribute('data-on-demand')) firstVideo.play().catch(() => {});
        }

        scheduleNext();
    }
});

document.addEventListener('DOMContentLoaded', () => {

    // Fetches the events section (calendar + upcoming events list) for the
    // given URL and swaps it into the current page in place — no navigation,
    // no reload, no scroll jump. Used by both the month-nav arrows and the
    // program filter dropdown below.
    let calendarRequest;
    async function refreshEventsSection(url) {
        calendarRequest?.abort();
        const request=new AbortController();calendarRequest=request;
        const response = await fetch(url,{signal:request.signal});
        if (!response.ok) throw new Error('Calendar request failed: '+response.status);
        const html = await response.text();
        if(request!==calendarRequest || request.signal.aborted)return;

        const parser = new DOMParser();
        const doc = parser.parseFromString(html, 'text/html');

        const newCalendar = doc.querySelector('.gnc-cal-card');
        const calCard = document.querySelector('.gnc-cal-card');
        if (newCalendar && calCard) calCard.innerHTML = newCalendar.innerHTML;

        const newUpcoming = doc.querySelector('.gnc-upcoming-card');
        const upcomingCard = document.querySelector('.gnc-upcoming-card');
        if (newUpcoming && upcomingCard) upcomingCard.innerHTML = newUpcoming.innerHTML;

        const newEvents=doc.querySelector('.gnc-evs'), events=document.querySelector('.gnc-evs');
        if(newEvents&&events)events.innerHTML=newEvents.innerHTML;

        window.history.pushState({}, '', url);
        document.dispatchEvent(new CustomEvent('calendar:updated'));
    }

    // Prev/Next month arrows
    document.body.addEventListener('click', async (e) => {
        const navLink = e.target.closest('.gnc-cal-nav');
        if (!navLink || navLink.getAttribute('aria-disabled')==='true' || !navLink.href) return;

        e.preventDefault();
        const url = navLink.href;
        const currentParams=new URLSearchParams(location.search);
        const targetUrl=new URL(url);
        ['program','department'].forEach(key=>{if(currentParams.has(key))targetUrl.searchParams.set(key,currentParams.get(key));});

        try {
            await refreshEventsSection(targetUrl.href);
        } catch (error) {
            if(error.name==='AbortError')return;
            console.error('Failed to load calendar:', error);
            calendarError();
        }
    });

    document.body.addEventListener('click',async e => {
        const link=e.target.closest('.gnc-programs-list-item,.gnc-departments-list-item,.gnc-calendar-filter-reset,.gnc-evs-head a.gnc-programs-count');
        if(!link || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button!==0)return;
        e.preventDefault();
        const targetUrl=new URL(link.href),currentParams=new URLSearchParams(location.search);
        ['evt_month','evt_year'].forEach(key=>{if(currentParams.has(key))targetUrl.searchParams.set(key,currentParams.get(key));});
        try {await refreshEventsSection(targetUrl.href);}
        catch(error){if(error.name!=='AbortError')calendarError();}
    });

    function calendarError(){
        const target=document.querySelector('.gnc-cal-card');if(!target)return;
        let status=target.querySelector('[data-request-status]');
        if(!status){status=document.createElement('p');status.dataset.requestStatus='1';status.setAttribute('role','status');target.append(status);}
        status.textContent='Calendar details could not be loaded. Please wait a moment and try again.';
    }

    // Program filter dropdown — stays exactly where the user is, no reload.
    const programSelect = document.getElementById('evtProgramFilter');
    if (programSelect) {
        programSelect.addEventListener('change', async () => {
            const form = programSelect.closest('form');
            if (!form) return;

            const params = new URLSearchParams(new FormData(form));
            const url = form.action.split('#')[0] + '?' + params.toString();

            try {
                await refreshEventsSection(url);
            } catch (error) {
                console.error('Failed to filter events:', error);
                form.submit();
            }
        });
    }
});

document.addEventListener('DOMContentLoaded', function () {
    var lazyBgEls    = document.querySelectorAll('.lazy-bg[data-bg]');
    var lazyVideoEls = document.querySelectorAll('.lazy-video[data-src]');

    function loadBg(el) {
        if (!el.dataset.bg) return;
        el.style.backgroundImage = "url('" + el.dataset.bg + "')";
        el.classList.remove('lazy-bg');
        el.removeAttribute('data-bg');
    }

    function loadVideo(video) {
        if (video.dataset.src) {
            video.src = video.dataset.src;
            video.removeAttribute('data-src');
        }
        if (video.dataset.poster) {
            video.poster = video.dataset.poster;
            video.removeAttribute('data-poster');
        }
        video.preload = 'metadata';
        video.load();
        video.classList.remove('lazy-video');
    }

    if ('IntersectionObserver' in window) {
        var bgObserver = new IntersectionObserver(function (entries, observer) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    loadBg(entry.target);
                    observer.unobserve(entry.target);
                }
            });
        }, { rootMargin: '200px 0px' });

        var videoObserver = new IntersectionObserver(function (entries, observer) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    loadVideo(entry.target);
                    observer.unobserve(entry.target);
                }
            });
        }, { rootMargin: '200px 0px' });

        lazyBgEls.forEach(function (el) { bgObserver.observe(el); });
        lazyVideoEls.forEach(function (video) { videoObserver.observe(video); });
    } else {
        // Older browsers without IntersectionObserver support: just load everything.
        lazyBgEls.forEach(loadBg);
        lazyVideoEls.forEach(loadVideo);
    }

    // The hero slideshow also needs the *next* slide ready just before
    // it's swiped/advanced to, so playback/transition doesn't stall.
    document.querySelectorAll('.hero-dots span, #slide-next, #slide-prev').forEach(function (control) {
        control.addEventListener('click', function () {
            document.querySelectorAll('.hero-slide').forEach(function (slideEl) {
                var bg = slideEl.querySelector('.lazy-bg[data-bg]');
                if (bg) loadBg(bg);
                var vid = slideEl.querySelector('.lazy-video[data-src]');
                if (vid) loadVideo(vid);
            });
        });
    });
});

if (window.location.hash === '#events' && window.location.search.includes('evt_')) {
    history.scrollRestoration = 'manual';

    // Note: the page is already hidden by an inline <script> in <head>
    // (runs before first paint) so there's nothing to see until we reveal it below.

    function revealAtEvents() {
        var target = document.getElementById('events');
        if (target) {
            target.scrollIntoView({ behavior: 'auto', block: 'start' });
        }
        document.documentElement.style.visibility = 'visible';
    }

    // Safety net: never leave the page hidden if 'load' is slow/unfired
    // (e.g. a stalled video/image request).
    var revealTimeout = setTimeout(revealAtEvents, 1500);

    window.addEventListener('load', function () {
        clearTimeout(revealTimeout);
        // Two rAF calls: first lets the browser finish any pending
        // layout from the load event, second scrolls after that
        // layout has been painted — avoids a second late shift.
        requestAnimationFrame(function () {
            requestAnimationFrame(revealAtEvents);
        });
    });
}

(function () {
    var targets = document.querySelectorAll('.gnc-reveal, .gnc-reveal-stagger');
    if (!targets.length) return;

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduceMotion || !('IntersectionObserver' in window)) {
        targets.forEach(function (el) { el.classList.add('is-visible'); });
        return;
    }

    var observer = new IntersectionObserver(function (entries, obs) {
        entries.forEach(function (entry) {
            if (entry.isIntersecting) {
                entry.target.classList.add('is-visible');
                obs.unobserve(entry.target);
            }
        });
    }, { threshold: 0.15, rootMargin: '0px 0px -60px 0px' });

    targets.forEach(function (el) { observer.observe(el); });
})();
