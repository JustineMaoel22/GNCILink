(() => {
    let timer;

    function syncTheme() {
        clearTimeout(timer);
        const now = new Date();
        document.documentElement.classList.toggle('christmas-theme',
            now.getMonth() === 11);

        if (!document.hidden) {
            const midnight = new Date(now);
            midnight.setHours(24, 0, 0, 0);
            // Watch for device clock edits as well as the local midnight rollover.
            timer = setTimeout(syncTheme, Math.min(midnight - now, 10000));
        }
    }

    document.addEventListener('visibilitychange', syncTheme);
    window.addEventListener('focus', syncTheme);
    window.addEventListener('pageshow', syncTheme);
    syncTheme();
})();
