# Program seo: content without a meta title

`seo_missing_meta_title` lists published objects (main locations) under a node whose meta title is empty, in tree
order: node, object, name, class, the field and the language.

```
seo_missing_meta_title { "subtree_node_id": 2, "classes": [ "article" ], "language": "eng-GB", "limit": 50 }
  -> { "items": [ { "node_id": 60, "object_id": 58, "name": "News", "class": "article", "field": "meta_title", "language": "eng-GB" } ],
       "next_offset": 2000, "scanned": 2000, "fields": [ "article.meta_title", "folder.meta_title" ] }
```

Which fields are meta titles is the site's choice, in tron.ini:

```ini
[SeoSettings]
MetaTitleAttributes[]
MetaTitleAttributes[]=meta_title
MetaTitleAttributes[]=seo_title
MetaTitleDatatypes[]
MetaTitleDatatypes[]=xrowmetadata
```

A text field is empty when it is blank; a metadata datatype that stores XML (xrowmetadata) when its title element is
missing or blank. `fields` lists the class fields checked: a class without such a field is not in the answer.

## Paging

The lookup scans candidates in tree order and leaves out the ones the calling user may not read, so `offset` counts
candidates, not results: pass the answer's `next_offset` to go on (`null` at the end). `scanned` says how many
candidates this page read (at most 2000).

## Gates

Policy content/read (limited is fine); the subtree node and every result pass the kernel's read check for the
calling user. An unreadable subtree answers like a missing node.

## Proof

`tests/unit/UserRichTextLookupTest.php` (results, emptiness rules, paging, filters, permission rows) and
`tests/kernel/programs_live.php`.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
