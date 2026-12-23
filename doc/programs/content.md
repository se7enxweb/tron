# Program content: drafts, versions and publishing

The program `content` changes content the way an editor does: a draft first, field values on it, then the
installation's publish operation. Every write is a computed dry run first (`tron_plan`), applied with `tron_apply`
([../dry-run.md](../dry-run.md)), and audited before it runs.

| Tool | Kind | Policy | What it does |
|---|---|---|---|
| `content_draft_create` | write | content/create (limited is fine) | a new object of a class under a parent node, version 1 a draft in a language, with field values |
| `content_version_create` | write | content/edit (limited is fine) | a new draft version of an existing object (a new translation too), copied from the current version |
| `content_draft_update` | write, idempotent | content/edit (limited is fine) | field values on one of your drafts |
| `content_version_publish` | write | content/edit (limited is fine), content/publish where the object is held for review | publishes one of your drafts through the content/publish operation |
| `content_draft_discard` | write, destructive | content/edit (limited is fine) | removes one of your drafts; an object never published goes with it |
| `content_draft_list` | read | content/read (limited is fine) | your drafts, newest first |
| `content_node_update` | write | content/edit (limited is fine) | the shortcut: a new published version with simple fields changed |

## Gates

The policy opens the tool; the kernel's own object check decides every call:

- **create**: the parent object's `checkAccess( 'create', <class>, ..., <language> )`, so the Class, Section,
  Subtree, ParentClass, ParentDepth and Language limitations of content/create apply exactly as in the admin.
- **edit**: the object's `checkAccess( 'edit', ..., <language> )`; an object never published may be edited by whoever
  may create it under its parent (the kernel's `draftCreateAccess()`).
- **a draft belongs to its creator**: nobody else updates, publishes or discards it (the answer says so).
- **review hold**: an object in the state `review_hold/held` publishes only for users with content/publish on it.

A node or object the user may not read answers like a missing one. `tron_policy_check` takes a target: a node id
(`"43"`, or `"43/article"` for one class) for `content_draft_create`, an object id for the others.

## Field values

| Datatype | Give |
|---|---|
| `ezstring` | text, one line, at most 255 characters |
| `eztext` | text |
| `ezxmltext` | plain text (paragraphs at blank lines), or `{"format": "text"|"markdown"|"html"|"xml", "text": "..."}`; converted by the installation's rich text parser, as [richtext_convert](richtext.md) does |
| `ezinteger`, `ezfloat` | numbers |
| `ezboolean` | `true`, `false`, `1`, `0` |
| `ezdate`, `ezdatetime` | a Unix timestamp or ISO 8601 (`"2026-12-24"`, `"2026-12-24T18:00:00+01:00"`); `null` clears |
| `ezurl` | `"https://..."` or `{"url": "...", "text": "..."}`; http, https, mailto, ftp or a path starting with `/` |
| `ezemail` | an e-mail address; `""` clears |
| `ezkeyword` | a list of keywords, or one comma-separated string |
| `ezselection` | option names as the class defines them (a list for a multiple selection) |
| `ezobjectrelation` | an object id; `null` clears |
| `ezobjectrelationlist` | a list of object ids |

Related objects must exist and be readable by the user. Other datatypes (images, files, matrices ...) are refused
with the list of the types these tools set. Values are stored with the datatype's own `fromString()`.

## Example

```
tron_plan  { "tool": "content_draft_create", "arguments": { "parent_node_id": 43, "class": "article", "language": "eng-GB",
             "fields": { "title": "Launch", "body": { "format": "markdown", "text": "# Hello\n\nSome **bold** text." } } } }
  -> { "plan_id": "...", "changes": [ { "kind": "object", "op": "create", "class": "article", ... },
                                      { "kind": "attribute", "field": "title", "from": "", "to": "Launch" }, ... ],
       "effects": [ "a new article object under node 43 (Media), version 1 a draft in eng-GB owned by you; nothing is published", ... ] }
tron_apply { "plan_id": "...", "tool": "content_draft_create", "arguments": { the same } }
  -> { "draft": { "object_id": 812, "version": 1, "status": "draft", "fields": { ... } }, "changed": [ "body", "title" ] }
tron_plan  { "tool": "content_version_publish", "arguments": { "object_id": 812, "version": 1 } }   then tron_apply
  -> { "object_id": 812, "version": 1, "status": "published", "node_id": 905 }
```

`status` is `deferred` when a workflow holds the version (approval, scheduled publishing): the version waits as the
workflow decides, and nothing more is needed from the agent.

## How it is done

The kernel's own APIs, so workflows, triggers, name patterns, URL aliases, caches and the search index behave as
for an editor: `eZContentObject::createWithNodeAssignment()` (the internal draft becomes a draft, as the edit form
makes it), `createNewVersionIn()`, `fromString()` per field and the class name pattern, the `content/publish`
operation through `eZOperationHandler`, and `eZContentObjectVersion::removeThis()`. Every change runs while the
calling user is the request's current user (the user instance cache only, never the session), so owner and creator
are that user.

A plan's state covers the draft's values, status and modification time, so an apply after someone else changed the
draft is refused. Rich text in a plan is converted without registering link addresses; the apply converts again and
registers them.

## Proof

- `tests/unit/ContentDraftsTest.php`: create, update and publish through plans (the dry run changes nothing), required
  fields, a new version archiving the previous one, discards, the draft list, every value form and its refusals, the
  permission rows (allowed, limited by the object check, denied, another user's draft, held for review).
- `tests/kernel/programs_live.php`: the same chain on a real installation, the object tables unchanged by each dry run.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
