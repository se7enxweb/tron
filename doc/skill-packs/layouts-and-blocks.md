# Skill pack: Layouts and blocks

Exponential Layouts: layout inventory, shared layouts, drafts, zones and their links, blocks and broken blocks, which layout a node or URL gets and why, rules, block definitions by category; and the plans that build one: a new layout, a copy, a draft, blocks, zone links, publishing, rules and deleting a layout (wave B: each plans a change, tron_apply makes it).

- Pack: `layouts-and-blocks` 0.0.0.3 in `share/skills/layouts-and-blocks/` (Exponential Tron's own packs)
- Prefix: `layout.`
- Skills: 28
- Works on: `explayouts`
- Audience: Site builders and editors who work with Exponential Layouts.

## Skills

| Skill | What it answers | Parameters | Units | Wave |
|---|---|---|---|---|
| `layout.inventory` | Every published layout with its type, whether it is shared and how many zones it has. | (none) | layout_list | A |
| `layout.shared` | The shared layouts (header, footer, prefooter ...) whose zones other layouts link to. | (none) | layout_list | A |
| `layout.drafts` | The layouts that have an unpublished draft, oldest change first. | (none) | layout_list | A |
| `layout.recent` | The layouts changed most recently, newest first. | (none) | layout_list | A |
| `layout.types` | How many layouts use each layout type. | (none) | layout_list | A |
| `layout.zones` | The zones of a layout: which are linked to a shared layout, where their blocks come from, and how many blocks each has. | `--layout-id` | layout_read | A |
| `layout.blocks` | Every block of a layout with its definition and view type, and how many of each definition it uses. | `--layout-id` | layout_read | A |
| `layout.empty-blocks` | The blocks of a layout that have no block definition (left over or broken), which render nothing. | `--layout-id` | layout_read | A |
| `layout.for-node` | Which layout a node resolves to, through which rule (or the default), and which rules were tried on the way. | `--node-id` | layout_rule_resolve | A |
| `layout.for-path` | Which layout a URL path resolves to and through which rule. | `--path` | layout_rule_resolve | A |
| `layout.rules` | Every layout rule by priority, with its targets and conditions. | (none) | layout_rule_list | A |
| `layout.rules-disabled` | The layout rules that are switched off. | (none) | layout_rule_list | A |
| `layout.rules-of-layout` | The rules that send pages to one layout. | `--layout-id` | layout_rule_list | A |
| `layout.rules-unconditional` | The layout rules that apply to every request of their targets (no siteaccess, class or other condition). | (none) | layout_rule_list | A |
| `layout.rules-per-layout` | How many layout rules point to each layout. | (none) | layout_rule_list | A |
| `layout.block-definitions` | Every block definition editors can place, with its category and view types. | (none) | layout_block_definitions | A |
| `layout.block-definitions-collections` | The block definitions that hold a collection of content (lists, grids, sliders). | (none) | layout_block_definitions | A |
| `layout.block-categories` | How many block definitions each category has. | (none) | layout_block_definitions | A |
| `layout.blocks.category` | The block definitions of one category (text, media, listing, navigation, form, container). | `--category` | layout_block_definitions | A |
| `layout.new` | Plans a new layout of a layout type as a draft, with the zones of its type and no blocks. | `--layout`, `--name`, `--type` | layout_create | B |
| `layout.draft-start` | Plans a draft of a published layout, or names the draft it already has. | `--layout-id` | layout_draft_create | B |
| `layout.zone-link` | Plans linking a zone of the draft to the same zone of a published shared layout (header, footer). | `--layout-id`, `--zone`, `--shared` | layout_zone_link | B |
| `layout.block-add` | Plans a block of a block type at the end of a zone of the draft, with its view type. | `--layout-id`, `--zone`, `--definition`, `--view-type`, `--name` | layout_block_add | B |
| `layout.publish` | Plans publishing the draft: what it replaces and the enabled rules that start showing it. | `--layout-id` | layout_draft_publish | B |
| `layout.rule-for-path` | Plans a rule that gives one URL path a published layout (disabled unless `--enabled`). | `--layout-id`, `--path`, `--enabled` | layout_rule_add | B |
| `layout.rule-switch-on` | Plans switching a layout rule on. | `--rule-id` | layout_rule_enable | B |
| `layout.copy` | Plans a copy of a published layout as a new draft with a new identifier and name (no rules). | `--layout-id`, `--new-identifier`, `--name` | layout_copy | B |
| `layout.delete` | Plans removing a layout for good, published and draft, listing the rules and links that hold it. | `--layout-id`, `--with-rules`, `--unlink-zones` | layout_delete | B |

## Planning a change (wave B)

The wave B skills each end in a write unit that runs as a dry run only: the skill answers the plan (`tool`,
`arguments`, `plan_id`, `changes`, `effects`) and changes nothing. Read it, then apply it as the same user:

```
xsh tron:skill:run layout.new --layout=spring_sale --name="Spring sale" --type=layout_2
tron_apply { "plan_id": "<plan_id>", "tool": "layout_create", "arguments": { <arguments> } }
```

The whole landing page (create, link header and footer, blocks, publish, rule) step by step: Exponential Tron's
doc/programs/layout.md.

## Examples

### Layout inventory

Every published layout with its type, whether it is shared and how many zones it has.

```
xsh tron:skill:run layout.inventory
```

### Shared layouts

The shared layouts (header, footer, prefooter ...) whose zones other layouts link to.

```
xsh tron:skill:run layout.shared
```

### Layouts with drafts

The layouts that have an unpublished draft, oldest change first.

```
xsh tron:skill:run layout.drafts
```

### Recently changed layouts

The layouts changed most recently, newest first.

```
xsh tron:skill:run layout.recent
```

### Layout types in use

How many layouts use each layout type.

```
xsh tron:skill:run layout.types
```

Back to [skills.md](../skills.md) and the [conventions](../extension-conventions.md).

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
