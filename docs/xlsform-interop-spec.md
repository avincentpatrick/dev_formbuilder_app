# XLSForm Interop Spec

**Project:** Form-Builder SaaS (`dev_formbuilder_app`)
**Status:** Implemented (Increment G7 — export G7a + import G7b; see §8 as-built) — the column-by-column import/export mapping the architecture plan calls for (§4 item 16), and the concrete Kobo/ODK/SurveyCTO migration path. Targets **XLSForm** by its real, external name (`docs/domain-glossary.md` §3 — never renamed or treated as this product's own vocabulary).
**Resolves an explicitly deferred question**: `docs/form-versioning-schema-migration.md` §11 flagged "does an import always create a new form, or can it target an existing form's draft?" as deferred to this document. **Answer, §5 below**: it targets an existing form's draft, matching the endpoint shape already fixed in `docs/architecture/technical-architecture.md` §7.1 (`POST /api/v1/forms/{form}/draft/xlsform-import`) — a brand-new form is created first via the ordinary builder flow (even an empty one), then populated by import, exactly mirroring how `docs/form-versioning-schema-migration.md` §6 already models "restore an old version" as a draft-repopulation convenience.

---

## 1. XLSForm Structure Recap

XLSForm is a real external standard (not this product's invention): a `.xlsx` workbook with three sheets — **`survey`** (one row per question/group, columns `type`/`name`/`label`/`hint`/`required`/`relevant`/`constraint`/`constraint_message`/`calculation`/`appearance`/`default`/`choice_filter`/etc.), **`choices`** (one row per option, columns `list_name`/`name`/`label`), and **`settings`** (one row, columns `form_title`/`form_id`/`version`/`default_language`). This document maps this product's data model onto that structure in both directions.

---

## 2. Survey Sheet — Column Mapping

| XLSForm column | Maps to | Direction notes |
|---|---|---|
| `type` | `form_fields.field_type` (via §3's type table) | Also drives `begin group`/`end group` → `form_sections`, `begin repeat`/`end repeat` → `form_sections.is_repeatable` |
| `name` | `form_fields.key` / `form_sections.key` | **Import**: an XLSForm `name` becomes the stable `key` for a newly-imported field/section. **Export**: the existing `key` is written back verbatim — round-tripping an exported-then-reimported form preserves `key` continuity, which matters for `docs/form-versioning-schema-migration.md` §5's cross-version analytics alignment. |
| `label` | `form_fields.label`/`label_translations`, `form_sections.label`/`label_translations` | Multi-language XLSForm columns (`label::English`, `label::Français`, etc.) map to the `{column}_translations` JSONB map — a native fit, since both conventions solve the same problem the same shape of way. **`${…}` inside a label cell (Phase 3, Doc #26):** XLSForm's own piping idiom is a `${name}` reference written directly into `label`, and this product's template grammar uses the same lexeme, so the *token* round-trips unchanged in both directions. What does **not** yet round-trip is validity: an imported label's holes are persisted raw and resolved only at publish (the same treatment `relevant`/`constraint` already get, §8), and this product's template grammar is narrower than XLSForm's — no filters, no nesting, and object-valued geo/media/grid types may not be a piping source, so a Kobo form piping a `geopoint` into a label imports but will not publish until the author edits it. `$${` is this product's escape for a literal `${`; XLSForm has no counterpart, so a label legitimately containing `${` cannot be expressed in an exported `.xlsx` without ambiguity — an accepted, documented export limitation. **Markdown and languages (M244, `R-5957b273`, `R-49262cca`):** ODK renders markdown in a label, and this product keeps a question's label, hint and choices as plain text, so on import their inline formatting is taken out (bold, italic, code, links — a link keeps its address in brackets) with one warning per cell, while a heading's `#` and a list's `1.` stay as the author's words; a **note** is read into content blocks instead (§3). A `label::Name (code)` column is keyed by its code (`label::English (en)` → `en`, `label::Filipino` → `fil`), and when there is no bare `label` column the `default_language`'s column is the base label, as ODK reads it; a language it cannot name keeps its name, with a warning. |
| `hint` | `form_fields.hint`/`hint_translations` | Same multi-language handling as `label`. |
| `required` | `form_fields.is_required`, and for `conditional` its "Required when…" rules (`required_if`/`required_with` rows) | ODK's `required` takes `yes`/blank **or a formula**, which is "Required when…" (M244, `R-ea0cc482`, `R-0ceefbb4`; until M244 this row said XLSForm had no such column and that export folded the condition into `relevant`, and both were false — export wrote `yes`, so a round trip made the question always required). **Import**: `yes`/`true`/`1`/`true()` → `required`; blank/`no`/`false`/`0`/`false()` → `optional`; anything else is read as "Required when…" by `XlsformRequiredFormula`: checks joined by `or`, `and` and brackets, each comparing one question with a value either way round (`= != > < >= <=`), `selected(${k}, 'v')`, `contains(${k}, 'v')`, `${k} = ''` or `${k} != ''`, optionally inside `not(…)` — every either-of branch a rule, every all-of branch one rule group (at most 10 branches, 40 checks). Each check is held to what the compared question's shape takes (`ValueShape::allowsOperator()`), so `${multi} = 'x'` is not read. A formula it cannot read imports the question as `optional`, with a warning naming the question and the formula. **Export**: `conditional` is written as the formula its rules stand for, which the import reads back to the same rules; `yes` only when a rule cannot be written so (a value holding both quote marks, or a rule naming a question that is gone). |
| `required_message` | the "Required when…" rules' `error_message`/`error_message_translations` | Since M244, both ways. On a question required every time it has nowhere to go (the app's own message shows), so import drops it with a warning. |
| `relevant` | `form_fields.relevant_expression`, `form_sections.relevant_expression` | Same expression grammar both directions — `docs/architecture/technical-architecture.md` §5's expression engine is explicitly modeled on XLSForm's `relevant`/`constraint` semantics, so this is closer to a straight pass-through than a translation. |
| `constraint` | `form_field_validations`: an expression-based row (`expression` populated, `rule_type` null per the schema's XOR constraint), or a Pattern or length rule | A `constraint` imports as **one expression-based** validation row, with two exact exceptions (M244, `D228`): a top-level `and`-part that is the whole of `regex(., 'R')` or `string-length(.) op N` becomes a `pattern` or `min_length`/`max_length` row, where the question's shape takes that rule and the pattern compiles in both engines (`XlsformExpressionTranslator`). Splitting on `and` is exact — every constraint row must pass, and both a constraint and a structured rule skip a blank answer — and it is not done when the constraint also has a top-level `or`. ODK's `regex()` searches while a Pattern matches the whole answer, so an anchored `^…$` keeps its inside and an unanchored side is padded with `[\s\S]*`. Anything else stays one expression in the author's words: decomposing arbitrary XLSForm expressions is a pattern-matching problem with no complete solution. ODK's spellings are read on import: `count-selected` is `count`; any other function, operator or word the grammar does not have (`regex` elsewhere, `jr:choice-name`, `div`, `true()`) is kept as written, named in a warning, and named again when publish refuses it (`R-bb470c3a`). The same reading applies to `relevant` and `calculation`. Adding `regex`/`string-length` to the grammar itself is its own row. |
| `constraint_message` | `form_field_validations.error_message`/`error_message_translations` | Direct mapping. |
| `calculation` | `form_fields.config.calculated_formula` on a `calculate` row; `form_fields.default_value` (with `default_value_is_expression = true`) on any other | Maps to the `calculated` `FieldType` case (§3) when the field itself has no other visible input widget; a "hidden calculated field" and a "visible field with a calculation default" are distinguished by `field_type = calculated` vs. an ordinary type with `default_value_is_expression = true`. **Since `M180` a formula default is worked out ONCE, when the form opens (`D154`)** — ODK recalculates a visible question's `calculation` as the answers change, so the export's meaning differs until `R-ddbf337d` writes it to `default`. |
| `appearance` | `form_fields.appearance` | **Not a plain pass-through, corrected by M130.** On import the cell is stored verbatim unless the type mapping consumes it (`select_one` + `minimal` becomes a Dropdown; `multiline`, `numbers`, `hidden` and `signature` likewise pick a type), and it is matched as the WHOLE cell, so `minimal autocomplete` does not make a Dropdown. A cell longer than the 60 characters the column holds (an ODK `search(...)` call, say) is not stored: the question is imported without it and the import warns, naming the question (M219). On export a type with a forced appearance writes that one and drops any stored value; every other type writes the stored value as it is. The builder offers `columns-pack` and `columns` on single and multiple choice (`App\Enums\FieldAppearance`), both of which round-trip verbatim. Not translated. |
| `default` | `form_fields.default_value` (`default_value_is_expression = false`) | Literal default value — filled in when a form opens fresh since `M180` (`R-20784770`), shaped for its question (a choice only from its own options, a multiple choice's space-separated values as a list). |
| `media::image`, `image`, `audio`, `video`, `big-image` (and their `::language` columns) | — | The workbook carries only a file's name, so an import cannot attach it; since M244 each row that names one gets a warning naming the row and the file (`R-915e5d0c`), on the survey and the choices sheet. The export writes no media column (`R-b6e9eac2`). |
| `choice_filter` | Cascading-select hierarchy data, folded into `form_fields.config` | Powers `cascading_select` (§3) — the filter expression referencing a parent field's selected value is preserved inside `config`, not decomposed into a separate reference table (`docs/data-dictionary.md` §5's Design Notes already state cascading-select hierarchy data is stored inline in `config`, consistent with this). |
| `repeat_count` | `form_sections.max_instances` (when a static, non-expression integer) | XLSForm allows `repeat_count` to itself be an expression (dynamic repeat count) — this product's `min_instances`/`max_instances` are plain integers (`docs/data-dictionary.md` §4), so an **expression-valued** `repeat_count` is a documented import limitation (§6): imported as an unbounded repeat (`max_instances = NULL`) with a warning, since there is no lossless structural home for a dynamic count today. |
| `begin group` / `end group` | `form_sections` (non-repeating) | **Since `M249` (`D233`), an outer group made only of groups is a CHAPTER.** On import, an outermost plain group with no `relevant`, no `field-list`, no question, note or page break of its own and at least one group inside — the way ODK and Kobo name a run of pages — creates no section: its `label` (and `label::<lang>`) becomes `form_sections.chapter` (and `chapter_translations`) on its first inner group, cut at a word to 60 characters with a warning. Every other nested group keeps the flattening it always had. On export, each chapter is an outer `begin group` named `ch_<first section key>` (counted up past any name already taken) around the sections it holds; pages before the first chapter stay flat. A section's `progress_label` has no column and is not carried (`xlsform-progress-label`). |
| `begin repeat` / `end repeat` | `form_sections` (`is_repeatable = true`) | — |

---

## 3. Field-Type Mapping & Round-Trip Fidelity

| This product's `FieldType` | XLSForm `type` | Round-trip fidelity |
|---|---|---|
| `short_text` | `text` | Full |
| `long_text` | `text` (`appearance: multiline`) | Full |
| `email` | `text` (with a `#meridian: email` marker) | Full for this product's own round trip, which reads the marker back. The email-shape `pattern` rule is **not** exported (§8: `pattern` rules are omitted), so a foreign ODK client sees a plain text question — XLSForm itself has no native email type. (`M243` corrected this row, which said the shape travelled as a `constraint` regex; the exporter has never written one.) |
| `phone` | `text` (`appearance: numbers` optionally) | Full, same caveat as `email`. |
| `url` | `text` | Full. |
| `integer` | `integer` | Full. |
| `decimal` | `decimal` | Full. |
| `calculated` | `calculate` | Full. |
| `date` | `date` | Full. |
| `time` | `time` | Full. |
| `datetime` | `dateTime` | Full. |
| `duration` | *(no native XLSForm type)* | **Lossy export**: exported as `decimal` (seconds) with a `#meridian` marker noting the original semantic type (not an `appearance`, corrected by M130); **import**: a plain `decimal`/`integer` field is never inferred as `duration` — reimporting an exported "duration" field produces a `decimal`, not a `duration`, unless the user manually re-marks it in the builder. Documented as a known, one-way limitation, not silently rounded off. |
| `single_select` | `select_one` | Full. |
| `multi_select` | `select_multiple` | Full. |
| "Other, please specify" (M177, `R-71509975`) — a choice question's `other` choice plus a Short text shown when it is picked, linked by `config.other_specify_key` | `select_one <list> or_other` / `select_multiple <list> or_other` on import; the explicit pattern on export | **Import**: the `or_other` modifier becomes the pair — the choice `other` (an existing `other` adopted) and a required text question `<name>_other` placed right after it, shown when `selected(${<name>}, 'other')`. **Export**: the two real questions — a choice `other` in the list and a `text` row whose `relevant` names it — never the `or_other` modifier, which ODK advises against because it breaks translations. |
| `dropdown` | `select_one` (`appearance: minimal`) | Full. |
| `yes_no` | `select_one`, referencing a synthesized two-option `list_name` (`yes`/`no`) | Full on export; **import**: any `select_one` referencing a list with exactly two options is a candidate for `yes_no`, but this product does **not** auto-infer `yes_no` from an arbitrary two-option list on import (a two-option list could just as easily be a real `single_select`, e.g., "Male"/"Female") — import always produces `single_select`, never guesses `yes_no`. This is a deliberate, conservative import rule, not an oversight. |
| `cascading_select` | `select_one` + `choice_filter` | Full. |
| `likert_scale` | `select_one` (numeric-labeled choice list) | Full — the numeric-score storage (`docs/data-dictionary.md` §5) is preserved since XLSForm's `select_one` choice values are themselves stored as strings that this product casts to its own scored representation on import. |
| `likert_matrix` | *(no reliable native equivalent — ODK Collect's own matrix-widget support is inconsistent across client versions)* | **Not supported for import.** **Export**: flattened into one `select_one` question per matrix row (each sharing the same numeric-scale choice list, `{key}_scale`, and named `{key}_{row}`), each carrying a `#meridian` marker (`meridian:likert_matrix:{key}`) noting the original matrix grouping — a lossy but usable export, since the underlying XLSForm ecosystem itself lacks a universal matrix convention to target. |
| `geopoint` | `geopoint` | Full. |
| `geotrace` | `geotrace` | Full. |
| `geoshape` | `geoshape` | Full. |
| `file_upload` | `file` | Full. |
| `image_capture` | `image` | Full. |
| `audio_capture` | `audio` | Full. |
| `video_capture` | `video` | Full. |
| `signature` | `image` (`appearance: signature`, the real ODK Collect convention for this) | Full. |
| `note` | `note` | Full since M244 (`R-7e134c37`, `R-5957b273`): export writes a note's content blocks as markdown in its label — headings `#`/`##`, bold, italic, code and links, a callout as a `>` quote (its tone is not kept), a divider as `---`; a picture is left out, since the workbook carries no file. Import reads a note's markdown back into content blocks when it is formatted or longer than the 500-character label holds, keeping its plain words, cut to fit, as the label (which names it in the builder and prints on paper, `R-c083b711`). A note that shows an earlier answer (`${…}`) stays a label, because content is not piped; so does one with translations that fits a label, because content shows in the default language only (`D70`). Either loses its formatting, with a warning. |
| `page_break` | *(no native XLSForm type)* | **Lossy export**: represented as a zero-width `begin group`/`end group` boundary with an appearance hint (`field-list`), since XLSForm's own multi-screen behavior is conventionally driven by group boundaries, not an explicit page-break marker — this is the closest faithful analogue, not an invented workaround. **Import**: a plain group boundary is never assumed to mean "page break" (it might be a genuine content grouping) — only re-imports of this product's own prior export (carrying a recognizable marker comment) restore it as `page_break`. |
| `hidden` | `calculate` (no visible widget) when the value is computed; a `text` field with `appearance: hidden` when it holds a literal default | Full for the computed case; the literal-default case depends on the target ODK/Kobo client actually honoring `appearance: hidden` (most modern ODK Collect versions do). ⚠️ **Increment H7 added a prefill SOURCE (`config.prefill_source` / `config.url_param`) that has no XLSForm expression at all** — XLSForm has no notion of "fill this from the sharing link", so an exported hidden field keeps its literal (via `default`) but silently loses whether that literal was authoritative and loses a `url` source entirely. A re-import therefore yields a source-less hidden field, which holds nothing. Recorded rather than worked around: inventing a `#meridian` marker for it would encode a web-link concept into a paper/mobile form spec. |
| `matrix` (generic grid) | *(no native equivalent)* | **Not supported for import**, same reasoning as `likert_matrix`. **Export**: flattened into one question per cell, named `{key}_{row}_{column}`, each carrying a `#meridian` marker (`meridian:matrix:{key}`) documenting the original grid. **Since `M183` each cell is a question of its column's type** — `integer`, `decimal`, `date`, `text`, or a `select_one`/`select_multiple` over the column's own `{key}_{column}_choices` list (else the shared `{key}_cells` list) — and a required column's cells are `required`. **Since `M217` a cell's `label::…` is its row's translation and its column's together**, either one borrowing its own default-language text when only the other has that language; a language neither has stays blank. **Since `M246` a cell carries its grid's rules:** its `relevant` is the grid's own show-when, its row's, its column's and its column's needed-when joined with `and` (`${.col}` naming that row's cell question), its "Required when…" is an ODK `required` formula, a cell its row marks "Not needed" is not written, and every `${grid.row.col}` in any expression or label is written `${grid_row_col}`; two questions that would share a name refuse the export. A `likert_matrix` row's question carries the grid's `required` and its row's show-when. Row details are not exported yet (`xlsform-grid-row-details`). |

**Honest summary**: 27 of 31 field types round-trip with full fidelity; `duration`, `likert_matrix`, `page_break`, and `matrix` have documented, one-directional export-only or lossy behavior, because the underlying XLSForm/ODK ecosystem itself has no universal native representation for them — this is a limitation of the target format, not a gap this product's mapping introduces, and it is stated plainly here rather than glossed over.

### 3.1 Geospatial value serialization (`geopoint` / `geotrace` / `geoshape`)

The "Full" fidelity claim for the three geo rows above depends on a value-serialization mapping the §3 table's `type`-column mapping does not itself define. That mapping is pinned by **ADR-0006 §D2** and repeated here for the import/export implementation (Increment G7):

- **This product's stored shape** (`submission_answers.answers`, ADR-0006 §D2) is a **GeoJSON geometry envelope** in **`[longitude, latitude, (altitude)]` position order** — `geopoint` → `Point`, `geotrace` → `LineString` (≥ 2 positions), `geoshape` → `Polygon` (one **closed** linear ring, first == last, ≥ 4 positions) — with an optional foreign member `accuracy` (metres) on a `geopoint`.
- **The XLSForm/ODK wire form** is a **space-delimited string in `"latitude longitude altitude accuracy"` order** (latitude first) for a `geopoint`; `geotrace`/`geoshape` are a **`;`-delimited list** of such point strings (a `geoshape` list repeats the first point at the end to close the ring).

| Type | XLSForm/ODK string | Meridian stored envelope |
|---|---|---|
| `geopoint` | `"14.6 121.0 32 4.2"` | `{ "type":"Point", "coordinates":[121.0, 14.6, 32], "accuracy":4.2 }` |
| `geotrace` | `"14.6 121.0 0 0; 14.7 121.1 0 0"` | `{ "type":"LineString", "coordinates":[[121.0,14.6],[121.1,14.7]] }` |
| `geoshape` | `"14.6 121.0 0 0; 14.6 121.1 0 0; 14.7 121.1 0 0; 14.6 121.0 0 0"` | `{ "type":"Polygon", "coordinates":[[[121.0,14.6],[121.1,14.6],[121.1,14.7],[121.0,14.6]]] }` |

**The load-bearing detail — the lat/lon order flips between the two conventions** (ODK is latitude-first; GeoJSON/PostGIS are longitude-first). This is the single most likely source of a silent import/export bug, so the swap is confined to exactly one place — the geo converter in the XLSForm import/export path — plus, cosmetically, the manual-entry UI (which shows a human "Lat, then Lon" and swaps on assembly). Everything internal (JSONB, the PHP + TS engines, the PostGIS `geometry(4326)` projection) is longitude-first. Round-trip fidelity is therefore full **provided the converter honors this order flip and the geoshape ring-closure convention**; the converter must be unit-tested in both directions (import string → envelope → export string) to keep the "Full" claim honest.

---

## 4. Choices & Settings Sheets

- **`choices` sheet**: one row per `(list_name, name, label)` triple, generated from each choice-type field's `config.options` on export; imported rows populate the same `config.options` structure, keyed by `list_name` to support multiple fields sharing one reusable choice list (a common XLSForm authoring pattern this product's import preserves rather than duplicating the list per field). A language used anywhere on a question's options, on a grid's rows, columns or cells, or on a grid column's own choices opens its `label::…` column on both sheets, even when no question's own label has that language (`M217`, `R-df883cbf`); a likert grid's row translations go on its per-row questions.
- **A choice's short label (`M249`, `D233`)** — what a closed dropdown shows while that choice is chosen — rides an extra `short_label` column on the `choices` sheet, written only when some choice has one, in the form's own language. Import reads `short_label` and `short_label::<lang>` into `config.options[].short_label` / `short_label_translations`, cut to 60 characters. ODK and Kobo pass an unknown choices column over; export writes no `short_label::<lang>` column, since a translated extra choice column has not been proven safe in pyxform (`xlsform-short-label-translations`). A question's `placeholder` has no XLSForm column for any type (`xlsform-placeholder`).
- **`settings` sheet**: `form_title` ↔ `forms.title`; `form_id` ↔ `forms.public_slug` (falling back to a generated slug on import if absent); `version` ↔ the target `form_versions.version_number` **at export time only** (import never trusts a client-supplied `version` value — the product's own versioning model, `docs/form-versioning-schema-migration.md`, is authoritative and assigns version numbers itself, never accepting one from an imported file); `default_language` ↔ `forms.default_locale`, as a code: since M244 (`R-49262cca`) an ODK `Name (code)` takes its code, a name with one unambiguous code takes it (English `en`, Filipino `fil`, Cebuano `ceb`, …; Bikol and Bisaya are left out), and a bare code is kept; anything else leaves the form's locale as it was, with a warning. Until M244 the name was stored as it stands, so the guest page wrote `<html lang="English">`. With no `default_language`, a survey sheet that has only `label::X` columns takes X's code. `form_title` is at most 255 characters, like the column; a longer one is refused (§6).

---

## 5. Import Target: an Existing Form's Draft (resolving the deferred question)

Per `docs/architecture/technical-architecture.md` §7.1's already-fixed endpoint shape (`POST /api/v1/forms/{form}/draft/xlsform-import`), import always targets a **specific, existing** form's current draft — there is no "import creates a brand-new form" code path. The flow:

1. The user first creates a form via the ordinary builder flow (a lightweight action — a title is enough; the form starts with an empty draft per `docs/form-versioning-schema-migration.md` §3.1).
2. The user imports an `.xlsx` file against that form's draft.
3. **Exactly like "Restore version N"** (`docs/form-versioning-schema-migration.md` §6): if the draft already has diverging content, the user is warned that import **replaces the current draft's content**; on confirmation, the draft's `form_sections`/`form_fields`/`form_field_validations` rows are replaced with the imported structure.
4. The user reviews the now-populated draft like any other draft and explicitly hits **Publish**, going through the ordinary publish mechanics (validation gate, classification, checksum) unchanged.

This reuses the exact same "draft-repopulation convenience, not a special-cased publish path" pattern Doc #8 already established for version restore — a second data-population *source* (an XLSForm file, vs. an old version's own content) feeding the same one mechanism, rather than a third, subtly-different code path.

**Migrating an entire existing Kobo/ODK/SurveyCTO account** (the "concrete migration path" the architecture plan calls for) is the same per-form flow run once per form the customer wants to bring over — there is no bulk/multi-form import mechanism in Phase 2 (when XLSForm import ships, per `docs/PRD.md` Feature #8's phase gating). A bulk-import convenience (accepting a zip of `.xlsx` files, or crawling a Kobo account's API directly) is a plausible Phase 3 enhancement if migration volume ever justifies the extra build, not committed here.

---

## 6. Import Validation & Error Handling

- A malformed workbook (missing `survey` sheet, a `type` value with no mapping in §3) fails the import **before** touching the target form's draft at all — the destructive replace-the-draft step (§5.3) never partially executes; validation is fully upfront.
- An unmapped/unknown `type` value produces a specific, actionable error (`docs/api-specification.md` §2.3's error format: `code: "xlsform_unsupported_field_type"`, `details: { row, type }`), not a silent skip.
- A `repeat_count` expression (§2's noted limitation) produces a **warning**, not a hard failure — the import proceeds with an unbounded repeat and the warning is surfaced in the import-result summary the user reviews before publishing.
- **A cell longer than this product can store** (M244, `R-24ec82a6`) fails the import upfront with `code: "xlsform_cell_too_long"` and `details: { cells: [{ sheet, row, column, length, limit, unit }] }`, naming **every** such cell so the file is fixed in one pass (the message lists the first ten). The limits are the narrower of the column and the builder's own save rule (`XlsformColumnLimits`): a question's label 500 characters in every language, a section's 255, a hint 2,000, a constraint or required message 500, a choice's label 500 and its name 255, `form_title` 255, a formula 2,000, a note's content 50 blocks. Until M244 such a cell reached the database and the author saw a server error. A note too long for its label is not refused: it becomes note content (§3). A `name` longer than the 150-character key column is shortened, with the rename warned.
- **Every row a message names is the row the author sees in the sheet** (M244): the reader keeps blank rows' numbers, where it used to drop them and name the wrong row after any spacer row.

---

## 7. Out of Scope / Deferred

- Bulk/multi-form migration tooling (§5) — a Phase 3 candidate, not committed. *(Not planned — only if migration volume ever justifies it (§5))*
- A live, ongoing sync between an external Kobo/ODK deployment and this product (this spec covers one-shot import/export, not continuous synchronization) — no existing doc requests this, and it would be a materially larger, separately-scoped feature. *(Not planned — one-shot import and export only)*
- The XLSForm `settings` sheet's less common columns (e.g., `style`, `public_key` for encrypted forms) — deferred until a specific customer need surfaces one. *(Not planned — until a customer needs one)*

---

## 8. Implementation Notes (as-built)

**Export — Increment G7a (`app/Services/Xlsform/`, merged).** Reads the id-free canonical shape from `SchemaSnapshotSerializer::snapshot()`; the FieldType⇄XLSForm table lives in `XlsformTypeMap`; the §3.1 lat/lon flip is confined to `GeoWireConverter` (unit-tested both directions). Two pragmatic deviations from a strict reading of §2–§4, both **fully round-trippable through this product's own import** and documented for honesty:

- **Cascading select** is exported as **one** `select_one <key>` question whose choices list carries extra `level` / `parent` columns (plus a `#meridian: cascading` marker), rather than the canonical *N*-questions-with-`choice_filter` ODK idiom. This preserves the entire hierarchy losslessly for our own re-import (§4); a foreign ODK client renders it as a flat select. Multi-question `choice_filter` cascades authored elsewhere are still recognised on import. A level itself has no row in the workbook, so neither its label nor its translations leave the product, and export opens no language column for them (`M217`).
- **Constraints**: expression-based validation rows pass through verbatim; structured rules are rendered to the `constraint` column only where the frozen grammar (v2.0) can express them (`min_value`/`max_value` → `. >= v` / `. <= v`, `greater_than_field`/`less_than_field` → `(${k} = '' or . > ${k})` / `(${k} = '' or . < ${k})`, and since M178 `at_least_field`/`at_most_field` → `(${k} = '' or . >= ${k})` / `(${k} = '' or . <= ${k})`). The guard is M270's (`R-95dffd45`): here a field comparison lets the answer through while the compared question is blank, and ODK reads a blank as '' and an ordered comparison with it as false, so `. > ${k}` alone refused every answer there; it is bracketed because a question's rules are joined with `and`, which binds tighter than `or`. ⚠️ **What still does not travel:** since M178 an expression rule comparing with a blank answer also lets the answer through here, and it is exported verbatim, so ODK refuses it while the compared answer is blank (`R-c47ed18d`); and an ODK constraint imported here is more lenient than it was. Since M244 (`D228`) a `pattern` rule is written as `regex(., '^(?:body)$')` and `min_length`/`max_length` as `string-length(.) >= N` / `<= N`: ODK reads them, and this product's import reads them back into the same rules (§2). "Required when…" goes to the `required` column (§2); the skip rules have no XLSForm column.
- A `#meridian` survey column (ignored by pyxform) carries round-trip breadcrumbs XLSForm cannot natively express (`page_break`, `duration`, `email`/`url`/`phone` intent, the two grids). Only `page_break` and the text-intent markers are honoured on import; `duration`/`matrix`/`likert_matrix` are never reconstructed (§3).
- **Answer limits (`M243`, `R-1da063f4`)** ride the same `#meridian` column, as space-separated tokens after the row's type marker: `meridian:min_words=N` / `meridian:max_words=N` on a `short_text` or `long_text`, and `meridian:min_choices=N` / `meridian:max_choices=N` on a `select_multiple`. A multi-select's "only answer" choice is `meridian:exclusive` in a `#meridian` column of the `choices` sheet, written only when some choice has it. Import reads the type marker as the one token with no `=`, so every marker written before `M243` reads as it did; a limit the question's type does not take, or one that is not a whole number of at least 1, is left out with a warning naming the row. ⚠️ **No ODK `constraint` is written for them**, so a foreign ODK or Kobo client does not enforce them. That is deliberate: this product's own import refuses `count-selected()` and `regex()` at publish (the row `xlsform-import-odk-functions`), so a constraint would break the round trip. Reading Kobo's own spellings of these rules back into the settings belongs to that row.

Both HTTP surfaces expose export: tenant-web `GET /forms/{form}/versions/{version}/xlsform` (Inertia builder toolbar) and API-v1 `GET /api/v1/forms/{form}/versions/{version}/xlsform` (the pinned Kobo-migration endpoint), over one `XlsformExporter`.

**Import — Increment G7b (`app/Services/Xlsform/`, merged).** A `.xlsx` is read by `XlsformWorkbookReader`
(openspout, sheet/column-name tolerant) into a `RawWorkbook`, then `XlsformImportParser` (pure, DB-free)
turns it into an `ImportPlan`. Validation is **fully upfront** (§6): a missing `survey` sheet or an unmapped
`type` throws `XlsformImportException` (`xlsform_missing_survey_sheet` / `xlsform_unsupported_field_type` with
`details:{row,type}`) **before** any DB write. `XlsformImporter` then destructively replaces the target
form's current draft exactly like `RestoreService` (lock form → delete validations→fields→sections →
recreate sections→fields→validations with **explicit keys** + a key→id FK remap, `created_by` on fields),
maps `settings`→`forms.*` (`public_slug` generated fallback; `version_number` never trusted, §4), and runs
**no publish gates** — the author reviews the draft and publishes through the unchanged `PublishService`.
Reuses G7a's `XlsformTypeMap::toFieldType`/`isImportable` and `GeoWireConverter::wireToGeoJson`.

As-built import decisions (honest deviations from a naive reading of §2–§4):

- **Cascades** are reconstructed in `CascadeResolver` for **both** shapes: our own export (single `select_one`
  + `#meridian:cascading` marker + `level`/`parent` choice columns) rebuilt in place, **and** foreign
  Kobo/ODK multi-question `choice_filter` chains collapsed into one `cascading_select` (levels keyed by the
  chain questions, child questions removed). Non-linear / ambiguous filter chains degrade to independent
  single-selects with a warning, never an error.
- **`constraint`** imports as one expression-based validation row (§2), except a whole `regex`/`string-length`
  part, which is a Pattern or length rule (M244, `D228`). **`required`** is `yes`→required / blank→optional, and a
  formula is "Required when…" (M244, §2). A `constraint`/`relevant`/`calculation` with an unsupported function is
  persisted raw, **named in a warning at import** (M244), and rejected at **publish** by `ExpressionValidationGate`,
  which names the function too — **except a formula default**, which that gate never reads: the browser skips one that does not parse (`M180`), and `R-5ec49f06` files the missing check.
- **Type narrowing** (data preserved, conservative type, §3): `select_one yes_no` → `single_select` (never
  auto-inferred `yes_no`); a `select_one` with a numeric choice list → `single_select` (never auto-inferred
  `likert_scale`); `duration` → `decimal`; `matrix`/`likert_matrix` markers are **not** rebuilt (their cells
  import as separate single-selects). Each narrowing emits a warning; `calculate`, `page_break`, `email`/
  `url`/`phone` and `hidden` round-trip via their `#meridian` markers.
- **Key sanitization** rewrites an XLSForm `name` to `^[a-z][a-z0-9_]*$`, de-duplicated across the version's
  sections + fields, with a warning on rewrite. **⚠️ Known gap:** it rewrites the `key` columns only — it does
  **not** rewrite `${…}` references inside the imported expressions that point at them, so importing a form
  whose names need sanitizing (or that collide and get a `_2` suffix) leaves those references dangling, to be
  caught at publish rather than at import. Piping inherits this: from Phase 3 a `label` may also carry `${…}`
  holes (§2), widening the same gap to respondent-facing text. Recorded, not fixed here — Doc #26 §8 assigns it
  to whichever increment next touches the importer. A dynamic (expression) `repeat_count` imports as an unbounded
  repeat (`max_instances = null`) + warning; XLSForm has no `min_instances` column, so it does not round-trip.

Both HTTP surfaces expose import: tenant-web `POST /forms/{form}/draft/xlsform-import` (Inertia builder
confirm-modal + a dismissible warnings banner) and API-v1 `POST /api/v1/forms/{form}/draft/xlsform-import`
(`{data:{…counts}, warnings:[…]}`), gated as a form update (`can:update,form` / `WRITE_FORMS`), over one
`XlsformImporter`. The keystone `XlsformRoundTripTest` proves an exported form re-imports by key and then
**publishes** through both gates.

**Feature gating (follow-up).** `xlsform_export`/`xlsform_import` are paid capabilities
(`pricing-feature-gating-matrix.md`, Starter+), but no feature-flag enforcement layer exists yet and G7a
shipped export ungated; G7b import stays consistent (ungated) — gate both when the entitlement layer lands.
