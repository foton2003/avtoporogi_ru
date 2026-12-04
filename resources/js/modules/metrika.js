const PREFIX = 'dvashop:metrika:';

// Optional analytics: storage, blocked scripts and vendor errors must not reach form handlers.
export function createMetrika(win, doc) {
    const counter = Number(doc.querySelector('meta[name="metrika-counter"]')?.content);
    const seen = new Set();
    const read = (storage, key) => { try { return win[storage].getItem(PREFIX + key); } catch { return null; } };
    const write = (storage, key, value) => { try { win[storage].setItem(PREFIX + key, value); return true; } catch { return false; } };
    const track = (events) => {
        if (!counter || !Array.isArray(events)) return;
        for (const event of events) {
            try {
                if (!event?.id || seen.has(event.id)) continue;
                const storage = String(event.id).startsWith('purchase:') ? 'localStorage' : 'sessionStorage';
                if (read(storage, event.id)) continue;
                if (event.goal === 'lead') {
                    if (typeof win.ym !== 'function') continue;
                    win.ym(counter, 'reachGoal', 'lead');
                } else if (event.ecommerce) {
                    win.dataLayer = win.dataLayer || [];
                    win.dataLayer.push({ ecommerce: event.ecommerce });
                } else continue;
                seen.add(event.id);
                write(storage, event.id, '1');
            } catch { /* Fail open for purchases and inquiries. */ }
        }
    };

    const start = () => {
        if (!counter) return;
        try {
            doc.querySelectorAll('[data-metrika-events]').forEach((node) => {
                try { track(JSON.parse(node.textContent)); } catch { /* Invalid optional payload. */ }
            });
            startInterest(win, doc, counter, read, write);
        } catch { /* Analytics never blocks the application. */ }
    };
    return { track, start };
}

export function startInterest(win, doc, counter, read, write) {
    const day = () => {
        const date = new Date();
        return `${date.getFullYear()}-${date.getMonth() + 1}-${date.getDate()}`;
    };
    let date = day();
    let elapsed = Number(read('sessionStorage', `time:${date}`)) || 0;
    let visible = !doc.hidden;
    let last = win.performance.now();
    let interacted = false;
    let depth = 0;
    let stops = 0;
    let stopY = 0;
    let timer;
    let sent = false;
    const tick = () => {
        const now = win.performance.now();
        if (day() !== date) { date = day(); elapsed = 0; sent = false; }
        if (visible && interacted) elapsed += Math.max(0, now - last);
        last = now;
        write('sessionStorage', `time:${date}`, String(Math.min(elapsed, 120000)));
        if (sent || elapsed < 120000 || !interacted || (depth < 0.6 && stops < 3)) return;
        if (read('localStorage', 'InterestedUser') === date) { sent = true; return; }
        // If persistence is unavailable, omit this optional goal to preserve the daily limit.
        if (!write('localStorage', 'InterestedUser', date)) return;
        sent = true;
        try { win.ym?.(counter, 'reachGoal', 'InterestedUser'); } catch { /* Optional goal. */ }
    };
    const interact = (event) => {
        if (event.isTrusted) { tick(); interacted = true; }
    };
    ['pointerdown', 'keydown', 'touchstart', 'wheel'].forEach((name) => doc.addEventListener(name, interact, { passive: true }));
    win.addEventListener('scroll', () => {
        const height = doc.documentElement.scrollHeight - win.innerHeight;
        if (height > 0) depth = Math.max(depth, win.scrollY / height);
        win.clearTimeout(timer);
        timer = win.setTimeout(() => {
            if (Math.abs(win.scrollY - stopY) >= 80) { stops++; stopY = win.scrollY; }
        }, 300);
    }, { passive: true });
    doc.addEventListener('visibilitychange', () => { tick(); visible = !doc.hidden; });
    win.addEventListener('pagehide', () => { tick(); visible = false; });
    win.addEventListener('pageshow', () => { last = win.performance.now(); visible = !doc.hidden; });
    win.setInterval(tick, 1000);
}

const tracker = typeof window !== 'undefined' ? createMetrika(window, document) : null;
export const trackMetrikaEvents = (events) => { try { tracker?.track(events); } catch { /* Fail open. */ } };
if (tracker) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', tracker.start, { once: true });
    else tracker.start();
}
