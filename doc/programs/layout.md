# Program layout: Exponential Layouts, read and build

The program `layout` reads Exponential Layouts (layouts, zones, blocks, rules, which layout a page gets, block types)
and builds them the way the layout editor does: a draft first, zones linked to shared layouts, blocks with checked
parameters, then publish; rules give pages the published layout. Every write is a computed dry run first
(`tron_plan`), applied with `tron_apply` ([../dry-run.md](../dry-run.md)), and audited before it runs. A write unit
called directly, without its plan, is refused.

## Read units

| Tool | Policy | What it answers |
|---|---|---|
| `layout_list` | explayouts/read | published layouts (and drafts with `drafts=true`), type, shared, zones |
| `layout_read` | explayouts/read | one layout with its zones, where linked zones take their blocks from, every block |
| `layout_rule_list` | explayouts/read | the rules by priority, with targets and conditions |
| `layout_rule_resolve` | explayouts/read | which layout a node or URL path gets, through which rule, and the rules tried |
| `layout_block_definitions` | explayouts/read | the block types: view types, item view types, parameters |

## Write units

Each one changes one thing. The policy is explayouts/edit (limited is fine: a Language limitation does not hide the
tools).

| Tool | Unit | What it does |
|---|---|---|
| `layout_create` | layout.create | a new layout of a layout type (explayouts.ini `[LayoutType_*]`) as a draft, with the zones of its type and no blocks |
| `layout_draft_create` | layout.draft_create | a draft of a published layout (blocks, parameters and links copied), or the draft it already has |
| `layout_draft_publish` | layout.draft_publish | publishes the draft: it replaces the published layout and keeps its id; a layout never published becomes published |
| `layout_draft_discard` | layout.draft_discard | *destructive*: removes the draft and keeps the published layout; a layout never published goes with it (its rules are switched off) |
| `layout_delete` | layout.delete | *destructive*: removes the layout for good, published row and draft, with zones, blocks, parameters, translations and collections; refused while rules or other layouts' zones point to it, unless the plan removes (`with_rules`) or unlinks (`unlink_zones`) them; refused for the resolver's fallback layout |
| `layout_copy` | layout.copy | a published layout copied to a new draft with a new identifier and name (zones, links, blocks, parameters, collections; not its rules) |
| `layout_update` | layout.update | the name of the draft (the identifier never changes) |
| `layout_shared_set` | layout.shared_set | marks the draft shared or not shared; not shared is refused while zones of other layouts link to it |
| `layout_zone_link` | zone.link | a zone of the draft shows the blocks of a zone of a published shared layout (header, footer) |
| `layout_zone_unlink` | zone.unlink | the zone shows its own blocks again |
| `layout_block_add` | block.add | a block of a block type at the top level of a zone, with view type, item view type and parameters |
| `layout_block_update` | block.update | name, view type, item view type, parameters (`null` resets one) |
| `layout_block_move` | block.move | to another position or another zone of the same draft |
| `layout_block_remove` | block.remove | *destructive*: the block, with the blocks inside it and its collections |
| `layout_rule_add` | rule.add | a rule for a published layout: targets, conditions, priority (default: above every rule); added disabled unless `enabled=true` |
| `layout_rule_update` | rule.update | the rule's layout, priority, targets or conditions |
| `layout_rule_enable`, `layout_rule_disable` | rule.enable, rule.disable | switches a rule on or off |
| `layout_rule_remove` | rule.remove | *destructive*: the rule |

The layout units answer the type `layout-change` (`op`, `layout_id`, `identifier`, `status`, `changes`, and the
layout as it is afterwards); the rule units answer `rule-change` (`op`, `rule_id`, `layout_id`, `enabled`, `changes`,
the rule). [../units.md](../units.md) lists the types.

## What is refused

- **Only a draft changes.** Zones and blocks are written on the layout's draft (status draft), never on the published
  rows. A layout without a draft is answered with the hint to make one (`layout_draft_create`).
- **Shared layouts.** A published shared layout's blocks are never written directly: a block id of the published row
  is refused with the id of the draft that has its own copy. Editing a shared layout means drafting it like any other.
- **Linked zones.** A zone linked to a shared layout has no blocks of its own to show: adding, moving or removing a
  block there is refused with the shared layout and zone it links to. The link has two halves (layout and zone), both
  stored; a target must be a published shared layout that has the zone, and never the layout itself. Publishing a
  shared layout lists the zones of other layouts that link to it.
- **Block types.** The block type must exist and be offered for the layout's group (a mail layout takes the mail
  blocks). View types and item view types must be the block type's own. Parameters are checked against the block
  type's definition: text up to 64 KiB, integers within their minimum and maximum, a checkbox `true` or `false`, a
  select one of its options, a multiselect a list of them, a node id the user may read; an unknown parameter is
  refused with the list of known ones.
- **Rules.** Target types: `path` and `path_prefix` (a URL alias without leading slash, e.g. `Fit-Healthy`),
  `path_info_prefix`, `path_regex` (a valid regular expression), `node` and `subtree` (node ids), `route`, `module`,
  `module_view`. Condition types: `siteaccess`, `class`, `content_type`, `query_parameter`, `route_parameter`,
  `time`. A rule only points to a published layout, and is only switched on while that layout is published.
- **Nothing to change.** A change that changes nothing is answered as such, without a plan.

A plan's state covers the rows it depends on, so an apply after someone else changed the layout (or the rules) is
refused: make the dry run again.

## Step by step: a landing page

Plan, read the plan, apply it with the same arguments. Every `tron_plan` below is followed by
`tron_apply { "plan_id": "<its plan id>", "tool": "<the same tool>", "arguments": { the same } }`.

**1. Look at what exists.** The layout types and block types, the shared layouts, and what the URL gets now:

```
layout_list              { "shared": true }                          -> header_footer (2), prefooter (7)
layout_block_definitions { }                                         -> title, list, html ... with view types and parameters
layout_rule_resolve      { "path": "Spring-Sale" }                   -> the default layout, no rule matched
```

**2. Create the layout.** A draft of a layout type, with its zones and no blocks:

```
tron_plan { "tool": "layout_create", "arguments": { "identifier": "spring_sale", "name": "Spring sale", "layout_type": "layout_2" } }
  -> { "plan_id": "...", "changes": [ { "kind": "layout", "op": "create", "target": "layout spring_sale", "status": "draft", ... },
                                      { "kind": "zone", "op": "create", "zone": "header" }, { ... "main" }, { ... "footer" } ],
       "effects": [ "a new layout draft with the 3 zones of layout_2 and no blocks; no page shows it until it is published and a rule gives it to pages" ] }
tron_apply ...
  -> { "op": "create", "layout_id": 41, "identifier": "spring_sale", "status": "draft", "layout": { "zones": [ ... ] } }
```

**3. Link the header and footer** to the shared layout, so the page has the site's own:

```
tron_plan { "tool": "layout_zone_link", "arguments": { "layout_id": 41, "zone": "header", "shared_layout": "header_footer" } }
tron_plan { "tool": "layout_zone_link", "arguments": { "layout_id": 41, "zone": "footer", "shared_layout": "header_footer" } }
```

**4. Add blocks** to the main zone. Parameters are checked against the block type:

```
tron_plan { "tool": "layout_block_add", "arguments": { "layout_id": 41, "zone": "main", "definition": "title", "name": "Hero",
            "parameters": { "title": "Spring sale", "level": 1 } } }
tron_plan { "tool": "layout_block_add", "arguments": { "layout_id": 41, "zone": "main", "definition": "list", "view_type": "grid",
            "parameters": { "parent_node": 61, "columns": 3 } } }
```

A block moves with `layout_block_move { "block_id": ..., "position": 1 }` (or `"zone"` for another zone), changes
with `layout_block_update`, and goes with `layout_block_remove`.

**5. Publish.** The plan says what replaces what, and which enabled rules start showing the layout:

```
tron_plan { "tool": "layout_draft_publish", "arguments": { "layout_id": 41 } }
  -> { "changes": [ { "kind": "layout", "op": "publish", ... } ], "effects": [ "the draft becomes the published layout (id 41)" ] }
```

**6. Add a rule, check it, switch it on.** A rule is added disabled unless `enabled=true`:

```
tron_plan { "tool": "layout_rule_add", "arguments": { "layout_id": 41, "targets": [ { "type": "path", "value": "Spring-Sale" } ] } }
  -> ... { "op": "add", "rule_id": 12, "enabled": false, ... }
layout_rule_list { "layout_id": 41 }
tron_plan { "tool": "layout_rule_enable", "arguments": { "rule_id": 12 } }
layout_rule_resolve { "path": "Spring-Sale" }                         -> spring_sale through rule 12
```

**Start from a copy.** `layout_copy { "layout_id": 41, "new_identifier": "summer_sale", "name": "Summer sale" }`
makes a draft with the zones, links and blocks of the published layout; rename it with `layout_update`, change it,
publish it and give it its own rule.

**Change it later.** `layout_draft_create { "layout_id": 41 }` makes a draft of the published layout (with its blocks
and links); change the draft, then publish it, or throw it away with `layout_draft_discard`. The published layout
keeps its id, so the rules keep pointing to it.

## Deleting a layout

`layout_delete` removes both rows of a layout (published and draft) with the installation's own layout delete, which
also clears the resolver cache and the template block caches. Its dry run lists everything that goes: per row the
zones, blocks, block parameters, parameter translations, collections and collection items, and every rule and link
that holds the layout. What holds it is refused unless the plan says what happens to it:

```
tron_plan { "tool": "layout_delete", "arguments": { "layout_id": 41 } }
  -> error: The layout 'spring_sale' is given to pages by the rule(s) 12: give them another layout (layout_rule_update),
     remove them, or delete with with_rules=true to remove them in the same plan
tron_plan { "tool": "layout_delete", "arguments": { "layout_id": 41, "with_rules": true } }
  -> { "changes": [ { "kind": "rule", "op": "remove", "target": "rule 12", ... },
                    { "kind": "layout", "op": "delete", "layout_id": 41, "status": "published", "zones": 3, "blocks": 2,
                      "parameters": 5, "translations": 0, "collections": 1, "items": 3 } ],
       "effects": [ "the layout spring_sale is removed for good (published 41); ...", "the pages of the enabled rule(s) 12 get the next matching rule's layout, or the default layout" ] }
```

- A shared layout that zones of other layouts link to is refused with the list of those zones; `unlink_zones=true`
  unlinks them in the same plan (they show their own blocks again).
- The layout named by explayouts.ini `[ResolverSettings] DefaultLayout` or `[AdminLayoutSettings] DefaultLayout` is
  refused: name another one there first.
- To throw away only the draft and keep the published layout, use `layout_draft_discard`.

## Skills that plan

The pack `layouts-and-blocks` ([../skill-packs/layouts-and-blocks.md](../skill-packs/layouts-and-blocks.md)) has
wave B skills for these steps (`layout.new`, `layout.copy`, `layout.draft-start`, `layout.zone-link`,
`layout.block-add`, `layout.publish`, `layout.rule-for-path`, `layout.rule-switch-on`, `layout.delete`). A wave B skill runs its last step, a write unit,
as a dry run only: it answers the plan with `tool` and `arguments`, and the caller applies it with `tron_apply`. A
skill never writes by itself.

## How it is done

The installation's own Exponential Layouts classes: `expLayoutsCoreLayoutService` (create with the type's zones,
createDraft, publish of a draft only, discard, copy, update, delete), `expLayoutsCoreZoneService` (link to a shared layout's zone, the link
cleared), `expLayoutsCoreBlockService` (create, delete with collections), `expLayoutsBlockParameter`,
`expLayoutsCoreRuleService` (create, update, targets, conditions, enable, disable, delete; each clears the resolver
cache). The block types come from the block handler factory with their handler parameters. Changes of more than one
row (positions renumbered, a block with its children) run in one database transaction. Node parameters are checked
with the kernel's read check as the calling user.

The extension `explayouts_core` has a program of its own, `layouts`, that applies a whole layout specification at
once; the units here are the small steps.

## Proof

- `tests/unit/LayoutEditTest.php`: a landing page from create to rule through plans (each dry run changes nothing,
  every apply bound to its plan), a draft of a published layout and its discard, a layout never published leaving with
  its draft, shared layouts and linked zones, every check (block types, view types, parameters, rule types), the
  policies per role, delete (rules and links refused or handled in the plan, the fallback layout refused), copy,
  rename and shared, the wave B skills (plan only, the caller applies) and the units left out without Exponential
  Layouts.
- `tests/kernel/layout_edit_live.php`: the same chain on a real installation as a throwaway administrator (create,
  link, block, publish, rule, resolve, share, copy, rename, link the copy, delete refused for the rule and the link,
  delete with both handled, delete the copy), every layout table back to its row count at the start.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
