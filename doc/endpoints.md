# Named endpoints

`/tron/mcp` offers every program of the installation; the token's scopes and the user's policies decide what one
caller sees. A **named endpoint** is a second address, `/tron/mcp/<id>`, that offers a chosen set of programs for one
kind of work: an editor's assistant gets content, search and nodes, an operator's agent gets settings, templates and
checks. A client connected to it sees a short, fitting tool list, and a token that leaks from it reaches nothing else.

## Declaring one

Each endpoint is a group in tron.ini. Set it in `settings/override/tron.ini.append.php` (or an extension's own
`settings/tron.ini.append.php`):

```ini
[Endpoint_editor]
Enabled=enabled
Title=Exponential editor
Instructions=You work with an editor on the site's content.
Path=
Policy=
Programs[]
Programs[]=content
Programs[]=search
Programs[]=node
Programs[]=class
Tools[]
Tools[]=class_list
Tools[]=class_describe
Tools[]=class_diff
```

| Setting | Meaning |
|---|---|
| `Enabled` | `enabled` or `disabled` (the default). A disabled or unknown endpoint answers 404, like a closed `/tron/mcp`. |
| `Title` | The server title clients show (`serverInfo.title`); empty: `[ServerSettings] Title`. |
| `Instructions` | Appended to the instructions of `initialize`, after the general ones. |
| `Path` | Empty: `tron/mcp/<id>`. Another path (e.g. `mcp/editor`) is served through a URL alias; store it with `tron.php endpoint:alias <id>`. |
| `Policy` | `module/function` a user needs to use the endpoint, besides `tron/use`. Empty: `tron/use` only. |
| `Programs[]` | The programs offered. The core program `tron` is always there. A program that is not installed here is skipped; `tron.php endpoints` and Setup > tron > Programs and tools say so. |
| `Tools[]` | Optional, finer: a program with a tool listed here offers only its listed tools; programs with none listed offer all of theirs. |

The id is `a-z`, `0-9` and `_`, at most 32 characters, starting with a letter. A group that cannot be an endpoint (a
bad id, path or policy) is listed as unusable and never served.

## What a caller sees

Three filters apply, all of them on every list and every call:

1. the endpoint: its programs, narrowed by `Tools[]`;
2. the token's scopes (`tron.php token:create --scopes=...`, Setup > tron > Tokens);
3. the user's policies.

A tool outside the endpoint is unknown there (`Unknown tool: <name>`), including through `tron_pipe`, `tron_plan`
and skills. Resources and prompts follow their program's membership: `centre_weekly_review` is offered wherever
`centre` is. Every call through a named endpoint records the endpoint's id in the audit entry's detail
(`"endpoint":"editor"`); a refused sign-in on one names it too.

## The two shipped examples

Both ship **disabled**. Switch one on in an override with `Enabled=enabled`.

| Endpoint | Policy | Programs |
|---|---|---|
| `editor` | `tron/use` | content, search, node, class (its read tools `class_list`, `class_describe`, `class_diff`), richtext (skipped until that program is installed) |
| `ops` | `tron/admin` | ini, tpl, layout, role, validate, diff, system, web, browser, api |

## Over stdio

```bash
TRON_TOKEN=<token> <php> extension/tron/bin/php/tron.php serve --siteaccess=<sa> --endpoint=editor
```

The same checks: the endpoint must be enabled, and the user must hold its policy.

## Checking

```bash
<php> extension/tron/bin/php/tron.php endpoints --siteaccess=<sa>
```

lists the default endpoint and every named one with its state, path, policy, programs and tool count, the programs it
skips and why, and tools in `Tools[]` that do not exist. `tron.php status` adds one line per endpoint. Setup > tron >
Programs and tools shows the same table.

## Connecting a client

Use the endpoint's address wherever `/tron/mcp` appears in [connect-a-client.md](connect-a-client.md):

```bash
claude mcp add --transport http tron-editor https://<host>/tron/mcp/editor --header "Authorization: Bearer $TRON_TOKEN"
```

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
