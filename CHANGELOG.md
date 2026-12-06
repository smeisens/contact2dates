# Changelog

## 0.5.1
- App id `contact_to_dates`: app ids in the Nextcloud App Store may only contain
  lowercase letters and underscores, so `contact2dates` was not allowed. The
  name “Contact2Dates” stays.
- Settings are taken over from `contact2dates` (0.5.0) or `contactdates` (≤ 0.4.x)

## 0.5.0
- Renamed: app id `contact2dates` (previously `contactdates`), name “Contact2Dates”
- Settings of the previous app are taken over automatically on first use; the
  calendar is kept (same internal address), including events added by hand

## 0.4.2
- New placeholder `{customlabel}`: the label you set yourself on the iPhone, empty for
  Nextcloud fields and Apple standard labels. Example: `{customlabel|firstname}` for
  a child's birthday entered on the parent's contact with the child's name as label.

## 0.4.1
- New option (on by default): an iPhone date of the kind “Other dates” (e.g. the
  iPhone label “Other”) is merged with a Nextcloud date of another kind on the same
  contact if day, month **and** year are exactly the same; the event takes the kind
  of the Nextcloud date. A missing year never counts as matching here.

## 0.4.0
- Overview of all labels of iPhone dates in the settings (with number of contacts
  and an example); each label can be assigned to a kind of date or ignored
- Labels are compared after normalising: “✝ Hannes”, “✝️ Hannes” (with invisible
  variation selector) and “✝ hannes” count as the same label
- Suggestion by first character (✝ † → date of death, 🎂 → birthday, 💍 → anniversary)
- Option “Label as title”: the event is called exactly like the label
- Two dates of the same kind on the same day on one contact give one event
  (e.g. date of death entered on the iPhone and in Nextcloud); a missing year
  counts as matching, the year is taken from the other date

## 0.3.2
- `{label}` available for all kinds of dates (birthday, anniversary, date of death,
  iPhone label), inserted in the user's language at sync time
- Default templates for anniversaries and dates of death use `{label}`

## 0.3.1
- Language for default templates, ordinals, example and calendar name now follows
  the same order as Nextcloud's UI: force_language → user language → server
  default language → English (previously: German or else English)

## 0.3.0
- Events added by hand to the calendar are kept
- Title template per kind of date (placeholders, fallbacks, optional groups)
- Mode per kind of date: one recurring event or separate events per year with age
- English base language, German translation; UI follows the user's language
- Live preview and validation of templates in the settings

## 0.2.2
- Fix: Apple anniversaries (`X-ABDATE` with `_$!<Anniversary>!$_`) were lost
  together with all other Apple dates of the same contact

## 0.2.1
- Retry when deleting an event fails; status distinguishes contact and write errors
- Empty `UID:` handled; logs never contain contact data

## 0.2.0
- Per-contact error isolation, per-user lock, deterministic UID conflict rule
- Reacts to deleted address books, changed shares and moved contacts
