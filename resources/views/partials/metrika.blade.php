@if (config('metrika.enabled'))
    <meta name="metrika-counter" content="{{ config('metrika.counter') }}">
    <script>
        // Keep validated campaign tags on the landing hit; referrers remain query-free.
        (function (w, d) {
            if (w.__dvashopMetrika) return;
            w.__dvashopMetrika = true;
            w.dataLayer = w.dataLayer || [];
            w.ym = w.ym || function () { (w.ym.a = w.ym.a || []).push(arguments); };
            w.ym.l = Date.now();
            var clean = function (value, advertising) {
                try {
                    var url = new URL(value);
                    var result = new URL(url.origin + url.pathname);
                    if (advertising) {
                        ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id',
                            'yclid', 'ymclid', 'ysclid', 'gclid', 'yzclid'].forEach(function (key) {
                            var values = url.searchParams.getAll(key);
                            // Ambiguous duplicates are omitted rather than selecting one value.
                            if (values.length !== 1) return;
                            var tag = values[0];
                            var clickId = !key.startsWith('utm_');
                            if (!tag || tag.length > (clickId ? 128 : 200)) return;
                            // Machine-readable tags only: no spaces, URLs, emails, controls or nested encoding.
                            if (!/^[a-zA-Z0-9\u0400-\u04ff_.-]+$/.test(tag)) return;
                            if (/(?:^|[_.-])(?:email|phone|tel|token|name|address|fio|имя|фио|телефон|почта|адрес)(?:[_.-]|$)/i.test(tag)) return;
                            // Reject phone-like numbers, but retain long numeric advertising click IDs.
                            if (/^\d{7,15}$/.test(tag.replace(/[_.-]/g, ''))) return;
                            if (!clickId && /\d{7,}/.test(tag)) return;
                            result.searchParams.set(key, tag);
                        });
                    }
                    return result.origin + result.pathname + result.search;
                } catch (_) { return ''; }
            };
            try {
                var script = d.createElement('script');
                script.async = true;
                script.referrerPolicy = 'no-referrer';
                script.src = 'https://mc.yandex.ru/metrika/tag.js';
                d.head.appendChild(script);
                w.ym({{ (int) config('metrika.counter') }}, 'init', {
                    clickmap: true, trackLinks: true, accurateTrackBounce: true,
                    webvisor: true, ecommerce: 'dataLayer', defer: true
                });
                w.ym({{ (int) config('metrika.counter') }}, 'hit', clean(w.location.href, true), { referer: clean(d.referrer) });
            } catch (_) { /* Analytics must never interrupt the storefront. */ }
        })(window, document);
    </script>
@endif
