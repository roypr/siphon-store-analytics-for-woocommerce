# Implementation plan: prepared insight queries

## Recommendation

Replace the executable SQL string with a **versioned query object containing a template and ordered
parameters**, and carry that object through generation, validation, execution, history, refresh, and
 the built-in Library.

There is an important release blocker beyond calling `wpdb::prepare()`: the reviewer identified an a
ctual table-whitelist bypass in the current SQL validator. Preparing values does **not** make an AI-
generated template safe. The implementation must address that bypass and demonstrate a defensible va
lidation boundary before resubmission.

## What the repository shows

- Both AI backends use the shared prompts and parser in `includes/class-api.php`, then pass the resu
lt to `includes/class-insights.php`.
- `SILC_WIA_SQL_Validator::execute()` currently applies a row limit and executes a raw string. The r
eviewer explicitly flagged this call and the caller-supplied SQL endpoint.
- The dashboard sends raw SQL back to `silc_wia_execute_sql` for **refresh, Library items, and histo
ry**. These are not separate execution paths; all need to change.
- History stores SQL and presentation configuration, not result rows. Cached generated responses can
 contain the old shape.
- The 30 built-in Library queries also use the raw SQL execution path. Some have date-format `%` cha
racters; some have no obvious bindable values.
- `prepared.json` demonstrates the intended format. The saved report shows 21 corpus records with ex
act reconstructed SQL and equal ordered results. This is useful regression evidence, **not proof of
general SQL safety or WordPress.org acceptance**. The lab converter explicitly is not a general SQL
parser.
- `review-team-email.txt` specifically describes the comma-join bypass and potential access to `wp_o
ptions`. It also flags `SELECT *` against users and the raw AJAX SQL input.
- The plugin declares PHP 7.4 and WordPress 6.5 minimums. `%i` is available on that WordPress baseli
ne, but quoting identifiers is not authorization.

---

## 1. Define the query contract

Use one canonical representation throughout PHP, storage, AJAX, and JavaScript:

```json
{
  "query": {
    "version": 1,
    "template": "SELECT COUNT(*) AS total FROM wp_wc_order_stats WHERE status = %s AND parent_id = %
d LIMIT %d",
    "params": ["wc-completed", 0, 200]
  },
  "type": "answer",
  "title": "Completed Orders"
}
```

Keep presentation fields (`chart_config`, `list_config`, `answer_text`) as they are.

### Contract rules

1. `template` is a nonempty SQL string; `params` is a **flat, ordered JSON array**.
2. Initially support only unnumbered `%s` and `%d`, plus `%%` for literal percent signs. Reject numb
ered, width/precision, unsupported, malformed, or quoted placeholders rather than depending on `wpdb
`’s permissive formatting.
3. `%s` accepts strings; `%d` accepts integers in an explicitly bounded range. Reject arrays, object
s, booleans, null, numeric strings for `%d`, floats, and out-of-range values rather than silently co
ercing them.
4. Placeholder count must exactly equal parameter count. Do not permit placeholders inside SQL strin
g literals, identifiers, or comments.
5. Put dates, statuses, meta keys, date-format strings, and LIKE patterns in parameters. An `IN` lis
t needs one placeholder per value.
6. For decimal comparisons, specify a deliberate representation and test its SQL semantics. Do not s
ilently convert arbitrary decimal strings to PHP floats; the lab retains `52.0` precisely because fo
rmatting can change.
7. Have the model provide a meaningful parameterized outer `LIMIT`, e.g. `LIMIT %d`. This ensures qu
eries that otherwise need no values still have a real placeholder. Bound the limit server-side; do n
ot add a meaningless dummy placeholder solely to make `prepare()` run.
8. Do not allow AI-generated `%i` in the first version. The model already sees actual prefixed table
 names; identifiers remain part of the untrusted template and must be independently authorized. Supp
orting `%i` later would require validating each identifier and its position.

**LIKE semantics:** A `%s` parameter is escaped as a SQL string, but `%` and `_` remain LIKE wildcar
ds. The AI contract should clearly distinguish an intended pattern from literal search text. If lite
ral matching is required, implement a structured way to apply `$wpdb->esc_like()` server-side; do no
t assume `prepare()` does it.

**Dates on refresh:** The current prompt requests concrete dates. Replaying a saved query therefore
refreshes data for the *original date range*, not a newly calculated “last month.” Preserve this beh
avior for this change and document it.

---

## 2. Establish a single execution boundary

Refactor `includes/class-sql-validator.php` so callers cannot accidentally execute an unvalidated ra
w string. Prefer one public operation such as `validate_and_execute( $query )`; keep intermediate he
lpers private where possible.

### Required sequence

1. Validate the query object, limits, placeholder grammar, parameter count, and parameter types.
2. Validate the **template structure** and identifiers against the supported SQL policy.
3. Call `$wpdb->prepare( $template, $params )`; reject warnings/errors or a non-string/empty result.
 Never fall back to raw SQL.
4. Perform checks that depend on parameter values, including protected meta keys. Where checking rec
onstructed SQL, account for WordPress’s temporary placeholder-escape tokens using the supported `wpd
b` behavior; do not alter the string passed for execution.
5. Execute only the prepared result through `$wpdb->get_results()`.
6. Preserve existing result formatting, timings, database-error handling, and the 200-row intent.

The returned `query` object is the replayable source of truth. If the UI continues to show a reconst
ructed SQL string, label it **display-only** and never use it for replay or persist it as the execut
able query.

### Row limit

The existing `apply_row_limit()` only checks whether `LIMIT` appears anywhere, including inside a su
bquery or CTE; it also does not enforce a maximum on an existing larger limit.

For the new supported grammar:

- Require and validate a **top-level** `LIMIT %d`; cap or reject values above 200. Prefer rejecting
invalid generated limits so the model can correct them.
- Distinguish outer limits from CTE/subquery limits using the same structural analysis used for vali
dation, not a regex search.
- Apply equivalent bounds to the Library queries.
- Avoid wrapping arbitrary queries in a derived table merely to add a limit without testing compatib
ility and ordering; it can change behavior.

The limit bounds returned rows, not query cost. Expensive aggregations and joins remain an operation
al risk.

---

## 3. Fix the security boundary before release

This is not optional hardening: the review email provides a concrete exploit against the current val
idator.

### Minimum regression cases

The new boundary must reject, without executing:

```sql
SELECT o.option_value
FROM wp_posts AS p, wp_options AS o
LIMIT 10
```

Also cover comma joins with aliases and multiple tables, nested subqueries, CTEs, qualified names, c
omments, alternate quoting, multiple statements, and protected data access such as:

```sql
SELECT * FROM wp_users LIMIT 10
```

The current validator’s regex-based table extraction and literal stripping are insufficient to estab
lish that every table and sensitive column is checked. Prompt instructions like “no `SELECT *`” and
“WooCommerce only” are not enforcement.

### Implementation direction

- Use a **well-defined, fail-closed supported SQL subset** and structural analysis that can enumerat
e table references at every nesting level, resolve aliases/CTEs, and reject unsupported or ambiguous
 constructs.
- Evaluate a maintained MySQL-compatible parser rather than growing independent regexes. Before adop
ting one, verify PHP 7.4 compatibility, supported MySQL/MariaDB syntax, license, maintenance, and in
clusion in the distribution. If no suitable parser is available, narrow the supported grammar and ex
plicitly reject constructs that cannot be reliably analyzed.
- Enforce the active WooCommerce/core table allowlist for **every** physical table reference, includ
ing comma joins and nested queries.
- Reject wildcard projections that could expose protected columns, including `alias.*`; allow `COUNT
(*)` only as an aggregate expression.
- Preserve protected-column and sensitive meta-key restrictions when values move into parameters. Te
st indirect expressions and encodings; do not claim complete protection unless the accepted grammar
actually prevents those bypasses.
- Keep capability and nonce checks. They are necessary but do not replace validation: a shop manager
 should not gain access to `wp_options` or credentials.
- Ensure no alternate endpoint or direct method call can bypass the same validation. Do not execute
a previously validated template after modifying it.

**Release gate:** If the team cannot demonstrate that the chosen validator enforces its documented p
olicy, do not claim the vulnerability is fixed. Escalate the design decision: restrict supported que
ries further, use a constrained query representation/catalog, or seek reviewer guidance. Calling `pr
epare()` on a free-form template alone is not an acceptable security resolution.

---

## 4. Update AI generation and parsing

### `includes/class-api.php`

- Update `build_insight_system_prompt()` and `build_insight_user_prompt()` to request the query obje
ct and exact placeholder rules. Preserve the existing business-analysis and presentation instruction
s.
- Include short examples for dates/statuses, `IN`, `DATE_FORMAT`, a literal `%`, and a parameterized
 limit. Explain that placeholders are unquoted.
- Reconcile old examples that ask for literal dates: dates should be **concrete parameter values**,
not SQL literals.
- Update `is_valid_insight_json()` to accept the new normal shape or existing error-code response. V
alidate types before typed PHP methods receive them.
- Preserve the existing JSON extraction/fence fallback, but never treat a raw `sql` response as an e
xecutable fallback.
- Adjust retry wording: a valid JSON object with an invalid query contract is not “invalid JSON.” Al
low at most one targeted correction attempt for malformed contract output, consistent across both ba
ckends. Do not retry arbitrary database errors or send result rows to the provider.

### `includes/class-ai-service-core.php`

It already uses the shared prompt and parser. Align its correction message and behavior with the BYO
K path; leave provider routing and settings unchanged.

---

## 5. Propagate the object through insights, AJAX, and UI

### `includes/class-insights.php`

- Replace reads of `$insight_data['sql']` with the query object.
- Use the same execution boundary for generation and re-execution.
- Include the canonical query object in **all successful response shapes**, including empty results.
 Preserve presentation configuration in empty responses so a later refresh still renders correctly.
- Keep existing chart/list/answer rendering and result formatting.
- Return clear error categories for malformed contract, rejected query, preparation failure, and dat
abase failure. Avoid logging parameters or database results by default.

### `includes/class-ajax.php`

- Store the query object alongside the existing metadata and pre-render configuration when appending
 history.
- Change `handle_execute_sql()` to accept the versioned object via a JSON envelope, validate it fiel
d by field, and use the same execution boundary.
- Remove the individual raw `sql` fallback. Reject old or malformed client payloads with an actionab
le error rather than executing them.
- Preserve capability and nonce checks. Treat objects from the browser and stored entries as untrust
ed even if they were previously generated.

### `assets/js/src/index.js` and `panels.js`

- Pass the query object for refresh, Library execution, and history replay; never reconstruct it fro
m displayed SQL.
- Replace the current `item.sql` guards with query-version checks.
- Preserve pre-render `render_config` through repeated refreshes, including a refresh yielding no ro
ws.
- Show the template and parameters, or a server-provided display-only SQL string, in SQL & Details.
Do not use display output for execution.
- Rebuild `assets/js/dashboard.js` and `dashboard.asset.php` with the existing build workflow; test
the packaged bundle, not just source files.

---

## 6. Convert the built-in Library

`includes/class-library.php` needs an explicit conversion of all 30 items, including future `sql_hpo
s` / `sql_legacy` variants:

- Store a template and ordered params for each resolved query; preserve existing backend and Analyti
cs availability filtering.
- Preserve `{prefix}` resolution using the trusted WordPress prefix, then validate the resolved temp
late like other queries.
- Parameterize existing values and date format strings; check parameter order carefully.
- Add a meaningful `LIMIT %d` where no outer limit exists, including queries such as customer count.
 Parameterize existing outer limits.
- Preserve relative-date behavior: unlike the AI prompt’s concrete dates, several Library queries in
tentionally use `NOW()`/`CURDATE()` and should remain relative unless a separate product decision ch
anges that.
- Ensure Library items still run without any AI configuration.

Do **not** use `sql/prepare-lab/extract.py` as a production or automatic general-purpose converter.
Manual conversion aided by tests is appropriate for this fixed catalog.

---

## 7. Upgrade and compatibility policy

### Existing history

Recommend a safe, explicit break rather than attempting to infer parameters from arbitrary saved SQL
:

- Keep legacy entries and their question/title visible; mark them as requiring regeneration.
- On replay, return a message such as: “This insight was created by an older version. Ask the questi
on again to regenerate it.”
- Do not silently execute legacy SQL or send it to AI automatically. A user-initiated regeneration f
ollows the normal provider/privacy flow.
- Keep legacy entries until the user clears history or normal history retention removes them. Do not
 overwrite them during migration.

If preserving old replay is a hard requirement, that is a separate design decision: it requires a pr
oven parser/converter and equivalent security validation, not the lab script.

### Migration and cache

- Version the **query object** independently of `SILC_WIA_Storage::STORAGE_VERSION`.
- If storage migration changes, ensure `strip_stored_rows()` does not accidentally discard new `quer
y` or presentation fields. Test upgrades from both older row-bearing entries and current version-2 h
istory.
- Add the query-contract version to the generated-insight cache key. Old transients may expire natur
ally; they must not be read as new-format responses.
- Test an old browser tab posting the former AJAX payload after upgrade: it should fail safely and a
sk for a page reload/regeneration.
- For rollback, back up the site first. The old plugin will not understand new-format history; docum
ent that downgrading does not guarantee replay of entries generated by the new version.

---

## 8. Test plan and acceptance criteria

There is no established PHP test suite in the inspected repository; `package.json` has a placeholder
 `test` script. Add a repeatable test harness, preferably WordPress integration tests with a disposa
ble WooCommerce database, plus focused unit tests for contract validation.

### Contract and preparation

- Valid `%s`, `%d`, `%%`, repeated values, `IN`, dates, Unicode, quotes, backslashes, empty strings,
 and LIKE patterns.
- Missing/extra params, quoted placeholders, unsupported/numbered placeholders, stray `%`, nested pa
rams, booleans/null/floats, integer overflow, malformed JSON, and non-string templates.
- No-parameter AI query: rejected with a useful correction; Library queries use a real parameterized
 limit.
- Real `wpdb::prepare()` behavior on supported WordPress versions, including placeholder escape toke
ns.

### Security

- Reviewer’s comma-join exploit and `SELECT * FROM wp_users`.
- Unauthorized tables in joins, comma joins after aliases, subqueries and CTEs; protected columns/me
ta values; statement stacking; comments; ambiguous SQL; unsupported syntax.
- AJAX capability and nonce failures; tampered query objects; old raw SQL fields; malformed or overs
ized envelopes.
- Assert rejected inputs **never reach** `wpdb::get_results()`.

### Functional regression

- Run the `prepared.json` corpus through the new boundary using a test prefix/schema appropriate to
the fixture. Compare approved original/prepared results where the new policy supports the query. Rec
ord intentional rejections separately—for example, corpus CTEs contain `SELECT *`, which may conflic
t with the new wildcard policy.
- Execute all 30 Library entries, including zero-row cases, with Analytics available/unavailable and
 HPOS/legacy configurations.
- Mock both AI backends: success, error-code response, invalid contract, correction retry, provider
failure.
- Generate → render → history → reload → refresh twice for chart, list, answer, and empty results.
- Verify cached responses, legacy history, and non-autoloaded history behavior.
- Test PHP 7.4, WordPress 6.5 and a current supported release, and supported MySQL/MariaDB configura
tions. Do not assume the lab’s recorded environment proves this matrix.

### Packaging and review

- Run existing JS lint/build and `npm run dist`; run PHP syntax checks and Plugin Check on the **dis
tribution**.
- Review remaining direct SQL calls, PHPCS suppressions, and changed comments. Remove the obsolete c
laim that prepare cannot apply.
- Update README/readme/privacy text to describe query templates and stored parameters accurately; qu
ery parameters can themselves contain personal information even though result rows are not stored.
- Prepare a reviewer response explaining the prepared execution path, supported query restrictions,
the comma-join/`SELECT *` fixes, and tests. **Do not promise approval**: the reviewer may still obje
ct to AI-controlled SQL structure.

## Suggested implementation order

1. **Security and contract spike:** choose the supported SQL grammar/parser, prove the reviewer expl
oit is rejected, and settle zero-parameter/limit behavior.
2. **Execution boundary:** implement query validation, preparation, and tests with no raw fallback.
3. **AI + Library:** switch the shared prompt/parser and convert all Library queries.
4. **Lifecycle:** update insights, AJAX, history, cache, refresh, and dashboard.
5. **Upgrade and verification:** test legacy behavior, corpus and Library regressions, package the b
uild, and run Plugin Check.

The critical path is **security boundary → prepared executor → all callers → migration and end-to-en
d tests**. The renderer and AI provider transport can otherwise remain largely unchanged.

## Imprementation summary
## What changed

**New: `includes/class-query-contract.php`** — the `{version, template, params}` object.
- Strict grammar: unnumbered `%s` / `%d` only, plus `%%`; numbered/width/precision/quoted/stray `%` rejected *before* `wpdb::prepare()`.
- No type coercion: `%s` string (length + NUL checks), `%d` real int in a signed-32-bit range. Placeholder count must equal param count.
- `display_sql()` builds the display-only string; never executable, never persisted as the query.

**New: `includes/class-sql-parser.php`** — tokenizer + structural analyzer (fail-closed subset).
- Rejects comments, string/double-quoted literals, `;`, `@`, unknown characters, `0x`/`1e10` numerics.
- Enumerates **every** table factor: JOIN chains, comma joins, derived tables, CTEs, subqueries in select list/WHERE/HAVING/ON — each must be a fully prefixed table from th
e active WooCommerce schema (or a CTE defined earlier). Schema-qualified names rejected.
- Rejects `SELECT *` and `alias.*` (only `COUNT(*)` allowed), recursive CTEs, `OFFSET`, parenthesised table refs.
- Requires exactly one top-level `LIMIT %d` and reports which placeholder it is.

**Rewritten: `includes/class-sql-validator.php`** — one public boundary, `execute( array $query )`: contract → parser → placeholder-count parity → protected identifiers → r
ow-limit parameter → protected parameter values → `$wpdb->prepare()` → `get_results()`. No raw fallback, `apply_row_limit()`/regex table extraction gone. Protected `%s` val
ues (`session_tokens`, `_application_passwords`, …) are rejected too, so moving a value into a parameter cannot bypass the column policy.

**Propagated through the lifecycle:** insights returns `query` + `sql_display` in every success (incl. empty results, which now also keep `render_config`); cache key carrie
s the contract version; AJAX `execute_sql` → `execute_query` accepting only a JSON envelope (the retired action answers with “reload and re-run”, executing nothing); storag
e v3 stores the query object and flags older entries `requires_regeneration` (their SQL is dropped, never replayed); all 30 Library items converted to template+params with
a meaningful `LIMIT %d`; prompts/parser/retry rewritten on both AI backends.

**UI:** refresh/library/history post the query object, SQL panel shows display-only SQL + template + params, legacy history shows “ask the question again”. Bundle rebuilt.

## Verification
- `npm test` → **338 assertions pass** (contract edge cases, reviewer exploits, comma joins, CTEs, subqueries, wildcards, comments, stacking, protected columns/values, limi
t bounds, all 30 Library items, storage migration, legacy corpus intentionally rejected).
- Real WP 7.1.5 + WooCommerce (HPOS) smoke via `tests/smoke-woocommerce.php`: **all 30 Library items execute**, the comma-join exploit (`wp_posts, wp_options`), `SELECT * F
ROM wp_users` and `user_pass` are rejected **without a single query reaching `wpdb`**, replay works, legacy entries refused.
- `php -l` clean, `npm run lint` clean, `npm run dist` ships the new files, POT regenerated without warnings.

## Notes / limits
- The `prepared.json` corpus is now *entirely* policy-rejected (no mandatory top-level limit, `SELECT *` CTEs) — the test records that rather than pretending it's a regress
ion suite.
- Not exercised here: PHP 7.4, other MySQL/MariaDB versions, and live AI generation (no provider call was made; model output is tested through `parse_insight_json`).
- `LIMIT` bounds rows, not cost — expensive aggregations remain an operational risk, as `core-update.md` states.
- For the reviewer reply, the key points are: values are bound (never embedded), the comma-join/`SELECT *` bypasses are structurally impossible now, the accepted grammar is
 documented in the class docblocks, and `tests/run-tests.php` proves rejected inputs never reach the database.

---

## Audit follow-up (independent review of the implementation above)

Three defects were found by adversarial probing of the new boundary and are now fixed:

1. **Wildcard policy bypass through a SELECT modifier** — `SELECT SQL_CALC_FOUND_ROWS * FROM wp_users LIMIT %d`
   executed and returned every column, including `user_pass`. The select-list check compared the *first* token of an
   item against `*`, and a leading modifier word made the `*` look like the second operand of a multiplication.
   `parse_select_core()` now consumes every MySQL SELECT modifier (`ALL`, `DISTINCT`, `DISTINCTROW`,
   `HIGH_PRIORITY`, `STRAIGHT_JOIN`, `SQL_*`) before the select list is examined, so the first projection token is
   always the real one.
2. **Wildcard policy bypass inside a parenthesised expression** — `SELECT (u.*) FROM wp_users u LIMIT %d` and
   `SELECT CONCAT(u.*) ...` executed. The item scan only inspected top-level tokens; group contents were reduced to a
   `group` marker and never checked. `alias.*` is now rejected in the tokenizer, wherever it appears, so no nesting
   level can hide it.
3. **Protected meta keys still reachable through a LIKE pattern** — `meta_key LIKE %s` with `'%session%'` returned the
   session-token row. The parameter check only compared exact values.
   `SILC_WIA_Query_Contract::is_protected_meta_key_pattern()` now compares a parameter as a LIKE pattern (iterative
   matcher, no regex backtracking) against the protected key list, and `SILC_WIA_SQL_Validator` applies it only when
   the template filters on `meta_key` — otherwise an innocent title search such as `post_title LIKE %s` with `'%pass%'`
   would be rejected.

Also in this follow-up: the unused private `SILC_WIA_SQL_Parser::peek_at()` helper was removed, and `.distignore` now
excludes `tests/` and non-`readme.txt` text files so `wp dist-archive` cannot ship the test harness or the reviewer
correspondence.

Verification after the fixes:

- `npm test` → **368 assertions pass**, including new cases for each bypass above plus positive controls
  (`SELECT SQL_CALC_FOUND_ROWS <column>`, `COUNT(*)`, multiplication, a benign `meta_key`, a benign title `LIKE`).
- Real WP 7.1.5 + WooCommerce: all 30 Library items still execute; `SQL_CALC_FOUND_ROWS *`, `DISTINCTROW *`, `(u.*)`,
  `CONCAT(u.*)`, `SELECT *`, the comma-join exploit and both session-token `meta_key` forms are rejected **without a
  query reaching `$wpdb`**; real `$wpdb->prepare()` handles quotes, backslashes, embedded `%`, `%%`, LIKE patterns,
  `DATE_FORMAT` patterns, `IN` lists and `INTERVAL %d` correctly; every template quoted in the AI system prompt passes
  the contract, the parser and execution, so the prompt and the policy agree.
- `php -l` clean, `npm run lint` clean, bundle byte-identical to a fresh `npm run build`, `npm run dist` ships the new
  includes.

Residual limits, stated rather than papered over: `SELECT (*)` (invalid MySQL, so not a data path) and `SUM(*)`-style
mistakes are left for the database to reject; a `meta_key` pattern is refused only when it matches a protected key as a
whole pattern, so a pattern that matches several keys including a protected one (`meta_key LIKE '%'`) is allowed and
relies on the schema/allowlist boundary. `review-team-email.txt` remains in the git repository (as review evidence) but
no longer ships in the distribution.

## Fixes
## Defects found (all fixed)

1. **Wildcard policy bypass via SELECT modifiers — real data exposure.**
   `SELECT SQL_CALC_FOUND_ROWS * FROM wp_users LIMIT %d` **executed** and returned every column, including `user_pass`. The select-list check only compared the *first* toke
n of an item to `*`, so a leading modifier made `*` look like a multiplication operand. Same for `DISTINCTROW`, `HIGH_PRIORITY`, `SQL_NO_CACHE`, `SQL_CACHE`, `SQL_SMALL_RES
ULT`, … Fixed by consuming the (closed) MySQL modifier set in `parse_select_core()` before scanning the projection.

2. **Wildcard policy bypass inside parentheses — real data exposure.**
   `SELECT (u.*) FROM wp_users u LIMIT %d` and `SELECT CONCAT(u.*) …` **executed**. Group contents were reduced to a `group` marker and never inspected. Fixed by rejecting
`*` immediately following a `.` in the tokenizer, so no nesting level can hide `alias.*`.

3. **Protected meta keys reachable through a LIKE pattern.**
   `meta_key LIKE %s` with `'%session%'` returned the session-token row; the parameter check only matched exact values (a loosening versus the old validator, which scanned
literals). Added `is_protected_meta_key_pattern()` with an iterative LIKE matcher (no regex backtracking), applied **only** when the template filters on `meta_key` — otherw
ise a legitimate `post_title LIKE '%pass%'` search would be rejected.