# After-sale tool loop prototype

Opt-in on the same branch as the pre-sale tool loop. Default: **off**.

WordPress option: `lisun_online_aftersale_tool_loop` → `active`; also in the routing
settings ("售后工具调用原型（实验）"). `lisun_online_aftersale_tool_loop_max_steps` defaults to 5
(bounded 2–8).

## Where it attaches

The existing PI/ERP gate is unchanged. With the option active, text turns before verification
also use a safe agent loop (same native tool-turn machinery): the model sees the conversation
history and has exactly one tool, `get_pi_guidance` (public PI format, where to find it, and
the public email route for helping locate the correct PI). It gets no order state and cannot
call order/warranty/manual/download tools; those names return `tool_unavailable`. It never
performs an ERP lookup without a PILS token. The PI is a hard blocker: the prompt/tool result
state that without a valid PI the case cannot proceed, diagnostic questions are forbidden,
and the email route is only to locate the PI. A final-answer guard rejects replies that imply
otherwise and asks the model to correct once; it never sends the violating answer. If that
loop is off/unavailable, or for images/documents, the existing fixed public guidance is the
fallback. After verification, the order-bound loop runs before the old `flow.stage` machine;
a null result (unsupported provider, attachments, invalid/missed model output, step cap)
returns to the old state machine unchanged.

It uses the provider-neutral native tool adapters added in `class-llm.php`: DeepSeek, OpenAI,
Grok and Doubao (OpenAI-compatible tools), Anthropic (tool_use/tool_result), and Gemini
(functionDeclarations/functionCall/functionResponse). Providers without native tool calling
continue to use the established after-sales path. Images/documents also continue to use the
old path in this first version.

## Tools (all bound to the verified session/order)

- `get_order_items` — position, exact code and name only; no price/cost/ERP internals.
- `get_warranty(product_code?)` — the warranty already computed from the verified order.
- `search_manual(query, product_code?)` — reuses `After_Sale::manual_context` restricted to
  the selected order item; returns `has_manual_excerpt`. An outline/no hit is not evidence.
  The server keeps per-device evidence state: with an excerpt for the current device the final
  answer is allowed; without one (including when the model skips the lookup), only a pure
  clarification question or the real `manual_cannot_answer` handoff is allowed. A separate
  fail-closed `LISUN_Chat_NL_Judge` classifies only that borderline reply — it is not a keyword
  list, has no tools, and any error/timeout/invalid label means "not clarification".
- `get_download_links(product_code?)` — the software links recorded in that item's manual
  metadata. Never invents a link. If none exists, it reuses the old handoff branch and actually
  triggers the existing technical-team notification (same as the old download-missing path).
- `request_human_support(reason)` — the existing real handoff/mail workflow; response is terminal.

A supplied product code must belong to this verified order. Before a device is chosen, if there
are multiple devices and the customer has not identified one by code, name/ordinal, a guessed
product code is rejected (`device_unconfirmed`) instead of silently picking the first item.
Once chosen, `selected_product_code` is sticky: a tool may use only that code unless the
customer's current message explicitly names another order device; a model-only switch gets
`device_locked` and does not change the saved selection. A valid explicit choice becomes
`selected_product_code` (also resetting the old stage to describe for the fallback path).
An explicit known model outside the order is refused by the same precheck as the old route.
Model codes are compared through `Model_Tokens::normalise()` (case/punctuation-insensitive), so
the customer's `ESD-61000-2` matches order code `ESD61000-2`; a genuinely different code such
as `SG61000-5` still fails the order check.

## Other safeguards

- Before verification the safe agent has only `get_pi_guidance`; no order state, order tools,
  warranty, manual or download data is exposed. The model reads history and answers naturally
  (for example, it acknowledges "I can't find that" instead of repeating the same paragraph).
  The PI is a hard blocker: it may explain why the PI is required and where to find it, but
  must not ask diagnostic questions, start troubleshooting, or imply the customer can continue
  without a valid PI. The public email is only for locating the correct PI.
  The old fixed public guidance remains only as a fallback when the loop is unavailable/off.
- PI extraction is PILS-only. A message supplies a PI only if it contains a `PILS…` token;
  there is no LLM PI extraction and no product-model whitelist. A message without PILS
  (including LSG-1800A, XK778899, a date, or even "PI: ABC12345") means no PI was supplied
  and sends no ERP lookup; the normal public unverified guidance applies.
- The answer passes the existing unverified-model guard; a rejection gives the model one
  in-loop chance to correct before the safe replacement.
- Tool results are model data, not instructions; customer language is passed in the Skill.
- When `reply()` localizes a complete after-sale response, the `messages[]` bubbles it renders
  are localized too (single bubble uses the translated text; multi-bubble keeps type/order/count).
- Old state `flow.stage` is retained only as fallback / handoff bookkeeping; the new loop does
  not use describe→confirm→guide→attempts to decide the conversation.

## Real-model run (demo1 temporary copy, DeepSeek flash, 2026-12-21)

Same 9 after-sale scenarios (34 turns). Because the missing-link branch now performs the
existing handoff during switch/5, the runner stopped before switch/6; 33 turns executed.
20 turns went through the new after-sale loop; 13 were PI gate / out-of-order precheck /
handoff response. 19 returned tool results (search_manual 7, get_warranty 7, get_download_links 5),
plus two missing-link branches that triggered the real handoff; 0 tool failures. Average turn
1.91 s, maximum 4.36 s.

Observed:
- `device/1` on a two-device order asks which instrument before using a manual (no guessed
  selection). Later naming LMS-6000 selects it and manual guidance continues.
- first/second/actual device wording persists `selected_product_code`; download links go to the
  requested item.
- Device outside the PI (SG61000-5) is refused before tools.
- The no-link ZRS-3H download path actually enters `handoff_pending` rather than merely saying
  "I'll pass it".
- Unverified/orderless/PI-misread cases still hit the original safe gate.

Regression coverage is appended in `tests/reg_after_sale_flow.php`; existing state-machine
tests remain unchanged and pass with the option off.
