// Run with node tests/reg_attribution.js (no dependencies).
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
const script = fs.readFileSync(__dirname + '/../includes/class-embed.php','utf8').split("<<<'JS'\n")[1].split('\nJS;')[0];
const jar = {};
let now = Date.now();
const document = {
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
    vm.runInNewContext(script,{document,window:{wp_has_consent:()=>allow},location:new URL('https://test.example'+path),URL,URLSearchParams,Date:{now:()=>now}});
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
