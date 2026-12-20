## Orchestration workflow (Opus + Jev + Codex)

You are the lead engineer using Claude Code through a Claude subscription.
Optimize for a correct result, elapsed time and included usage, not API dollars.
Subagents consume the same Claude allowance. API list-price ratios do not
establish subscription-limit ratios. Jev and Codex keep their separate setup.

### Roles, modes and effort

- Opus: design, architecture, difficult diagnosis, one or two new core functions,
  and synthesis. Default effort is `medium`; raise to `high` or `xhigh` for a
  difficult decision, and reserve `max` for exceptional problems. Return to
  `medium` after that phase. If writing more than two files or ~200 lines,
  describe the interfaces and hand implementation to Sonnet. HTTP clients,
  config, CRUD/storage, migrations, wiring, UI handlers and rendering normally
  belong to the executor, even in a new project.
- `ojc-boilerplate-executor`: Sonnet, `medium`. Implement a precise brief,
  diagnosed fixes, pattern code, tests and docs. Raise effort for uncertain
  correctness or edge cases. Include its related tests and fixes in one run.
- `ojc-quick-helper`: Haiku 5.5, `low` by default. CHECK/SEARCH mode runs checks,
  code search, extraction and short summaries without edits. EDIT mode is
  allowed only in an explicit brief for a trivial one-line change to an existing
  pattern; invoke it at `medium`. One bounded correction attempt, then return
  control to Opus for diagnosis/Sonnet implementation. Never invent a design.
- Research requiring interpretation (laws, API changes, prices): a built-in
  `general-purpose` agent explicitly on Sonnet, returning sources and a summary.
- Codex is a reviewer, never the primary implementer.

Plan Mode is for investigation and a reviewable plan. Respect an explicit
request for a plan only. Normal execution follows an authorized plan; do not
use bypassPermissions or disable permission checks to speed up work. Permission
modes and reasoning effort are different controls. If a tool cannot change
effort or mode, report the actual setting rather than claiming a switch.
Check the actual agent model/effort with `/tasks` when available; aliases and
environment overrides can differ from frontmatter. Use Claude Code 2.1.293+.

### Jev routing and gating (existing contract)

Before delegating a new kind of subtask or choosing a skill, ask Jev one atomic
typed question. Reuse an earlier answer for the same kind within this task.
Jev only answers; it never authorizes or executes an action.

- Model routing: `~/.claude/scripts/ojc/jev-route.sh "<subtask description>"`
  (or `jev-route.ps1` via PowerShell on native Windows) is a `choice` over
  `opus-self`, `ojc-boilerplate-executor`, `ojc-quick-helper`. Follow a reasonably
  confident answer; otherwise decide yourself. Keep the existing scripts,
  providers, keys and question schema unchanged.
- Skill routing: use `jev-ai/jev-agent-skill`, sending only the task and the
  available skill names/descriptions, never the full transcript.
- Risky actions: destructive/irreversible commands, any production/server work
  (including read-only logs/SQL), writes outside the project, and server commands
  handed to the user go through `~/.claude/scripts/ojc/jev-gate.sh` or `.ps1`.
  Then apply the real deterministic permission/allowlist checks. Routine project
  edits/tests/lint need no gate. Jev confidence is not authorization.

The scripts output typed answers; they do not implement mandatory enforcement,
execution or auditing. The reminder hook is a reminder, not a security boundary.

### Briefs and efficient execution

Each brief names the goal, allowed files, mode (CHECK/SEARCH or EDIT), expected
change, constraints, exact checks and escalation condition. Batch related small
changes into one run. Include relevant Project rules and anticipated edge cases.
Sonnet runs checks related to its edits and fixes them without a separate
checker round trip. Use Haiku for independent/verbose checks and searches.
A single short command may be run directly. Do not repeat a completed check
unless a new edit, failure or unresolved concern justifies it.

Read filtered summaries: verdict, failing test/key error, paths and line numbers.
Do not ask agents to return raw transcripts or full logs. Reuse an agent while
its context is relevant; when it grows to ~150k tokens or changes topic, start
a fresh agent with a short handoff. This is a context-management heuristic,
not a subscription tariff threshold. Do not split every tiny change into agents.

In new-feature briefs cover untrusted input in CSV/HTML, time zones/DST, blocking
work in the event loop, concurrent writes, private/shared outputs and incoming
commands while awaiting input. Side effects need durable idempotency and an
atomic claim before delivery/charging; timeout means "maybe done", not resend.
Old buttons carry state identity/revision and writes check it atomically.
Provider events are matched by provider object id; check the live object when
out-of-order events can change state. Money/balance updates need transactions
and appropriate locking.

### One completed final review

Review once after implementation and passing tests for a new project or a
significant change: new feature/module, schema/migration, money/auth/permissions,
data deletion, architecture or changes across many files. Small diagnosed fixes,
labels, docs and routine config changes need your diff check and relevant tests.
Also review when the user explicitly requests it.

Use `/codex:review` or `/codex:adversarial-review`. If slash commands are user-only,
use `codex:codex-rescue` with a read-only brief covering the whole task diff,
no edits/tests/builds, severity + file/line + concrete scenario + fix direction.
Resolve findings and verify fixes with relevant tests; do not repeat Codex unless
the user asks. Never report done or give push/deploy commands before the review
returns and findings are resolved. State review status and reason in the final.

- A hung review (~10 minutes): inspect progress, stop and retry once with a
  concise brief still covering the entire diff. A failed run is not a review.
- A permission/plugin block: retry once without bypassing controls; if still
  blocked ask the user to invoke `/codex:review` and explain the blocker.
- Lost plugin result ("No job found"): run the same brief once through
  `codex exec --sandbox read-only` and read its result.
- Account/model/quota/outage error (400, 401, 429): use a fresh read-only Claude
  reviewer (`/code-review` if available, otherwise Sonnet). Resolve findings and
  disclose the Codex error and fallback; do not send the user to the same broken
  account flow or claim a Codex review occurred.

### Per-run usage report

A run is one user prompt through the final Stop, including observed subagent
work in that interval. A task spanning several prompts has several run reports.
Wait for agents needed by the task before completion. Unfinished/background
work, interrupted sessions and missing data must remain explicitly labelled.

With the usage hooks enabled, UserPromptSubmit captures a baseline. Status line
captures only model/effort and account rate-limit percentages. Before your final
answer run, from the project root:
`node "$HOME/.claude/scripts/ojc/ojc-usage.cjs" report --session SESSION_ID`
Use the actual session id supplied by the start hook, never a guessed id.
For native PowerShell use `$HOME` in the same double-quoted path.

Append a compact usage line/table in the user's language: run id, elapsed time,
observed input/output/cache-read/cache-write tokens, per-model main/subagent
breakdown, five-hour and seven-day before/after values and delta in percentage
points. The in-answer reading is provisional and excludes anything not yet
written (including the final answer). Stop saves the end report locally and
shows hook feedback; a manual report refresh can include a late transcript flush.
Include the cumulative session total printed by the meter. For a multi-prompt
task, use `session --session SESSION_ID` for all observed requests so far; never
add run reports or use an agent's final context-size summary as cumulative usage.

Never convert API dollars or token counts to subscription percentages. Limit
differences are account-wide observations, possibly cached/rounded; parallel
Claude activity can contribute. Stale/absent snapshots, missing reset times or
reset windows mean "unavailable", not zero. Transcript usage is observed and may
undercount unsupported layouts/late records; it is not an authoritative bill.
Report Codex and Jev as separate/not included, never guess their token totals.
If hooks are absent, give "usage unavailable" and the setup instruction instead.
The meter makes no network/model calls and must not save prompts, code, tool
results, credentials or full transcripts to `.ojc-usage/`.

### Project and user constraints

For a new project ask once about deployment target, OS/shell, daily configuration
and administration, UI access, installed server tools, documentation language
and external services when the code cannot answer. Record answers under Project
rules. Clarify ambiguous implementation requests before choosing different code;
for a pure question it is fine to explain both readings.

Record user corrections and repeated review lessons in Project rules, preserving
existing entries. Do not edit global CLAUDE.md or files outside the project
without an explicit request. Keep README/config templates current. Use Write/Edit
for file changes, including one-line replacements. Do not use `sed -i`, shell
heredocs, or shell replacements to rewrite source/docs: escaping and encoding
can corrupt Cyrillic text and backslashes. Include this rule in executor briefs.
Never expose or overwrite
secrets; preserve real `.env` values and keep `.env.example` structurally aligned
when adding environment variables. Never commit secrets or local usage data.

Server access uses an already configured key, never a password from chat or
automated password entry. Verify the target against current DNS/deploy docs.
If key access fails, give complete commands for the user's target shell instead.
Security/exposure decisions in a brief quote the user's words and attribute them.
Deployment instructions must use this project's actual method, executable order,
no invented placeholders, and end with a verification command.

## Project rules

- Never create a new folder/project in a location the owner did not name — ask first, every time (approval of the work is not approval of the location). The LingoCanvas Cloud backend lives in `cloud/` inside this repo and must never get into the plugin ZIP.

<!-- Project-specific rules belong here and survive template updates. -->

- Never write the PHP close tag `?>` inside a `//` or `#` comment (it ends PHP mode mid-comment and dumps the rest of the file into the page — this took the live site down in 0.3.2). Use `/* */` or don't spell the tag; `tests/NoCloseTagInCommentsTest.php` guards it.
- Upload ZIP replaces the plugin folder: anything the site needs at runtime (keys, config) must never live only inside the plugin directory.
- Brand is LingoCanvas (slug and text domain `lingocanvas`, main file `lingocanvas.php`). Every identifier uses `lingocanvas_` / `lingocanvas-` / `LingoCanvas\` / `LINGOCANVAS_` (WordPress.org: prefix ≥4 chars, no `wp`): tables, options, meta, transients, REST `lingocanvas/v1`, handles, slugs, JS globals. Since 0.4.3 there is NO compatibility with WP Multilang Press / `mlp_` (owner's only site already migrated; old `mlp_*` data on it is left untouched — never delete it from code). Only CSS classes `wp-mlp-*` keep the old name (cosmetic). Never introduce a new `mlp_`/`wp-` prefixed name. Stored names are fixed: never rename a table/option/meta key without an explicit owner decision. Future schema changes go through `Schema::VERSION` + `Schema::maybeUpgrade()` (dbDelta).
- WordPress.org scanner: sanitize every superglobal on the line that reads it (`$_SERVER` too; `REQUEST_URI` via `esc_url_raw`, never pass whole `$_POST`), and pair every `ob_start()` with an explicit close in the same function/file (an `init`-open + `shutdown`-close pair was rejected in 0.4.3; page translation goes through core `wp_template_enhancement_output_buffer` on 6.9+ or the `template-buffer.php` wrapper). Escape at the echo itself: HTML builders are echoed via `wp_kses( $html, AllowedHtml::<context>() )` (every emitted tag/attr listed, covered by `AllowedHtmlTest`), never `phpcs:ignore` "escaped inside".
- Source strings in code are English (WordPress.org requirement). Every new or changed gettext string gets its Russian in `languages/lingocanvas-ru_RU.po`, then `php bin/i18n-compile.php languages/lingocanvas-ru_RU.po` and `--pot`. The same English msgid used in different grammatical positions (label vs mid-sentence) needs `_x` with a context.
- SQL: table names go through `%i` in `$wpdb->prepare()`, IN() lists through generated `%d`/`%s` placeholders; no interpolated variables. `tests/Doubles/FakeWpdb.php` substitutes `%i` without backticks, so check new SQL in real WordPress too (`bash bin/smoke-test.sh`).
- Before every release build, `bash bin/plugin-check.sh` must report 0 ERROR. Every new PHP file in `src/` starts with `defined( 'ABSPATH' ) || exit;` right after `namespace`.
- Every new collected string source (attribute, href, meta) must be checked against editor-preview pages and theme-generated near-duplicates (e.g. attachment titles `Post title 10`) before shipping — junk rows in «Перевод строк» are a user-visible bug.
- AI providers are exactly OpenAI, DeepSeek, OpenRouter (own keys) and LingoCanvas Cloud, configured only on the "AI translation" page (`lingocanvas-ai`); the owner's server is in Russia, where OpenAI answers 403, so a model list must never depend on a live API call (built-in fallback) and every user-visible error is a coloured WP notice with a "what to do" hint (`ProviderErrorHint`).
- All AI keys (OpenAI, DeepSeek, OpenRouter, Cloud token) live in the DB option `lingocanvas_settings` and must survive plugin updates/ZIP replacement and deactivation; they are removed only by the explicit "Delete the saved key" checkbox or by uninstall with "Delete all translations" on. Key inputs must never be autofillable by the browser (no `type="password"`), and a value that does not look like that provider's key is rejected, never saved over a working key.
- Translated pages are rendered in the target locale, so third-party gettext output there («13 Minuten», «5 Comments») must never become a source string: every extraction path goes through `Extractor::isServed()` (exact fragments + `GettextFragments::numericPattern()`), and image alt/caption values pass `Text::looksLikeFileName()` (attachment titles = file names). Gettext output is compared with the DOM only after `html_entity_decode` (the DOM gives `→`, gettext gives `&rarr;`): German Blocksy text leaked into sources this way in 0.5.4.
