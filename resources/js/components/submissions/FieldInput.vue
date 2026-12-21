<script setup lang="ts">
/**
 * One manual-encoding input (Increment F4b). Maps a published field descriptor onto the matching shared
 * design-system control and binds its value + per-field 422 error. "Render-supported, mark-the-rest": the
 * ~14 Phase-1 scalar types render a real control; `note` renders its content blocks (`NoteContent`, M130) or, with
 * none, its label as static prose; anything else (advanced
 * types, or a field inside a repeatable section) shows a read-only "not available for manual entry" notice
 * rather than being silently dropped.
 *
 * Single controls (text/number/select/date) use MdsFormField (label ↔ input association). Group controls
 * (a multi-select checkbox group, the yes/no segmented control) can't be driven by one label-for, so they
 * render a real <fieldset>/<legend> with their own aria-live error region — same visual anatomy, correct
 * grouping semantics.
 */
import {
    MdsButton,
    MdsCheckbox,
    MdsFormField,
    MdsNumberInput,
    MdsRadio,
    MdsSegmentedControl,
    MdsSelect,
    MdsTextarea,
    MdsTextInput,
} from '@meridian/design-system';
import { computed, defineAsyncComponent, nextTick, ref, useId } from 'vue';
import { displayValue } from '../../../public-runtime/engine/display-value';
import LikertLine from './LikertLine.vue';
import MatrixGrid from './MatrixGrid.vue';
import NoteContent from './NoteContent.vue';
import { choiceLayoutFor } from './choice-layout';
import { choiceLocked, choiceNote, nextChoices, wordCount, wordCounterText, type AnswerLimitsView } from './answer-limits';
import { renderableBlocks } from './note-content';

// Geospatial capture (Increment G5b2) is lazy-loaded so its Leaflet dependency + CSS only ship in the chunk a
// geo-bearing form actually mounts — geo-free forms pay zero bundle cost.
const GeoInput = defineAsyncComponent(() => import('./GeoInput.vue'));

// Media capture (Increment G6) is lazy-loaded so its upload/preview logic only ships in a media-bearing form.
const MediaInput = defineAsyncComponent(() => import('./MediaInput.vue'));

// M187 (`R-af2d278b`): the signature pad, lazy for the same reason — only a form with a Signature question loads it.
const SignaturePad = defineAsyncComponent(() => import('./SignaturePad.vue'));

export interface CascadeLevel {
    key: string;
    label: string;
}

export interface CascadeOption {
    value: string;
    label: string;
    level: string;
    parent: string | null;
}

export interface MatrixOption {
    value: string;
    label: string;
    /** M249 (`D233`): what a closed dropdown cell shows while this choice is chosen; absent shows `label`. */
    shortLabel?: string | null;
}

// M183 (`R-5033e87e`): a matrix column carries its type, its choices (its own, else the cells) and its required flag;
// a Likert matrix's column is a scale point and carries none. `layout` (`R-1c1d7266`): `stacked` = cards everywhere.
export interface MatrixColumn extends MatrixOption {
    type?: string;
    options?: MatrixOption[];
    required?: boolean;
}

export interface MatrixConfig {
    rows: MatrixOption[];
    columns: MatrixColumn[];
    cells: MatrixOption[];
    layout?: 'table' | 'stacked';
    /** M246: a row's details — note content shown under its label — keyed by row value; absent rows have none. */
    rowDetails?: Record<string, unknown[]>;
}

/** M246: which of a grid's rows, columns and cells its own rules ask, as the engine reports it (`GridRelevance`). */
export interface GridRelevanceView {
    rows: Record<string, boolean>;
    columns: Record<string, boolean>;
    cells: Record<string, Record<string, boolean>>;
}

// A GeoJSON geometry envelope (Increment G5b2): coordinates in [lon, lat(, alt)] order (the frozen G5b1
// contract). `coordinates` nesting varies by geometry: Point number[], LineString number[][], Polygon
// number[][][]. Concrete (not `unknown`) so Inertia's useForm accepts it as form data.
export interface GeoEnvelope {
    type: string;
    coordinates: number[] | number[][] | number[][][];
    accuracy?: number;
}

// Author config for a geo field (Increment G5b2); labels-free, so it needs no translation resolution. The
// backend emits it (EncodeFormPresenter::geo / schema-mapping buildGeo); the GeoInput control reads it.
export interface GeoFieldConfig {
    captureAltitude: boolean;
    accuracyThreshold: number | null;
    defaultCenter: { lat: number; lon: number } | null;
    defaultZoom: number | null;
}

// One uploaded-file reference an answer to a media field carries (Increment G6). `id` is authoritative (an
// `attachments` row); the rest is display metadata the control shows without a server round-trip. Matches the
// TS engine `MediaAnswer` element + the PHP AttachmentRef the upload endpoint returns.
export interface MediaAttachmentRef {
    id: string;
    mime?: string;
    size?: number;
    name?: string;
    width?: number;
    height?: number;
    duration?: number;
}

// Author config for a media field (Increment G6); the backend emits it (EncodeFormPresenter::media /
// schema-mapping buildMedia). `acceptedTypes`/`maxFileSizeBytes`/`captureSource` drive the file input;
// `maxCount`/`minCount` bound the list (also enforced server-side by processMedia).
export interface MediaFieldConfig {
    acceptedTypes: string[];
    maxFileSizeBytes: number | null;
    maxCount: number | null;
    minCount: number | null;
    captureSource: string | null;
}

// Where a media control POSTs a staged upload (Increment G6): the channel's own endpoint (form-scoped for
// manual encode, share-token-scoped for the guest SPA). Null for non-media fields.
export interface MediaUploadConfig {
    url: string;
    // Increment G8b — offline fallback (guest SPA only): when the live upload can't run (offline / network
    // failure), stash the picked file locally and return a placeholder ref that replays on reconnect. Absent
    // for the always-online manual-encode channel, which keeps the pure upload-on-selection behaviour.
    stashOffline?: (file: File, fieldKey: string) => Promise<MediaAttachmentRef>;
}

export interface EncodeField {
    key: string;
    field_type: string;
    label: string;
    hint: string | null;
    placeholder: string | null;
    required: boolean;
    // M249 (`D233`): `shortLabel` is what a closed dropdown shows while that choice is chosen (resolved for the locale).
    options: { value: string; label: string; shortLabel?: string | null }[];
    // Cascading-select hierarchy (Increment G4a); labels already resolved to the active locale by the caller.
    // M186 (`R-70c7673a`): `skip_single` — a level with one choice under the one picked above is filled in for the person.
    cascade?: { levels: CascadeLevel[]; options: CascadeOption[]; skip_single?: boolean } | null;
    // Composite grid config (Increment G4b: matrix / likert_matrix); labels already resolved by the caller.
    matrix?: MatrixConfig | null;
    // Geo capture config (Increment G5b2: geopoint / geotrace / geoshape); null for every other type.
    geo?: GeoFieldConfig | null;
    // Media capture config + upload endpoint (Increment G6: file / image / audio / video); null otherwise.
    media?: MediaFieldConfig | null;
    upload?: MediaUploadConfig | null;
    // Where a hidden field's value comes from (Increment H7); null for every other field type, and absent
    // entirely on the public runtime, which never passes a hidden field at all. `'url'` is externally
    // sourced and keyable on this channel (the keyer is the only possible source of it on paper); `'fixed'`
    // is written by the server from the authored literal and shown read-only.
    prefill?: 'fixed' | 'url' | 'none' | null;
    // The server-set value displayed beside a `'fixed'` row, so a blank is never unexplained.
    prefill_value?: string | null;
    // The author's layout for a list question's choices (M130), read by `choiceLayoutFor()`; any other stored
    // appearance — an XLSForm import's — is carried and ignored.
    appearance?: string | null;
    // A note's content blocks (M130, `R-c9f50df2`), carried RAW from `config.content` and read by
    // `renderableBlocks()`; null for every other type. With blocks, the note's label is the author's alone (`D69`).
    content?: unknown[] | null;
    // M180 (`R-f77aa45d`) — a calculation's display settings (`calculated_type`, `decimal_places`, `duration_unit`), read by
    // `displayValue()` so its value shows by its Type; null for every other type, and for an untyped calculation.
    calculation?: Record<string, unknown> | null;
    // M184 (`R-596d6afd`) — a Short text's suggestions (a list file's labels, or another form's answers), offered as the
    // person types; null for every other type. Free text stays accepted, and the server never checks it against them.
    suggestions?: string[] | null;
    // M186 (`R-ed7f3127`) — what narrows the choices by what another form recorded: one entry per filter, `level` the
    // cascade level it narrows (null for a question's own list), `values` the other form's answers — null when they could
    // not be read (`D163`: every choice is shown, and the question says so). Display only: no engine reads it.
    choice_filter?: ChoiceFilter[] | null;
    // M243 (`R-1da063f4`) — the answer limits: word limits on a text question (a live count under the box), choice limits and
    // "only answer" values on a multi-select (a box that cannot take one more; an only answer clears and locks the rest).
    // Null when the question has none. The engines hold the answer to the same limits on submit.
    limits?: AnswerLimitsView | null;
    supported: boolean;
}

export interface ChoiceFilter {
    level: number | null;
    mode: 'present' | 'absent';
    values: string[] | null;
}

// The value shapes an answer slot can hold across the encode controls (list for multi-select, an object for
// the G4b grids, number for numeric fields, "" otherwise). Kept concrete (not `unknown`) so Inertia's useForm
// accepts the form data. `Record<string,string>` = a likert_matrix `{row:score}`; the nested record = a
// matrix `{row:{col:cell}}`, whose cell (M183) is a string, a number or a list, by its column's type.
export type AnswerValue =
    | string
    | number
    | boolean
    | string[]
    | Record<string, string>
    | Record<string, Record<string, string | number | string[]>>
    // A geospatial answer envelope (Increment G5b2).
    | GeoEnvelope
    // A media answer: a list of attachment references (Increment G6).
    | MediaAttachmentRef[]
    | null;

// The visual requirement marker (UX §4.4). When omitted it derives from `field.required`, preserving the
// original manual-encode behaviour (F4b) exactly; the public runtime (F6b) passes it explicitly so an
// `optional` field shows a muted "(optional)" suffix and a `conditional` field shows the required marker
// only once its condition has triggered ('none' until then).
export type RequiredMarker = 'required' | 'optional' | 'none';

const props = defineProps<{
    field: EncodeField;
    modelValue: AnswerValue;
    error?: string;
    requiredMarker?: RequiredMarker;
    /**
     * Render MEDIA answers as a read-only summary (Increment I9c). Set only by the post-submission edit
     * surface, where files are deliberately out of scope: replacing an upload means re-pointing attachment
     * ownership, deciding what happens to the displaced rows, rewriting `attachment_refs` and gating on scan
     * status — a vertical of its own — `docs/feature-backlog.md`, row 'Post-submission MEDIA editing'.
     *
     * ⚠️ IT AFFECTS MEDIA ONLY, and it is a DISPLAY affordance, not a security control. The server refuses
     * client-supplied media on that route regardless
     * ({@link SubmissionAnswerEditService::mergeMedia}) — a disabled control is a suggestion, and the PATCH
     * body is a plain JSON document. If this prop is ever widened to disable other controls, the same rule
     * applies: the server has to say no too, or it is not a no.
     */
    readOnly?: boolean;
    /** M246: which of a grid's rows, columns and cells its own rules ask (the engine's), and each cell's own error. */
    gridRelevance?: GridRelevanceView | null;
    cellErrors?: Record<string, string>;
    /**
     * M248 (`D232`) — who is reading a read-only media question, for the one sentence that tells them what to do: staff
     * correcting a response are pointed at an administrator; a respondent changing their own sent response is told a
     * file cannot be changed after sending. Absent means staff, every caller before M248.
     */
    readOnlyAudience?: 'staff' | 'respondent';
}>();
const emit = defineEmits<{ 'update:modelValue': [value: AnswerValue]; cellTouched: [path: string] }>();

const marker = computed<RequiredMarker>(() => props.requiredMarker ?? (props.field.required ? 'required' : 'none'));
const showRequiredMarker = computed<boolean>(() => marker.value === 'required');
const showOptionalMarker = computed<boolean>(() => marker.value === 'optional');
// MdsFormField renders its own "(required)" affordance but has no "(optional)" one, so for single controls we
// fold the optional suffix into the label text (kept accessible — it is part of the <label>).
const singleLabel = computed<string>(() =>
    showOptionalMarker.value ? `${props.field.label} (optional)` : props.field.label,
);

const yesNoOptions = [
    { value: 'yes', label: 'Yes' },
    { value: 'no', label: 'No' },
];

/**
 * The five media field types, matching PHP's `FieldType::isMedia()`. The read-only summary below displays what a
 * submission already holds, whichever control captured it (a signature has its own pad since M187).
 */
const MEDIA_TYPES = ['file_upload', 'image_capture', 'audio_capture', 'video_capture', 'signature'];

/** The attachment list behind a read-only media row; empty for any other value shape. */
const readOnlyFiles = computed<MediaAttachmentRef[]>(() =>
    Array.isArray(props.modelValue) ? (props.modelValue as MediaAttachmentRef[]).filter((ref) => typeof ref === 'object' && ref !== null) : [],
);

/**
 * M177 (`R-f44e9d00`): a calculation's value as text — a dash until the answers it reads are given. M180 (`R-f77aa45d`): by
 * its Type when it has one — a Number to its decimal places, a Duration with its unit — through the same `displayValue()`
 * the PDF, the inbox and piping use.
 */
const computedText = computed<string>(() => {
    const value = props.modelValue;
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (typeof value === 'object') return '—';

    return props.field.calculation ? displayValue('calculated', value, props.field.calculation) : String(value);
});

const control = computed<
    | 'text'
    | 'textarea'
    | 'number'
    | 'select'
    | 'radios'
    | 'checkboxes'
    | 'yesno'
    | 'scale'
    | 'cascading'
    | 'matrix'
    | 'likert-matrix'
    | 'geo'
    | 'media'
    | 'signature'
    | 'media-readonly'
    | 'note'
    | 'prefilled'
    | 'computed'
    | 'unsupported'
>(() => {
    const t = props.field.field_type;
    if (t === 'note') return 'note';
    // Increment I9c — the edit surface shows what was captured and offers no way to change it. Ordered
    // BEFORE the `supported` check, so a read-only file question can never fall through to the notice that
    // says it is "not available for manual entry yet".
    if (props.readOnly === true && MEDIA_TYPES.includes(t)) return 'media-readonly';
    // Increment H7 — a hidden field. Externally sourced ⇒ a real text input (this channel has no URL, so a
    // keyer is the only possible source). Otherwise a read-only row: the server writes the authored literal
    // over anything this page could send, so an editable control would be a lie. Ordered BEFORE the
    // `supported` check because a non-`url` hidden field is deliberately `supported: false` and must not
    // fall through to the "not available for manual entry (Phase 2)" notice, which would be wrong copy.
    if (t === 'hidden') return props.field.prefill === 'url' ? 'text' : 'prefilled';
    // M177 (`R-f44e9d00`): a calculation reaches a page only when its author set it to Always — its value, worked out from
    // the other answers, read-only. Before the `supported` check: nobody types a calculation on any channel.
    if (t === 'calculated') return 'computed';
    if (!props.field.supported) return 'unsupported';
    if (['short_text', 'email', 'phone', 'url', 'date', 'time', 'datetime'].includes(t)) return 'text';
    if (t === 'long_text') return 'textarea';
    if (t === 'integer' || t === 'decimal') return 'number';
    // M130 (`D77`): a single choice is round buttons, as in ODK and on the printed form; Dropdown stays the dropdown.
    if (t === 'single_select') return 'radios';
    if (t === 'dropdown') return 'select';
    if (t === 'multi_select') return 'checkboxes';
    if (t === 'yes_no') return 'yesno';
    if (t === 'likert_scale') return 'scale';
    if (t === 'cascading_select') return 'cascading';
    if (t === 'likert_matrix') return 'likert-matrix';
    if (t === 'matrix') return 'matrix';
    if (t === 'geopoint' || t === 'geotrace' || t === 'geoshape') return 'geo';
    if (t === 'file_upload' || t === 'image_capture' || t === 'audio_capture' || t === 'video_capture') return 'media';
    if (t === 'signature') return 'signature';
    return 'unsupported';
});

const textType = computed<'text' | 'email' | 'tel' | 'url' | 'date' | 'time' | 'datetime-local'>(() => {
    switch (props.field.field_type) {
        case 'email':
            return 'email';
        case 'phone':
            return 'tel';
        case 'url':
            return 'url';
        case 'date':
            return 'date';
        case 'time':
            return 'time';
        case 'datetime':
            return 'datetime-local';
        default:
            return 'text';
    }
});

// The bare-string binding for text/select/yesno controls (modelValue is typed `unknown` for the union). The yes/no binding also shows a stored boolean (M124): resume, edit and offline review all seed one.
const stringValue = computed<string>(() => (typeof props.modelValue === 'string' ? props.modelValue : ''));
const numberValue = computed<number | null>(() => (typeof props.modelValue === 'number' ? props.modelValue : null));
const listValue = computed<string[]>(() => (Array.isArray(props.modelValue) ? (props.modelValue as string[]) : []));

// M184 (`R-596d6afd`) — a Short text's suggestions, in a `<datalist>` the browser offers as the person types: at most this
// many, the ones containing what is typed (any case), so a list of thousands never puts thousands of options in the page.
// Free text stays accepted — a datalist suggests and never restricts.
const SUGGESTIONS_SHOWN = 100;
const hasSuggestions = computed(() => props.field.field_type === 'short_text' && (props.field.suggestions?.length ?? 0) > 0);
const shownSuggestions = computed<string[]>(() => {
    const all = hasSuggestions.value ? (props.field.suggestions ?? []) : [];
    const typed = stringValue.value.trim().toLowerCase();

    return (typed === '' ? all : all.filter((suggestion) => suggestion.toLowerCase().includes(typed))).slice(0, SUGGESTIONS_SHOWN);
});

// ── Choices narrowed by what another form recorded (M186, `R-ed7f3127`, `D162`, `D163`) ─────────────────────────
// Only what is SHOWN narrows: the engine and the server read the full list, so an answer outside the set — a resumed
// draft's, an offline device's — still saves, and is kept on screen here. A choice matches a set by its value or its
// label (a list fed by another form saves the label it showed).
const NOTE_UNAVAILABLE = 'These choices could not be narrowed just now, so every choice is shown.';
const NOTE_NONE_LEFT = 'No choices are left to show.';

interface NarrowingSet {
    level: number | null;
    mode: 'present' | 'absent';
    values: Set<string> | null;
}
const narrowing = computed<NarrowingSet[]>(() =>
    (props.field.choice_filter ?? []).map((filter) => ({
        level: filter.level,
        mode: filter.mode,
        values: filter.values === null ? null : new Set(filter.values),
    })),
);
/** Does this choice pass the filter? A filter that could not be read passes everything (`D163`). */
function passesNarrowing(filter: NarrowingSet | undefined, option: { value: string; label: string }): boolean {
    if (filter === undefined || filter.values === null) return true;
    const has = filter.values.has(option.value) || filter.values.has(option.label);
    return filter.mode === 'present' ? has : !has;
}

const flatNarrowing = computed<NarrowingSet | undefined>(() => narrowing.value.find((filter) => filter.level === null));
/** A choice question's options as shown: the narrowed ones, and whatever the answer already holds. */
const shownOptions = computed<{ value: string; label: string; shortLabel?: string | null }[]>(() => {
    const filter = flatNarrowing.value;
    if (filter === undefined || filter.values === null) return props.field.options;
    const held = new Set([stringValue.value, ...listValue.value]);
    return props.field.options.filter((option) => passesNarrowing(filter, option) || held.has(option.value));
});

const narrowingNote = computed<string | null>(() => {
    if (narrowing.value.some((filter) => filter.values === null)) return NOTE_UNAVAILABLE;
    if (flatNarrowing.value !== undefined && props.field.options.length > 0 && shownOptions.value.length === 0) return NOTE_NONE_LEFT;
    const firstLevel = cascadeViable.value[0];
    if (firstLevel !== null && firstLevel !== undefined && firstLevel.size === 0 && (props.field.cascade?.options.length ?? 0) > 0) return NOTE_NONE_LEFT;
    return null;
});
/** The hint as shown: the author's, then what narrowing has to say. */
const shownHint = computed<string | null>(() => [props.field.hint, narrowingNote.value, choiceLimitNote.value].filter((part): part is string => !!part).join(' ') || null);

function toggleOption(value: string, checked: boolean): void {
    const current = listValue.value;
    emit('update:modelValue', nextChoices(current, value, checked, exclusiveValues.value));
}

// ── The group controls' wiring (M130) ───────────────────────────────────────────────────────────────
// ⛔ ONE NAME PER RENDERED COPY, NEVER THE FIELD KEY. Every instance of a repeat carries the same member key,
// so a radio group named after it joined every instance into one group: choosing in the second cleared the
// first on screen while its stored answer stayed (`R-de624bb1`, the likert scale's old `scale-<key>` name).
const groupName = useId();
// The fieldset's description, which `MdsFormField` supplies for a single control and nothing supplied here:
// a summary jump lands on the first (or checked) radio, and without these ids its error was never read out.
const hintId = useId();
const errorId = useId();
const groupDescribedby = computed<string | undefined>(() => {
    const ids = [shownHint.value ? hintId : null, props.error ? errorId : null].filter((id): id is string => id !== null);
    return ids.length > 0 ? ids.join(' ') : undefined;
});

// A note's drawable content blocks (`R-c9f50df2`); empty for any other type, and for a note with none.
const noteBlocks = computed(() => (props.field.field_type === 'note' ? renderableBlocks(props.field.content) : []));

// The author's layout for a list question's choices (`R-048a3286`); one per line unless they chose otherwise.
const layoutClass = computed<Record<string, boolean>>(() => {
    const layout = choiceLayoutFor(props.field.field_type, props.field.appearance);
    return { 'encode-choices--pack': layout === 'pack', 'encode-choices--columns': layout === 'columns' };
});

// A chosen radio cannot be un-chosen, so an optional single choice offers to clear it. `''` is what an untouched
// question holds and what the engine reads as empty — and it also clears a value that is no longer an option.
const groupEl = ref<HTMLFieldSetElement | null>(null);
const canClear = computed<boolean>(() => stringValue.value !== '' && marker.value !== 'required');

async function clearChoice(): Promise<void> {
    emit('update:modelValue', '');
    // The button disappears with the value, so focus moves to the first radio rather than to the page.
    await nextTick();
    groupEl.value?.querySelector<HTMLInputElement>('input[type="radio"]')?.focus();
}

// ── Cascading select (Increment G4a) ────────────────────────────────────────────────────────────
// The value is an ordered string[] — one chosen value per level. Each level's select is filtered by the
// parent level's current choice; choosing a value drops every deeper level (its parent changed).
const cascadeLevels = computed<CascadeLevel[]>(() => props.field.cascade?.levels ?? []);
const cascadeValue = computed<string[]>(() => (Array.isArray(props.modelValue) ? (props.modelValue as string[]) : []));

// M141 (`R-f69aab42`) — indexed ONCE by level and parent. A CSV choice list can hold 42,000 options, and each level's
// select used to filter the whole list on every render. A root option is keyed by an empty parent.
const cascadeIndex = computed<Map<string, { value: string; label: string }[]>>(() => {
    const index = new Map<string, { value: string; label: string }[]>();
    for (const option of (props.field.cascade?.options ?? []) as CascadeOption[]) {
        const key = `${option.level}\u0000${option.parent ?? ''}`;
        const group = index.get(key) ?? [];
        if (group.length === 0) index.set(key, group);
        group.push({ value: option.value, label: option.label });
    }
    return index;
});

// M186 (`D162`): a level a filter narrows shows the choices that pass it, and every level ABOVE shows only the choices
// with at least one shown choice below — so nobody picks a city and finds no barangay. Worked out once, from the bottom
// level up; `null` at a level means nothing narrows it. Each level by its own values: one code may sit at two levels.
const cascadeViable = computed<(Set<string> | null)[]>(() => {
    const levels = cascadeLevels.value;
    const filters = levels.map((_, index) => narrowing.value.find((filter) => filter.level === index && filter.values !== null));
    const viable: (Set<string> | null)[] = levels.map(() => null);
    if (!filters.some((filter) => filter !== undefined)) return viable;

    const options = (props.field.cascade?.options ?? []) as CascadeOption[];
    let parentsBelow: Set<string> | null = null; // the values one level up that have a shown choice under them
    for (let index = levels.length - 1; index >= 0; index--) {
        const filter = filters[index];
        if (filter === undefined && parentsBelow === null) continue;
        const shown = new Set<string>();
        const parents = new Set<string>();
        for (const option of options) {
            if (option.level !== levels[index].key) continue;
            if (!passesNarrowing(filter, option) || (parentsBelow !== null && !parentsBelow.has(option.value))) continue;
            shown.add(option.value);
            parents.add(option.parent ?? '');
        }
        viable[index] = shown;
        parentsBelow = parents;
    }
    return viable;
});

/** The choices at a level under one parent (`''` for the first level) — narrowed, keeping what the answer holds there. */
function cascadeChoicesUnder(index: number, parent: string): { value: string; label: string }[] {
    const level = cascadeLevels.value[index];
    if (!level || (index > 0 && parent === '')) return [];
    const all = cascadeIndex.value.get(`${level.key}\u0000${parent}`) ?? [];
    const viable = cascadeViable.value[index];
    if (viable === null || viable === undefined) return all;
    const held = cascadeValue.value[index];
    return all.filter((choice) => viable.has(choice.value) || choice.value === held);
}

// M186 (`R-70c7673a`): with `skip_single_choice_levels`, a level whose choices under the one picked above are exactly one
// is IMPLIED — a city outside any province is its own one choice at the city level. The chain below is the stored answer
// extended by those levels, and every select reads it. ⛔ NO WATCHER WRITES THEM: an emit on render would start the
// encode page's autosave (an empty draft row) and race a guest draft's restore. They are written only by
// `setCascadeLevel()`, inside the person's own pick — and the LAST level is never implied, so a narrowed cascade always
// leaves the person something to choose and a required question can be answered.
const cascadeSkipsSingle = computed<boolean>(() => props.field.cascade?.skip_single === true);

/** Extend `chain` with the implied levels that follow it, stopping before the last level. */
function withImpliedLevels(chain: string[]): string[] {
    const next = [...chain];
    if (!cascadeSkipsSingle.value) return next;
    for (let i = next.length; i < cascadeLevels.value.length - 1; i++) {
        const choices = cascadeChoicesUnder(i, i === 0 ? '' : next[i - 1] ?? '');
        if (choices.length !== 1) break;
        next.push(choices[0].value);
    }
    return next;
}

const cascadeChain = computed<string[]>(() => {
    const stored: string[] = [];
    for (const value of cascadeValue.value) {
        if (value === '' || value === undefined) break;
        stored.push(value);
    }
    return withImpliedLevels(stored);
});

/**
 * Is this level filled in for the person rather than chosen — one choice under the one picked above, and not the last
 * level? Then it is shown as text, not a select, whether or not the answer holds it yet.
 */
function cascadeImplied(index: number): boolean {
    if (!cascadeSkipsSingle.value || index >= cascadeLevels.value.length - 1) return false;
    const value = cascadeChain.value[index];
    const choices = cascadeChoicesUnder(index, index === 0 ? '' : cascadeChain.value[index - 1] ?? '');
    return value !== undefined && choices.length === 1 && choices[0].value === value;
}

function cascadeImpliedLabel(index: number): string {
    const value = cascadeChain.value[index] ?? '';
    return cascadeChoicesUnder(index, index === 0 ? '' : cascadeChain.value[index - 1] ?? '').find((choice) => choice.value === value)?.label ?? value;
}

function cascadeOptionsAt(index: number): { value: string; label: string }[] {
    return cascadeChoicesUnder(index, index === 0 ? '' : cascadeChain.value[index - 1] ?? '');
}

function cascadeDisabled(index: number): boolean {
    if (index === 0) return false;
    const parent = cascadeChain.value[index - 1];
    return parent === '' || parent === undefined;
}

function setCascadeLevel(index: number, value: string): void {
    // Shallower levels kept — any implied ones with them, now written — this and deeper dropped (their parent changed).
    const next = cascadeChain.value.slice(0, index);
    if (value === '') {
        emit('update:modelValue', next);

        return;
    }
    next.push(value);
    emit('update:modelValue', withImpliedLevels(next));
}

// ── M243 (`R-1da063f4`): answer limits ──────────────────────────────────────────────────────────────────────────
// Read only for the control that shows them, so a stray limit on another type does nothing here, as in the engines.
const wordLimits = computed(() => (control.value === 'text' || control.value === 'textarea' ? (props.field.limits?.words ?? null) : null));
const wordsTyped = computed<number>(() => wordCount(stringValue.value));
const wordsOver = computed<boolean>(() => wordLimits.value?.max != null && wordsTyped.value > wordLimits.value.max);
/** The line under a text box with a word limit. Tied to the box by `aria-describedby`, not a live region (as `MdsTextarea`'s
 *  own counter is): announced on every keystroke, it would talk over the person's typing. */
const wordCounter = computed<string | null>(() => (wordLimits.value === null ? null : wordCounterText(wordsTyped.value, wordLimits.value)));
const counterId = useId();
function withCounter(describedby: string | undefined): string | undefined {
    return [describedby, wordCounter.value !== null ? counterId : null].filter((id): id is string => !!id).join(' ') || undefined;
}

const choiceLimits = computed(() => (control.value === 'checkboxes' ? (props.field.limits?.choices ?? null) : null));
const exclusiveValues = computed<ReadonlySet<string>>(() => new Set(control.value === 'checkboxes' ? (props.field.limits?.exclusive ?? []) : []));
const choiceLimitNote = computed<string | null>(() =>
    control.value === 'checkboxes'
        ? choiceNote(listValue.value, choiceLimits.value, exclusiveValues.value, (value) => props.field.options.find((option) => option.value === value)?.label ?? value)
        : null,
);

</script>

<template>
    <!-- Single-control fields: label ↔ input via MdsFormField -->
    <MdsFormField
        v-if="['text', 'textarea', 'number', 'select'].includes(control)"
        :label="singleLabel"
        :required="showRequiredMarker"
        :help="shownHint ?? undefined"
        :error="error"
        v-slot="{ id, describedby, invalid }"
    >
        <template v-if="control === 'text'">
            <MdsTextInput
                :id="id"
                :type="textType"
                :model-value="stringValue"
                :placeholder="field.placeholder ?? undefined"
                :describedby="withCounter(describedby)"
                :invalid="invalid"
                :list="hasSuggestions ? `${id}-suggestions` : undefined"
                :autocomplete="hasSuggestions ? 'off' : undefined"
                @update:model-value="emit('update:modelValue', $event)"
            />
            <datalist v-if="hasSuggestions" :id="`${id}-suggestions`" data-suggestions>
                <option v-for="suggestion in shownSuggestions" :key="suggestion" :value="suggestion" />
            </datalist>
            <p v-if="wordCounter" :id="counterId" class="encode-field__count" :class="{ 'encode-field__count--over': wordsOver }" data-word-count>
                {{ wordCounter }}
            </p>
        </template>
        <template v-else-if="control === 'textarea'">
            <MdsTextarea
                :id="id"
                :model-value="stringValue"
                :placeholder="field.placeholder ?? undefined"
                :describedby="withCounter(describedby)"
                :invalid="invalid"
                @update:model-value="emit('update:modelValue', $event)"
            />
            <p v-if="wordCounter" :id="counterId" class="encode-field__count" :class="{ 'encode-field__count--over': wordsOver }" data-word-count>
                {{ wordCounter }}
            </p>
        </template>
        <MdsNumberInput
            v-else-if="control === 'number'"
            :id="id"
            :model-value="numberValue"
            :step="field.field_type === 'integer' ? 1 : undefined"
            :placeholder="field.placeholder ?? undefined"
            :describedby="describedby"
            :invalid="invalid"
            @update:model-value="emit('update:modelValue', $event)"
        />
        <MdsSelect
            v-else-if="control === 'select'"
            :id="id"
            :model-value="stringValue"
            :options="shownOptions"
            :placeholder="field.placeholder || 'Select an option'"
            :clearable="marker !== 'required'"
            :describedby="describedby"
            :invalid="invalid"
            @update:model-value="emit('update:modelValue', $event)"
        />
    </MdsFormField>

    <!-- Group controls: real fieldset/legend + their own aria-live error region -->
    <fieldset
        v-else-if="control === 'checkboxes' || control === 'radios' || control === 'yesno' || control === 'scale' || control === 'cascading'"
        ref="groupEl"
        class="encode-field"
        :aria-describedby="groupDescribedby"
    >
        <legend class="encode-field__legend">
            {{ field.label
            }}<span v-if="showRequiredMarker" class="encode-field__required"> (required)</span
            ><span v-else-if="showOptionalMarker" class="encode-field__required"> (optional)</span>
        </legend>
        <p v-if="shownHint" :id="hintId" class="encode-field__help">{{ shownHint }}</p>

        <div v-if="control === 'checkboxes'" class="encode-field__checks" :class="layoutClass" data-choice-list>
            <MdsCheckbox
                v-for="opt in shownOptions"
                :key="opt.value"
                :label="opt.label"
                :model-value="listValue.includes(opt.value)"
                :disabled="choiceLocked(opt.value, listValue, choiceLimits?.max ?? null, exclusiveValues)"
                :invalid="Boolean(error)"
                :describedby="error ? errorId : undefined"
                @update:model-value="toggleOption(opt.value, $event)"
            />
        </div>
        <!-- M130 (`D77`): a single choice is a list of round buttons; native radios sharing one name, so the
             arrow keys move within the question and nowhere else. -->
        <div v-else-if="control === 'radios'" class="encode-choices" :class="layoutClass" data-choice-list>
            <MdsRadio
                v-for="opt in shownOptions"
                :key="opt.value"
                :name="groupName"
                :value="opt.value"
                :label="opt.label"
                :model-value="stringValue"
                :invalid="Boolean(error)"
                :describedby="error ? errorId : undefined"
                @update:model-value="emit('update:modelValue', $event)"
            />
        </div>
        <!-- Likert scale (M183, `R-f03cf999`): KoboToolbox's `likert` line — the points on one joined line, each
             word under its radio, at every width; native radios sharing this copy's name, so the arrow keys move
             along the scale; marked with the group's error as the round buttons above are. -->
        <LikertLine
            v-else-if="control === 'scale'"
            :name="groupName"
            :options="field.options"
            :model-value="stringValue"
            :invalid="Boolean(error)"
            :describedby="error ? errorId : undefined"
            @update:model-value="emit('update:modelValue', $event)"
        />
        <!-- Cascading select: one dependent select per level, each filtered by the parent level's choice. -->
        <div v-else-if="control === 'cascading'" class="encode-cascade">
            <MdsFormField
                v-for="(level, i) in cascadeLevels"
                :key="level.key"
                :label="level.label"
                v-slot="{ id, describedby }"
            >
                <!-- M186: a level with one choice under the one picked above, filled in for the person. -->
                <p v-if="cascadeImplied(i)" :id="id" class="encode-cascade__implied" data-implied>{{ cascadeImpliedLabel(i) }}</p>
                <MdsSelect
                    v-else
                    :id="id"
                    :model-value="cascadeValue[i] ?? ''"
                    :options="cascadeOptionsAt(i)"
                    :disabled="cascadeDisabled(i)"
                    placeholder="Select an option"
                    :describedby="describedby"
                    @update:model-value="setCascadeLevel(i, $event)"
                />
            </MdsFormField>
        </div>
        <MdsSegmentedControl
            v-else
            :model-value="typeof modelValue === 'boolean' ? (modelValue ? 'yes' : 'no') : stringValue"
            :options="yesNoOptions"
            :ariaLabel="field.label"
            @update:model-value="emit('update:modelValue', $event)"
        />
        <MdsButton v-if="control === 'radios' && canClear" class="encode-choices__clear" size="sm" variant="tertiary" @click="clearChoice">
            Clear selection
        </MdsButton>

        <div :id="errorId" class="encode-field__error" aria-live="polite">
            <template v-if="error">
                <svg class="encode-field__error-icon" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                    <path
                        fill="currentColor"
                        d="M8 1a7 7 0 100 14A7 7 0 008 1zm-.9 3.6h1.8l-.2 5h-1.4l-.2-5zM8 12.4a1 1 0 110-2 1 1 0 010 2z"
                    />
                </svg>
                <span>{{ error }}</span>
            </template>
        </div>
    </fieldset>

    <!-- Composite grids (Increment G4b): matrix (per-cell select) + likert_matrix (radiogroup per row) -->
    <MatrixGrid
        v-else-if="control === 'matrix' || control === 'likert-matrix'"
        :field="field"
        :kind="control"
        :model-value="props.modelValue"
        :error="error"
        :required-marker="marker"
        :relevance="gridRelevance ?? null"
        :cell-errors="cellErrors"
        @update:model-value="emit('update:modelValue', $event)"
        @cell-touched="emit('cellTouched', $event)"
    />

    <!-- Geospatial capture (Increment G5b2): geopoint / geotrace / geoshape (lazy Leaflet + a11y baseline) -->
    <GeoInput
        v-else-if="control === 'geo'"
        :field="field"
        :model-value="props.modelValue"
        :error="error"
        :required-marker="marker"
        @update:model-value="emit('update:modelValue', $event)"
    />

    <!-- Media capture (Increment G6): file / image / audio / video (upload-on-selection + preview) -->
    <MediaInput
        v-else-if="control === 'media'"
        :field="field"
        :model-value="props.modelValue"
        :error="error"
        :required-marker="marker"
        @update:model-value="emit('update:modelValue', $event)"
    />

    <!-- Signature (M187, `R-af2d278b`): drawn on a pad, saved as a PNG through the same upload a photo uses -->
    <SignaturePad
        v-else-if="control === 'signature'"
        :field="field"
        :model-value="props.modelValue"
        :error="error"
        :required-marker="marker"
        @update:model-value="emit('update:modelValue', $event)"
    />

    <!-- Media, read-only (Increment I9c): what the submission already holds, with no way to change it.
         Names the files rather than showing a bare count, because "2 files" gives an editor nothing to
         check against the paper form in front of them. -->
    <div v-else-if="control === 'media-readonly'" class="encode-readonly-media">
        <span class="encode-readonly-media__label">{{ field.label }}</span>
        <ul v-if="readOnlyFiles.length > 0" class="encode-readonly-media__list">
            <li v-for="file in readOnlyFiles" :key="file.id" class="encode-readonly-media__item">
                {{ file.name ?? file.mime ?? 'Attached file' }}
            </li>
        </ul>
        <p class="encode-readonly-media__note">
            {{
                readOnlyFiles.length > 0
                    ? readOnlyAudience === 'respondent'
                        ? 'Files you sent cannot be changed.'
                        : 'Files cannot be changed here.'
                    : readOnlyAudience === 'respondent'
                      ? 'No file was sent. Files cannot be added after sending.'
                      : 'No file was captured. Files cannot be added here.'
            }}
        </p>
        <!-- ⚠️ THE ERROR IS RENDERED HERE OR IT IS RENDERED NOWHERE, and "nowhere" is a dead end rather than
             a cosmetic gap. An edit that flips a branch answer can make a previously-irrelevant REQUIRED
             media field relevant; Stage 3 then raises `field_required` on a field this surface offers no
             control for. Without this line the editor gets "1 answer needs attention", a jump link that
             lands on a block whose whole text is "No file was captured", and no way to ever satisfy it.
             With it, the message names the only escape. `aria-live` because the summary jump moves the
             reader here and the block holds no focusable element to announce on arrival. -->
        <p v-if="error" class="encode-readonly-media__error" role="alert" aria-live="polite">
            {{ error }}
            {{
                readOnlyAudience === 'respondent'
                    ? 'Files cannot be added after sending — undo the change that made this question apply.'
                    : 'Files cannot be added on this screen — undo the change that made this question apply, or ask an administrator.'
            }}
        </p>
    </div>

    <!-- Display-only note: its content blocks when it has any (M130 — the label is then the author's alone, `D69`),
         else its label, as before. -->
    <NoteContent v-else-if="control === 'note' && noteBlocks.length > 0" :blocks="noteBlocks" />
    <p v-else-if="control === 'note'" class="encode-note">{{ field.label }}</p>

    <!-- Hidden field with a server-set value (Increment H7): shown so the keyer knows it exists and what
         will be recorded, never editable — the server writes the authored literal regardless. -->
    <div v-else-if="control === 'prefilled'" class="encode-prefilled">
        <span class="encode-prefilled__label">{{ field.label }}</span>
        <span v-if="field.prefill_value" class="encode-prefilled__value">{{ field.prefill_value }}</span>
        <p class="encode-prefilled__note">
            {{ field.prefill_value ? 'Set automatically — not editable here.' : 'Set outside this form — nothing to enter here.' }}
        </p>
    </div>

    <!-- M177 (`R-f44e9d00`): a calculation set to Always — its current value, never an input. -->
    <div v-else-if="control === 'computed'" class="encode-prefilled" data-computed>
        <span class="encode-prefilled__label">{{ field.label }}</span>
        <output class="encode-prefilled__value">{{ computedText }}</output>
        <p class="encode-prefilled__note">Worked out from the other answers.</p>
    </div>

    <!-- Unsupported (advanced / repeat) — surfaced, not silently dropped -->
    <div v-else class="encode-unsupported">
        <span class="encode-unsupported__label">{{ field.label }}</span>
        <p class="encode-unsupported__note">Not available for manual entry yet (Phase 2).</p>
    </div>
</template>

<style scoped>
.encode-field {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    margin: 0;
    padding: 0;
    border: 0;
    min-width: 0;
}

/* D28's `.encode-field` host, and the one that PROVES the illustration was inert: this fieldset has
   carried `min-width: 0` since it was written and still spills, because a flex COLUMN child is
   already exactly container-width. The overflow is the control's own flex LINE. Note this host is
   the odd one out on D28's table — it renders in an `MdsCard` and in the public runtime, not in a
   modal — so its containing scroller is whatever the page provides. */
.encode-field .mds-segmented {
    flex-wrap: wrap;
}

.encode-field__legend {
    padding: 0;
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-label-font-size);
    line-height: var(--mds-type-label-line-height);
    font-weight: var(--mds-font-weight-medium);
    color: var(--mds-color-text-body);
}

.encode-field__required {
    font-weight: var(--mds-font-weight-regular);
    color: var(--mds-color-text-secondary);
}

.encode-field__help {
    margin: 0;
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-caption-font-size);
    line-height: var(--mds-type-caption-line-height);
    color: var(--mds-color-text-secondary);
}

.encode-field__checks {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
}

/* Cascading select — one stacked select per level. */
.encode-cascade {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-3);
    min-width: 0;
}

.encode-field__error {
    display: flex;
    align-items: flex-start;
    gap: var(--mds-space-1);
    margin: 0;
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-danger-text);
}
.encode-field__error:empty {
    display: none;
}

.encode-field__error-icon {
    flex-shrink: 0;
    width: 1em;
    height: 1em;
    margin-top: 0.15em;
}

.encode-note {
    margin: 0;
    padding: var(--mds-space-3) var(--mds-space-4);
    border-left: 3px solid var(--mds-color-border-strong);
    background-color: var(--mds-color-bg-sunken);
    border-radius: var(--mds-radius-sm);
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-md-font-size);
    line-height: var(--mds-type-body-md-line-height);
    color: var(--mds-color-text-body);
}

.encode-unsupported {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
    padding: var(--mds-space-3) var(--mds-space-4);
    border: 1px dashed var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-sunken);
}

.encode-unsupported__label {
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-label-font-size);
    font-weight: var(--mds-font-weight-medium);
    color: var(--mds-color-text-secondary);
}

.encode-unsupported__note {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
    font-style: italic;
}

/* M186 — a cascade level filled in for the person: read as the prefilled value below reads, in its sunken box. */
.encode-cascade__implied {
    margin: 0;
    padding: var(--mds-space-2) var(--mds-space-3);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-sunken);
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-body);
}

/* Increment H7 — a server-set hidden field. Every token below is already used elsewhere in this file, so
   none of them is a newly-invented name (the G11 token-references gate). */
.encode-prefilled {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
    padding: var(--mds-space-3) var(--mds-space-4);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-sunken);
}

.encode-prefilled__label {
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-label-font-size);
    font-weight: var(--mds-font-weight-medium);
    color: var(--mds-color-text-body);
}

.encode-prefilled__value {
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-body);
    /* A prefilled value is untrusted external text of any length — wrap it rather than letting a long one
       push the encode card into horizontal overflow (the 375px responsive-axe gate, the standing lesson). */
    overflow-wrap: anywhere;
}

.encode-prefilled__note {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
    font-style: italic;
}

/* Read-only media (Increment I9c) — the same sunken-card treatment as a prefilled row, because it says the
   same thing to the reader: this is recorded, and you cannot change it here. */
.encode-readonly-media {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
    padding: var(--mds-space-3) var(--mds-space-4);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-sunken);
}

.encode-readonly-media__label {
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-label-font-size);
    font-weight: var(--mds-font-weight-medium);
    color: var(--mds-color-text-body);
}

.encode-readonly-media__list {
    margin: 0;
    padding-left: var(--mds-space-5);
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
}

.encode-readonly-media__item {
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-body);
    /* A stored filename is untrusted text of any length — wrap it rather than letting it push the encode
       card into horizontal overflow (the 375px responsive-axe gate, the standing lesson). */
    overflow-wrap: anywhere;
}

.encode-readonly-media__note {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
    font-style: italic;
}

.encode-readonly-media__error {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-status-danger-fg);
}

/* M130 — a single choice's round buttons, one per line by default (`D77`). Appended at the end because this file
   is cited by line from the backlog. */
.encode-choices {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
    min-width: 0;
}

/* The author's layout (`R-048a3286`), for the round buttons and the multiple-choice checkboxes alike. Side by
   side WRAPS, so a long list never forces horizontal page overflow; in columns, each column is at least 12rem
   but never wider than the question, so a narrow screen falls back to one column on its own. */
.encode-choices--pack {
    flex-direction: row;
    flex-wrap: wrap;
    column-gap: var(--mds-space-4);
}

.encode-choices--columns {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 12rem), 1fr));
    column-gap: var(--mds-space-4);
}

/* A long choice wraps inside its own option instead of widening the row or the grid track past the question. */
.encode-choices--pack > *,
.encode-choices--columns > * {
    min-width: 0;
    max-width: 100%;
}

.encode-choices__clear {
    align-self: flex-start;
}

/* M243 (`R-1da063f4`): the word count under a text box with a word limit — the design system's counter (`MdsTextarea`),
   in the danger tone once over, with the overage said in words so the tone is never the only signal. */
.encode-field__count {
    margin: var(--mds-space-1) 0 0;
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
    text-align: end;
}

.encode-field__count--over {
    color: var(--mds-color-danger-text);
}

</style>
