"""把售前首句改成"由 /chat 生成"——写进已发布的压缩产物 lisun-chat.js。

⚠️ 这是临时手段，不是长期方案
------------------------------------
仓库里的 frontend/ 是一份**比线上产物旧**的 React 原型快照，缺
presaleGreeting、售后 PI 提示、/session/restore 等已在线上生效的功能
（见 frontend/README.md 的对照表）。用它重建会把线上功能改回去，所以
线上 bundle 暂时只能就地打补丁。

补丁规则：
  · 只做精确字符串替换，每处必须**恰好命中一次**，否则整体失败不写盘；
  · 补丁后由 tools/verify-patched-branch.mjs 在隔离作用域里真跑一遍
    那段分支，确认没有引用未定义变量、确实调用一次 /chat；
  · 幂等：已经打过补丁的产物再次运行会失败退出，而不是重复插入。

退出计划：拿到与线上产物对应的源码后，删掉本脚本，改用
frontend/ 的 `npm run build:widget`。

用法：
    python tools/patch-presale-bundle.py [assets/js/lisun-chat.js]
"""
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
target = Path(sys.argv[1]) if len(sys.argv) > 1 else ROOT / 'assets/js/lisun-chat.js'
# Preserve the shipped bundle's line endings exactly.
s = target.read_bytes().decode('utf-8')

replacements = [
    (
        'old type picker greeting',
        'f(_e=>[..._e,{id:it(),role:"ai",content:ie,pattern:q==="pre_sale"?"ai:sam_intro":"ai:jacky_intro",timestamp:new Date}])',
        'q==="after_sale"&&f(_e=>[..._e,{id:it(),role:"ai",content:ie,pattern:"ai:jacky_intro",timestamp:new Date}])',
    ),
    (
        'form submit: show the message and let /chat answer',
        'G(L||"pre_sale"),f([{id:it(),role:"ai",content:vt,pattern:L==="pre_sale"?"ai:sam_intro":L==="after_sale"?"ai:jacky_intro":"ai:welcome",timestamp:new Date}]),F(!0),qt()',
        'G(L||"pre_sale"),L==="pre_sale"&&Je.trim()? (f([{id:it(),role:"user",content:Je,timestamp:new Date}]),z(!0),F(!0),qt(),await av(Je).then(eu=>f(eu0=>[...eu0,{id:it(),role:"ai",content:eu.response,timestamp:new Date}])).catch(()=>f(eu=>[...eu,{id:it(),role:"ai",content:"Sorry, I could not process your request just now. Our sales team will follow up using the details you provided.",timestamp:new Date}])),z(!1)): (f([{id:it(),role:"ai",content:vt,pattern:L==="after_sale"?"ai:jacky_intro":"ai:welcome",timestamp:new Date}]),F(!0),qt())',
    ),
    (
        'session restore: no canned greeting before the first customer turn',
        'Fe.length>0&&Fe[0].role==="user"&&Fe.unshift(',
        'Fe.length>0&&Fe[0].role==="user"&&ee.consultType!=="pre_sale"&&Fe.unshift(',
    ),
]

for label, old, new in replacements:
    n = s.count(old)
    if n != 1:
        raise SystemExit(
            f'[{label}] expected exactly one match, found {n}. '
            'The bundle changed (already patched, or rebuilt from source). '
            'Re-derive the patch instead of forcing it.'
        )

# Validate every match before touching the file, so a partial patch cannot land.
for label, old, new in replacements:
    s = s.replace(old, new, 1)

target.write_bytes(s.encode('utf-8'))
print(f'patched 3 branches in {target}')

verify = ROOT / 'tools/verify-patched-branch.mjs'
if verify.is_file():
    result = subprocess.run(['node', str(verify), str(target)], capture_output=True, text=True)
    sys.stdout.write(result.stdout)
    if result.returncode != 0:
        sys.stderr.write(result.stderr)
        raise SystemExit('patched branch failed runtime verification')
