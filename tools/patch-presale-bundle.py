"""Patch the shipped minified widget (source files are not in this repository).

Fail closed if any exact token changes; this avoids replacing the wrong minified branch.
"""
from pathlib import Path

p = Path(__file__).resolve().parents[1] / 'assets/js/lisun-chat.js'
# Work with raw bytes to preserve the shipped minified bundle's CRLF exactly.
s = p.read_bytes().decode('utf-8')
replacements = [
    # The old type picker sends a pre-sale introduction before the user has
    # even entered the form. After-sales PI introduction remains unchanged.
    ('f(_e=>[..._e,{id:it(),role:"ai",content:ie,pattern:q==="pre_sale"?"ai:sam_intro":"ai:jacky_intro",timestamp:new Date}])',
     'q==="after_sale"&&f(_e=>[..._e,{id:it(),role:"ai",content:ie,pattern:"ai:jacky_intro",timestamp:new Date}])'),
    # /lead stores the profile, while /chat runs RAG + LLM and persists the
    # customer's single message. Display it once and await that first reply.
    ('G(L||"pre_sale"),f([{id:it(),role:"ai",content:vt,pattern:L==="pre_sale"?"ai:sam_intro":L==="after_sale"?"ai:jacky_intro":"ai:welcome",timestamp:new Date}]),F(!0),qt()',
     'G(L||"pre_sale"),L==="pre_sale"&&Je.trim()? (f([{id:it(),role:"user",content:Je,timestamp:new Date}]),z(!0),F(!0),qt(),await av(Je).then(eu=>f(eu0=>[...eu0,{id:it(),role:"ai",content:eu.response,timestamp:new Date}])).catch(()=>f(eu=>[...eu,{id:it(),role:"ai",content:"Sorry, I could not process your request just now. Our sales team will follow up using the details you provided.",timestamp:new Date}])),z(!1)): (f([{id:it(),role:"ai",content:vt,pattern:L==="after_sale"?"ai:jacky_intro":"ai:welcome",timestamp:new Date}]),F(!0),qt())'),
    # Session restore must not insert the generic canned greeting before the
    # first pre-sale customer turn if the user reloads during generation.
    ('Fe.length>0&&Fe[0].role==="user"&&Fe.unshift(',
     'Fe.length>0&&Fe[0].role==="user"&&ee.consultType!=="pre_sale"&&Fe.unshift('),
]
for old, new in replacements:
    n = s.count(old)
    if n != 1:
        raise SystemExit(f'expected exactly one match; found {n}: {old[:90]}')
    s = s.replace(old, new, 1)
p.write_bytes(s.encode('utf-8'))
print('Patched three unique presale greeting/submit/restore branches')
