# Changelog

## 0.4.0 — 2026-12-26

### Added

- **Surveys.** An assessment can be of the kind "Survey": no points, no result levels, a thank-you page at the end, and an address that may be optional.
- **Free text questions**, optional or required, up to 5000 characters.
- **Quotes with a permission.** A survey can ask whether an answer may be quoted with the first name. The checkbox is never ticked in advance, the wording is stored with the answer, and the person can take the permission back on their thank-you page. "Quotes" in the Control Panel lists only what is allowed right now. Nothing is published automatically.
- **Invitations.** `Assessments::invite()` asks once per package or workshop and never somebody who opted out. With `invitations.coaching_package` set, the last session of a coaching package creates one. New event `AssessmentInvited`, new automation trigger `assessments.invited`. The addon itself sends nothing.
- "Links" in the Control Panel: the general link of a survey, and links for a group. Personal links are shown only to somebody who may edit.
- Answers to a survey show in a panel on the LeadHub contact screen, for users with `view assessment responses`. They are read from this addon and not copied, so a deleted answer is gone there too. A survey makes no contact and writes no timeline event.
- A single answer or a personal link can be deleted in the Control Panel. With `goldnead/statamic-accounts`, both are in a person's data export and go with the account.

### Changed

- What a visitor typed is escaped before it reaches the form and result templates (`name`, `email`, `answers`). A published copy of the form template that prints `{{ old:name }}` should switch to `{{ assessment:name }}`.
- `assessment_responses.email` may be null, for surveys that do not require an address.

### Upgrading

- Run `php artisan migrate`.
- Published copies of the templates know neither free text questions nor the permission to quote. Compare them with the shipped ones before you publish a survey.

### Fixed

- **The form says what is missing.** After a rejected submit the box for the messages was there but empty. The messages now come as `assessment:errors`; a published copy of the form template that loops over `{{ errors }}` should switch to it. Questions stand in quotation marks inside a message.
- The addon no longer translates the global words "To" and "Open". In a German Control Panel they read "Bis" and "Öffnen" everywhere; the score range label is now `assessments::cp.to`, the unused "Open" key is gone. Required for Statamic 6.45.0.

## 0.3.4 — 2026-11-25

### Fixed

- **CSV export puts every answer under its own question.** The header came from the current questions while the cells came from the snapshot taken at submission, both by position, so reordering, inserting or deleting a question after answers had arrived shifted answers under the wrong column. There is now one column per question text (duplicate texts become "Text (2)"); questions that no longer exist get a column of their own at the end.
- A failed hand-over to LeadHub is reported with `report()` and still logged with the response id (no address); the answer stays saved and nothing is retried, so no event is sent twice. With the switch on but LeadHub missing or without `ingest()`, one info-level line per process says so.

### Upgrading

- The export layout changes only if questions were changed after answers came in (extra columns at the end, empty cells). Scripts that read the file by position should read by header. No migration, no new config key.

## 0.3.3 — 2026-11-16

### Fixed

- Control Panel: the detail pages (edit, update, delete, responses, export) show the same setup screen as the listing when the addon's tables are missing, instead of a query error (HTTP 500). They carry the `brand.setup-guard` middleware of statamic-brand-context 1.27, which runs before route-model binding.

### Upgrading

- Requires statamic-brand-context 1.27 or newer. No migration, no new config key.

## 0.3.2 — 2026-10-17

### Changed

- Settings: the addon now declares `settingsNavParent()` (`[section, name]` of its own Control Panel navigation entry). With statamic-brand-context 1.16 or newer its settings show as the sub-item "Einstellungen" under that entry; addons without a navigation of their own share one "Addon-Suite" page under Settings. Older brand-context versions ignore the method and keep the previous layout.

### Upgrading

- No migration, no new config key.

## 0.3.1 — 2026-09-25

### Fixed

- `lang/de.json` no longer translates Statamic's "Details", "Handle", "Required", "Options", "Min", "Max" and "Redirect" globally ("Required" read "Pflicht" in every blueprint). The editor uses keys under `assessments::cp`.

## 0.3.0 — 2026-09-08

### Fixed: an unmigrated install no longer answers HTTP 500

`/cp/assessments` and the responses screen used to die with `no such table: assessments` when
the addon was installed but its migrations had never run. Both pages now show an empty state
that names the missing tables and says to run `php artisan migrate`, and the reason is written
to the log — the page stays quiet about nothing.

## 0.2.0 — 2026-09-07

### New: three values changeable without file access

Under **Settings → Addon Settings** there is a section for this addon, with two groups:

- **Presentation:** the Antlers layout the shipped templates are wrapped in (if the view is
  missing, the addon still falls back to its own plain shell instead of showing an error), and
  a switch for the shipped stylesheet. Off means the templates no longer include it; markup and
  class names stay, your own CSS still applies.
- **Neighbouring addons:** whether the address captured in the assessment goes to LeadHub as a
  contact. Off means it stays inside this addon.

Only the deviation is stored; everything else still follows `config/assessments.php`.

Not on the page: `routes.prefix` and `routes.throttle` are read while the routes are being
registered, `integrations.automations` at boot, and the bridge remembers at that point that it
has registered the trigger. A later "off" would not take it out again, a later "on" would not
add it. Both keys stay in the config, and the group descriptions on the page say so.

**New permission `manage assessments settings`.** Until it is assigned to a role nobody sees
it, not even a user who may do everything else in this addon. Existing permissions are
unchanged.

**Requires `goldnead/statamic-brand-context` 1.13 or later.** Under older versions the page is
there, but its values are not reliable: on an installation with a single brand the settings of
the addons registered last did not reach the config at all, and up to 1.12 a second save of the
same section silently deleted the first save's override. If you set values before this update,
check after updating whether they are still there.

## 0.1.1 — 2026-09-05

The shipped bundle was older than the source it was meant to come from.

### Fixed

- **`dist/` rebuilt to match the source.** Commit `6f2ee23` (error banners as `Alert`, delete
  moved into the header menu) changed `resources/js` and `resources/css`, but the committed
  `dist/build` still dated from 0.1.0. A site on this commit would have run the new PHP with the
  old JavaScript — the class of mismatch that produced "Cannot read properties of undefined" in
  the suite on 2026-09-03. A fresh build from the committed source is byte-identical to the
  unreviewed build that sat in the working tree; that is what is committed now.
- **Error banners are an `Alert`, delete lives in the `…` menu.** Two error banners sat as a red
  `div` directly on the grey panel; the delete button was a red header button rather than an entry
  in the header menu.
- **CI never ran.** The repository is private and the workflow declared `permissions: {}`, so
  `actions/checkout` could not read the repository and every job failed before a single test.
  Now `contents: read`. The `dist` job in this CI is the check that would have caught the mismatch
  above.

### Changed

- **Icon and cover in the suite's handwriting.** The icon is now a scale with three level marks
  and a needle in the third: points become a level, and only a scale shows both at once. Accent
  is a leaf green (`#44B234` → `#246619`), the largest free gap in the suite's hue circle. A cover
  image exists now, so the docs page has a share image.
- **This changelog is in English**, like the READMEs, the Marketplace copy and every other
  changelog in the suite. Content unchanged.

## 0.1.0 — 2026-09-02

First cut. A questionnaire with points per answer and result levels by score; the result becomes a
contact event and an automation trigger. No certificate, no file upload, no course required.

### Added

- **Three question types.** `single` (the chosen option's points), `multi` (the sum of the chosen
  options), `scale` (value × points per step). Every question is required; a skipped one is never
  quietly counted as zero.
- **Result levels** as gapless `min`–`max` ranges, inclusive at both ends. The server refuses
  overlaps and gaps always; that the levels cover the whole achievable range, only on publishing.
  Each level may redirect instead of showing the result page.
- **Public pages** at `/a/{handle}` (the form, `assessment.antlers.html`) and `/a/{handle}/r/{token}`
  (the result, `result.antlers.html`), inside the site's layout, with a shell of their own as a
  fallback. Both templates are publishable. `POST …/submit` with CSRF and a throttle (`20,1`),
  honeypot `website`, and a preview of an unpublished assessment for editors only.
- **Tags** `{{ assessments:url }}`, `{{ assessments:form }} … {{ /assessments:form }}` and
  `{{ assessments:result }} … {{ /assessments:result }}` for pages that draw the form themselves.
- **Event** `AssessmentCompleted`. With `statamic-leadhub` the address becomes a contact **without
  consent** and the result a timeline event `assessment.completed` carrying `score`, `result_key`,
  `result_label` and the answers. With `statamic-automations` there is the trigger
  `assessments.completed`, filterable by assessment and level.
- **Control Panel** under Tools → Assessments: listing, editor with a question and a level editor,
  responses per assessment with CSV export. Permissions `view assessments`, `edit assessments`,
  `view assessment responses`. German and English, light and dark mode.
- **Brand-scoped** through `statamic-brand-context`; the handle is unique across all brands, so the
  public address stays unambiguous.
- **Answers stay readable.** Every response holds an `answers_readable` snapshot (question text,
  chosen options, points) from the moment it was submitted; the editor updates questions by `id`
  rather than replacing them. The result token is only ever made server-side, the result page shows
  no address, the CSV export defuses formula cells, and the same address may answer more than once
  (each answer an event of its own).
