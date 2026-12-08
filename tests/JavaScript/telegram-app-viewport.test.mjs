import assert from 'node:assert/strict';
import test from 'node:test';
import { isTelegramMiniApp, legacyTelegramTop, initializeAppViewport } from '../../resources/themes/mskba_app/js/app-viewport.js';
import { bootstrapTelegram, sameOriginDestination, canOfferSiteFallback, hasContextualLaunch } from '../../resources/themes/mskba_app/js/telegram-bootstrap.js';
import { visualModalViewport } from '../../resources/themes/mskba_app/js/modal-dragging.js';

test('ordinary browsers and old/new Telegram clients remain distinct', () => {
    assert.equal(isTelegramMiniApp(undefined), false);
    assert.equal(isTelegramMiniApp({ platform: 'unknown', initData: '' }), false);
    assert.equal(isTelegramMiniApp({ platform: 'ios', initData: 'signed-data' }), true);
    assert.equal(legacyTelegramTop({ platform: 'unknown' }), 0);
    assert.equal(legacyTelegramTop({ platform: 'ios', isVersionAtLeast: () => false, safeAreaInset: {}, contentSafeAreaInset: {} }), 80);
    assert.equal(legacyTelegramTop({ platform: 'android', safeAreaInset: {}, contentSafeAreaInset: {} }), 0);
});

test('viewport values follow live SDK events and clear on ordinary browser context', () => {
    const vars = new Map(), handlers = new Map(), root = { dataset: {}, style: { setProperty: (k,v) => vars.set(k,v) } };
    const doc = { documentElement: root, body: { hasAttribute: () => true }, querySelector: () => null };
    const webApp = { platform: 'ios', initData: 'signed-data', viewportStableHeight: 744, safeAreaInset: { top: 44, bottom: 34 }, contentSafeAreaInset: { top: 48 }, onEvent: (k,v) => handlers.set(k,v) };
    const host = { Telegram: { WebApp: webApp }, addEventListener: (k,v) => handlers.set(k,v), dispatchEvent: () => {} };
    initializeAppViewport(doc,host);
    assert.equal(root.dataset.appViewport, 'telegram-mini-app');
    assert.equal(vars.get('--app-telegram-safe-top'), '44px');
    assert.equal(vars.get('--app-telegram-content-top'), '48px');
    assert.equal(vars.get('--app-telegram-stable-height'), '744px');
    webApp.contentSafeAreaInset.top = 22;
    handlers.get('contentSafeAreaChanged')();
    assert.equal(vars.get('--app-telegram-content-top'), '22px');
    host.Telegram.WebApp = { platform: 'unknown', initData: '' };
    handlers.get('pageshow')();
    assert.equal(root.dataset.appViewport, 'browser');
    assert.equal(vars.get('--app-telegram-safe-top'), '0px');
    assert.equal(vars.get('--app-telegram-stable-height'), '100dvh');
});

test('modal movement intersects visual viewport and safe area instead of adding overlapping insets', () => {
    const win = {
        innerWidth: 390, innerHeight: 844,
        document: { getElementById: () => ({}) },
        getComputedStyle: () => ({paddingTop:'92px',paddingBottom:'34px',paddingLeft:'0px',paddingRight:'0px'}),
        visualViewport: {offsetTop:0,offsetLeft:0,width:390,height:600},
    };
    assert.deepEqual(visualModalViewport(win), {left:0,top:92,width:390,height:508});
});

test('only same-origin relative destinations are permitted; contextual failures retain retry', () => {
    const origin='https://dev.mskba.ru';
    assert.equal(sameOriginDestination('/event-invites/continue',origin),'/event-invites/continue');
    assert.equal(sameOriginDestination('//evil.example',origin),null);
    assert.equal(sameOriginDestination('/\\evil.example',origin),null);
    assert.equal(sameOriginDestination('https://evil.example',origin),null);
    assert.equal(canOfferSiteFallback('auth_date=1'),true);
    assert.equal(canOfferSiteFallback('auth_date=1&start_param=event_invite_x'),false);
    assert.equal(canOfferSiteFallback(''),false);
    assert.equal(hasContextualLaunch('start_param=event_42'),true);
});

function bootstrapFixture(initData, response, timeout = false) {
    const elements = new Map();
    const node = () => ({ hidden:false, textContent:'', dataset:{}, focus(){}, addEventListener(k,v){this[k]=v;} });
    for(const key of ['title','status','spinner','error-icon','actions','fallback','retry']) elements.set('[data-loading-'+key+']',node());
    const screen={...node(),querySelector:key=>elements.get(key)};
    const body={hasAttribute:()=>true,dataset:{telegramAuthUrl:'https://dev.mskba.ru/auth',telegramAuthFallback:'/'}};
    const doc={body,querySelector:key=>key==='[data-app-loading-layer]'?screen:{content:'csrf'}};
    const state={redirect:null, sent:null, reloads:0};
    class XHR {
        open(){}
        setRequestHeader(){}
        send(payload) {
            state.sent=JSON.parse(payload);
            queueMicrotask(() => {
                if(timeout) {this.ontimeout();return;}
                this.status=200;this.responseText=JSON.stringify(response);this.onload();
            });
        }
    }
    const host={Telegram:{WebApp:{initData}},XMLHttpRequest:XHR,location:{hash:'',origin:'https://dev.mskba.ru',replace:v=>state.redirect=v,reload:()=>state.reloads++},setTimeout:()=>{}};
    return {doc,host,body,screen,elements,state};
}

test('successful auth retains loading screen until contextual navigation',async()=>{
    const f=bootstrapFixture('auth_date=1&start_param=event_42',{status:'success',start_destination:'/events/42'});
    await bootstrapTelegram(f.doc,f.host);
    assert.equal(f.body.dataset.telegramAuthState,'authenticated');
    assert.equal(f.state.redirect,'/events/42');
    assert.equal(f.state.sent.init_data,'auth_date=1&start_param=event_42');
    assert.equal(f.screen.dataset.loadingState,'loading');
});

test('timeout stops spinner, reveals retry, never abandons a personal invitation',async()=>{
    const f=bootstrapFixture('auth_date=1&start_param=event_invite_x',{},true);
    await bootstrapTelegram(f.doc,f.host);
    assert.equal(f.body.dataset.telegramAuthState,'error');
    assert.equal(f.screen.dataset.loadingState,'error');
    assert.equal(f.elements.get('[data-loading-spinner]').hidden,true);
    assert.equal(f.elements.get('[data-loading-actions]').hidden,false);
    assert.equal(f.elements.get('[data-loading-fallback]').hidden,true);
    assert.equal(f.state.redirect,null);
    f.elements.get('[data-loading-retry]').click();
    assert.equal(f.state.reloads,1);
});

test('unresolved contextual destination does not silently redirect to homepage',async()=>{
    const f=bootstrapFixture('auth_date=1&start_param=event_42',{status:'success',start_destination:null});
    await bootstrapTelegram(f.doc,f.host);
    assert.equal(f.screen.dataset.loadingState,'error');
    assert.equal(f.state.redirect,null);
});
