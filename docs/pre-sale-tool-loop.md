# Pre-sale tool loop prototype

This branch is an opt-in experiment. It does not replace the PR #9 flow by default.

## Switch

WordPress option: `lisun_online_presale_tool_loop`

- `off` (default): existing pre-sale routing and generation.
- `active`: pre-sale text conversations use the tool loop.

The setting is in LISUN Chat settings under routing ("售前工具调用原型（实验）").
Only pre-sale text turns are covered. Turns with an image or uploaded document, and any
loop failure, return to the established flow. No table schema or email template changes.

## What changed

- The model gets a large pre-sale skill (configured persona + tool policies) and three
  read-only tools:
  - `search_products(query)` — candidate codes/names/short descriptions/URLs.
  - `get_product_details(code)` — complete catalogue record including the DOM-expanded
    specification tables, and its product page URL.
  - `search_knowledge(query)` — approved knowledge-base excerpts with sources.
- The model chooses the tool and the query. It sees the tool result before choosing the
  next tool or producing the customer answer. It is not tied to a question stage.
- Prices and internal ERP fields are never returned by these tools.
- Every model turn is also a potential answer turn; greetings need no tool.
- Final answers still pass the existing unverified-model gate and contact-promise sanitizer.
- At most `lisun_online_presale_tool_loop_max_steps` model steps per message (default 5,
  bounded 2–8). If no final answer is produced, the handler returns null and the old path runs.
- A tool call emits the action `lisun_chat_tool_call` with step/name/ok/ms (no customer text).
  Each model step is recorded in `lisun_chat_timing_ms` as `tool_loop_step_N`. Successful results
  use response `source = "tool_loop"`; sources come from the tools actually called.

## Native tool calling and fallback

`class-llm.php` now gives every configured provider native tool support. DeepSeek, OpenAI,
Grok and Doubao use their OpenAI-compatible `tools` / `tool_calls` API with their own
endpoint. Anthropic uses `input_schema` plus `tool_use` / `tool_result` blocks; Gemini uses
`functionDeclarations` + `functionCall` / `functionResponse`, with Gemini-native parts
(including `thoughtSignature`) replayed on the next turn and function-calling mode AUTO.
All parallel calls in one assistant turn are executed and answered with matching tool ids,
then the loop continues. The strict JSON fallback still exists for a provider that is
unavailable or has no native implementation. The same tool registry, validation and guard
apply to both paths.

## Evidence from demo1 real-model run

The same 9 pre-sale scenarios (38 turns) were run against a temporary plugin copy on demo1
with the switch active. All 38 turns completed through the tool loop (no fallback to the old path).
In the latest full run, 26 turns called at least one tool and 12 short follow-ups / restatements
answered from the conversation without a new call (their `sources` list is consequently empty).
66 tool calls were made: `get_product_details` 36, `search_products` 24, `search_knowledge` 6.
Average turn latency was about 3.7 seconds and the maximum about 9.1 seconds. After adding two
skill rules, a 25 kV ESD question and a "which measurements would we lose" follow-up were re-run
and returned consistent answers. A final-answer model-number rejection now sends the validator
feedback back to the model for one correction (or a safe replacement if no step remains).

This is a prototype result, not a claim of deterministic correctness. Model answers remain
subject to stochastic variation; review `/tmp` results/logs or re-run the scenario harness.

## Regression tests

`tests/reg_tool_loop.php` covers both the JSON fallback and native tool_calls path:
tool result feedback, source collection, malformed-output recovery, step cap, unverified
model guard, parallel tool-call id matching, and the opt-in default.
