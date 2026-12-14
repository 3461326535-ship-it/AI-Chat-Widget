// Run with node tests/reg_attribution.js (no dependencies).
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const template = fs.readFileSync(__dirname + '/../includes/class-embed.php','utf8').split("<<<'JS'\n")[1].split('\nJS;')[0];
function configured(policy) { return template.replace('__LISUN_POLICY__', JSON.stringify(policy)); }
const script = configured({mode:'zaraz',ads_id:'Encx',analytics_id:'uzbE'});
const jar = {};
let now = Date.now();
const events = {};
const document = {
    addEventListener(name, fn) { events[name] = fn; },
    get cookie() { return Object.entries(jar).map(([k,v]) => k+'='+v).join('; '); },
    set cookie(value) {
        const [k,v] = value.split(';')[0].split('=');
        if (value.includes('max-age=0;')) delete jar[k];
        else jar[k] = v;
    }
};
function hit(path,ref='',allow=true) {
    document.title = 'Product';
    document.referrer = ref;
    now += 10000;
    vm.runInNewContext(script,{document,window:{zaraz:{consent:{APIReady:true,getAll:()=>({Encx:allow,uzbE:allow})}}},location:new URL('https://test.example'+path),URL,URLSearchParams,Date:{now:()=>now}});
    return JSON.parse(decodeURIComponent(jar.lisun_landing || '%7B%7D'));
}
const first = hit('/item?gclid=one&gbraid=two&utm_term=LED&utm_content=blue&private=secret','https://google.com/').first;
assert.equal(first.ids.gbraid,'two');
assert.equal(first.utm.utm_content,'blue');
assert.ok(!document.cookie.includes('secret'));
let state = hit('/contact','https://test.example/item');
assert.equal(state.last,'first');
assert.equal(state.paid,'first');
now += 4*86400000;
state = hit('/other');
assert.equal(state.first.ids.gclid,'one');
assert.equal(state.paid,'first');
assert.deepEqual(state.last.ids,{});
state = hit('/offer?yclid=next');
assert.equal(state.paid,'last');
state = hit('/home','https://social.example/');
assert.deepEqual(state.paid.ids,{yclid:'next'});
assert.equal(state.last.referrer,'https://social.example/');
for(let i=0;i<25;i++) hit('/product/'+i,'https://test.example/');
assert.ok(jar.lisun_visits.length<=3100);
assert.ok(JSON.parse(decodeURIComponent(jar.lisun_visits)).length<=20);
now += 31*86400000;
state = hit('/new?msclkid=test');
assert.deepEqual(state.first.ids,{msclkid:'test'});
hit('/refuse','',false);
assert.equal(Object.keys(jar).length,0);
console.log('journey tests passed');

// Same document, asynchronous CMP, separate choices and withdrawal.
let choices = {};
const consent = {APIReady:false, getAll:()=>choices};
vm.runInNewContext(script,{document,window:{zaraz:{consent}},
    location:new URL('https://test.example/page?gclid=same-page'),URL,URLSearchParams,Date:{now:()=>now}});
assert.deepEqual(jar,{});
consent.APIReady = true;
events.zarazConsentAPIReady();
assert.deepEqual(jar,{});
choices.uzbE = true;
events.zarazConsentChoicesUpdated();
assert.ok(jar.lisun_visits && !jar.lisun_landing);
now += 10000;
choices.Encx = true;
events.zarazConsentChoicesUpdated();
assert.equal(JSON.parse(decodeURIComponent(jar.lisun_landing)).first.ids.gclid,'same-page');
assert.equal(JSON.parse(decodeURIComponent(jar.lisun_visits)).length,1);
const previous = jar.lisun_landing;
now += 10000;
events.zarazConsentChoicesUpdated();
assert.equal(jar.lisun_landing, previous);
choices.uzbE = false;
events.zarazConsentChoicesUpdated();
assert.ok(jar.lisun_landing && !jar.lisun_visits);
choices.Encx = false;
events.zarazConsentChoicesUpdated();
assert.deepEqual(jar,{});
console.log('Zaraz consent tests passed');

function runMode(policy, api={}) {
    vm.runInNewContext(configured(policy), {document,window:api,
        location:new URL('https://test.example/demo?gclid=demo'),URL,URLSearchParams,Date:{now:()=>now}});
}
runMode({mode:'zaraz'});
runMode({mode:'wp'});
assert.deepEqual(jar,{});
runMode({mode:'manual',ads:true,analytics:false});
assert.ok(jar.lisun_landing && !jar.lisun_visits);
runMode({mode:'manual',ads:false,analytics:true});
assert.ok(!jar.lisun_landing && jar.lisun_visits);
runMode({mode:'manual',ads:true,analytics:true});
assert.ok(jar.lisun_landing && jar.lisun_visits);
runMode({mode:'off'});
assert.deepEqual(jar,{});
let wpAllowed = 'statistics';
runMode({mode:'wp'}, {wp_has_consent:key=>key===wpAllowed});
assert.ok(!jar.lisun_landing && jar.lisun_visits);
wpAllowed = 'marketing';
events.wp_listen_for_consent_change();
assert.ok(jar.lisun_landing && !jar.lisun_visits);
runMode({mode:'zaraz',ads_id:'adv',analytics_id:'stat'}, {zaraz:{consent:{APIReady:true,getAll:()=>({adv:false,stat:true})}}});
assert.ok(!jar.lisun_landing && jar.lisun_visits);
console.log('tracking modes passed');
