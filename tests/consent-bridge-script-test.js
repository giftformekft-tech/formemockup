// node tests/consent-bridge-script-test.js
// A híd csak a látogató döntését adhatja tovább: a consent-típus nélküli
// wp_has_consent() mindig igazat mond, az még nem hozzájárulás.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const html = execFileSync('php', ['-r', `define('ABSPATH', '/');
function is_admin() { return false; } function add_action() {}
function get_option($key, $default = false) { return array('conversion_id' => 'AW-1'); }
require $argv[1]; MG_Consent_Bridge::output_bridge_script();`, path.join(__dirname, '../includes/class-consent-bridge.php')], { encoding: 'utf8' });
const source = html.match(/<script>([\s\S]*?)<\/script>/)[1];

function open(cookies = {}, extra = {}) {
    const jar = new Map(Object.entries(cookies));
    const listeners = {}, ticks = [], calls = [];
    const document = {
        get cookie() { return [...jar].map(([k, v]) => `${k}=${v}`).join('; '); },
        set cookie(text) {
            const [name, value] = text.split(';')[0].split('=');
            if (/max-age=0/.test(text)) jar.delete(name); else jar.set(name, value);
        },
        addEventListener: (name, fn) => { (listeners[name] ||= []).push(fn); },
        dispatchEvent: event => (listeners[event.type] || []).forEach(fn => fn(event))
    };
    const window = { dataLayer: [], addEventListener() {}, mgGadsSetConsent: v => calls.push(v), ...extra };
    vm.runInNewContext(source, { window, document, location: { protocol: 'https:' }, Date, RegExp, JSON, String, decodeURIComponent,
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
        setInterval: fn => { ticks.push(fn); return ticks.length; }, clearInterval() {}, setTimeout: fn => ticks.push(fn) });
    return { jar, calls, tick: () => ticks.forEach(fn => fn()),
        gtag: state => window.dataLayer.push(['consent', 'update', { ad_storage: state }]) };
}
const always = () => true;

let page = open({}, { wp_has_consent: always });
page.tick();
assert.deepEqual(page.calls, [], 'no consent type: nothing is granted before a decision');
assert.equal(page.jar.has('mg_marketing_consent'), false);

page.gtag('denied'); page.tick();
assert.deepEqual(page.calls, [false], 'a refusal is not overturned a second later');
assert.equal(page.jar.get('mg_marketing_consent'), 'denied');
page.gtag('granted'); page.tick();
assert.deepEqual(page.calls, [false, true], 'a later acceptance counts');
assert.equal(page.jar.get('mg_marketing_consent'), 'granted');

page = open({ mg_gads_consent: 'granted' }, { wp_has_consent: always });
assert.deepEqual(page.calls, [], 'the old, click-free cookie proves nothing');
assert.equal(page.jar.has('mg_gads_consent'), false, 'and is removed');

page = open({}, { wp_has_consent: () => false, wp_consent_type: 'optin' });
assert.deepEqual(page.calls, [], 'opt-in without an answer is undecided');
page = open({ wp_consent_marketing: 'allow' }, { wp_has_consent: always, wp_consent_type: 'optin' });
assert.deepEqual(page.calls, [true], 'saved WP Consent API answer');
page = open({}, { wp_has_consent: always, wp_consent_type: 'optout' });
assert.deepEqual(page.calls, [true], 'explicit opt-out rule');
page = open({ cmplz_marketing: 'deny' });
assert.deepEqual(page.calls, [false], 'other cookie managers still recognised');
console.log('Consent bridge: undecided, refusal, acceptance, legacy cookie and consent types passed.');
