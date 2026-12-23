# Program translation: languages and missing translations

| Tool | What it answers |
|---|---|
| `translation_languages` | the content languages, the default first: id, locale, name and how many published objects have a translation in it |
| `translation_missing` | published objects (main locations) under a node without a translation in a language: node, object, name, class, the languages it has and its main language |

```
translation_missing { "language": "ger-DE", "subtree_node_id": 2, "classes": [ "article" ], "limit": 50 }
  -> { "items": [ { "node_id": 43, "object_id": 41, "name": "Media", "class": "folder", "languages": [ "eng-GB" ], "main_language": "eng-GB" } ],
       "next_offset": null, "scanned": 312 }
```

Paging and gates are those of [seo.md](seo.md): `offset` counts candidates, pass `next_offset`; policy content/read
(limited is fine), every result checked with the kernel's read check for the calling user.

The lookups use SQL (the language mask through eZDB's `bitAnd()`, so MySQL, MariaDB, PostgreSQL, SQLite and Oracle);
on the MongoDB driver the tools are left out, and `tron_status` says why.

To add a missing translation: `content_version_create { "object_id": ..., "language": "ger-DE", "fields": { ... } }`,
then `content_version_publish` ([content.md](content.md)).

## Proof

`tests/unit/UserRichTextLookupTest.php` and `tests/kernel/programs_live.php`.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
