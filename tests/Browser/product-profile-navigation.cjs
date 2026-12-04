// Render the fixture with PROFILE_NAVIGATION_HTML first; all browser requests are intercepted.
// Usage: node script.cjs <fixture.html> <public directory> <artifact directory>
const { chromium, expect } = require(process.env.PLAYWRIGHT_MODULE || 'playwright/test');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const [fixture, publicRoot, artifacts] = process.argv.slice(2);
(async () => {
    const browser = await chromium.launch({ channel: 'msedge', headless: true });
    try {
        const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const mime = { '.css': 'text/css', '.js': 'application/javascript', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf' };
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (route.request().isNavigationRequest()) {
                let html = fs.readFileSync(url.hostname === 'profile.test' ? fixture : fixture + '.other.html', 'utf8');
                // The local application may have a Vite hot file. Test the built assets without touching it.
                html = html.replace(/<script[^>]+src="[^"]*:5173[^"]*"[^>]*><\/script>/g, '')
                    .replace(/<link[^>]+href="[^"]*:5173[^"]*"[^>]*\/?>/g, '');
                const manifest = JSON.parse(fs.readFileSync(path.join(publicRoot, 'build/manifest.json'), 'utf8'));
                const css = [manifest['resources/scss/app.scss'].file, ...(manifest['resources/js/app.js'].css || [])];
                html = html.replace('</head>', css.map(file => `<link rel="stylesheet" href="/build/${file}">`).join('')
                    + `<script type="module" src="/build/${manifest['resources/js/app.js'].file}"></script></head>`);
                return route.fulfill({ contentType: 'text/html', body: html });
            }
            const file = path.join(publicRoot, decodeURIComponent(url.pathname));
            if (file.startsWith(publicRoot) && fs.existsSync(file) && fs.statSync(file).isFile()) {
                return route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' }, contentType: mime[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file) });
            }
            return route.fulfill({ status: 404, body: '' });
        });
        await page.goto('http://profile.test/fixture');
        const nav = page.locator('.part-profile-links');
        assert.equal(await nav.locator('a').count(), 2);
        assert.equal((await nav.locator('[aria-current="page"]').innerText()).trim(), 'Увеличенный');
        assert.equal(await page.locator('.part-option-group[hidden]').isVisible(), false);
        const input = page.locator('[data-selected-variant]');
        const initial = await input.inputValue();
        await page.locator('label').filter({ hasText: 'Оцинковка' }).locator('.part-radio__label').click();
        assert.notEqual(await input.inputValue(), initial, 'Material must still resolve a different variant');
        assert.equal(await page.locator('[data-selected-price]').innerText(), '4 500 руб.');
        const colors = await nav.locator('[aria-current]').evaluate(el => ({ background: getComputedStyle(el).backgroundColor, text: getComputedStyle(el).color }));
        assert.notEqual(colors.background, colors.text);
        await nav.locator('a:not([aria-current])').hover();
        await expect(nav.locator('a:not([aria-current])')).toHaveCSS('background-color', colors.background);
        await page.mouse.move(0, 0);
        await nav.screenshot({ path: path.join(artifacts, 'desktop.png') });
        const mobile = [];
        for (const width of [390, 320]) {
            await page.setViewportSize({ width, height: 844 });
            const layout = await nav.evaluate(el => ({ width: el.clientWidth, scroll: el.scrollWidth, tops: [...el.querySelectorAll('a')].map(a => a.getBoundingClientRect().top) }));
            assert(layout.scroll <= layout.width + 1, 'Navigation must not overflow');
            if (width === 320) assert(layout.tops[1] > layout.tops[0], 'Buttons must wrap when they do not fit');
            mobile.push({ viewport: width, ...layout });
            await nav.screenshot({ path: path.join(artifacts, `mobile-${width}.png`) });
        }
        await nav.locator('a:not([aria-current])').focus();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Shift+Tab');
        const focus = await nav.locator('a:not([aria-current])').evaluate(el => getComputedStyle(el).outlineStyle);
        assert.equal(focus, 'solid');
        await nav.locator('a:not([aria-current])').click();
        await page.waitForURL(url => url.hostname !== 'profile.test');
        assert.equal((await page.locator('.part-profile-links [aria-current="page"]').innerText()).trim(), 'Стандартный');
        assert(new URL(page.url()).searchParams.has('generation'));
        assert.deepEqual(errors, []);
        const result = { result: 'PASS', cases: ['real anchor navigation', 'active profile changes', 'material variant selection', 'hidden technical profile', 'focus outline', 'hover', 'desktop', 'mobile wrapping 390/320'], colors, mobile, javascriptErrors: errors, externalRequests: 0 };
        fs.writeFileSync(path.join(artifacts, 'browser.json'), JSON.stringify(result, null, 2));
        console.log(JSON.stringify(result));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
