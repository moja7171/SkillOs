import Alpine from 'alpinejs';
import 'plyr/dist/plyr.css';
import { mountPlayers, playVideoAt, setActiveVideo } from './player';
import { mountDownloadFallbacks } from './download-fallback';
import { pushAlerts } from './push';

window.Alpine = Alpine;

// Instant feedback for every internal link and form: a progress bar at the top and a spinner on
// the pressed button, so a slow server never feels like the tap did nothing.
function mountNavFeedback() {
    const bar = document.createElement('div');
    bar.id = 'nav-progress';
    document.body.appendChild(bar);
    const reset = () => {
        bar.classList.remove('active');
        document.querySelectorAll('.is-loading').forEach((el) => el.classList.remove('is-loading'));
    };
    const start = (el) => {
        bar.classList.remove('active');
        void bar.offsetWidth;
        bar.classList.add('active');
        el?.classList.add('is-loading');
    };
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download') || link.origin !== location.origin) return;
        if (link.pathname === location.pathname && link.search === location.search) return;
        start(link);
    });
    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        start(event.submitter ?? event.target.querySelector('[type=submit]'));
    });
    window.addEventListener('pageshow', reset);
}

Alpine.data('pushAlerts', pushAlerts);

window.setActiveVideo = setActiveVideo;
window.playVideoAt = playVideoAt;

window.toggleTheme = function () {
    const dark = document.documentElement.classList.toggle('dark');
    document.querySelector('meta[name=theme-color]')?.setAttribute('content', dark ? '#161b22' : '#f1f3f7');
    try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch (e) {}
};

// Each code line becomes its own bidi paragraph (LTR), so a Persian comment at the
// end of a line renders right-to-left inside the line without shuffling the line itself.
function isolateCodeLines() {
    document.querySelectorAll('.prose-fa pre code').forEach((code) => {
        if (code.dataset.isolated) return;
        const lines = code.textContent.replace(/\n$/, '').split('\n');
        code.textContent = '';
        lines.forEach((line) => {
            const span = document.createElement('span');
            span.className = 'code-line';
            span.textContent = line === '' ? ' ' : line;
            code.appendChild(span);
        });
        code.dataset.isolated = '1';
    });
}
document.addEventListener('DOMContentLoaded', () => { isolateCodeLines(); mountPlayers(); mountDownloadFallbacks(); mountNavFeedback(); });

// PWA (DECISIONS.md §78). Service workers need a secure context (HTTPS or localhost).
if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => { /* installability is an enhancement only */ });
    });
}

Alpine.start();
