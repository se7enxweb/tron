# Program richtext: text to rich text XML

`richtext_convert` turns plain text, Markdown or HTML into the XML a rich text field stores, with the installation's
own input parser, so the XML is what the editor would store.

```
richtext_convert { "text": "## Hello\n\nSome **bold** text and a [link](https://example.org/).", "format": "markdown" }
  -> { "target": "ezxmltext", "format": "markdown", "parser": "eZOEInputParser",
       "xml": "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<section ...><header level=\"2\">Hello</header><paragraph>Some <strong>bold</strong> ...",
       "html": "<h2>Hello</h2>\n<p>Some <strong>bold</strong> ...", "warnings": [ ... ],
       "links": [ { "url": "https://example.org/", "registered": true } ] }
```

| Format | Read as |
|---|---|
| `text` | paragraphs at blank lines, a line break at each newline; every character is text |
| `markdown` (default) | ATX headings, paragraphs, hard breaks, bold, italic, code, links (http, https, mailto, paths), bullet and numbered lists, fenced and indented code, quotes. Images, tables and HTML inside Markdown stay text, with a warning |
| `html` | what the online editor accepts |

Targets: `ezxmltext`; `ezrichtext` only where the installation has that datatype (the answer names the ones it has).

## Reads and changes nothing

The parsers register the addresses of links in the shared URL table while they parse. `richtext_convert` parses
inside a database transaction that it rolls back, so nothing is written; a link to an address the table did not
hold yet is reported with `"registered": false` (its url id in that XML is not valid). To put text into content, give
the source text to `content_draft_update` (`{"format": "markdown", "text": "..."}`): it converts again and registers
the links ([content.md](content.md)).

Policy: `tron/use`.

## How it is done

Markdown and plain text become HTML in tron (`tronRichTextMarkup`, escaped, pure); the HTML goes through
`eZOEInputParser` when the ezoe extension is there, else the kernel's `eZSimplifiedXMLInputParser`; the parser's
messages come back as warnings.

## Proof

- `tests/unit/UserRichTextLookupTest.php`: every Markdown form, plain text, the warnings, the tool with a stand-in
  parser and its permission rows.
- `tests/kernel/programs_live.php`: Markdown through the installation's parser, no row written.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
