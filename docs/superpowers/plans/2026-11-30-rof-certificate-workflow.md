# ROF, certificate and workflow rework Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Faithful-copy PDFs of the certificate and both ROFs, new lookups and customer line fields, and a modal-based ROF workflow.

**Architecture:** Keep the data builders (`ApCertificates::data`, `ApRof::document`) and rewrite only the renderers as fixed-grid TCPDF HTML tables. Add lookup tables through `ApSchema`; surface them in the public intake, staff screens and settings. Add one shared modal helper in `assets/js/allpest/` and move ROF sections onto it.

**Tech Stack:** PHP 8, MySQL/SQLite test stand-in, TCPDF (`lib/tcpdf`), vanilla JS. Tests: `php tests/AllPest/run.php tests/Unit/AllPest` (356 passing now; MiniTestCase shim, `pdftotext` for PDF content).

**Spec:** `docs/superpowers/specs/2026-11-30-rof-certificate-workflow-design.md`

## Global Constraints
- PDFs are built in memory (`Output(..., 'S')`) and never written to disk (existing scan test must still pass).
- Times print in Fiji time; stored data and certificate hashes stay unchanged (`ApCertificates::hash` input must not change in slice 1).
- Tick boxes print as ☐ / ☒ (use the DejaVu font if helvetica lacks them).
- `import/export` and `commercial/personal` are not printed on any PDF.
- Stylesheet links keep `?v=<filemtime>`; new CSS is prefixed `.ap-scope`.
- Saved readings are never edited in place; corrections use `ApSigning::correct`.

## Review Focus
- A certificate/ROF with empty optional fields still renders every grid cell (no collapsed rows).
- ROF with more than 5 reading locations or more than one container: one grid row per reading set per container.
- Non-perishable ROF has no temperature grid; perishable has the 7-probe grid and no top-up table.
- Unsheeted-container treatment with a missing stated volume is rejected, not computed as zero.
- Country dropdown rejects values not in the table; blank allowed on the public form only where it is optional today.

---

### Task 1: Certificate PDF as a form copy
**Files:** Modify `core/allpest/ApCertificateRenderer.php`; Test `tests/Unit/AllPest/ApCertificateFormTest.php` (new).
**Interfaces:** Consumes `ApCertificates::data()` output unchanged. Produces `ApCertificateRenderer::render(array): string` (same signature).
- [ ] Write failing tests: text from `pdftotext -layout` contains, in order, "Treatment certificate", "Certificate number", "Treatment provider ID number", "Consignment details", "Target of fumigation (pick all that apply)", "Enclosure type (pick one)", "Treatment schedule (prescribed/specified treatment schedule)", "Fumigation details (treatment applied)", "Declaration", "Additional declarations"; contains `☒ Container` for a container target and `☐ Packaging`; no "Job reference"; date shown dd/mm/yyyy; stored `ApCertificates::hash` unchanged.
- [ ] Run, expect FAIL (headings and ☐ missing).
- [ ] Rewrite the renderer: two-column grid copies of the form (certificate number / provider ID header band; consignment rows with commodity quantity and destination country as paired cells; target and enclosure as side-by-side boxes; schedule and applied as four-cell rows "Dose rate | Exposure period | Temperature"; place of fumigation block; commenced/completed rows with am/pm; TLV row; declaration with two numbered points; signature, full name, date, accreditation rows).
- [ ] Run suite, expect PASS; render a sample to PNG and compare visually with the supplied form.
- [ ] Commit.

### Task 2: ROF non-perishable PDF as a form copy
**Files:** Modify `core/allpest/ApRofRenderer.php` (split into `renderGeneral`/`renderPerishable` private methods; `render()` dispatches on `$d['variant']`); Test `tests/Unit/AllPest/ApRofFormTest.php` (new).
**Interfaces:** Consumes `ApRof::pdfData()`. Produces `ApRofRenderer::render(array): string` (unchanged).
- [ ] Failing tests (general variant): headings "Record of fumigation – Methyl bromide fumigation (non-perishable commodity)", "Section A: Fumigator in charge" … "Section E: Fumigator declaration"; "Top-up details" with "Amount (g/m³)", "Time (hh:mm)", "Concentration (g/m³)"; "Final TLV readings (all)"; footer "Department of Agriculture, Fisheries and Forestry" and a page number; Section D grid header has five location columns "1".."5", "Equilibrium result (%)", "Standard (g/m³)", "Date (dd/mm)", "Time (hh:mm)", "Fumigator/s initials"; Start/During/End bands; no "Temperature readings".
- [ ] Failing test: one grid row per reading set; values land in the column matching their location number; a container with 6 locations is rejected by the data layer, not the renderer.
- [ ] Implement `renderGeneral` and a `readingGrid(array $sets, array $containers)` helper used by both variants. Top-up concentration comes from the first reading set after `topup_at` (empty if none); do not invent it.
- [ ] Run, PASS, visual check, commit.

### Task 3: ROF perishable PDF as a form copy
**Files:** Modify `core/allpest/ApRofRenderer.php`; extend `ApRofFormTest.php`.
- [ ] Failing tests: title "Record of treatment – Methyl bromide fumigation (perishable commodity)"; Section C has "Consignment suitability (section 3 of the methodology)", "Temperature probe location" with ☐ Inside packaging / ☐ Inserted into pulp, "Load factor" Maximum % / Estimated %, "Retention rate (%)", "or CT product"; Section D has "Temperature readings (°C) Each reading must be signed…" grid with probes 1–7, Date, Time, signature; monitoring grid as Task 2; no top-up table.
- [ ] Implement `renderPerishable` reusing `readingGrid`.
- [ ] Run, PASS, visual check against the perishable form, commit, push (slice 1 done; user checks live).

### Task 4: Lookup tables and seeds
**Files:** Modify `core/allpest/ApSchema.php`; Create `core/allpest/ApLookups.php`; Test `tests/Unit/AllPest/ApLookupsTest.php`.
**Interfaces:** Produces `ApLookups::countries(bool $activeOnly=true): array<int,array{iso2,name}>`, `ApLookups::options(string $kind): array<int,array{code,label}>` (kinds `movement`, `purpose`), `ApLookups::isCountry(string $name): bool`, `ApLookups::save(string $kind,string $code,string $label,bool $active,string $userId)`. Tables `ap_countries(iso2 PK, name, active)` and `ap_lookups(kind, code, label, sort, active)`; seeds: full ISO 3166 list (Fiji first in display order), movement import/export, purpose commercial/personal. Seeding is idempotent.
- [ ] Failing tests: seeds exist after `ApSchema::ensure` run twice (no duplicates); `isCountry('Fiji')` true, `isCountry('Narnia')` false; inactive country hidden from `countries()`.
- [ ] Implement; PASS; commit.

### Task 5: Consignment fields, customer intake and staff screens
**Files:** Modify `ApSchema.php` (consignments add `movement VARCHAR(20)`, `purpose VARCHAR(20)`, `stated_volume_m3 DECIMAL(10,3)`), `core/allpest/ApRequests.php`, `api/allpest/request_public.php` (no change to contract besides new keys), public intake page, `modules/allpest_work/allpest_work.php`; Tests in `ApIntakeTest.php`, `ApRequestFlowTest.php`.
- [ ] Failing tests: public submit stores movement, purpose, origin and destination as chosen; origin/destination not in `ApLookups::countries` rejected with a clear message; movement/purpose must be a listed code; `stated_volume_m3` must be a number between 1 and 200; staff can edit all fields until the treatment is signed.
- [ ] Implement; the public form's container lines get dropdowns fed by an `ApLookups` read-only list (no stored data returned). PASS; commit.

### Task 6: Stated volume for unsheeted containers
**Files:** Modify `core/allpest/ApTreatments.php` (precheck), `assets/js/allpest/rof.js`; Test `ApTreatmentsTest.php`.
**Interfaces:** `ApTreatments::precheck` accepts `stated_volumes: [containerId => float]` when `enclosure_type === 'container'`; volume = sum; length/height/width ignored and stored null.
- [ ] Failing tests: two containers 33.2 + 67.7 → volume 100.9 and dose from `ApDose::doseGrams`; missing stated volume for any container → InvalidArgumentException; stated volume pre-filled from the consignment line; non-container enclosure still requires dimensions.
- [ ] Implement; PASS; commit; push (slice 2 done).

### Task 7: Shared modal helper
**Files:** Create `assets/js/allpest/modal.js`; CSS in `assets/css/allpest-studio.css` (`.ap-scope .ap-modal…`); Test `ApScreensTest.php` (wiring: script linked with `?v=`, CSS scoped).
**Interfaces:** `ApModal.open({title, body, readOnly, onSave}) → {close()}`; focus trap, Esc closes, `readOnly` hides Save.
- [ ] Failing wiring test; implement; PASS; commit.

### Task 8: ROF sections in modals, editable until sign-off
**Files:** Modify `assets/js/allpest/rof.js`, `modules/allpest_rof/allpest_rof.php`, `api/allpest/rof.php`; Test `ApRofTest.php`, `ApScreensTest.php`.
- [ ] Failing tests: each of sections A–E has a card with an Edit button wired to `ApModal.open`; `ApRof::saveDetails` still throws `ApLockedException` after sign-off and the cards then render read-only.
- [ ] Implement cards (summary line per section, Edit opens modal); PASS; commit.

### Task 9: Concentration readings: modal, read-only once saved
**Files:** Modify `rof.js`, `core/allpest/ApReadings.php` only if an update path exists; Test `ApReadingsTest.php`.
- [ ] Failing tests: no API path updates a saved reading set (attempt returns an error); the readings modal opens with `readOnly: true` for saved sets and with a create form only for a new set; correction after sign-off still works through `ApSigning::correct` with reason and audit.
- [ ] Implement; PASS; full suite; commit; push (slice 3 done).
- [ ] Final: update the user's server pull notes, live check in the built-in browser.
