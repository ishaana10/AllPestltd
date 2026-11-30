# ROF, certificate and workflow rework - design

Status: approved by the user in chat on 2026-11-30 (approach: three slices; calls below accepted).

## Intent and why
The Record of Fumigation (ROF) and treatment certificate must look like the methodology v3.0 forms the user supplied (certificate, ROF perishable, ROF non-perishable) so officers recognise them. The current workflow is complicated and confusing; screens will move to one modal per section.

## Goals
- Certificate and both ROF PDFs are faithful copies of the supplied forms (grid, section order, tick boxes, five location columns, Start/During/End bands, perishable vs non-perishable differences, top-up table with concentration, footer text and page number on the non-perishable form).
- Concentration reading form opens in a modal and is read-only once saved.
- ROF sections A to E each open in a modal; technician may edit until sign-off.
- Public request form: each container line captures container no, seal no, commodity, origin country, destination country, quantity, import/export, commercial/personal, stated volume (m3).
- New lookups: countries, movement (import/export), purpose (commercial/personal), as dropdowns.
- Unsheeted containers: stated volume entered directly per container; dose uses the sum; L x H x W skipped.

## Non-goals / anti-goals
- No PDF is stored on the server (existing rule).
- Movement and purpose are stored and shown in the app but NOT printed on the forms (no place on the forms).
- No guessing of values the forms or methodology do not give.

## Approaches considered
1. One big pass. 2. Three slices, each pushed and checked live (chosen). 3. Modals first.
Chosen: 2, so the PDFs are seen before screens change.

## Slices
1. PDFs: rebuild ApCertificateRenderer and ApRofRenderer (both variants) as form copies; tests compare content and structure via pdftotext.
2. Data: ap_countries (seeded full list), ap_lookups (movement, purpose) editable by admin in All Pest Settings; consignment columns movement, purpose, stated_volume_m3; public intake and staff screens use dropdowns; unsheeted-container treatments take stated volume.
3. Workflow: shared modal helper; ROF sections as modals (editable pre-sign-off); readings modal create-only and read-only after save; saved readings never edited, mistakes fixed through the existing signed-record correction with reason and audit.

## Calls made (user accepted)
- Countries table seeded with the full list, admin-editable.
- Corrections to saved readings use the existing correction flow.

## Left to the builder
Exact grid dimensions and fonts of the PDFs; modal styling consistent with the studio CSS.
