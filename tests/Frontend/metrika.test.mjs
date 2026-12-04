import test from 'node:test';
import assert from 'node:assert/strict';
import { createMetrika } from '../../resources/js/modules/metrika.js';
const storage = () => { const map = new Map(); return { getItem: (k) => map.get(k) ?? null, setItem: (k,v) => map.set(k,v) }; };
function browser(enabled = true, saved = storage()) {
    let now = 0, tick;
    const dl = {}, wl = {}, calls = [];
    const doc = { hidden: false, readyState: 'complete', documentElement: { scrollHeight: 2000 },
        querySelector: () => enabled ? {content: '96837875'} : null,
        querySelectorAll: () => [], addEventListener: (n, cb) => { dl[n] = cb; } };
    const win = { localStorage: saved, sessionStorage: storage(), dataLayer: [], performance: {now: () => now},
        innerHeight: 1000, scrollY: 0, ym: (...args) => calls.push(args),
        addEventListener: (n,cb) => { wl[n] = cb; }, setInterval: cb => {tick=cb;}, setTimeout: cb => cb(), clearTimeout: () => {} };
    const tracker = createMetrika(win, doc); tracker.start();
    return {win,doc,tracker,calls,dl,wl, advance: ms => { now+=ms; tick?.(); }};
}
test('events are optional, deduplicated, vendor failures do not escape', () => {
    const b=browser(); const event={id:'lead-1',goal:'lead'};
    b.tracker.track([event,event]); assert.equal(b.calls.length,1);
    b.win.ym=()=>{throw Error('blocked');}; assert.doesNotThrow(()=>b.tracker.track([{id:'lead-2',goal:'lead'}]));
    const off=browser(false); off.tracker.track([event]); assert.equal(off.calls.length,0);
});
test('ecommerce queues without loaded vendor and purchase survives repeat pages', () => {
    const b=browser(); delete b.win.ym;
    const event={id:'purchase:123',ecommerce:{currencyCode:'RUB',purchase:{actionField:{id:'123',revenue:100},products:[]}}};
    b.tracker.track([event,event]); assert.equal(b.win.dataLayer.length,1);
    const next=browser(true,b.win.localStorage); next.tracker.track([event]); assert.equal(next.win.dataLayer.length,0);
});
test('InterestedUser requires 120 visible seconds, interaction, scroll and daily limit', () => {
    const b=browser(); b.advance(120000); assert.equal(b.calls.length,0);
    b.dl.pointerdown({isTrusted:true}); b.win.scrollY=650; b.wl.scroll(); b.advance(1); assert.equal(b.calls.length,0); b.advance(119999);
    assert.equal(b.calls[0][2],'InterestedUser'); b.advance(120000); assert.equal(b.calls.length,1);
    const next=browser(true,b.win.localStorage); next.dl.pointerdown({isTrusted:true}); next.win.scrollY=650;next.wl.scroll();next.advance(120000);assert.equal(next.calls.length,0);
});
test('hidden tabs and BFCache suspension add no viewing time', () => {
    const b=browser(); b.dl.pointerdown({isTrusted:true});b.win.scrollY=650;b.wl.scroll();b.advance(60000);
    b.doc.hidden=true;b.dl.visibilitychange();b.advance(300000);assert.equal(b.calls.length,0);
    b.doc.hidden=false;b.dl.visibilitychange();b.advance(59000);assert.equal(b.calls.length,0);b.advance(1000);assert.equal(b.calls.length,1);
    const c=browser();c.dl.pointerdown({isTrusted:true});c.win.scrollY=650;c.wl.scroll();c.advance(60000);c.wl.pagehide();c.advance(300000);c.wl.pageshow();c.advance(59000);assert.equal(c.calls.length,0);
});
test('several scroll stops suffice and untrusted input does not', () => {
    const b=browser();b.dl.pointerdown({isTrusted:false});
    for(const y of [90,180,270]) { b.win.scrollY=y;b.wl.scroll(); }
    b.advance(120000);assert.equal(b.calls.length,0);b.dl.keydown({isTrusted:true});b.advance(120000);assert.equal(b.calls.length,1);
});

test('public snippet initializes once and strips secret query parameters before hit', async () => {
    const {readFileSync} = await import('node:fs');
    const {runInNewContext} = await import('node:vm');
    const blade = readFileSync(new URL('../../resources/views/partials/metrika.blade.php', import.meta.url),'utf8');
    const source = blade.match(/<script>([\s\S]*?)<\/script>/)[1].replaceAll("{{ (int) config('metrika.counter') }}",'96837875');
    const calls=[],scripts=[];
    const window={location:{href:'https://shop.test/thanks/ORDER?token=secret&email=private#secret'},ym:(...args)=>calls.push(args)};
    const document={referrer:'https://shop.test/checkout?phone=private',createElement:()=>({}),head:{appendChild:s=>scripts.push(s)}};
    const context={window,document,URL,Date};
    runInNewContext(source,context);runInNewContext(source,context);
    assert.equal(scripts.length,1);assert.equal(calls.length,2);assert.equal(calls[0][1],'init');assert.equal(calls[0][2].defer,true);
    assert.equal(calls[1][1],'hit');assert.equal(calls[1][2],'https://shop.test/thanks/ORDER');assert.equal(calls[1][3].referer,'https://shop.test/checkout');
    assert.ok(!JSON.stringify(calls).includes('private'));assert.ok(!JSON.stringify(calls).includes('secret'));
    assert.doesNotThrow(()=>runInNewContext(source,{window:{location:window.location,ym:()=>{throw Error('blocked');}},document,URL,Date}));
});

test('actual AJAX cart handler emits only after an OK server response', async () => {
    const {readFileSync}=await import('node:fs');
    const {runInNewContext}=await import('node:vm');
    const source=readFileSync(new URL('../../resources/js/app.js',import.meta.url),'utf8');
    const handler=source.match(/const cartRequest = async \(form, data\) => \{[\s\S]*?\n\};/)[0];
    const calls=[];
    const context={fetch:async()=>({ok:false,json:async()=>({metrika:[{id:'bad',goal:'lead'}]})}),firstCartError:()=> 'failed',trackMetrikaEvents:e=>calls.push(e)};
    const request=runInNewContext(handler+'\ncartRequest',context);
    await assert.rejects(()=>request({action:'/cart',method:'POST'},{}));assert.equal(calls.length,0);
    context.fetch=async()=>({ok:true,json:async()=>({metrika:[{id:'ok',ecommerce:{}}]})});
    await request({action:'/cart',method:'POST'},{});assert.equal(calls.length,1);assert.equal(calls[0][0].id,'ok');
});

test('blocked browser storage does not prevent server-confirmed events or break timers', () => {
    const b=browser();
    Object.defineProperty(b.win,'localStorage',{get(){throw Error('denied');}});
    Object.defineProperty(b.win,'sessionStorage',{get(){throw Error('denied');}});
    assert.doesNotThrow(()=>b.tracker.track([{id:'confirmed',goal:'lead'}]));assert.equal(b.calls.length,1);
    b.dl.pointerdown({isTrusted:true});b.win.scrollY=650;b.wl.scroll();assert.doesNotThrow(()=>b.advance(120000));
    assert.equal(b.calls.length,1); // Daily goal is omitted when its limit cannot be persisted.
});


async function landingHit(query, referrer = 'https://referrer.test/path?utm_source=private&email=private#private') {
    const {readFileSync} = await import('node:fs');
    const {runInNewContext} = await import('node:vm');
    const blade = readFileSync(new URL('../../resources/views/partials/metrika.blade.php', import.meta.url), 'utf8');
    const source = blade.match(/<script>([\s\S]*?)<\/script>/)[1]
        .replaceAll("{{ (int) config('metrika.counter') }}", '96837875');
    const calls = [];
    runInNewContext(source, {
        window: {location: {href: `https://shop.test/product?${query}#private`}, ym: (...args) => calls.push(args)},
        document: {referrer, createElement: () => ({}), head: {appendChild: () => {}}}, URL, Date,
    });
    assert.equal(calls.length, 2);
    assert.equal(calls[0][1], 'init');
    assert.equal(calls[0][2].defer, true);
    assert.equal(calls[1][1], 'hit');
    assert.equal(calls[1][3].referer, 'https://referrer.test/path');
    return new URL(calls[1][2]);
}

test('first advertising hit preserves all allowed tags and excludes other parameters and fragment', async () => {
    const tags = {
        utm_source: 'yandex', utm_medium: 'cpc', utm_campaign: 'campaign_123', utm_content: 'banner-2',
        utm_term: 'кузовные_детали', utm_id: 'campaign.42', yclid: '1234567890123456789',
        ymclid: 'YmClick_42', ysclid: 'YsClick-42', gclid: 'GClick_42', yzclid: 'YzClick42',
    };
    const query = new URLSearchParams({...tags, token: 'secret', email: 'private@example.test', phone: '+79991234567', other: 'private'});
    const url = await landingHit(query);
    assert.deepEqual(Object.fromEntries(url.searchParams), tags);
    assert.equal(url.hash, '');
    assert.ok(!url.href.includes('secret'));
    assert.ok(!url.href.includes('private'));
});

test('advertising values reject PII patterns, nested encoding, controls, duplicates and excessive length', async () => {
    const suspicious = [
        'private@example.test', '+7 (999) 123-45-67', '79991234567', 'phone_79991234567',
        '7-999-123-45-67', '7_999_123_45_67', 'Ivan Petrov', 'name_Ivan', 'адрес_Москва', 'https://example.test/private',
        '%40example.test', '%2540example.test', '<script>', 'campaign\nprivate', 'campaign\u0000private',
        'x'.repeat(201), 'campaign_79991234567',
    ];
    for (const value of suspicious) {
        const url = await landingHit(new URLSearchParams({utm_campaign: value, utm_source: 'yandex'}));
        assert.equal(url.searchParams.has('utm_campaign'), false, value);
        assert.equal(url.searchParams.get('utm_source'), 'yandex');
    }
    for (const value of ['79991234567', '7-999-123-45-67', 'x'.repeat(129), 'private@example.test', '%2B79991234567']) {
        assert.equal((await landingHit(new URLSearchParams({yclid: value}))).search, '');
    }
    assert.equal((await landingHit('utm_source=yandex&utm_source=other&token=secret')).search, '');
    assert.equal((await landingHit('utm_source=&UTM_SOURCE=other')).search, '');
    assert.equal((await landingHit(new URLSearchParams({utm_content: 'x'.repeat(200)}))).searchParams.get('utm_content').length, 200);
    assert.equal((await landingHit(new URLSearchParams({gclid: 'x'.repeat(128)}))).searchParams.get('gclid').length, 128);
});
