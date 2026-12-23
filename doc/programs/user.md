# Program user: groups and accounts

Read-only views of the user tree.

| Tool | What it answers |
|---|---|
| `user_group_list` | the groups under a group node (default: the top of the user tree, `content.ini [NodeSettings] UserRootNode`), with their subgroup and user counts; `subtree` for every level |
| `user_list` | the users of a group, paged; `subtree`, `enabled` |
| `user_get` | one account by object id or login |

An account is: id, node id, login, name, e-mail (masked), enabled, groups, created, last visit. Never a password hash,
a salt or a login address.

## Gates

- The policy `tron/users`: reading accounts is its own grant, apart from reading content. Grant it to the roles that
  should see accounts.
- Then every group and user is read **as the calling user**: tree fetches run with the user as the request's current
  user, so the kernel applies that user's content/read limitations itself, as in the admin's user tree; a single
  account is checked with the object's own read check. A group or account the user may not read answers like a
  missing one.

## Masking

E-mail addresses are masked by the program (`anna@example.org` becomes `a***@e***.org`) and again by the redactor
([../redaction.md](../redaction.md)). Logins are not masked: they are how users are named in audits.

## Settings

```ini
[UserSettings]
# The classes whose objects are user groups
GroupClasses[]
GroupClasses[]=user_group
```

Users are the objects of the classes with an `ezuser` field.

## Proof

- `tests/unit/UserRichTextLookupTest.php`: lists, paging, the enabled filter, lookup by login; no hash or address in
  any answer; the permission rows (denied without tron/users, limited by content/read, allowed).
- `tests/kernel/programs_live.php`: the tools on a real installation, no password hash in the answer.

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
