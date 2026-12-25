# Tools, resources and prompts

The index of every program and tool Exponential Tron ships, with the page that describes each area in full. Every
list is what an administrator sees: a user sees only what the endpoint ([endpoints.md](endpoints.md)), the token's
scope and the user's policies allow. Every tool's exact input schema is in its `tools/list` entry; arguments outside
the schema are refused. Write tools are marked *write*; every other tool only reads.

## Index

| Program | Tools | Described in |
|---|---|---|
| `tron` (core) | `tron_whoami`, `tron_status`, `tron_pipe`, `tron_plan`, `tron_apply` (*write*), `tron_policy_check`, `tron_rules`, `tron_journal_note`, `tron_journal_list`, `tron_journal_show`, `tron_journal_search` | [below](#program-tron), [units.md](units.md#pipes), [dry-run.md](dry-run.md), [policy-simulator.md](policy-simulator.md), [agent-rules.md](agent-rules.md), [activity-journal.md](activity-journal.md) |
| `centre` | `centre_ticket_create`, `_update`, `_comment`, `_move`, `_close`, `_link`, `centre_decision_record` (all *write*), `centre_ticket_list`, `centre_ticket_get`, `centre_board_view`, `centre_decision_review`, `centre_links_find` | [below](#program-centre-exponential-trons-own-tables) |
| `katalyst` | `katalyst_plans_list`, `katalyst_services_list`, `katalyst_orders_list` | [below](#program-katalyst) |
| `search` | `search_query`, `search_index` | [below](#program-search), [units.md](units.md#search) |
| `content` | `content_draft_create`, `content_version_create`, `content_draft_update`, `content_version_publish`, `content_draft_discard`, `content_node_update` (all *write*, with a dry run), `content_draft_list` | [programs/content.md](programs/content.md), [dry-run.md](dry-run.md) |
| `node` | `node_read`, `node_tree`, `node_find`, `node_versions` | [units.md](units.md#catalog-wave-a-read) |
| `class` | `class_list`, `class_describe`, `class_diff`; `class_create`, `class_draft_create`, `class_field_add`, `class_field_update`, `class_field_remove`, `class_draft_publish`, `class_draft_discard` (all *write*, with a dry run) | [units.md](units.md#catalog-wave-a-read), [programs/class.md](programs/class.md) |
| `user` | `user_group_list`, `user_list`, `user_get` | [programs/user.md](programs/user.md) |
| `richtext` | `richtext_convert` | [programs/richtext.md](programs/richtext.md) |
| `seo` | `seo_missing_meta_title` | [programs/seo.md](programs/seo.md) |
| `translation` | `translation_languages`, `translation_missing` | [programs/translation.md](programs/translation.md) |
| `ini` | `ini_resolve`, `ini_diff`, `ini_list` | [units.md](units.md#catalog-wave-a-read) |
| `tpl` | `tpl_resolve`, `tpl_lint`, `tpl_source` | [units.md](units.md#catalog-wave-a-read) |
| `layout` | `layout_list`, `layout_read`, `layout_rule_list`, `layout_rule_resolve`, `layout_block_definitions`; `layout_create`, `layout_draft_create`, `layout_draft_publish`, `layout_draft_discard`, `layout_delete`, `layout_copy`, `layout_update`, `layout_shared_set`, `layout_zone_link`, `layout_zone_unlink`, `layout_block_add`, `layout_block_update`, `layout_block_move`, `layout_block_remove`, `layout_rule_add`, `layout_rule_update`, `layout_rule_enable`, `layout_rule_disable`, `layout_rule_remove` (*write*, plan first) | [programs/layout.md](programs/layout.md), [units.md](units.md#catalog-wave-b-write) |
| `role` | `role_describe`, `role_user_find` | [units.md](units.md#catalog-wave-a-read) |
| `skill` | `skill_list`, `skill_packs`, `skill_show`, `skill_run`, `skill_validate`, `skill_draft` and `skill_fork` (*write*), plus every approved skill as a tool | [skills.md](skills.md) |
| `system` | `system_catalog`, `system_coverage`, `system_fetch_describe`, `system_fetch_call`, `system_operator_eval`, `system_module_view_describe`, `system_module_view_read`, `system_console_command`, `system_cli_script`, `system_queue_job`, `system_queue_jobs` | [system-adapters.md](system-adapters.md), [api-coverage.md](api-coverage.md) |
| `web` | `web_fetch`, `web_url_check`, `web_robots`, `web_search` | [web.md](web.md), [root-programs.md](root-programs.md#web-policy-tronweb) |
| `browser` | `browser_engines`, `browser_install` (*write*), `browser_open`, `browser_screenshot`, `browser_dom`, `browser_console`, `browser_a11y`, `browser_flow` (*write*), `browser_job` | [browser.md](browser.md), [root-programs.md](root-programs.md#browser-policy-tronbrowser-install-tronbrowser_install) |
| `validate` | `validate_html`, `validate_css`, `validate_json`, `validate_xml`, `validate_yaml`, `validate_ini`, `validate_tpl`, `validate_php`, `validate_links`, `validate_a11y`, `validate_format`, `validate_seo` | [validate.md](validate.md) |
| `diff` | `diff_text`, `diff_json`, `diff_xml`, `diff_ini`, `diff_yaml`, `diff_class`, `diff_layout`, `diff_content_versions`, `diff_merge3` | [diff.md](diff.md) |
| `api` | `api_endpoints`, `api_rest_v1`, `api_rest_v2`, `api_rest_v2_write` (*write*), `api_graphql`, `api_http_request` (*write*), `api_http_inspect` | [api.md](api.md) |

Some tools are offered only where their part is present (the kernel, a content source, the extension that serves an
API, a browser runner node, a configured search provider); `tron_status` and `tron.php status` list the ones left out
here and why. MCP engines add their tools as `<engine>__<tool>` ([mcp-engines.md](mcp-engines.md)).

## Annotations

Every tool carries the MCP annotations from protocol 2025-03-26 on, so a client can tell reads from changes before
it calls anything:

| Annotation | Value |
|---|---|
| `readOnlyHint` | true for every tool that is not a write tool |
| `destructiveHint` | true for a write tool that removes or overwrites what cannot be restored |
| `idempotentHint` | true for reads, and for a write tool whose repeat changes nothing more |
| `openWorldHint` | true for the tools of `web`, `browser` and `api`, which reach outside the site; a tool can override it |
| `title` | the tool's title (also the tool's own `title` from 2025-06-18 on) |

Tool icons, where a program gives them, go out from 2025-11-25 on. Writing a tool with these: [programs.md](programs.md).

## Program tron

| Tool | Policy | Arguments | Answer |
|---|---|---|---|
| `tron_whoami` | tron/use | none | user_id, login, token_id, scopes, transport, protocol_version |
| `tron_status` | tron/use | none | Exponential Tron version, protocol versions, programs (name, version, state, reason, counts; with tron/admin also origin and ms), tool count, `not_registered` (tool => reason) |

Resources: `tron://status` (as tron_status), `tron://programs` (the programs part).

## Program centre, Exponential Tron's own tables

Used where the extension expcentre is not in the installation (`[CentreSettings] Backend=auto` or `tron`).

| Tool | Policy | Write | Arguments |
|---|---|---|---|
| `centre_ticket_create` | centre_write | yes | **title**, body, kind (ticket, card, decision), board (main), lane (first lane), priority (low, normal, high, urgent), labels[], assignee (login), due (YYYY-MM-DD), decision_week (2026-W48) |
| `centre_ticket_update` | centre_write | yes, idempotent | **id**, title, body, kind, priority, labels[], assignee ('' clears), due ('' clears), decision_week ('' clears), status (only "open": reopen) |
| `centre_ticket_comment` | centre_write | yes | **id**, **body** |
| `centre_ticket_move` | centre_write | yes, idempotent | **id**, **lane**, board, position (0 = top; default: end of lane) |
| `centre_ticket_close` | centre_write | yes, idempotent | **id**, reason (done) |
| `centre_ticket_list` | centre_read | | status (open, closed, any), kind, board, lane, assignee, label, query (title words), decision_week, limit (50, at most 200), offset |
| `centre_ticket_get` | centre_read | | **id**: the ticket with body, decision, comments, links, history |
| `centre_board_view` | centre_read | | board (main), per_lane (25): lanes in order with count and items by position |
| `centre_decision_review` | centre_read | | week (this week): overdue, due, undated, later, decided this week |
| `centre_decision_record` | centre_decide | yes, idempotent | **id**, **decision**, close (true) |
| `centre_ticket_link` | centre_write | yes, idempotent | **id**, **kind**, **ref**, note. Kinds: `gnubus` (gb-20261124T101500Z-cloud-1a2b), `todo` (claude@cloud#12), `url`, `ticket` (an id), `commit` (se7enxweb/tron@1a2b3c4) |
| `centre_links_find` | centre_read | | **kind**, **ref**: the tickets linked to that message, to-do, URL, ticket or commit |

Rules: a decision gets this ISO week when none is given; closing a closed ticket changes nothing; every change is a
history row (field, from, to, who, when); labels are lower case, at most 8; lanes come from `[CentreSettings] Lanes[]`
(inbox, next, doing, waiting, done), boards from `Boards[]` (empty: any name). Lists carry no bodies.

Resources: `centre://ticket/{id}` (as centre_ticket_get), `centre://board/{board}` (as centre_board_view).
Prompts: `centre_weekly_review` (week), `centre_triage` (board).

## Program centre, with expcentre (centre.se7enx.com)

Where expCentreApi exists (`Backend=auto` or `expcentre`), the centre program offers the tools of centre's API
contract instead, passes each call to `expCentreApi::call( $tool, $args, $user )` as the session's user, and turns
centre's `{"ok":false,"error":{"code","message"}}` into a tool error `<code>: <message>`. Exponential Tron checks `centre/api`
first; centre checks its own policies per card.

| Tool | Write | Arguments |
|---|---|---|
| `centre_whoami` | | none |
| `centre_list_projects` | | state (active, archived) |
| `centre_get_project` | | **prefix** (EXP) |
| `centre_get_board` | | **prefix** |
| `centre_search_cards` | | **query**, prefix |
| `centre_get_card` | | **number** (EXP-123, or an adopted help desk ticket's number such as 7X-2026-00012), include[] (comments, subtasks, links, time) |
| `centre_create_card` | yes | **prefix**, **title**, body, lane, priority (low, medium, high, urgent), source (ts, card), decision_needed, decision_question, assignee_id, due (YYYY-MM-DD), tags (comma separated), idempotency_key |
| `centre_update_card` | yes, idempotent | **number**, **fields** |
| `centre_move_card` | yes, idempotent | **number**, **lane**, position |
| `centre_comment` | yes | **number**, **body** |
| `centre_add_subtask` | yes | **number**, **title** |
| `centre_update_subtask` | yes | **number**, **id**, status (0, 1, 2), title |
| `centre_set_flags` | yes, idempotent | **number**, decision_needed, decision_question, public, public_title, public_summary |
| `centre_link` | yes | **number**, **kind** (card, ticket, commit, pr, gnubus, url), **target**, label |
| `centre_log_time` | yes | **number**, **minutes** (1-1440), billable, note |
| `centre_decisions` | | prefix, since (YYYY-MM-DD) |
| `centre_record_decision` | yes | **number**, **decision** |
| `centre_list_assignable_users` | | **prefix** |
| `centre_set_tags` | yes, idempotent | **number**, **tags** |
| `centre_close_card` | yes, idempotent | **number**, resolution (why: a key of centre's resolutions, e.g. not_needed, duplicate, wont_fix, released; empty = "Closed"), ref (what the resolution names: a card, a link or a version), comment (mailed to the customer of a help desk ticket card) (moves it to Done; a help desk ticket card is resolved and its reply names the resolution) |
| `centre_open_card` | yes, idempotent | **number** (back to Ready; a help desk ticket card is reopened) |
| `centre_activity` | | prefix, number, limit (50, at most 200) |
| `centre_overview` | | none: what needs you now, and your projects with lane counts |
| `centre_workload` | | none: who holds which open cards in the projects you lead |
| `centre_notifications` | | limit |
| `centre_desk` | | none (staff only): open help desk tickets with SLA timers, decisions waiting, unbilled time |
| `centre_customer` | | customer_id (staff, or the customer's own users) |
| `centre_sync_status` | | none (staff only) |
| `centre_status` | | none: the public status page |

29 tools since centre 0.0.0.2 (17 before).

## Program katalyst

Registered only where sevenx_katalyst is active (`[KatalystSettings] Source=kernel`). Read only.

| Tool | Policy | Arguments | Columns returned |
|---|---|---|---|
| `katalyst_plans_list` | katalyst_read | source, hidden, gone (false), limit, offset | id, source, server_id, external_id, name, group_name, type, pay_type, price_monthly, currency, hidden, gone, created, modified |
| `katalyst_services_list` | katalyst_read | status, server_id, plan_id, customer_id, domain (needs katalyst_detail), gone (false), limit, offset | id, customer_id, server_id, domain (masked without katalyst_detail), status, hosting_type, plan_id, plesk_plan_id, service_kind, billing_cycle, next_due_date, disk_total_bytes, traffic_bytes, gone, created, modified |
| `katalyst_orders_list` | katalyst_read | state, customer_id, since (YYYY-MM-DD), limit, offset | id, source, shop_order_nr, customer_id, state, currency, total_ex_vat, total_inc_vat, item_count, fraud_state, created, modified (newest first) |

## Program search

The installation's search, as the calling user (units `search.query` and `search.index`, see [units.md](units.md#search)).
Registered wherever Exponential Tron runs inside an installation. Read only.

| Tool | Policy | Arguments | Answer |
|---|---|---|---|
| `search_query` | content/read (limited is fine) | **text**, node_id (below this node), subtree (node ids, at most 10), class (identifier or comma list), section (id), language (eng-GB), sort (relevance, published, modified, name, path, class_identifier, section), order (desc), facets (class, section, language), include_hidden (false), limit (10, max 50), offset | total, offset, items (node_id, object_id, name, class_identifier, url_alias, section_id, language, published, modified, excerpt), engine, sort (what the engine sorted by), facets_supported, facets (field => value, name, count), stop_words |
| `search_index` | content/read (limited is fine) | node_id or object_id (both optional) | engine (name, class, facets, delayed_indexing), pending (objects in the indexing queue), object (object_id, node_id, name, indexed: true, false or null, queued) |

Only content the user may read is found, and `total` counts only that: the user's content/read policies are the
search's limitation, as on the site's own search page. A node the user may not read is "not found" in `search_index`.

## Errors

| What | How it comes back |
|---|---|
| Unknown or out-of-scope tool | JSON-RPC error -32602 "Unknown tool: ..." |
| Policy missing | tool result, isError, "Permission denied: this tool needs the policy ..." |
| Arguments outside the schema | tool result, isError, "Invalid arguments: ..." plus the inputSchema |
| The tool's own refusal | tool result, isError, the tool's message |
| Anything else | tool result, isError, "internal error"; details in the server log |
| Unknown resource | JSON-RPC error -32002 with data.uri |
| Unknown method | -32600 (the legacy layer: -32601); malformed JSON -32700; malformed request -32600 |

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
