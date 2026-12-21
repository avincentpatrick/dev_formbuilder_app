/**
 * Public-runtime SPA types (Increment F6b). Three layers:
 *  1. RAW — the exact JSON the F5 backend returns (the mint dataset + the `/api/v1/public` schema envelope,
 *     whose `version.schema` is the id-free, FK-by-key `schema_snapshot`).
 *  2. RENDER — the UI-facing model the components walk (labels/translations/options/control kind). The F6a
 *     engine's `SchemaField` deliberately omits all of this (it only needs relevance/validation columns), so
 *     the render model is a strict superset built alongside the `SemanticInput` in `schema-mapping.ts`.
 *  3. RUNTIME — bootstrap, normalized errors, and the localStorage draft blob.
 */

import type { CompositeAnswer, EngineValue, GeoAnswer, InstanceAnswers, MediaAnswer, RequiredMode } from '../engine';

// Re-exported so runtime/lib modules can pull the answer-value type from one place alongside the SPA types.
export type { EngineValue, InstanceAnswers, CompositeAnswer, GeoAnswer, MediaAnswer } from '../engine';

/**
 * The runtime answer map (Increment G2/G4b/G5b2). A flat field key maps to a scalar {@link EngineValue}; a
 * repeatable section key maps to a list of per-instance answer maps ({@link InstanceAnswers}[]); a composite
 * grid field key (matrix/likert_matrix) maps to its object-valued answer ({@link CompositeAnswer}); a geo
 * field key maps to its GeoJSON envelope ({@link GeoAnswer}); a media field key maps to its AttachmentRef
 * list ({@link MediaAnswer}) — the exact nested shapes the G1/G4b/G5b1/G6 pipeline persists and the F6a
 * engine consumes.
 */
export type AnswerMap = Record<string, EngineValue | InstanceAnswers[] | CompositeAnswer | GeoAnswer | MediaAnswer>;

// ── 1. RAW (wire) ────────────────────────────────────────────────────────────────────────────

/** A single author-defined choice option inside `config.options` (forward-compatible translations). */
export interface RawOption {
    value: string | number;
    label?: string;
    label_translations?: Record<string, string> | null;
}

export interface RawFieldConfig {
    options?: RawOption[];
    [key: string]: unknown;
}

export interface RawValidation {
    rule_type: string | null;
    operator: string | null;
    rule_value: string | number | null;
    expression: string | null;
    error_message: string | null;
    error_message_translations: Record<string, string> | null;
    related_field_key: string | null;
    logic_group_ordinal: number | null;
    logic_operator: string | null;
    sequence: number;
}

export interface RawField {
    key: string;
    section_key: string | null;
    field_type: string;
    config: RawFieldConfig | null;
    label: string;
    label_translations: Record<string, string> | null;
    hint: string | null;
    hint_translations: Record<string, string> | null;
    placeholder: string | null;
    default_value: string | null;
    default_value_is_expression: boolean;
    is_required: RequiredMode;
    relevant_expression: string | null;
    appearance: string | null;
    sequence: number;
    section_sequence: number | null;
    validations: RawValidation[];
}

export interface RawSection {
    key: string;
    label: string;
    label_translations: Record<string, string> | null;
    description: string | null;
    description_translations: Record<string, string> | null;
    sequence: number;
    is_repeatable: boolean;
    /** Repeat-group instance bounds (Increment G1/G2). Null = unbounded on that side. */
    min_instances: number | null;
    max_instances: number | null;
    /**
     * M185 (`R-0a7275ce`): `table` lays a repeatable section out as a table. Absent — every snapshot published before it, and
     * every section drawn as cards since — is the cards.
     */
    repeat_layout?: 'table' | 'cards' | null;
    page_width?: 'wide' | null; // M247 (`D231`): `wide` widens the page while the section is on screen; absent is the reading width.
    /**
     * M249 (`progress-chapters`, `D233`): the name of the chapter this section STARTS on the progress bar, its names per
     * language (XLSForm import only), and a short name for its page on the bar. Absent — every snapshot published before
     * them, and every section since without them — starts no chapter and is listed under its title.
     */
    chapter?: string | null;
    chapter_translations?: Record<string, string> | null;
    progress_label?: string | null;
    relevant_expression: string | null;
}

export interface RawSchemaSnapshot {
    sections: RawSection[];
    fields: RawField[];
    /** M245 (`R-d0bbb7bb`): the version's glossary. Optional: a snapshot without one, or a cached older one, has no key. */
    glossary?: { term: string; definition: string }[];
}

/** The live scheduled-form label the runtime branches on (Increment H12a backend; consumed by H12b). */
export type ScheduleAcceptance = 'open' | 'opens_soon' | 'closed' | 'capacity_reached';

/**
 * The scheduled-form window + response cap block (Increment H12a `PublicFormPresenter.form.schedule`).
 * `acceptance` is computed SERVER-SIDE at load; `remaining` is cap headroom (null when uncapped). Enforcement
 * is authoritative in the write path — the block is advisory for rendering the closed/opens-soon/full states.
 */
export interface ScheduleBlock {
    opens_at: string | null;
    closes_at: string | null;
    timezone: string;
    max_responses: number | null;
    acceptance: ScheduleAcceptance;
    remaining: number | null;
}

export interface SchemaResponse {
    form: {
        id: string;
        title: string;
        description: string | null;
        default_locale: string;
        supported_locales: string[];
        single_page_mode: boolean;
        // Increment H10 — whether the SPA should offer "Save and finish later" (per-form opt-in AND tenant
        // plan; the backend PublicFormPresenter ANDs both). Older cached manifests may omit it → treat as false.
        save_and_resume?: boolean;
        // Increment H12a/b — the schedule window + response cap. Optional: an older cached manifest may omit
        // it, which the runtime treats as an unconstrained (always-open) form.
        schedule?: ScheduleBlock;
        // Increment H6a/H6b — the author-editable confirmation copy (Doc #26 §6.2), on the wire RAW: a
        // TEMPLATE with its `${key}` holes unfilled, plus its locale variants. The SPA resolves the locale
        // THEN renders the holes at submit time, which is §4's normative order and which only the client
        // can honour (it picks the locale reactively, and `version.schema` travels under a checksum the
        // runtime pins against, so server-side interpolation would break that pin).
        //
        // Optional for the same reason as the two above: the service worker's schema cache can serve a
        // manifest minted before H6a shipped, which carries neither key. Absent, null, or rendering to
        // blank all fall back to `App.vue`'s hardcoded default — which is exactly the pre-H6b behaviour,
        // so no cache-version bump is owed.
        confirmation_message?: string | null;
        confirmation_message_translations?: Record<string, string> | null;
        // Increment I8b — whether this form requires a proof-of-work spam check before it accepts a
        // submission. A HINT ONLY: `ApiClient.submit()` retries once on a 403 `challenge_required`, so
        // correctness never depends on this reaching the client. That matters because `replay.ts` caches
        // one SchemaResponse per slug per pass, so rows 2..n of a drain construct a client that never
        // called fetchSchema(). Optional for the usual reason — the service worker can serve a manifest
        // cached before I8b shipped, and absent must mean "off", which is what every form defaults to.
        bot_challenge?: 'off' | 'proof_of_work';
        // M248 (`D232`) — what the thank-you page offers next: another response, "Change my answers" until the form
        // closes, or one response from this device. Optional for the usual reason: a manifest cached before M248 has
        // none, and absent means `another`, what every form did before.
        after_submit?: 'another' | 'amend' | 'once';
        // M165 (`R-7173c02c`, `D106`) — whether to offer "Upload a filled paper copy", with the limits the picker
        // checks before sending. A HINT: `POST f/{shareToken}/scans` decides every upload. Optional for the usual
        // reason — a manifest cached before M165 has none, and absent means the upload is not offered.
        paper_upload?: PaperUploadLimits | null;
    };
    version: {
        id: string;
        version_number: number;
        checksum: string;
        schema: RawSchemaSnapshot; reference_files?: GuestReferenceFile[]; // M132 — optional: an older cached schema has none
    };
}

/** M165 — a paper copy's limits, the staff scan upload's: pages, the types a page may be, and the sizes. */
export interface PaperUploadLimits {
    max_pages: number;
    accepted_types: string[];
    max_bytes_per_file: number;
    max_bytes_per_scan: number;
}

/**
 * M165 — what the server answers a paper copy with: a reference to quote and (M166, `D116`) a short-lived paper token, the
 * sender's only way to wait for the reading and check what was read. Never the read answers themselves.
 */
export interface PaperCopyReceipt {
    reference: string;
    paperToken: string;
}

/** M166 — what the reader made of one question, as `OcrAnswerCarry` describes it; the page words it for the guest. */
export interface PaperFieldMeta {
    /** `read`, `blank`, `unreadable`, `not_found`, `skipped`, or `not_on_paper`. */
    state: string;
    /** `auto`, `review` or `manual`; null when nothing was read. */
    tier: string | null;
    confidence: number | null;
    text: string | null;
    page: number | null;
    /** Whether the read value was filled into the question. */
    carried: boolean;
    reason: string | null;
    /** Whether the paper printed boxes to tick for it. */
    ticks: boolean;
    /** Whether a tick was read from the ink in its box rather than as text. */
    inked: boolean;
    /** M167, `D117` — whether the value is the nearest one the question can hold, because what was read did not fit as written. */
    repaired: boolean;
}

/** M166 — one scanned page, served to its sender while they check it. */
export interface PaperPage {
    number: number;
    url: string;
    mime: string;
    /** False while the file waits for its virus check. */
    servable: boolean;
}

/** M166 — where a sent paper copy stands (`GET /api/v1/public/paper/{shareToken}/{paperToken}`). */
export type PaperStatus =
    | { status: 'reading' }
    | { status: 'failed' }
    | { status: 'submitted' }
    | {
          status: 'read';
          version_id: string;
          answers: AnswerMap;
          fields: Record<string, PaperFieldMeta>;
          pages: PaperPage[];
      };

/** M166 — what a session checking a read paper copy needs: the token its Submit carries, the notes, and the pages. */
export interface PaperReview {
    token: string;
    fields: Record<string, PaperFieldMeta>;
    pages: PaperPage[];
}

/** The mint JSON re-fetched by the SPA (`Accept: application/json` on `GET /f/{slug}`). */
export interface MintResponse {
    shareToken: string;
    expiresAt: string;
    form: { id: string; title: string };
}

// ── 2. RENDER ────────────────────────────────────────────────────────────────────────────────

export interface RenderOption {
    value: string;
    label: string;
    labelTranslations: Record<string, string> | null;
    /**
     * M249 (`dropdown-placeholder`, `D233`): what a CLOSED dropdown shows while this choice is chosen, and its names per
     * language (XLSForm import only). Present only when the choice has one, so every other option keeps its shape.
     */
    shortLabel?: string;
    shortLabelTranslations?: Record<string, string> | null;
}

/** One cascading-select level's label (Increment G4a); translations resolved by the render layer. */
export interface RenderCascadeLevel {
    key: string;
    label: string;
    labelTranslations: Record<string, string> | null;
}

/** One cascading-select option, tagged with its owning level + parent value (Increment G4a). */
export interface RenderCascadeOption {
    value: string;
    label: string;
    labelTranslations: Record<string, string> | null;
    level: string;
    parent: string | null;
}

export interface RenderCascade {
    levels: RenderCascadeLevel[];
    options: RenderCascadeOption[];
    /** M186 (`R-70c7673a`): `config.skip_single_choice_levels` — a level with one choice is filled in for the person. */
    skipSingle?: boolean;
}

/**
 * Composite grid render config (Increment G4b): the rows + columns (and, for `matrix`, the shared per-cell
 * choice pool `cells`); translations resolved by the render layer. `cells` is empty for `likert_matrix`
 * (its per-row choice IS the column scale). Reuses {@link RenderOption} for each value/label entry.
 */
export interface RenderMatrix {
    rows: RenderOption[];
    columns: RenderMatrixColumn[];
    cells: RenderOption[];
    /** M183 (`R-1c1d7266`): `stacked` draws cards at every width; `table` (the default) a table wherever one fits. */
    layout: 'table' | 'stacked';
    /**
     * M246 (`grid-question-table`): a row's details — note content drawn under its label — keyed by row value. Optional
     * because a manifest cached before M246 has none.
     */
    rowDetails?: Record<string, unknown[]>;
}

/**
 * A grid column (M183, `R-5033e87e`). A `matrix` column carries its answer rule resolved: its `type` (a single
 * choice when the author set none), its `options` (its own, else the shared `cells`; empty for a column that takes
 * no choices) and `required`. A `likert_matrix` column is a scale point and carries none of the three.
 */
export interface RenderMatrixColumn extends RenderOption {
    type?: string;
    options?: RenderOption[];
    required?: boolean;
}

/**
 * Geo capture config (Increment G5b2): author options for the geopoint/geotrace/geoshape control. Labels-free
 * (no translation resolution). Mirrors the `GeoFieldConfig` the shared `FieldInput.vue` control reads.
 */
export interface RenderGeo {
    captureAltitude: boolean;
    accuracyThreshold: number | null;
    defaultCenter: { lat: number; lon: number } | null;
    defaultZoom: number | null;
}

/**
 * Media capture config (Increment G6): author options for the file/image/audio/video control. Mirrors the
 * `MediaFieldConfig` the shared `FieldInput.vue` control reads (camelCase). `acceptedTypes`/`maxFileSizeBytes`/
 * `captureSource` drive upload-time behaviour (client reject + `accept`/`capture` attrs); `maxCount`/`minCount`
 * also feed the engine's count check via `SchemaField.media`.
 */
export interface RenderMedia {
    acceptedTypes: string[];
    maxFileSizeBytes: number | null;
    maxCount: number | null;
    minCount: number | null;
    captureSource: string | null;
}

/** M186 (`R-ed7f3127`): one filter on a question's choices — `level` a cascade level's index, or null for its own list. */
export interface RenderChoiceFilter {
    level: number | null;
    mode: 'present' | 'absent';
    /** The other form's answers, or null when they could not be read — every choice is then shown (`D163`). */
    values: string[] | null;
}

export interface RenderField {
    key: string;
    sectionKey: string | null;
    fieldType: string;
    supported: boolean;
    isRequired: RequiredMode;
    /** True when a validation rule (`required_if`/`required_with`) can make this field conditionally required. */
    hasConditionalRequirement: boolean;
    label: string;
    labelTranslations: Record<string, string> | null;
    hint: string | null;
    hintTranslations: Record<string, string> | null;
    placeholder: string | null;
    options: RenderOption[];
    /** Cascading-select hierarchy (Increment G4a); null for every other field type. */
    cascade: RenderCascade | null;
    /** Composite grid config (Increment G4b: matrix / likert_matrix); null for every other field type. */
    matrix: RenderMatrix | null;
    /** Geo capture config (Increment G5b2: geopoint / geotrace / geoshape); null for every other field type. */
    geo: RenderGeo | null;
    /** Media capture config (Increment G6: file / image / audio / video); null for every other field type. */
    media: RenderMedia | null;
    /** The author's layout for a list question's choices (M130), carried raw; `FieldInput` reads it. */
    appearance: string | null;
    /** A note's content blocks (M130), carried raw from `config.content`; null for every other type. */
    content: unknown[] | null;
    /** M180 (`R-f77aa45d`): a calculation's display settings — its Type, decimal places and unit; null otherwise. */
    calculation: Record<string, unknown> | null;
    /** M184 (`R-596d6afd`): a Short text's suggestions, offered as the person types; null for every other type. */
    suggestions: string[] | null;
    /**
     * M186 (`R-ed7f3127`): what narrows the choices shown by what another form recorded, or null. Optional, so a render
     * field built by hand in a test needs none. Display only: no engine reads it.
     */
    choiceFilter?: RenderChoiceFilter[] | null;
    /**
     * M243 (`R-1da063f4`): the answer limits — words on a text question, choices and "only answer" values on a multi-select —
     * or null. Optional, so a render field built by hand in a test needs none. The engine reads its own projection.
     */
    limits?: { words: { min: number | null; max: number | null } | null; choices: { min: number | null; max: number | null } | null; exclusive: string[] } | null;
    /** M177 (`R-f44e9d00`): Show to respondents — `hidden` (Never) or `shown` (Always); null keeps the type's own rule. */
    visibility: 'hidden' | 'shown' | null;
    sequence: number;
    sectionSequence: number | null;
}

export interface RenderSection {
    key: string;
    label: string;
    labelTranslations: Record<string, string> | null;
    description: string | null;
    descriptionTranslations: Record<string, string> | null;
    sequence: number;
    isRepeatable: boolean;
    /** Repeat-group instance bounds (Increment G2). Null = unbounded on that side. */
    minInstances: number | null;
    maxInstances: number | null;
    /** M185: the section is drawn as a table when it holds only questions a table can hold (`repeat-table.ts`). */
    repeatLayout: 'table' | 'cards';
    /** M247 (`D231`): `wide` widens the respondent's page while this section is on screen (`page-width.ts`). */
    pageWidth: 'wide' | 'normal';
    /** M249 (`D233`): the chapter this section starts (null starts none) and its names per language (`chapters.ts`). */
    chapter: string | null;
    chapterTranslations: Record<string, string> | null;
    /** M249: the page's short name on the progress bar, in place of its title; untranslated (`resolveShort()`). */
    progressLabel: string | null;
    relevantExpression: string | null;
}

export interface RenderModel {
    form: SchemaResponse['form'];
    sections: RenderSection[];
    fields: RenderField[];
}

// ── 3. RUNTIME ───────────────────────────────────────────────────────────────────────────────

/** Read once from the `#app` mount node's dataset (see `public-runtime.blade.php`). */
export interface Bootstrap {
    shareToken: string;
    expiresAt: string;
    formId: string;
    formTitle: string;
    slug: string;
    defaultLocale: string;
    // Increment H10 — present (non-empty) only when the SPA was opened via the `/f/resume/{token}` web shell.
    // Drives the resume-and-restore flow (App.vue `load()`); empty on a normal `/f/{slug}` entry.
    resumeToken: string;
    // M248 (`D232`) — present (non-empty) only when the SPA was opened from a respondent's `/f/amend/{token}` link, to
    // change the response they sent. Read from the address, like the resume token.
    amendToken: string;
    // Increment H23b — the fingerprint of the tenant brand ramp THIS document was rendered with (`none`
    // when the tenant renders unbranded). Nothing in the UI reads it; it exists so the SPA can notice that
    // OTHER guest shells cached on this device are showing a superseded brand. See lib/brand-cache.ts.
    brandVersion: string;
}

/** How the SPA should react to a normalized API error. */
export type ErrorKind =
    | 'field' // 422 — map onto fields
    | 'remint' // token expired — silently re-mint + retry, same schema
    | 'refresh' // version superseded — re-mint + re-fetch schema
    | 'rate_limited' // 429 — back off
    | 'schedule' // 403 form_not_open/form_closed/max_responses_reached — show the schedule state (H12b)
    // I8b — 403 challenge_required/challenge_failed. ⚠️ ITS OWN KIND ON PURPOSE: without it these fall to
    // `terminal`, and replay.ts maps terminal to markNeedsAttention — PARKING THE ROW FOR A HUMAN, which
    // is exactly wrong for a spam check that just needs re-solving. api-client re-solves and retries once.
    | 'challenge'
    // Increment M14 — the four causes below all arrive as `409`, and until M14 the classifier read the status
    // and never the code, so every one of them became `refresh` ("the form was republished"). They are their
    // own kinds for the I8b reason one line up: `replay.ts` and both `RuntimeSession` folds branch on KIND,
    // so a shared kind is a shared REMEDY — and these four remedies are mutually exclusive. The server names
    // the right one in `error.code`; this union is where the client finally hears it.
    //
    // ⚠️ `refresh` KEEPS ITS EXACT PRE-M14 MEANING AND ITS EXACT PRE-M14 CONSUMERS. It is still `form_updated`
    // / `submission_version_superseded` only, and still the DEFAULT for an unrecognised or bodyless 409 —
    // failing toward the recovery that re-mints and re-fetches, which is safe for any cause.
    | 'draft_stale' // 409 draft_conflict (P3a save / M12 promote) — RE-READ THE DRAFT AND KEEP THE UUID
    | 'conflict' // 409 submission_conflict — a content conflict; park it for the G8c review flow
    | 'uuid_claimed' // 409 submission_uuid_claimed (M11 cause, own code since M14) — mint a fresh uuid
    | 'finalized' // 409 draft_already_finalized (H9a) — already submitted; stop saving, do not re-read
    // M248 (`D232`) — a respondent's change to a sent response was refused: 403 amend_not_allowed, 409
    // response_under_review or response_changed. Its own kind so no 409 here can fall to `refresh`, whose re-mint
    // would move the page to the form's CURRENT version in the middle of changing an answer to an older one.
    | 'amend'
    | 'terminal' // 401 invalid / 403 disabled / 404 — unrecoverable
    | 'unknown';

export interface NormalizedError {
    httpStatus: number;
    code: string;
    message: string;
    /** Field key → messages, already stripped of any `answers.` request-validation prefix. */
    fieldErrors: Record<string, string[]>;
    kind: ErrorKind;
    retryAfterSeconds: number | null;
}

/** The client-only autosave payload (localStorage; device-scoped, UX §5.1). */
export interface DraftBlob {
    checksum: string;
    locale: string;
    currentStepKey: string;
    answers: AnswerMap;
    savedAt: string;
}

export interface SubmitResult {
    id: string;
    /**
     * The server-issued short handle, already grouped (`7K4M-2QXB`) — Increment J2e.
     *
     * The confirmation screen prints THIS rather than a code derived on the device, because a derived one is
     * stored nowhere and so is unfindable by the tenant the respondent would quote it to.
     */
    reference: string;
    status: string;
    created: boolean;
    /**
     * M130 (`R-db169c29`, `D76`) — where to send the respondent after the thank-you screen, or null to stay.
     * Only a submit the server ACCEPTED has one: a response queued offline never gets this answer, so it can
     * never move. Optional so a test double that predates it still type-checks; absent reads as null.
     */
    redirect?: SubmitRedirect | null;
    /**
     * M248 (`D232`) — the link a respondent keeps to change this response, when the form offers "Change my answers"
     * and the response was finalized as `submitted`. Optional so a test double that predates it still type-checks.
     */
    amend?: AmendLink | null;
}

/** M248 — a respondent's way back to the response they sent: the token the device remembers, its page, and the close. */
export interface AmendLink {
    token: string;
    url: string;
    /** When the form stops taking changes (ISO), or null when it has no closing date. */
    until: string | null;
}

/** M248 — `GET /api/v1/public/submissions/amend/{token}`: the sent response, to change it. */
export interface AmendRead {
    id: string;
    reference: string;
    formVersionId: string;
    answers: AnswerMap;
    /** The lost-update baseline the change carries back. */
    contentChecksum: string | null;
    /** The clock the form's date rules are checked against — the day it was sent, as the server checks it. */
    submittedAt: string | null;
    locale: string | null;
    until: string | null;
    amendedAt: string | null;
    shareToken: string;
}

/** M248 — `PUT /api/v1/public/submissions/amend/{token}`'s answer. */
export interface AmendResult {
    id: string;
    reference: string;
    contentChecksum: string | null;
    amendedAt: string | null;
}

/** A destination after the thank-you screen (M130, `D76`): where, and a name the screen can say it by. */
export interface SubmitRedirect {
    url: string;
    label: string;
    /** M138 (`R-df7f4b62`, `D91`): seconds the screen waits before moving — 5, 10, 20 or 30; anything else reads as 20. */
    delaySeconds: number;
}

// ── H10 save-and-resume ────────────────────────────────────────────────────────────────────────

/** Body of `POST /api/v1/public/f/{token}/draft` — an upsert of the durable server draft (UX §5.2). */
export interface SaveDraftPayload {
    answers: AnswerMap;
    clientSubmissionUuid: string;
    locale: string;
    /**
     * The SPA's current step key, resolved on resume by `goToStep()` (Increment H21b, Doc #27 §5.3 — an
     * unresolvable key walks to the nearest surviving predecessor, then to the first incomplete step).
     *
     * SENT IN BOTH PRESENTATION MODES. An earlier version of this comment claimed it was "omitted for
     * single-page forms"; that was never true — `RuntimeSession` sends it unconditionally, `currentStepKey` is
     * seeded from `visibleSteps[0]` regardless of mode, and the wire guard suppresses only an empty string. It
     * is harmless there, but planning against the old wording plans against a column that does not behave as
     * documented.
     */
    draftCurrentStep?: string | null;
    /**
     * The lost-update baseline (Increment P3a): the `answers_content_checksum` this device last saw, from the
     * resume response or its own previous save. Omitting it is NOT the unguarded path — the server checks
     * unconditionally on this channel, so a save with no base is refused against any draft that has one.
     */
    baseContentChecksum?: string | null;
    /** When set, "Save and finish later" also emails the resume link to this address. */
    guestContactEmail?: string | null;
    deviceId?: string | null;
    appVersion?: string | null;
    /** True for the explicit "Save and finish later" action (email the link); false for ambient draft saves. */
    finishLater?: boolean;
}

/** Response of a draft save — the durable resume handle. */
export interface SaveDraftResult {
    id: string;
    completenessPercent: number | null;
    resumeToken: string;
    resumeUrl: string;
    expiresAt: string;
    /**
     * The `answers_content_checksum` the server just wrote (Increment P3a) — this device's baseline for its
     * NEXT save. Chaining it forward is what distinguishes a same-device autosave (silent) from a second
     * device saving over answers it never saw (409 `draft_conflict`). Null only for a draft whose stored
     * checksum predates the column.
     */
    contentChecksum: string | null;
}

/** Response of `GET /api/v1/public/drafts/{resumeToken}` — the saved state to restore (server tier). */
export interface ResumeDraftResult {
    id: string;
    completenessPercent: number | null;
    clientSubmissionUuid: string | null;
    formVersionId: string;
    answers: AnswerMap;
    /** Server-side "last saved" (ISO 8601) — the tiebreaker for the Dexie↔server newest-wins reconciliation. */
    lastSavedAt: string | null;
    draftCurrentStep: string | null;
    /** The locale the draft was last saved in; null falls back to the form default. */
    locale: string | null;
    /** A fresh short-lived SHARE token for the pinned version — the resumed session drives the ordinary endpoints. */
    shareToken: string;
    shareTokenExpiresAt: string;
    /**
     * The resuming device's opening lost-update baseline (Increment P3a) — read from the SAME row version as
     * `answers`, so it describes exactly the state being restored. This is the value that makes a resumed
     * session a first-class writer rather than one that clobbers whatever arrived while it was away.
     */
    contentChecksum: string | null;
}

/**
 * One reference file a form version shows its respondents (M132, `R-bf49e4c1`): listed under the form's description
 * and fetched through `lib/reference-files.ts`. Only files past their virus check are sent. Declared on
 * `SchemaResponse.version` on the same line as `schema`, because a line inserted there would move lines of this file
 * that documents cite by number.
 */
export interface GuestReferenceFile {
    id: string;
    label: string;
    mime_type: string;
    size_bytes: number;
}
