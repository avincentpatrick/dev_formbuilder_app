<?php

declare(strict_types=1);

namespace App\Services\Submissions;

use App\Enums\FieldType;
use App\Enums\PrefillSource;
use App\Enums\RequiredMode;
use App\Enums\SubmissionStatus;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSection;
use App\Models\FormVersion;
use App\Models\Submission;
use App\Services\Forms\ChoiceListMaterializer;
use App\Services\Forms\LinkedChoiceService;
use App\Services\Forms\StepGraphInspector;
use App\Services\Templates\TemplateRenderer;
use App\Services\Templates\TemplateSources;
use App\Services\Validation\SemanticValidator;
use App\Support\Forms\FieldVisibility;
use App\Support\Forms\FormClock;
use App\Support\Forms\FormScheduleView;
use App\Support\Forms\MatrixColumns;
use App\Support\Forms\StepDescriptor;
use App\Support\Forms\StepProjection;
use Illuminate\Support\Collection;

/**
 * Read model for the manual-encoding page (Increment F4b) — turns a form's published version into the flat,
 * render-ready schema the Encode.vue page walks. Fields are grouped into their sections (ungrouped fields
 * lead as a section-less block), in document order.
 *
 * * "Render-supported, mark-the-rest" (confirmed scope decision): the ~14 Phase-1 scalar field types render a real
 * input; everything else (advanced geo/media/matrix/likert/cascading, duration, signature) is emitted with `supported
 * = false` so the page shows a read-only "not available for manual entry (Phase 2)" notice rather than silently
 * dropping it. Display-only `note` fields render as static prose. `page_break` and `calculated` are
 * structural/derived and are omitted from the encode surface entirely (they are never a manually-entered answer).
 *
 * Hidden fields (Increment H7) are NOT omitted, and this channel is deliberately asymmetric with the guest
 * SPA on that point. A respondent must never see a hidden field — that is what the type means. A keyer is
 * the opposite case: they are staff transcribing a paper form, so a `url`-sourced hidden field has no URL to
 * come from and they are the only possible source (stamping a batch id on a linelist sheet). Each row
 * therefore carries `prefill`: `'url'` rows are `supported` and render a real text input, `'fixed'` rows are
 * server-set and render read-only.
 *
 * Repeat groups (Increment G2): a repeatable section is now emitted with its `min_instances`/`max_instances`
 * bounds; its member fields render exactly like any other (a scalar type is supported), and the page renders
 * an add/remove-instance loop over them (the pipeline persists the nested per-instance answer document, G1).
 *
 * THE STEP MODEL (Increment H21c, Doc #27 §7). Until this increment the payload had "no step key, no
 * `single_page_mode` read, and zero occurrences of `relevant_expression`" — the encode channel applied
 * relevance server-side at submit and nowhere else, so a keyer saw every branch and was told nothing when
 * half of what they typed was pruned. Three things are ADDED here, and `blocks` is deliberately unchanged:
 *
 *  - `version.schema` (the frozen `schema_snapshot`) + `version.checksum` + the `form.*` runtime flags, which
 *    together are exactly the {@see PublicFormPresenter} envelope the guest SPA's store consumes. `Encode.vue`
 *    mounts the SAME `createFormRuntime()` on it, so the two channels' step lists are equal BY CONSTRUCTION
 *    rather than by a hand-copied predicate list.
 *  - `version.now`, the session clock, stamped ONCE by the server (see {@see clock()}).
 *  - `steps`, this version's projection under the answer document being presented — EMPTY on the create page,
 *    the draft's own answers on a resume (Increment I9b) — via {@see StepProjection}. Doc #27 §9
 *    and the `StepProjection` docblock both name `EncodeFormPresenter` as the class that must consume it.
 *
 * `blocks` STAYS, and the duplication it carries is recorded rather than quietly tolerated: `geo()`,
 * `media()`, `cascade()`, `matrix()` and `options()` below are hand-mirrors of `schema-mapping.ts`'s
 * `buildGeo`/`buildMedia`/etc., and collapsing them onto the client's `buildRenderModel(snapshot)` is a real
 * simplification this increment deliberately declines (Doc #27 §10). §9's parity obligation is about the STEP
 * LIST, not the field render model, and the collapse would put every G4a/G4b/G5b2/G6/H7 encode test into the
 * blast radius of an increment that is already an L.
 */
final class EncodeFormPresenter
{
    /**
     * The scalar field types with a Phase-1 manual-encoding input. Any other answerable type is surfaced as
     * an explicit unsupported notice.
     *
     * @var list<FieldType>
     */
    private const SUPPORTED = [
        FieldType::ShortText, FieldType::LongText, FieldType::Email, FieldType::Phone, FieldType::Url,
        FieldType::Integer, FieldType::Decimal,
        FieldType::Date, FieldType::Time, FieldType::Datetime,
        FieldType::SingleSelect, FieldType::MultiSelect, FieldType::Dropdown, FieldType::YesNo,
        // Increment G4a: a single-choice rating scale + an N-level dependent select.
        FieldType::LikertScale, FieldType::CascadingSelect,
        // Increment G4b: the object-valued grids (matrix = per-cell single-select, likert_matrix = per-row scale).
        FieldType::Matrix, FieldType::LikertMatrix,
        // Increment G5b2: geospatial capture (coordinate/vertex control + progressive-enhancement Leaflet map).
        FieldType::Geopoint, FieldType::Geotrace, FieldType::Geoshape,
        // Increment G6: media capture (upload-on-selection + progressive-enhancement getUserMedia).
        FieldType::FileUpload, FieldType::ImageCapture, FieldType::AudioCapture, FieldType::VideoCapture,
        // M187 (`R-af2d278b`): a signature, drawn on a pad and uploaded as a PNG through the same staging endpoint.
        FieldType::Signature,
    ];

    /**
     * Structural / server-derived types that never carry a manually-entered answer — omitted from the page.
     * `hidden` LEFT this list in Increment H7 (see the class docblock); it is now presented, with its
     * keyability decided per-field by {@see PrefillSource}.
     */
    private const OMITTED = [FieldType::PageBreak, FieldType::Calculated];

    /**
     * Whether a type has an input on this page — and, by `FieldTypeMirrorDriftTest`'s pin, on the guest form too. Read by
     * the readiness table in Help (`FieldReadiness`, M187) rather than copied into it.
     */
    public static function supports(FieldType $type): bool
    {
        return in_array($type, self::SUPPORTED, true);
    }

    /** @var array<string, array<string, array{stamp: string, available: bool, truncated: bool, options: list<array{value: string, label: string}>}>> each version's linked lists, read once (M184) */
    private array $linkedLists = [];

    /** @var array<string, list<array{field_key: string, level: int|null, stamp: string, available: bool, truncated: bool, values: list<string>}>> each version's narrowing sets, read once (M186) */
    private array $filterSets = [];

    public function __construct(
        private readonly SchemaValueFormatter $formatter,
        private readonly TemplateRenderer $templates,
        // Increment H21c — the relevance masks the step projection consumes. The projection itself evaluates
        // nothing (it is pure and static); this is the only thing on this page that runs the engine.
        private readonly SemanticValidator $semantic,
        private readonly StructuralAnswerNormalizer $normalizer,
    ) {}

    /**
     * `$subject` hydrates the page from an EXISTING submission. It is an OPTIONAL THIRD PARAMETER WITH A
     * DEFAULT on purpose: every existing caller and every existing test compiles unchanged, which is what
     * kept the resume feature from being a rewrite of the create page. Pass null (or omit) for the blank
     * keying form.
     *
     * ── THREE MODES, ONE PARAMETER (I9b added the second, I9c the third) ────────────────────────────────
     *   - `$subject === null`            → CREATE: a blank keying form.
     *   - `$subject->status === Draft`   → RESUME (I9b): autosave on, `draft` block populated.
     *   - any other status               → EDIT (I9c): autosave OFF, `editing` block populated.
     *
     * ⚠️ THE MODE IS DERIVED FROM THE ROW'S STATUS, never passed alongside it as a flag. A `bool $editing`
     * second argument could disagree with `$subject`, and the failure would be silent in the worst direction:
     * a finalized submission presented in resume mode gets `draft_url`, so the page would autosave a
     * correction into the draft channel instead of the audited edit one — no exception, no audit row, and the
     * respondent's original answers overwritten by a path with no ledger entry. The parameter was named
     * `$draft` until I9c; it is `$subject` now because it is no longer always one.
     *
     * @return array<string, mixed>
     */
    public function present(Form $form, FormVersion $version, ?Submission $subject = null): array
    {
        $isDraft = $subject !== null && $subject->status === SubmissionStatus::Draft;
        $draft = $isDraft ? $subject : null;
        $editing = $isDraft ? null : $subject;
        $sections = $version->sections()->orderBy('sequence')->get();
        $allFields = $version->fields()->orderBy('sequence')->get();
        // M177 (`R-f44e9d00`): a keyer types what is on the paper. A question set to Never is on none (the printed form
        // leaves it off), so it is not here either — the Hidden type keeps its keyer row whatever it says (H7). A
        // calculation set to Always IS here, read-only, worked out as the keyer types.
        $fields = $allFields
            ->reject(fn (FormField $f): bool => (in_array($f->field_type, self::OMITTED, true)
                    && ! ($f->field_type === FieldType::Calculated && FieldVisibility::of($f->config) === FieldVisibility::SHOWN))
                || ($f->field_type !== FieldType::Hidden && FieldVisibility::of($f->config) === FieldVisibility::HIDDEN));

        // Increment H6a — piping (Doc #26 §3.4). ~~This page serves a BLANK keying form: there is no
        // submission and therefore no answer document, so every hole renders as the empty string.~~
        // AMENDED IN I9b, because the premise stopped being true rather than the rule changing: the page now
        // ALSO serves a saved draft, and when it does, the stored answers are what the piping renderer reads,
        // exactly as `SubmissionInboxPresenter` reads them for the detail view. On the blank form the
        // behaviour is unchanged and every hole still renders as the empty string. In both cases a hole is
        // never emitted as the raw `${key}` token, and §8 records the same narrowing for a printed OCR form
        // ("prose with a gap", not a substitution).
        //
        // Note that `OMITTED` still drops `calculated`, which IS a pipeable SOURCE per §3.1. That is fine:
        // a source need not have a row on this page for its consumer's label to be correct, and the source
        // map is built from EVERY field for exactly that reason — including the ones with no row.
        // (Increment H7 un-omitted `hidden`; `calculated` remains omitted.)
        $sources = TemplateSources::fromFields($allFields);
        $stored = data_get($subject, 'answers.answers');
        /** @var array<string, mixed> $answers */
        $answers = is_array($stored) ? $stored : [];

        /** @var Collection<string, Collection<int, FormField>> $bySection */
        $bySection = $fields->groupBy(fn (FormField $f): string => $f->form_section_id ?? '');

        $blocks = [];

        // Ungrouped (section-less) fields lead, matching how the builder renders top-level fields.
        $ungrouped = $bySection->get('');
        if ($ungrouped !== null && $ungrouped->isNotEmpty()) {
            $blocks[] = [
                'id' => null,
                'key' => null,
                'label' => null,
                'description' => null,
                'repeatable' => false,
                'min_instances' => null,
                'max_instances' => null,
                'repeat_layout' => null, 'page_width' => null,
                'fields' => $ungrouped->map(fn (FormField $f): array => $this->field($form, $f, $sources, $answers))->values()->all(),
            ];
        }

        foreach ($sections as $section) {
            $sectionFields = $bySection->get($section->id);
            if ($sectionFields === null || $sectionFields->isEmpty()) {
                continue;
            }

            $blocks[] = [
                'id' => $section->id,
                // The stable section KEY — a repeatable section's nested instance answers are keyed on it (G2),
                // matching the StructuralAnswerNormalizer / schema_snapshot contract.
                'key' => $section->key,
                'label' => $this->templates->render($section->label, $sources, $answers),
                'description' => $this->templates->renderOptional($section->description, $sources, $answers),
                'repeatable' => $section->is_repeatable,
                'min_instances' => $section->is_repeatable ? $section->min_instances : null,
                'max_instances' => $section->is_repeatable ? $section->max_instances : null,
                // M185 (`R-0a7275ce`): `table` when the author laid the section out as one; whether every question fits a
                // cell is the page's to decide (`repeat-table.ts`), as the guest form decides it.
                'repeat_layout' => $section->is_repeatable && $section->repeat_layout === 'table' ? 'table' : null, 'page_width' => $section->page_width === 'wide' ? 'wide' : null,
                'fields' => $sectionFields
                    ->map(fn (FormField $f): array => $this->field($form, $f, $sources, $answers))
                    ->values()->all(),
            ];
        }

        $now = $this->clock($form, $editing);

        return [
            'form' => [
                'id' => $form->id,
                'title' => $form->title,
                'description' => $form->description,
                // Increment H21c — the presentation mode this channel never read. `false` (the column
                // default) is the STEPPED flow; a one-section form still projects to exactly one step, so
                // the difference is invisible until a form actually has branches.
                'single_page_mode' => $form->single_page_mode,
                // Required by the runtime store's `SchemaResponse`. The encode channel is SINGLE-LOCALE — a
                // recorded narrowing, not an oversight: `blocks` above resolves no `*_translations` either
                // (a keyer transcribes the paper form in front of them, and the language switcher is a
                // respondent affordance). Emitting the default alone is what keeps that switcher absent.
                'default_locale' => $form->default_locale,
                'supported_locales' => [$form->default_locale],
                // Scheduled-form window + cap (Increment H12b) — the encode page pre-warns (banner + disabled
                // submit) when `acceptance` != 'open'. Enforcement stays authoritative in the pipeline
                // ({@see FormAcceptanceGuard}); this is advisory, the twin of PublicFormPresenter's block.
                'schedule' => $this->schedule($form),
            ],
            'version' => [
                'id' => $version->id,
                'version_number' => $version->version_number,
                // Increment H21c — the engine's input, verbatim. `checksum` travels with it for the same
                // reason it does on the guest channel: the snapshot is the frozen contract, and the pair
                // must be read together.
                'checksum' => $version->checksum,
                // M141 — without a CSV-backed cascade's list: the engine copy needs no options (the server checks the
                // answer). Since M186 (`R-7a2f4a13`) the render copy in `blocks` carries none either: the page fetches
                // them by version from `choice_lists_url`.
                'schema' => $version->schemaWithoutListOptions(),
                'now' => $now,
            ],
            'blocks' => $blocks,
            // Increment H21c — the step list at first paint, and the value the parity suite and the PDF
            // cross-check compare. I9b threads `$answers` through: under an empty document this is byte-
            // identical to before, but on a RESUME the projection must be computed under the draft's own
            // answers or the server's first paint shows the empty-document step list while the store
            // immediately recomputes a different one — a visible one-frame flip on every resume, and a
            // silent divergence from the parity contract.
            'steps' => $this->steps($version, $sections, $allFields, $now, $answers),
            // The draft being resumed, or null on the blank keying form. ONE nullable object rather than
            // five scalars, so the Vue prop block grows by exactly one entry and `draft === null` is the
            // single test for "am I in create mode".
            'draft' => $draft === null ? null : [
                'id' => $draft->id,
                'client_submission_uuid' => $draft->client_submission_uuid,
                'answers' => $answers,
                'current_step' => $draft->draft_current_step,
                'completeness_percent' => $draft->completeness_percent,
                'last_saved_at' => $draft->last_saved_at?->toIso8601String(),
                'expires_at' => $draft->draft_expires_at?->toIso8601String(),
                // Increment P3a — the SAME optimistic-concurrency token `editing` carries below, now on the
                // resume arm too. It was missing here for the whole of I9b/I9c, which is precisely why two
                // tabs on one draft overwrote each other while two editors on one submission could not.
                // Read off the already-loaded relation, exactly as `$answers` above is, so the two cannot
                // disagree about which row version they describe.
                'baseline' => data_get($draft, 'answers.answers_content_checksum'),
            ],
            // The submission being CORRECTED (I9c), or null in create/resume mode. Parallel in shape to
            // `draft` above and mutually exclusive with it by construction — the two can never both be
            // non-null, which is what lets the page treat "which mode am I in" as a single question.
            'editing' => $editing === null ? null : [
                'id' => $editing->id,
                'answers' => $answers,
                'status' => $editing->status->value,
                // The optimistic-concurrency token: the checksum of the document THIS page was rendered
                // from. It rides back on the PATCH so the server can tell a stale page from a fresh one —
                // see SubmissionAnswerEditService::edit()'s `$baseline`. Without it two editors, or one
                // editor pressing browser-Back and re-saving, silently overwrite each other.
                'baseline' => data_get($editing, 'answers.answers_content_checksum'),
                // Named on the page so the editor is told BEFORE they start typing that saving will send an
                // approved submission back for re-review. A consequence discovered at Save is a surprise.
                'demotes_on_save' => $editing->status === SubmissionStatus::Approved,
            ],
            'update_url' => $editing === null ? null : route('submissions.answers.update', $editing),
            // ⚠️ NULL IN EDIT MODE, and that is a safety property rather than tidiness. This is the autosave
            // endpoint; an edit must never reach it. If a future refactor left the autosave composable
            // mounted on the edit page, a null URL makes the mistake a loud client-side failure instead of a
            // silent write down the draft channel — which has no audit row, no policy check for `update`, and
            // would overwrite the respondent's answers with no ledger entry that it happened.
            'draft_url' => $editing === null ? route('forms.submissions.draft', $form) : null,
            // M186 (`R-7a2f4a13`): where the page fetches this version's list-backed cascades, or null when it has none.
            'choice_lists_url' => $allFields->contains(static fn (FormField $f): bool => $f->field_type === FieldType::CascadingSelect && ChoiceListMaterializer::isListBacked($f->config))
                ? route('forms.versions.choice-lists', [$form, $version])
                : null,
        ];
    }

    /**
     * The session clock, in Carbon's exact `toIso8601String()` shape — `2026-08-01T12:34:56+00:00`, never a
     * `Z`, never milliseconds (Doc #27 §3.4, amendment A1).
     *
     * STAMPED BY THE SERVER, and that is the one place this channel deliberately diverges from the guest
     * runtime, which stamps its own with `isoClock(new Date())` at `App.vue`. The encode page hands this
     * string straight to `RuntimeOptions.now`, so the `steps` computed below and the client's first
     * `visibleSteps` evaluate `today()`/`now()` against ONE clock. Let the client stamp its own and a keyer
     * working near midnight — or on a machine with a skewed clock — gets a step list that disagrees with the
     * one the server just rendered, on a page whose entire purpose is that the two agree.
     *
     * ── ⚠️ EDITING REPLAYS THE SUBMISSION'S OWN CLOCK (I9c), AND OMITTING THIS BREAKS THE AGREEMENT ──────
     * {@see SubmissionAnswerEditService::edit()} runs Stage 3 under `$submission->submitted_at`, for the
     * replay reason {@see SemanticValidator::validate()}'s `$now` parameter exists: a `constraint: . <=
     * today()` must be judged against the day the response was filled, not the day a typo was fixed. This
     * page therefore has to hand the client the SAME instant, or the two engines disagree by however long
     * ago the submission was made — the editor would see a field the server prunes, or type a date the
     * client accepts and the server rejects, on the one page whose entire purpose is that they agree. The
     * paragraph above is about a keyer near midnight; this is the same failure measured in months.
     *
     * Falls back to now() when `submitted_at` is null, which no EDITABLE status should ever have (all four
     * are finalized) — a defensive default rather than a reachable branch.
     */
    /**
     * A calculation's display settings — its Type, decimal places and unit — or null for any other type and for a
     * calculation with none (M180). The mirror of `calculationDisplayOf()` in `schema-mapping.ts`.
     *
     * @return array<string, mixed>|null
     */
    private function calculationDisplay(FormField $field): ?array
    {
        if ($field->field_type !== FieldType::Calculated) {
            return null;
        }

        $display = array_filter(
            array_intersect_key($field->config ?? [], array_flip(['calculated_type', 'decimal_places', 'duration_unit'])),
            static fn (mixed $value): bool => $value !== null,
        );

        return $display === [] ? null : $display;
    }

    private function clock(Form $form, ?Submission $editing = null): string
    {
        // M180 (`D153`): in the form's zone, as the server's own clock is — so `today()` is the form's calendar day.
        return FormClock::at($editing?->submitted_at?->toIso8601String(), $form->timezone);
    }

    /**
     * This version's step projection under `$answers` — the recipe
     * {@see StepGraphInspector::emptyAtOpen()} already uses, reused rather than
     * re-derived.
     *
     * `$answers` defaults to `[]`, which is the create page and the pre-I9b behaviour byte for byte, so
     * `EncodeStepPayloadTest`/`EncodeStepParityTest` are untouched. On a RESUME it carries the draft's own
     * document, and that is not cosmetic: the store recomputes `visibleSteps` from the restored answers the
     * instant it mounts, so a server first paint computed under an empty document would flip the step rail
     * in the first frame and would put the two engines' step lists out of agreement on the one page whose
     * entire purpose is that they agree.
     *
     * `$allFields` rather than the OMITTED-filtered `$fields`, and the reason is a CONTRACT rather than an
     * observable difference — recorded that way because a mutation proved it. The projection's emptiness
     * predicate is `PdfFieldRole::Omitted`, the RESPONDENT's "renders nothing" set, which is deliberately not
     * `self::OMITTED` (H7 makes the two channels asymmetric on `hidden`). Passing the pre-filtered list is a
     * NO-OP today and reddens nothing: `self::OMITTED` = {`page_break`, `calculated`} is a strict SUBSET of
     * `PdfFieldRole::Omitted` = {`hidden`, `calculated`, `page_break`}, so the projection simply re-drops what
     * the filter already dropped.
     *
     * That subset relation is an accident of the current lists, it is enforced nowhere, and the two answer
     * DIFFERENT questions — `self::OMITTED` is "never a manually-entered answer", `PdfFieldRole::Omitted` is
     * "the respondent sees nothing". Add a type to `self::OMITTED` that the respondent does see (a future
     * `signature`, say, keyed from paper by nobody) and the pre-filtered list would start hiding a step the
     * respondent was shown, silently. `EncodeStepParityTest` pins the subset relation directly so that day is
     * a red test rather than a divergence, and passing the complete list keeps the respondent's rule the only
     * one this projection ever applies.
     *
     * The `errors` from the validate call are ignored on purpose. An empty encode form is full of
     * required-field errors and not one of them is being reported here — only the three masks are wanted.
     *
     * @param  Collection<int, FormSection>  $sections
     * @param  Collection<int, FormField>  $fields
     * @param  array<string, mixed>  $answers
     * @return list<array{key: string, section_key: ?string, field_keys: list<string>, is_repeat: bool}>
     */
    private function steps(FormVersion $version, Collection $sections, Collection $fields, string $now, array $answers = []): array
    {
        $normalized = $this->normalizer->normalize($fields, $sections, $answers);
        $result = $this->semantic->validate($version, $normalized, null, $now);

        return array_map(
            static fn (StepDescriptor $step): array => [
                'key' => $step->key,
                'section_key' => $step->sectionKey,
                'field_keys' => $step->fieldKeys,
                'is_repeat' => $step->isRepeat,
            ],
            StepProjection::of(
                $sections,
                $fields,
                $result->sectionRelevance,
                $result->fieldRelevance,
                $result->repeatFieldRelevance,
            ),
        );
    }

    /**
     * The scheduled-form runtime block (Increment H12b) — the same wire shape the guest presenter emits, via
     * the shared {@see FormScheduleView}. The live COUNT is read only when a cap exists.
     *
     * @return array{opens_at: ?string, closes_at: ?string, timezone: string, max_responses: ?int, acceptance: string, remaining: ?int}
     */
    private function schedule(Form $form): array
    {
        $cap = $form->max_responses;
        $consumedCount = $cap === null ? null : $this->capacityCount($form);

        return FormScheduleView::present($form, $consumedCount);
    }

    /**
     * The live count of submissions that consumed one of this form's paid slots, RLS-scoped to the tenant.
     * Textually identical to `PublicFormPresenter::capacityCount()` on purpose — the two are display twins of
     * `FormAcceptanceGuard::assertCapacity()` and must not drift. See {@see Submission::scopeConsumesCapacity()}.
     */
    private function capacityCount(Form $form): int
    {
        return Submission::query()
            ->where('form_id', $form->id)
            ->consumesCapacity()
            ->count();
    }

    /**
     * @param  array<string, array{type: FieldType, config: array<string, mixed>}>  $sources
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function field(Form $form, FormField $field, array $sources, array $answers): array
    {
        $type = $field->field_type;
        $prefill = PrefillSource::for($type, $field->config);

        return [
            'key' => $field->key,
            'field_type' => $type->value,
            'label' => $this->templates->render($field->label, $sources, $answers),
            'hint' => $this->templates->renderOptional($field->hint, $sources, $answers),
            'placeholder' => $this->templates->renderOptional($field->placeholder, $sources, $answers),
            'required' => $field->is_required === RequiredMode::Required,
            'options' => $this->options($field),
            // Cascading hierarchy (Increment G4a); null for every other type so the shared FieldInput ignores it.
            'cascade' => $this->cascade($field),
            // Composite grid config (Increment G4b: matrix / likert_matrix); null for every other type.
            'matrix' => $this->matrix($field),
            // Geo capture config (Increment G5b2: geopoint / geotrace / geoshape); null for every other type.
            'geo' => $this->geo($field),
            // Media capture config (Increment G6: file/image/audio/video); null for every other type.
            'media' => $this->media($field),
            // Where a media control POSTs a staged upload (Increment G6) — the authenticated form-scoped
            // endpoint. Only media fields carry it; the shared FieldInput ignores it for other types.
            'upload' => $type->isMedia() ? ['url' => route('forms.attachments.store', $form)] : null,
            // Where a hidden field's value comes from (Increment H7); null for every other type, which is
            // what makes this additive for every existing row. `'fixed'` renders read-only (the server
            // writes the authored literal regardless of what this page sends), `'url'` renders a real input.
            'prefill' => $type === FieldType::Hidden ? $prefill->value : null,
            // The already-server-set value shown beside a `'fixed'` row, so the keyer can see what will be
            // recorded rather than an unexplained blank. Never editable, never submitted.
            'prefill_value' => $prefill === PrefillSource::Fixed ? $field->default_value : null,
            // M130 — the author's choice layout, carried raw for the shared FieldInput to read; the guest
            // adapters carry the same member (EncodeFieldAdapterParityTest).
            'appearance' => $field->appearance,
            // M130 (`R-c9f50df2`) — a note's content blocks, raw as the version holds them; FieldInput draws them in
            // place of the note's label (`D69`). Null for every other type, as the guest adapters send it.
            'content' => $type === FieldType::Note && is_array($field->config['content'] ?? null) ? $field->config['content'] : null,
            // M180 (`R-f77aa45d`) — a calculation's display settings, so its value shows by its Type, as on the guest form.
            'calculation' => $this->calculationDisplay($field),
            // M184 (`R-596d6afd`) — a Short text's suggestions, offered as the keyer types; null for every other type.
            'suggestions' => $this->suggestions($field),
            // M186 (`R-ed7f3127`) — what narrows this question's choices, or a cascade's levels', by what another form
            // recorded; null when nothing does. Display only, as on the guest form: the server checks no answer against it.
            'choice_filter' => $this->choiceFilter($field),
            // M243 (`R-1da063f4`) — the word limits, the choice limits and the "only answer" values, for the shared FieldInput's
            // word count and its choice locks; null when the question has none, as the guest adapters send it.
            'limits' => $field->answerLimits(),
            // `note` is display-only (handled by the page), never an input; a repeatable section's fields are
            // supported and render inside the add/remove-instance loop (Increment G2). A hidden field is
            // keyable ONLY when it is externally sourced — a `fixed` or source-less one has no answer this
            // channel could legitimately contribute (Increment H7).
            'supported' => $type === FieldType::Hidden
                ? $prefill === PrefillSource::Url
                : self::supports($type),
        ];
    }

    /**
     * The cascading-select hierarchy (Increment G4a) — levels + parented options, normalised to the flat shape
     * the shared FieldInput cascading control consumes. Null for every non-cascading type. The encode channel is
     * single-locale, so labels are emitted as authored (no translation resolution — same as {@see options()}).
     *
     * M186 (`R-70c7673a`): `skip_single` — a level with one choice under the one picked above is filled in for the person.
     *
     * @return array{levels: list<array{key: string, label: string}>, options: list<array{value: string, label: string, level: string, parent: string|null}>, skip_single: bool}|null
     */
    private function cascade(FormField $field): ?array
    {
        if ($field->field_type !== FieldType::CascadingSelect) {
            return null;
        }

        $levels = [];
        foreach ((array) data_get($field->config, 'levels', []) as $level) {
            if (! is_array($level) || ! isset($level['key'])) {
                continue;
            }
            $key = (string) $level['key'];
            $levels[] = ['key' => $key, 'label' => (string) ($level['label'] ?? $key)];
        }

        // M186 (`R-7a2f4a13`): a list-backed cascade's choices are fetched beside the page, by version (`choice_lists_url`),
        // not carried in it — a barangay list is 42,000 rows, several MB, on every load of this page.
        $listed = ChoiceListMaterializer::isListBacked($field->config);
        $options = [];
        foreach ($listed ? [] : (array) data_get($field->config, 'options', []) as $option) {
            if (! is_array($option) || ! isset($option['value'], $option['level'])) {
                continue;
            }
            $value = (string) $option['value'];
            $options[] = [
                'value' => $value,
                'label' => (string) ($option['label'] ?? $value),
                'level' => (string) $option['level'],
                'parent' => array_key_exists('parent', $option) && $option['parent'] !== null ? (string) $option['parent'] : null,
            ];
        }

        return ['levels' => $levels, 'options' => $options, 'skip_single' => data_get($field->config, 'skip_single_choice_levels') === true];
    }

    /**
     * The composite grid config (Increment G4b) — `rows`/`columns` for both grid types plus `cells` (the
     * shared per-cell choice pool) for `matrix`. Normalised to `{value,label}` pairs the shared FieldInput
     * grid controls consume; null for every non-grid type. Single-locale (labels as authored), like
     * {@see cascade()}/{@see options()}.
     *
     * M183 (`R-5033e87e`, `R-1c1d7266`): a `matrix` column also carries its `type`, its `options` — its own, else the
     * shared `cells` for a choice column, so the grid never resolves the fallback itself — and `required`; and both
     * grids carry `layout` (`table`, or `stacked` for cards at every width). Mirrors `schema-mapping.ts buildMatrix`.
     *
     * @return array{rows: list<array{value: string, label: string}>, columns: list<array<string, mixed>>, cells: list<array{value: string, label: string}>, layout: string, rowDetails?: array<string, array<array-key, mixed>>}|null
     */
    private function matrix(FormField $field): ?array
    {
        $type = $field->field_type;
        if ($type !== FieldType::Matrix && $type !== FieldType::LikertMatrix) {
            return null;
        }

        $matrix = [
            'rows' => $this->optionPairs($field, 'rows'),
            'columns' => $type === FieldType::Matrix ? $this->matrixColumns($field) : $this->optionPairs($field, 'columns'),
            'cells' => $type === FieldType::Matrix ? $this->optionPairs($field, 'cells') : [],
            'layout' => data_get($field->config, 'layout') === 'stacked' ? 'stacked' : 'table',
        ];

        // M246 (`grid-question-table`): a row's details, only for a row that has any — the guest runtime's `rowDetails`.
        $rowDetails = [];
        foreach ((array) data_get($field->config, 'rows', []) as $row) {
            if (is_array($row) && (string) ($row['value'] ?? '') !== '' && is_array($row['details'] ?? null) && $row['details'] !== []) {
                $rowDetails[(string) $row['value']] = $row['details'];
            }
        }

        return $rowDetails === [] ? $matrix : [...$matrix, 'rowDetails' => $rowDetails];
    }

    /**
     * A matrix's columns with their answer rules resolved (M183, {@see MatrixColumns}).
     *
     * @return list<array{value: string, label: string, type: string, options: list<array{value: string, label: string, shortLabel?: string}>, required: bool}>
     */
    private function matrixColumns(FormField $field): array
    {
        /** @var array<string, mixed> $config */
        $config = (array) $field->config;
        $columns = [];
        foreach (MatrixColumns::columns($config) as $column) {
            if (! isset($column['value']) || $column['value'] === '') {
                continue;
            }
            $value = (string) $column['value'];
            $columns[] = [
                'value' => $value,
                'label' => (string) ($column['label'] ?? $value),
                'type' => MatrixColumns::type($column)->value,
                'options' => $this->pairs(MatrixColumns::choices($column, $config)),
                'required' => ($column['required'] ?? false) === true,
            ];
        }

        return $columns;
    }

    /**
     * The geo capture config (Increment G5b2) — author options for the geopoint/geotrace/geoshape control,
     * normalised from the stored snake_case config into the camelCase shape the shared FieldInput geo control
     * consumes (mirrors schema-mapping.ts buildGeo). Null for every non-geo type. Labels-free (no translation).
     *
     * @return array{captureAltitude: bool, accuracyThreshold: float|null, defaultCenter: array{lat: float, lon: float}|null, defaultZoom: int|null}|null
     */
    private function geo(FormField $field): ?array
    {
        if (! $field->field_type->isGeo()) {
            return null;
        }

        $center = data_get($field->config, 'default_center');
        $defaultCenter = null;
        if (is_array($center)
            && isset($center['lat'], $center['lon'])
            && is_numeric($center['lat'])
            && is_numeric($center['lon'])
        ) {
            $defaultCenter = ['lat' => (float) $center['lat'], 'lon' => (float) $center['lon']];
        }

        $threshold = data_get($field->config, 'accuracy_threshold');
        $zoom = data_get($field->config, 'default_zoom');

        return [
            'captureAltitude' => data_get($field->config, 'capture_altitude') === true,
            'accuracyThreshold' => is_numeric($threshold) ? (float) $threshold : null,
            'defaultCenter' => $defaultCenter,
            'defaultZoom' => is_numeric($zoom) ? (int) $zoom : null,
        ];
    }

    /**
     * The media capture config (Increment G6) — author options for the file/image/audio/video control,
     * normalised from the stored snake_case config into the camelCase shape the shared FieldInput media
     * control consumes (mirrors schema-mapping.ts buildMedia). Null for every non-media type.
     *
     * @return array{acceptedTypes: list<string>, maxFileSizeBytes: int|null, maxCount: int|null, minCount: int|null, captureSource: string|null}|null
     */
    private function media(FormField $field): ?array
    {
        if (! $field->field_type->isMedia()) {
            return null;
        }

        $accepted = data_get($field->config, 'accepted_types');
        $maxSize = data_get($field->config, 'max_file_size_bytes');
        $maxCount = data_get($field->config, 'max_count');
        $minCount = data_get($field->config, 'min_count');
        $source = data_get($field->config, 'capture_source');

        return [
            'acceptedTypes' => is_array($accepted) ? array_values(array_filter($accepted, 'is_string')) : [],
            'maxFileSizeBytes' => is_numeric($maxSize) ? (int) $maxSize : null,
            'maxCount' => is_numeric($maxCount) ? (int) $maxCount : null,
            'minCount' => is_numeric($minCount) ? (int) $minCount : null,
            'captureSource' => is_string($source) ? $source : null,
        ];
    }

    /**
     * A `config.<key>` option list ({value,label}[]) normalised to `{value,label}` pairs, skipping entries
     * with no value and defaulting a blank label to the value.
     *
     * @return list<array{value: string, label: string, shortLabel?: string}>
     */
    private function optionPairs(FormField $field, string $configKey): array
    {
        return $this->pairs((array) data_get($field->config, $configKey, []));
    }

    /**
     * @param  array<mixed>  $options
     * @return list<array{value: string, label: string, shortLabel?: string}>
     */
    private function pairs(array $options): array
    {
        $pairs = [];
        foreach ($options as $option) {
            if (! is_array($option) || ! isset($option['value']) || $option['value'] === '') {
                continue;
            }
            $value = (string) $option['value'];
            $pairs[] = ['value' => $value, 'label' => (string) ($option['label'] ?? $value), ...self::shortLabelOf($option)];
        }

        return $pairs;
    }

    /**
     * M249 (`dropdown-placeholder`, `D233`): a choice's short label — what a closed dropdown shows while it is chosen —
     * as `shortLabel`, the member the shared `FieldInput` reads; nothing when it has none, so every other choice keeps its
     * shape. This page shows the form's base language, so the short label's translations are not read.
     *
     * @param  array<mixed>  $option
     * @return array{shortLabel?: string}
     */
    private static function shortLabelOf(array $option): array
    {
        $short = is_string($option['short_label'] ?? null) ? trim($option['short_label']) : '';

        return $short === '' ? [] : ['shortLabel' => $short];
    }

    /**
     * The author-defined option list for choice fields, normalised to `{value,label}` pairs (shared with the
     * F7 read side via {@see SchemaValueFormatter}). Empty for non-choice types.
     *
     * @return list<array{value: string, label: string, shortLabel?: string}>
     */
    private function options(FormField $field): array
    {
        if (! $field->field_type->hasOptions()) {
            return [];
        }

        if (LinkedChoiceService::declaresLink($field->config) && in_array($field->field_type, LinkedChoiceService::LINKABLE_TYPES, true)) {
            return $this->linkedOptions($field);
        }

        // M249: each choice keeps its short label, matched by value.
        $short = [];
        foreach ((array) data_get($field->config, 'options', []) as $option) {
            if (is_array($option) && isset($option['value'])) {
                $short[(string) $option['value']] = self::shortLabelOf($option);
            }
        }

        return array_map(
            static fn (array $pair): array => [...$pair, ...($short[$pair['value']] ?? [])],
            $this->formatter->options($field->config ?? []),
        );
    }

    /**
     * M133 (`R-5da4a30f`): a question that takes its choices from another form shows that form's answers as they read
     * now — a keyer is online, and transcribes what the paper says. Read through the same service the guest page's list
     * comes from, so the two channels show one list; the server accepts any text for it on both.
     *
     * Resolved from the container rather than injected, because this file is cited by line and a constructor argument
     * would move every cited line below it.
     *
     * @return list<array{value: string, label: string}>
     */
    private function linkedOptions(FormField $field): array
    {
        return $this->linkedLists($field)[$field->key]['options'] ?? [];
    }

    /**
     * M184 (`R-596d6afd`): a Short text's suggestions — a list file's labels, written into the version at publish, or
     * another form's answers as they read now (the same list a linked choice question is served). Null for every other
     * type, as the guest adapters send it. The answer stays free text: the server never checks it against these.
     *
     * @return list<string>|null
     */
    private function suggestions(FormField $field): ?array
    {
        if ($field->field_type !== FieldType::ShortText) {
            return null;
        }

        $config = (array) $field->config;
        if (LinkedChoiceService::declaresSuggestionLink($config)) {
            return array_column($this->linkedLists($field)[$field->key]['options'] ?? [], 'label');
        }

        $written = $config['suggestions'] ?? null;

        return is_array($written) ? array_values(array_filter($written, is_string(...))) : null;
    }

    /**
     * M186 (`R-ed7f3127`): each filter a question declares, with the values its set holds now — `values` null when the
     * set could not be read or is over its cap, so the shared FieldInput shows every choice and says why (`D163`). The
     * guest adapters build the same member from the sets served beside the schema (`EncodeFieldAdapterParityTest`).
     *
     * @return list<array{level: int|null, mode: string, values: list<string>|null}>|null
     */
    private function choiceFilter(FormField $field): ?array
    {
        $declared = LinkedChoiceService::declaredFilters($field->field_type, (array) $field->config);
        if ($declared === []) {
            return null;
        }

        $versionId = (string) $field->form_version_id;
        if (! array_key_exists($versionId, $this->filterSets)) {
            $version = FormVersion::query()->whereKey($field->form_version_id)->first();
            $form = $version === null ? null : Form::query()->whereKey($version->form_id)->first();
            $this->filterSets[$versionId] = $version === null || $form === null ? [] : app(LinkedChoiceService::class)->setsFor($form, $version);
        }

        $filters = [];
        foreach ($declared as $one) {
            $filter = LinkedChoiceService::filterOf($one['filter']);
            if ($filter === null) {
                continue;
            }
            $set = null;
            foreach ($this->filterSets[$versionId] as $candidate) {
                if ($candidate['field_key'] === $field->key && $candidate['level'] === $one['level']) {
                    $set = $candidate;
                    break;
                }
            }
            $filters[] = [
                'level' => $one['level'],
                'mode' => $filter['mode'],
                'values' => $set !== null && $set['available'] && ! $set['truncated'] ? $set['values'] : null,
            ];
        }

        return $filters === [] ? null : $filters;
    }

    /**
     * Every linked list of the field's version, read once per version for the whole page — a form with ten linked
     * questions used to read every list ten times (M184).
     *
     * @return array<string, array{stamp: string, available: bool, truncated: bool, options: list<array{value: string, label: string}>}>
     */
    private function linkedLists(FormField $field): array
    {
        $versionId = (string) $field->form_version_id;
        if (array_key_exists($versionId, $this->linkedLists)) {
            return $this->linkedLists[$versionId];
        }

        $version = FormVersion::query()->whereKey($field->form_version_id)->first();
        $form = $version === null ? null : Form::query()->whereKey($version->form_id)->first();

        return $this->linkedLists[$versionId] = $version === null || $form === null
            ? []
            : app(LinkedChoiceService::class)->listsFor($form, $version);
    }
}
