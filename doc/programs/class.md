# Program class: classes and their fields

Besides the read units (`class_list`, `class_describe`, `class_diff`, [../units.md](../units.md)), the program
`class` changes content classes with the class editor's semantics: changes go to the class's draft (its temporary
version), and publishing the draft is the editor's OK button. Every write is a computed dry run first (`tron_plan`),
applied with `tron_apply`.

| Tool | Kind | What it does |
|---|---|---|
| `class_create` | write | a new class in a class group, as a draft, with its fields |
| `class_draft_create` | write | opens a draft of a defined class |
| `class_field_add` | write | a field on the draft: identifier, name, datatype, flags, position |
| `class_field_update` | write | name, required, searchable, translatable, information collector, category, description, position |
| `class_field_remove` | write, destructive, plan only | removes a field from the draft |
| `class_draft_publish` | write, destructive | the draft becomes the class; plan only when it removes fields |
| `class_draft_discard` | write, destructive | drops the draft; a class never published goes with it |

Policy: `class/*`, as for the class editor (the kernel module `class` has no functions of its own). No limitation
applies.

## Rules the editor has too

- **The lock**: a draft another user changed within `content.ini [ClassSettings] DraftTimeout` is locked; after that,
  anyone with the policy may take it over.
- **Publishing** needs a name, at least one field and an identifier no other class has.
- **Datatype settings** of a new field start at the datatype's defaults (`initializeClassAttribute()`); the datatype
  and the identifier of a field do not change.

## Removing a field deletes data

When a draft without a field is published, the data of that field is deleted in every object of the class, in every
version and language. It cannot be undone. So:

- `class_field_remove` runs only as a planned change: a direct call is refused; `tron_plan` says how many objects
  lose data, `tron_apply` applies exactly that plan.
- `class_draft_publish` of a draft that removes fields is refused as a direct call the same way; its plan lists the
  fields added and removed and the number of objects.

## How it is done

The draft is the class's temporary version (`eZContentClass::VERSION_STATUS_TEMPORARY`) with its attributes and class
groups, as class/edit makes it. Publishing is class/edit's store: the `[ContentSettings] ContentClassEditHandler`
when objects of the class exist (it removes the removed fields' object data and adds new fields to every object),
else `storeVersioned()`; then the class cache event. Discarding is class/edit's discard.

## Proof

- `tests/unit/ClassEditTest.php`: a new class from create to publish, field add/update with positions, the refusal of
  a direct removal and of a direct publish that removes fields (nothing deleted), the planned ones applied, the
  lock, the refusals, the permission rows and the annotations.
- `tests/kernel/programs_live.php`: a throwaway class created, changed, published, drafted and discarded, then
  removed, each dry run leaving the class tables unchanged.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
