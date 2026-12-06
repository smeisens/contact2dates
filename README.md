# Contact2Dates – Birthdays & Anniversaries

Nextcloud app that creates a calendar **“Birthdays & Anniversaries”** per user
from the address books they choose.

- Choose address books per user (own and shared)
- Birthdays, anniversaries, dates of death, and other dates from iPhone contacts
  (Apple `X-ABDATE` with labels such as “Name day”)
- Title template per kind of date: `🎂 {nickname|firstname} {lastname}[ ({age})]`
- One recurring event, or separate events per year with the age in the title
- Assign iPhone labels (e.g. “✝ Hannes”) to a kind of date; the same date entered
  on the iPhone and in Nextcloud appears only once
- Reminders; immediate updates on contact changes; events you add yourself are kept
- Replaces the built-in birthday calendar only for users who enable it
- English and German UI

## Template syntax

| Syntax | Meaning |
|---|---|
| `{name}` `{firstname}` `{lastname}` `{nickname}` | from the vCard (FN, N, NICKNAME) |
| `{year}` `{age}` `{ordinal}` | year of the date; age and ordinal (only in “separate events” mode) |
| `{label}` | kind of date in the user's language (birthday, anniversary, …) or the iPhone label |
| `{customlabel}` | only a label you set yourself on the iPhone, otherwise empty (e.g. `{customlabel\|firstname}`) |
| `{a\|b}` | first non-empty value |
| `[ … ]` | optional group – omitted if a value inside is empty |

## Development

```
php tests/run.php                                      # 42 logic tests, no Nextcloud needed
sudo -u www-data php tests/server/eventbuilder-check.php   # on a server with the app installed
sh build-release.sh                                    # tests → npm build → tar.gz
```

Requires Nextcloud 35, Node.js ≥ 22 recommended for building.

License: AGPL-3.0-or-later. Parts are adapted from Nextcloud's own
`BirthdayService` (AGPL).
