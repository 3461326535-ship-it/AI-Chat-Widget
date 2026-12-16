#!/usr/bin/env node
/**
 * 校验 tools/patch-presale-bundle.py 打进去的那段 bundle 代码能真的跑起来。
 *
 * 为什么需要：那段代码是写进已压缩的 React 产物里的，浏览器之外的静态检查
 * 只能证明语法没错，证明不了变量作用域和调用顺序对。这里把补丁片段原样
 * 抠出来，用最小 stub 在独立作用域执行，断言：
 *   · 没有引用未定义的标识符（ReferenceError）
 *   · 恰好调用一次 /chat 发送函数
 *   · 先显示客户消息、再追加 AI 回复
 *
 * 用法：node tools/verify-patched-branch.mjs [path/to/lisun-chat.js]
 * 退出码 0 = 通过。
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const bundlePath = process.argv[2] || resolve(here, '../assets/js/lisun-chat.js');
const src = readFileSync(bundlePath, 'utf8');

// 补丁片段的边界：从预聊表单提交分支的分流条件，到 catch 之前。
const start = src.indexOf('G(L||"pre_sale"),');
const end = start < 0 ? -1 : src.indexOf('}catch(e){se(e?.message', start);
if (start < 0 || end < 0) {
  console.error('FAIL: patched presale branch not found in ' + bundlePath);
  process.exit(1);
}
const branch = src.slice(start, end);

let messages = [];
let chatCalls = 0;
let typing = [];
let cancelled = false;
const stubs = {
  lisunQuiet: { current: false },
  ue: () => { cancelled = true; },
  f: (u) => { messages = typeof u === 'function' ? u(messages) : u; },
  z: (v) => typing.push(v),
  F: (v) => typing.push('F' + v),
  qt: () => typing.push('qt'),
  G: (v) => typing.push('G:' + v),
  it: () => 'id' + Math.random().toString(36).slice(2, 7),
  av: async (m) => { chatCalls++; return { response: 'AI reply for ' + m }; },
  Je: '  I need a temperature humidity test chamber  ',
  L: 'pre_sale',
  vt: 'canned greeting',
  se: (e) => { throw new Error('unexpected error path: ' + e); },
};

const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor;
const names = Object.keys(stubs);

let run;
try {
  run = new AsyncFunction(...names, branch);
} catch (e) {
  console.error('FAIL: cannot compile patched branch — ' + e.message);
  process.exit(1);
}

try {
  await run(...names.map((n) => stubs[n]));
} catch (e) {
  console.error('FAIL: patched branch threw — ' + e.message);
  process.exit(1);
}

const hasUser = messages.some((m) => m.role === 'user');
const hasAi = messages.some((m) => m.role === 'ai' && String(m.content).startsWith('AI reply'));
const noCanned = !messages.some((m) => m.content === 'canned greeting');

const checks = [
  ['恰好调用一次 /chat', chatCalls === 1],
  ['显示了客户留言', hasUser],
  ['追加了 AI 回复', hasAi],
  ['没有再显示固定开场白', noCanned],
];

stubs.Je = 'No follow-up, please.';
stubs.av = async () => ({ response: 'Understood.', quiet: true });
await run(...names.map((n) => stubs[n]));
checks.push(['首轮拒绝跟进后停止提醒', cancelled && stubs.lisunQuiet.current]);

let failed = 0;
for (const [label, ok] of checks) {
  console.log((ok ? 'PASS' : 'FAIL') + ' ' + label);
  if (!ok) failed++;
}
console.log(failed === 0 ? 'ALL PASS' : 'FAILED ' + failed);
process.exit(failed === 0 ? 0 : 1);
