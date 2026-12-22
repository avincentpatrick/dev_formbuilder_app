<script setup lang="ts">
/**
 * The builder's right pane: the config editor for the selected field or section. Content edits update the
 * local model immediately (so the canvas reflects them live) and the store debounces one persist + one
 * undo/redo entry per editing burst; structural changes (move field to another section) go through their
 * own reorder command.
 *
 * ── THE SWITCHER IS `MdsTabs` AS OF J4c, AND IT USED TO BE HAND-ROLLED HERE ─────────────────────────────
 * Real tab semantics — deliberately NOT MdsSegmentedControl, which is a radiogroup — but the markup now
 * lives in the package. It was the product's ONLY in-page tablist, so it was both the component's sole
 * possible consumer and the reason the primitive was owed.
 *
 * ⚠️ THE MOVE BOUGHT SCRUTINY RATHER THAN REUSE, WHICH IS THE SAME JUSTIFICATION J4b RECORDED FOR MdsMenu,
 * AND IT FOUND THREE DEFECTS THE SAME WAY. An application-tree component gets no Storybook story and
 * therefore no accessibility scan; the builder's end-to-end specs click every tab on this page and have
 * never once asked what any of them points at. What that hid: the selected tab's underline drawn with a
 * FILL token on a non-text indicator (the WCAG 1.4.11 substitution J2a measured on MdsTabNav and J4a on the
 * personalization accent bar); a panel carrying a tabindex of 0 while full of form controls, which the APG
 * reserves for panels holding nothing focusable; and that panel then suppressing its own focus ring, so the
 * redundant stop it minted was invisible to whoever landed on it. None of the three is visible in a diff,
 * a screenshot, or a passing spec.
 *
 * ⚠️ THIS PAGE MAY HOLD EXACTLY ONE TABLIST, NOW AND PERMANENTLY. Thirteen end-to-end locators walk the tab
 * role on the builder — four of them loops that CLICK every match — so a second one would have its tabs
 * clicked mid-scan and every settle locator would resolve to whichever strip came first in the DOM. The
 * compact pane switcher and the Structure-versus-Logic toggle stay radiogroups; DSR §3.4 carries the
 * prohibition and Builder.vue restates it at the call site.
 */
import { computed, ref, watch } from 'vue';
import { useEntitlements } from '@/composables/useEntitlements';
import { MdsButton, MdsCheckbox, MdsFormField, MdsNumberInput, MdsRadio, MdsSegmentedControl, MdsSelect, MdsTabs, MdsTextarea, MdsTextInput } from '@meridian/design-system';
import CascadingEditor from './CascadingEditor.vue';
import ChoicesEditor from './ChoicesEditor.vue';
import ConditionEditor from './ConditionEditor.vue';
import ReferenceInput from './ReferenceInput.vue';
import CalculationEditor from './CalculationEditor.vue';
import type { CalculationQuestion } from './calculation-presets';
import ContentBlocksEditor from './ContentBlocksEditor.vue';
import FieldTypeControl from './FieldTypeControl.vue';
import GeoEditor from './GeoEditor.vue';
import LikertMatrixEditor from './LikertMatrixEditor.vue';
import RepeatLayoutSelect from './RepeatLayoutSelect.vue';
import LinkedChoicesEditor from './LinkedChoicesEditor.vue';
import SuggestionsEditor from './SuggestionsEditor.vue';
import { choiceSourceOf } from './choice-source';
import OtherSpecifyControl from './OtherSpecifyControl.vue';
import { applyShowMode, showModeFixed, showModeOf, type ShowMode } from './field-visibility';
import MatrixEditor from './MatrixEditor.vue';
import MediaEditor from './MediaEditor.vue';
import PrefillEditor from './PrefillEditor.vue';
import ValidationEditor from './ValidationEditor.vue';
import AnswerLimitsEditor from './AnswerLimitsEditor.vue';
import FieldHistory from './FieldHistory.vue';
import type { DiffWords } from './conflict-diff';
import { referenceCandidates, type ReferenceSource } from './reference-candidates';
import { cellNamesUsed, gridCellEntries } from './grid-condition-cells';
import { gridRuleSites } from './grid-rules';
import { TAKES_NO_DEFAULT } from '../../../public-runtime/lib/defaults';
import type { ContentBlock } from './content-blocks';
import { describeSavePath, freeKeyFor, sortFieldSaveErrors, tabForSavePath } from './field-save-errors';
import { LABEL_COUNT_FROM, LABEL_MAX, oneLine } from './label-text';
import { carrySentences } from './carry-notice';
import type { BuilderStore } from './useBuilderStore';
import type { BuilderValidation, ComparableField, ConditionCatalogue, ConditionFieldOption, EnumOption, LocalField, LocalSection } from './types';
interface Choice {
    value: string;
    label: string;
}
interface CascadeLevel {
    key: string;
    label: string;
}
interface CascadeOption {
    value: string;
    label: string;
    level: string;
    parent: string | null;
}
const props = defineProps<{ store: BuilderStore }>();

const field = props.store.selectedField;
const section = props.store.selectedSection;
const saveError = props.store.saveError;
const saveFieldErrors = props.store.saveFieldErrors;
// M128 (`R-d001de0c`): a refused save, marked ON the selected field's controls; every other key in words, and a line per OTHER refused field.
// M176 (`R-5554c526`): the editor row of each rule a question's last save sent, so a refused rule is named as it is on screen.
// Optional: a store double without it names rules by their place in the request, as before.
const saveRuleRows = computed<Record<string, number[]>>(() => props.store.saveRuleRows?.value ?? {});
const fieldSaveErrors = computed(() =>
    sortFieldSaveErrors(field.value ? saveFieldErrors.value[field.value.uid] : undefined, field.value ? saveRuleRows.value[field.value.uid] : undefined),
);
// M172 (`R-733eff09`): every other refused question by name WITH its reasons, as a button that selects it on the tab holding
// the error. The line it replaced — "has a change that was not saved. Select it to see why" — said neither, and selecting
// the question opened Basics, where the testers' key refusal was not shown.
interface OtherRefusal {
    uid: string;
    name: string;
    reasons: string;
}
const otherRefusals = computed<OtherRefusal[]>(() =>
    props.store.fields.value
        .filter((f) => f.uid !== field.value?.uid && saveFieldErrors.value[f.uid] !== undefined)
        .map((f) => ({ uid: f.uid, name: f.label || f.key, reasons: describeRefusal(saveFieldErrors.value[f.uid], saveRuleRows.value[f.uid]) })),
);
const saveIssues = computed<string[]>(() => [...fieldSaveErrors.value.listed.map((issue) => issue.text), ...inlineElsewhere.value]);
/**
 * M176 (`R-5554c526`) — the alert's lead line. A refusal that carries a list of items is said ONCE, by those items: the reply's
 * own `message` is Laravel's copy of the first of them ("… (and 1 more error)"), so leading with it said that item twice —
 * the testers' "Instructions repeat". A failure with no list (the network, a 500) keeps its own words.
 */
const leadLine = computed<string | null>(() => {
    const listedHere = field.value !== null && saveFieldErrors.value[field.value.uid] !== undefined;
    if (listedHere) {
        return saveIssues.value.length > 0 || otherRefusals.value.length > 0
            ? 'This question was not saved. Fix the items below.'
            : 'This question was not saved. Fix the marked items.';
    }
    if (otherRefusals.value.length > 0) return 'Some questions were not saved. Fix the items below.';

    return saveError.value;
});
const enums = props.store.enums;
// M188 — the words History shows a change in: the conflict dialog's (question keys as their labels, types by palette name).
const historyWords = computed<DiffWords>(() => ({
    enums,
    labels: Object.fromEntries(props.store.fields.value.map((f) => [f.key, f.label])),
    typeLabel: (value: string) => props.store.palette.flatMap((g) => g.types).find((t) => t.value === value)?.label ?? value,
}));
const saving = props.store.saving;
// Transient "Saved to library" confirmation (Increment G9b), cleared after a beat.
const librarySaved = props.store.librarySaved;

// The plan gate this pane was missing (M90, docs/feature-backlog.md:8919). Builder.vue hides the
// Fields⇄Library toggle behind exactly this check and states the rule at its own call site — "each is
// server-gated on its route; this only spares a 402 click" — but the Save-to-library button lives here and
// was never given one. It was the ONE route in the whole `feature:`/`module:` population a denied tenant
// could still reach, which is why the row that filed the server defect read as if it happened every time.
// The server arm is repaired too and is the load-bearing half; this spares the click.
const { feature } = useEntitlements();

const optionTypes = new Set<string>();
const configEditorByType = new Map<string, string | null>();
// M115 — `ValueShape::for()`'s answer per field type, arriving on the palette entry beside the three facts
// already harvested here. It decides what the Validation tab may offer and whether that tab exists at all.
const shapeByType = new Map<string, string>();
// M130 (`R-6c76bed2`) — the layouts an author may choose per type, `FieldAppearance::for()` transmitted on the palette.
const layoutsByType = new Map<string, EnumOption[]>();
props.store.palette.forEach((group) =>
    group.types.forEach((type) => {
        if (type.has_options) optionTypes.add(type.value);
        configEditorByType.set(type.value, type.config_editor);
        shapeByType.set(type.value, type.value_shape);
        layoutsByType.set(type.value, type.appearances ?? []);
    }),
);

/** The shape whose rules the Validation tab may offer. `no_answer` is `note` and `page_break`. */
const SHAPE_NO_ANSWER = 'no_answer';

/** `RequiredMode::Conditional`. `ServerField.is_required` is a bare string here, so the literal needs a home. */
const REQUIRED_MODE_CONDITIONAL = 'conditional';

/** M130 (`D69`): once a note has content blocks, respondents see those instead, and the label is the author's alone. */
const NOTE_LABEL_HELP = 'Respondents see this label only while the note has no content. Once it has content, the label names the note here and in the PDF.';

const requiredOptions = enums.required_modes;

// M177 (`R-f44e9d00`): Show to respondents — derived from what is stored, applied in ONE change (one touch, one undo entry).
const SHOW_OPTIONS: { value: ShowMode; label: string }[] = [
    { value: 'always', label: 'Always' },
    { value: 'never', label: 'Never' },
    { value: 'when', label: 'Only when…' },
];
const showMode = computed<ShowMode>(() => (field.value ? showModeOf(field.value) : 'always'));
const neverShown = computed(() => field.value?.config.visibility === 'hidden');
// The condition editor is re-mounted when Always clears its expression, so no row of a cleared condition lingers on screen.
const conditionMount = ref(0);
function setShowMode(mode: string): void {
    const current = field.value;
    if (!current) return;
    const next = applyShowMode(current, mode as ShowMode);
    const cleared = current.relevant_expression !== next.relevant_expression;
    current.config = next.config;
    current.relevant_expression = next.relevant_expression;
    if (cleared) conditionMount.value++;
    props.store.touch(current.uid, 'field');
}
const sectionOptions = computed<EnumOption[]>(() => [
    { value: '', label: 'No section (top level)' },
    ...props.store.sections.value.map((s) => ({ value: s.id, label: s.label })),
]);

const configEditor = computed<string | null>(() =>
    field.value ? configEditorByType.get(field.value.field_type) ?? null : null,
);

const valueShape = computed<string>(() =>
    field.value ? shapeByType.get(field.value.field_type) ?? '' : '',
);

/** M172 (`R-733eff09`): the tabs holding a control the selected question's last refused save marked. */
const errorTabs = computed<Set<string>>(() => {
    const errors = field.value ? saveFieldErrors.value[field.value.uid] ?? {} : {};

    return new Set(Object.keys(errors).map((path) => tabForSavePath(path)).filter((tab): tab is string => tab !== null));
});

const tabs = computed<{ key: string; label: string; alert?: boolean }[]>(() => {
    if (field.value) {
        const list = [{ key: 'basics', label: 'Basics' }];
        if (optionTypes.has(field.value.field_type)) list.push({ key: 'options', label: 'Options' });
        if (configEditor.value === 'cascading') list.push({ key: 'cascading', label: 'Levels' });
        if (configEditor.value === 'matrix' || configEditor.value === 'likert_matrix') list.push({ key: 'grid', label: 'Grid' });
        if (configEditor.value === 'geo') list.push({ key: 'geo', label: 'Map' });
        if (configEditor.value === 'media') list.push({ key: 'media', label: 'Media' });
        if (configEditor.value === 'prefill') list.push({ key: 'prefill', label: 'Prefill' });
        if (configEditor.value === 'content') list.push({ key: 'content', label: 'Content' });
        // ⛔ M115 — NO VALIDATION TAB FOR A FIELD THAT CARRIES NO ANSWER. `ValueShape::allows()` refuses
        // every rule type for `no_answer` (`note`, `page_break`), and since M113 the publish gate refuses
        // them too — so this tab was a route to a form that could not be published, offered on the two
        // types where it can never do anything.
        if (valueShape.value !== SHAPE_NO_ANSWER) list.push({ key: 'validation', label: 'Validation' });
        list.push({ key: 'advanced', label: 'Advanced' });
        // M188 (`R-3894369d`): every question keeps a history — and since M281 (`R-ed3b1699`) every section, below.
        list.push({ key: 'history', label: 'History' });
        // M172: a tab holding a refusal carries a dot (the design system's tab `alert`); the alert says it in words.
        return list.map((tab) => ({ ...tab, alert: errorTabs.value.has(tab.key) }));
    }
    if (section.value) {
        return [
            { key: 'basics', label: 'Basics' },
            { key: 'advanced', label: 'Advanced' },
            { key: 'history', label: 'History' },
        ];
    }
    return [];
});

const activeTab = ref('basics');

watch(
    () => field.value?.uid ?? section.value?.uid ?? null,
    () => {
        // M172 (`R-733eff09`): a question that holds a refusal opens on the tab showing it, not on Basics.
        activeTab.value = tabs.value.find((tab) => tab.alert === true)?.key ?? 'basics';
    },
);

/** M172: the selected question's refusals marked on a control of ANOTHER tab — said in the alert too, naming the tab. */
const inlineElsewhere = computed<string[]>(() =>
    Object.entries(fieldSaveErrors.value.inline)
        .filter(([path]) => {
            const tab = tabForSavePath(path);
            return tab !== null && tab !== activeTab.value && tabs.value.some((candidate) => candidate.key === tab);
        })
        .map(([path, message]) => {
            const tab = tabs.value.find((candidate) => candidate.key === tabForSavePath(path));
            return `${describeSavePath(path, field.value ? saveRuleRows.value[field.value.uid] : undefined)} (${tab?.label ?? ''} tab): ${message}`;
        }),
);

function describeRefusal(errors: Record<string, string[]> | undefined, ruleRows?: readonly number[]): string {
    const reasons = Object.entries(errors ?? {})
        .filter(([, messages]) => messages[0] !== undefined)
        .map(([path, messages]) => `${describeSavePath(path, ruleRows)}: ${messages[0]}`);

    return reasons.length > 0 ? reasons.join(' ') : 'A change was not saved.';
}

function openRefusal(uid: string): void {
    props.store.select({ kind: 'field', uid });
}

/**
 * M172 (`R-733eff09`, `D132`) — the key being typed is another question's, said AS IT IS TYPED with the key the save will
 * keep (the server's own rule, `freeKeyFor()`), and a button to take that key now. The save is never refused for it.
 */
const keyClash = computed<{ holder: string; free: string } | null>(() => {
    const target = field.value;
    if (!target || target.key === '') return null;
    const others = props.store.fields.value.filter((f) => f.uid !== target.uid);
    const holder = others.find((f) => f.key === target.key);

    return holder ? { holder: holder.label || holder.key, free: freeKeyFor(target.key, others.map((f) => f.key)) } : null;
});
/** M172: the server kept a different key than the one sent — said under Field key until the key is saved as typed. */
const keyNotice = computed(() => (field.value ? props.store.keyNotices?.value[field.value.uid] ?? null : null));
/** M242 (`R-ade0b598`): what the last rename carried into the rest of the draft — said under the key until the row's next save. */
const carryLines = computed<string[]>(() => {
    const notice = field.value ? props.store.carryNotices?.value[field.value.uid] : undefined;
    return notice ? carrySentences(notice) : [];
});
/** M242: the kept key for a section too — a rename that meets a question's key is kept with a number since this increment. */
const sectionKeyNotice = computed(() => (section.value ? props.store.keyNotices?.value[section.value.uid] ?? null : null));
const sectionCarryLines = computed<string[]>(() => {
    const notice = section.value ? props.store.carryNotices?.value[section.value.uid] : undefined;
    return notice ? carrySentences(notice) : [];
});
/** M172: the same as `keyClash`, among the form's sections. */
const sectionKeyClash = computed<{ holder: string; free: string } | null>(() => {
    const target = section.value;
    if (!target || target.key === '') return null;
    const others = props.store.sections.value.filter((s) => s.uid !== target.uid);
    const holder = others.find((s) => s.key === target.key);

    return holder ? { holder: holder.label || holder.key, free: freeKeyFor(target.key, others.map((s) => s.key)) } : null;
});
/** M172 (`R-d85d51d2`): one per failure, so a refusal identical to the last one re-mounts the alert and is announced again. */
const failureKey = computed(() => props.store.saveFailures?.value ?? 0);
watch(tabs, (list) => {
    if (!list.some((t) => t.key === activeTab.value)) activeTab.value = list[0]?.key ?? 'basics';
});

// M130 (`R-6c76bed2`): the free-text "Appearance hint" became a choice of layouts. A stored value outside the
// type's list — an XLSForm import's `likert`, or a layout kept through a type change — is shown as it is and
// may be kept or replaced, never edited, because the save request accepts it only unchanged.
const layoutOptions = computed<EnumOption[]>(() => (field.value ? layoutsByType.get(field.value.field_type) ?? [] : []));
const keptAppearance = computed<string | null>(() => {
    const stored = field.value?.appearance ?? null;
    return stored === null || stored === '' || layoutOptions.value.some((option) => option.value === stored) ? null : stored;
});
const layoutSelectOptions = computed<EnumOption[]>(() => [
    { value: '', label: 'One per line (default)' },
    ...layoutOptions.value,
    ...(keptAppearance.value !== null ? [{ value: keptAppearance.value, label: `Kept from an earlier setting or an import: ${keptAppearance.value}` }] : []),
]);
const isCalculated = computed(() => field.value?.field_type === 'calculated');
// M180 (`R-f77aa45d`) — the questions a calculation's presets may read: every other question, in canvas order.
const calculationQuestions = computed<CalculationQuestion[]>(() => {
    const sequenceOf = new Map(props.store.sections.value.map((s) => [s.id, s.sequence]));
    const position = (f: LocalField): [number, number] => [f.form_section_id === null ? -1 : (sequenceOf.get(f.form_section_id) ?? -1), f.sequence];

    return props.store.fields.value
        .filter((f) => f.key !== '' && f.key !== field.value?.key)
        .sort((a, b) => position(a)[0] - position(b)[0] || position(a)[1] - position(b)[1])
        .map((f) => ({ key: f.key, label: f.label, fieldType: f.field_type }));
});
const choices = computed<Choice[]>(() => (field.value?.config.options as Choice[] | undefined) ?? []);
// A cascading field keeps its LEVELS + parented OPTIONS under distinct config keys (Increment G4a).
const cascadeLevels = computed<CascadeLevel[]>(() => (field.value?.config.levels as CascadeLevel[] | undefined) ?? []);
// M186 (`R-ed7f3127`): the sources the editors that TAKE choices offer — a cascade a source ticked can only narrow them
// (Show only), so it is left out here, and a form sharing nothing else with it.
const choiceSources = computed(() =>
    (props.store.linkableSources ?? [])
        .map((source) => ({ ...source, questions: source.questions.filter((question) => question.field_type !== 'cascading_select') }))
        .filter((source) => source.questions.length > 0),
);
const cascadeOptions = computed<CascadeOption[]>(() => (field.value?.config.options as CascadeOption[] | undefined) ?? []);
// A composite grid (Increment G4b) keeps its ROWS/COLUMNS (+ matrix CELLS) under distinct config keys.
const gridRows = computed<Choice[]>(() => (field.value?.config.rows as Choice[] | undefined) ?? []);
const gridColumns = computed<Choice[]>(() => (field.value?.config.columns as Choice[] | undefined) ?? []);
const gridCells = computed<Choice[]>(() => (field.value?.config.cells as Choice[] | undefined) ?? []);
// M183 (`R-1c1d7266`): a grid's layout — `stacked` for cards everywhere, nothing for a table where it fits.
const gridLayout = computed<string | null>(() => (field.value?.config.layout as string | undefined) ?? null);
// A geospatial field (Increment G5b2b) carries capture + default-map-view options (all optional).
const geoCaptureAltitude = computed<boolean>(() => (field.value?.config.capture_altitude as boolean | undefined) ?? false);
const geoAccuracyThreshold = computed<number | null>(() => (field.value?.config.accuracy_threshold as number | undefined) ?? null);
const geoDefaultCenter = computed<{ lat: number; lon: number } | null>(() => (field.value?.config.default_center as { lat: number; lon: number } | undefined) ?? null);
const geoDefaultZoom = computed<number | null>(() => (field.value?.config.default_zoom as number | undefined) ?? null);
// A media field (Increment G6) carries upload constraints + capture options (all optional).
const mediaAcceptedTypes = computed<string[]>(() => {
    const raw = field.value?.config.accepted_types;
    return Array.isArray(raw) ? raw.filter((t): t is string => typeof t === 'string') : [];
});
const mediaMaxFileSizeBytes = computed<number | null>(() => (field.value?.config.max_file_size_bytes as number | undefined) ?? null);
const mediaMaxCount = computed<number | null>(() => (field.value?.config.max_count as number | undefined) ?? null);
const mediaMinCount = computed<number | null>(() => (field.value?.config.min_count as number | undefined) ?? null);
const mediaCaptureSource = computed<string | null>(() => (field.value?.config.capture_source as string | undefined) ?? null);
// A hidden field (Increment H7) carries only where its value comes from; the fixed literal reuses the
// existing `default_value` column rather than a second config key.
const prefillSource = computed<string | null>(() => (field.value?.config.prefill_source as string | undefined) ?? null);
const prefillUrlParam = computed<string | null>(() => (field.value?.config.url_param as string | undefined) ?? null);
// A note's content blocks (M129, `R-6dedc3a9`). The server's `ContentBlocks` rule is the authority on the shape.
const contentBlocks = computed<ContentBlock[]>(() => {
    const raw = field.value?.config.content;
    return Array.isArray(raw) ? (raw as ContentBlock[]) : [];
});

// What the structured condition editor may offer (Increment H21d2). Assembled here because the editor takes
// no store — the sub-editor house contract — and because only the panel knows which row is being edited.
//
// Every key is offered, including keys that come LATER in the form: a forward reference is legal at publish
// and warned rather than refused (Doc #27 §3.1), so hiding them would enforce a rule the engine does not
// have. What IS excluded is the row's own key, which can only ever be a self-cycle — and excluding it from
// the PICKER never rewrites an expression that already names it.
const NUMERIC_TYPES = new Set(['integer', 'decimal', 'calculated', 'likert_scale']);

function choicesOf(target: LocalField): EnumOption[] {
    const options = target.config.options;
    if (!Array.isArray(options)) return [];

    return options
        .filter((option): option is Choice => typeof option === 'object' && option !== null && 'value' in option)
        .map((option) => ({ value: String(option.value), label: String(option.label ?? option.value) }));
}

const catalogue = computed<ConditionCatalogue>(() => {
    const ownKey = field.value?.key ?? section.value?.key ?? null;

    return {
        fields: props.store.flattenedFields()
            .filter((f) => f.key !== '' && f.key !== ownKey)
            .map((f): ConditionFieldOption => ({
                key: f.key,
                label: f.label.trim() === '' ? f.key : f.label,
                numeric: NUMERIC_TYPES.has(f.field_type), operand_kind: props.store.palette.flatMap((g) => g.types).find((t) => t.value === f.field_type)?.operand_kind,
                options: choicesOf(f),
            }))
            // M246 (`R-ffd10da2`): every other grid's always-asked cells, each named by its whole path (`D230`).
            .concat(gridCellEntries(props.store.flattenedFields(), props.store.palette.flatMap((g) => g.types), ownKey)),
        kinds: enums.operand_kinds, // M134 (`R-910d2286`) — what each question may be compared with, transmitted
        // `count()` needs a repeatable section: a non-repeating one has no instances (H21a seeds repeatables only).
        repeatables: props.store.sections.value
            .filter((s) => s.is_repeatable && s.key !== '' && s.key !== ownKey)
            .map((s) => ({ key: s.key, label: s.label.trim() === '' ? s.key : s.label })),
    };
});

// M246 (`grid-question-table`): what names each of this grid's rows and columns elsewhere — `${grid.row…}` in a
// condition, a formula, a rule, piped text or another grid's rule — so renaming or removing one says so first.
const gridNamedBy = computed<Map<string, string[]>>(() => {
    const own = field.value;
    if (own === null || (own.field_type !== 'matrix' && own.field_type !== 'likert_matrix') || own.key === '') return new Map();
    const texts = props.store.flattenedFields().flatMap((f) => {
        const owner = f.label.trim() === '' ? f.key : f.label.trim();
        const config = (f.config ?? {}) as Record<string, unknown>;
        return [
            f.relevant_expression,
            typeof config.calculated_formula === 'string' ? config.calculated_formula : null,
            f.label,
            f.hint,
            f.placeholder,
            ...f.validations.map((v) => v.expression ?? null),
            ...gridRuleSites(f.field_type, f.config).map((site) => site.expression),
        ].map((text) => ({ owner, text }));
    });
    const sectionTexts = props.store.sections.value.flatMap((sec) => [sec.relevant_expression, sec.label, sec.description].map((text) => ({ owner: sec.label.trim() === '' ? sec.key : sec.label.trim(), text })));

    return cellNamesUsed(own.key, [...texts, ...sectionTexts]);
});

// The fields a validation row may compare against (M115). Same source as the catalogue above and the same
// two exclusions — an empty key cannot be referenced and the row's own field can only ever be a self-cycle
// — but it carries the VALUE SHAPE rather than the catalogue's `numeric` flag, because the operators a
// conditional rule may use are decided by the compared field's shape. Those two are NOT the same set:
// `numeric` is four field types and `ValueShape::allowsOperator()` admits five, a divergence
// `FieldTypeMirrorDriftTest` pins deliberately and `R-c1f90d7a` owns.
const comparableFields = computed<ComparableField[]>(() =>
    props.store.flattenedFields()
        .filter((f) => f.key !== '' && f.key !== (field.value?.key ?? null))
        .map((f) => ({
            key: f.key,
            label: f.label.trim() === '' ? f.key : f.label,
            value_shape: shapeByType.get(f.field_type) ?? '', computed: props.store.palette.flatMap((g) => g.types).find((t) => t.value === f.field_type)?.operand_kind === 'computed',
        })),
);

// M178 (`R-75719ac4`) — what the "Insert a question" picker offers at each spot (`reference-candidates.ts`): a formula spot
// any question a formula may name, a text spot only earlier questions a label may show, as the publish gate decides it.
const referenceSource = computed<ReferenceSource>(() => ({
    fields: props.store.fields.value, sections: props.store.sections.value, types: props.store.palette.flatMap((g) => g.types), kinds: enums.operand_kinds,
}));
const formulaReferences = computed(() => referenceCandidates(referenceSource.value, { grammar: 'expression', ownKey: field.value?.key ?? section.value?.key ?? null }));
const fieldTextReferences = computed(() => (field.value === null ? [] : referenceCandidates(referenceSource.value, { grammar: 'template', host: { kind: 'field', key: field.value.key } })));
const sectionTextReferences = computed(() => (section.value === null ? [] : referenceCandidates(referenceSource.value, { grammar: 'template', host: { kind: 'section', key: section.value.key } })));

// M180 (`R-20784770`, `R-fa3223d9`, `D154`) — the Default value: Fixed (an answer typed, or a choice's own option) or Formula
// (worked out once when the form opens, with the picker over the questions before this one and the dates). Switching
// clears the value, so a formula never sits in a fixed box. A question that takes no default has no box.
const takesDefault = computed(() => field.value !== null && !TAKES_NO_DEFAULT.has(field.value.field_type));
const defaultReferences = computed(() => (field.value === null ? [] : referenceCandidates(referenceSource.value, { grammar: 'expression', ownKey: field.value.key, earlierOnly: true })));
const defaultKindOptions = [{ value: 'fixed', label: 'Fixed' }, { value: 'formula', label: 'Formula' }];
const defaultChoices = computed<EnumOption[] | null>(() => {
    const current = field.value;
    if (current === null) return null;
    if (current.field_type === 'yes_no') return [{ value: 'yes', label: 'Yes' }, { value: 'no', label: 'No' }];
    const options = current.config.options;
    if (!['single_select', 'dropdown', 'likert_scale'].includes(current.field_type) || choiceSourceOf(current.config) !== 'typed' || !Array.isArray(options) || options.length === 0) return null;

    return (options as Array<{ value: string; label?: string }>).map((option) => ({ value: option.value, label: option.label || option.value }));
});
function setDefaultKind(kind: string): void {
    const target = field.value;
    if (!target) return;
    target.default_value_is_expression = kind === 'formula';
    target.default_value = null;
    props.store.touch(target.uid, 'field');
}

function setField<K extends keyof LocalField>(key: K, value: LocalField[K]): void {
    const target = field.value;
    if (!target) return;
    target[key] = value;
    props.store.touch(target.uid, 'field');
}
/** Several config keys as ONE edit — one save, one undo step (the calculation editor's patches). */
function patchConfig(patch: Record<string, unknown>): void {
    const target = field.value;
    if (!target) return;
    // M185 (`R-7418e6bd`): the store's one config write, which the Preview's grid editing shares — debounced here.
    props.store.setFieldConfig(target.uid, patch);
}
function setConfig(key: string, value: unknown): void {
    patchConfig({ [key]: value });
}
/**
 * An emptied list REMOVES the key rather than saving `[]`: a note with no `content` is today's one-line note, and
 * the absence is what every reader of the config already treats as "no blocks".
 */
function setContent(blocks: ContentBlock[]): void {
    const target = field.value;
    if (!target) return;
    if (blocks.length > 0) {
        setConfig('content', blocks);
        return;
    }
    const { content: _removed, ...rest } = target.config;
    target.config = rest;
    props.store.touch(target.uid, 'field');
}
function setValidations(value: BuilderValidation[]): void {
    setField('validations', value);
}

/*
|--------------------------------------------------------------------------
| Increment M116 — "Required when…" on the Basics tab.
|
| ⛔ CHOOSING `Conditional` USED TO DO NOTHING AT ALL. `SemanticValidator::requiredState()` honours the mode
| only through a `required_if` / `required_with` unit, and with none it falls out as OPTIONAL in silence —
| so the segmented control wrote a setting no engine acted on, and the editor it looked like it should open
| (Advanced → `ConditionEditor`) writes `relevant_expression`, which HIDES a field rather than requiring it.
|
| ⛔ AND THE ROW'S PRESCRIPTION — "reuse `ConditionRow.vue` directly" — IS WRONG, MEASURED. That component
| is bound to the `relevant_expression` AST: its props and emits are `Condition` values, its subject side
| offers count and literal operands a `required_if` cannot use, and its operator vocabulary diverges from
| the stored `ComparisonOperator` in both directions. `ValidationEditor` is the component that already
| renders this exact row, so the reveal mounts a second, restricted instance of it.
|
| ⛔ ONE ARRAY, TWO SURFACES, AND THE PARTITION IS WHAT KEEPS THEM HONEST. `ValidationEditor` emits a WHOLE
| fresh array, so handing this instance's output straight to `setValidations` would delete every rule the
| Validation tab owns. `setRequiredRules` substitutes POSITIONALLY instead: each row the Basics surface does
| not own keeps its index, so the Validation tab does not reshuffle under the author while they edit here.
| The two are never mounted at once (the tabs are `v-if`-switched) and both read the same reactive array, so
| a tab switch re-derives from truth rather than from a copy.
|--------------------------------------------------------------------------
*/

/** The rule kinds that can make a field required — transmitted, never a literal pair of names here. */
const requiredRuleTypes = computed<string[]>(() =>
    enums.validation_rule_types.filter((rule) => rule.governs_requiredness).map((rule) => rule.value),
);

/**
 * ⚠️ `expression === null` IS TESTED FIRST, MIRRORING `SemanticValidator::family()`. A raw-expression row
 * carries a null `rule_type` and is classified by its expression, never by the rule column.
 */
function isRequiredRule(row: BuilderValidation): boolean {
    return row.expression === null && row.rule_type !== null && requiredRuleTypes.value.includes(row.rule_type);
}

const requiredRules = computed<BuilderValidation[]>(() => (field.value?.validations ?? []).filter(isRequiredRule));

const isConditionalRequired = computed<boolean>(
    () => field.value?.is_required === REQUIRED_MODE_CONDITIONAL && valueShape.value !== SHAPE_NO_ANSWER,
);

function setRequiredRules(next: BuilderValidation[]): void {
    const current = field.value?.validations ?? [];
    const merged: BuilderValidation[] = [];
    let cursor = 0;

    for (const row of current) {
        if (isRequiredRule(row)) {
            // A slot this surface owns: take the next edited row, or drop the slot when one was removed.
            if (cursor < next.length) merged.push(next[cursor++]);
        } else {
            merged.push(row);
        }
    }
    // Anything left over is a rule the author just added here.
    while (cursor < next.length) merged.push(next[cursor++]);

    setValidations(merged.map((row, i) => ({ ...row, sequence: i })));
}
/**
 * M249 (`D233`): the name a newly ticked "Starts a chapter" begins with — the section's title without any piped answer
 * (a chapter name is plain text, and the save refuses `${…}`), cut to the 60 characters a chapter name may hold.
 */
function chapterSeed(title: string): string {
    const plain = title.replace(/\$\{[^}]*\}/g, '').replace(/\s+/g, ' ').trim().slice(0, 60).trim();

    return plain === '' ? 'Chapter' : plain;
}
function setSection<K extends keyof LocalSection>(key: K, value: LocalSection[K]): void {
    const target = section.value;
    if (!target) return;
    target[key] = value;
    props.store.touch(target.uid, 'section');
}
function reparent(sectionId: string): void {
    if (field.value) props.store.moveFieldToSection(field.value.uid, sectionId || null);
}

// One-click save to the question library (Increment G9b): the server names the item from the field label.
function saveToLibrary(): void {
    if (field.value) void props.store.saveFieldToLibrary(field.value.uid);
}

// M170 (`R-fdc743ab`, `R-76474e31`): an edit whose save failed with nothing to correct — the network, an ended session — is
// sent again from the alert. Absent from a test double, which reads as nothing to retry.
const hasUnsaved = props.store.hasUnsaved;

function retry(): void {
    void props.store.retryUnsaved();
}

watch(librarySaved, (value) => {
    if (value !== null) {
        setTimeout(() => {
            librarySaved.value = null;
        }, 2500);
    }
});

// M243 (`R-1da063f4`): the answer limits a question's type takes, at the top of its Validation tab — words or choices, by
// the server's lists (`word_limit_types`, `choice_limit_types`), never a list kept here.
const answerLimitKind = computed<'words' | 'choices' | null>(() => {
    const type = field.value?.field_type;
    if (type === undefined) return null;
    if (enums.word_limit_types?.includes(type)) return 'words';
    if (enums.choice_limit_types?.includes(type)) return 'choices';
    return null;
});
function answerLimit(end: 'min' | 'max'): number | null {
    const raw = answerLimitKind.value === null ? null : field.value?.config[`${end}_${answerLimitKind.value}`];
    return typeof raw === 'number' ? raw : null;
}

</script>

<template>
    <div class="config">
        <!-- ⚠️ A SIBLING OF BOTH BRANCHES, NOT A CHILD OF THE EDITOR ONE (J7). This alert used to live inside
             the `v-else` below, so it rendered ONLY when a field or section was selected — and selection goes
             null on exactly the paths most likely to fail: a delete that succeeds clears it, and a form with
             no fields starts with nothing selected. A failed write in that state was reported NOWHERE in the
             client. Hoisted, it is the assertive half of the pair whose polite half is the toolbar's status
             line; both now read one source of truth in the store.

             Above the strip, not between the strip and its own panel. A save failure is about the pane
             rather than about the selected tab, and wedging it into the tab-to-panel gap was the one
             place it could not belong. -->
        <div v-if="leadLine || saveIssues.length > 0 || otherRefusals.length > 0" :key="failureKey" class="config__error" role="alert">
            <p v-if="leadLine">{{ leadLine }}</p>
            <MdsButton v-if="hasUnsaved" class="config__retry" size="sm" variant="secondary" @click="retry">Retry</MdsButton>
            <ul v-if="saveIssues.length > 0 || otherRefusals.length > 0">
                <li v-for="issue in saveIssues" :key="issue">{{ issue }}</li>
                <li v-for="other in otherRefusals" :key="other.uid" data-other-refusal>
                    <MdsButton size="sm" variant="tertiary" @click="openRefusal(other.uid)">“{{ other.name }}”</MdsButton>
                    was not saved. {{ other.reasons }}
                </li>
            </ul>
        </div>

        <div v-if="!field && !section" class="config__empty">
            <p>Select a field or section to configure it.</p>
        </div>

        <template v-else>
            <MdsTabs
                :items="tabs"
                :model-value="activeTab"
                ariaLabel="Configuration sections"
                @update:model-value="activeTab = $event"
            >
                <!-- ── Field editor ─────────────────────────────────────────── -->
                <template v-if="field">
                    <template v-if="activeTab === 'basics'">
                        <FieldTypeControl :store="store" />
                        <MdsFormField label="Label" :help="field.field_type === 'note' ? NOTE_LABEL_HELP : undefined" :error="fieldSaveErrors.inline.label" v-slot="{ id, describedby, invalid }">
                            <!-- M176 (`R-923c5041`): a long question is read whole — the box grows with it; one line of text, so
                                 Enter adds no break and a pasted one becomes a space; the label's 500 counted near the end. -->
                            <ReferenceInput
                                :id="id" :candidates="fieldTextReferences"
                                :describedby="describedby"
                                :invalid="invalid"
                                autosize
                                :maxlength="LABEL_MAX"
                                :count-from="LABEL_COUNT_FROM"
                                :model-value="field.label"
                                @keydown.enter.prevent
                                @update:model-value="setField('label', oneLine($event))"
                            />
                        </MdsFormField>
                        <!-- M180 (`R-f77aa45d`): Type, Build it / Formula and the formula — CalculationEditor.vue. -->
                        <CalculationEditor
                            v-if="isCalculated"
                            :key="field.uid"
                            :config="field.config"
                            :questions="calculationQuestions"
                            :candidates="formulaReferences"
                            :formula-error="fieldSaveErrors.inline['config.calculated_formula']"
                            :places-error="fieldSaveErrors.inline['config.decimal_places']"
                            :unit-error="fieldSaveErrors.inline['config.duration_unit']"
                            @patch="patchConfig($event)"
                        />
                        <MdsFormField label="Help text" :error="fieldSaveErrors.inline.hint" v-slot="{ id, describedby, invalid }">
                            <ReferenceInput
                                :id="id" :describedby="describedby" :invalid="invalid" :candidates="fieldTextReferences"
                                :model-value="field.hint ?? ''"
                                :rows="2"
                                @update:model-value="setField('hint', $event || null)"
                            />
                        </MdsFormField>
                        <MdsFormField v-if="!isCalculated" label="Placeholder" :help="field.field_type === 'dropdown' ? 'Shown in the box before a choice is made, in place of “Select an option”.' : undefined" :error="fieldSaveErrors.inline.placeholder" v-slot="{ id, describedby, invalid }">
                            <ReferenceInput
                                single-line :id="id" :describedby="describedby" :invalid="invalid" :candidates="fieldTextReferences"
                                :model-value="field.placeholder ?? ''"
                                @update:model-value="setField('placeholder', $event || null)"
                            />
                        </MdsFormField>
                        <SuggestionsEditor v-if="field.field_type === 'short_text'" :config="field.config" :sources="choiceSources" :form-id="store.formId" @update:config="field.config = $event; props.store.touch(field.uid, 'field')" />
                        <p v-if="neverShown && !isCalculated" class="config__note" data-never-required>
                            Respondents never see this question, so it is never required. Change that under Show to respondents on the
                            Advanced tab.
                        </p>
                        <div v-if="!isCalculated && !neverShown" class="config__group">
                            <span class="config__group-label">Requiredness</span>
                            <MdsSegmentedControl
                                :model-value="field.is_required"
                                :options="requiredOptions"
                                ariaLabel="Requiredness"
                                @update:model-value="setField('is_required', $event)"
                            />

                            <fieldset v-if="isConditionalRequired" class="config__when">
                                <legend class="config__when-legend">Required when…</legend>
                                <ValidationEditor
                                    :validations="requiredRules" :field-validations="field.validations" combinator-family="required"
                                    :rule-types="enums.validation_rule_types"
                                    :operators="enums.comparison_operators"
                                    :value-shape="valueShape"
                                    :comparable-fields="comparableFields"
                                    :restrict-to-rule-types="requiredRuleTypes"
                                    add-label="Add condition"
                                    empty-text="No condition yet — this question stays optional until you add one."
                                    @update:validations="setRequiredRules"
                                />
                                <p class="config__when-note">These also appear on the Validation tab.</p>
                            </fieldset>
                        </div>
                    </template>

                    <template v-else-if="activeTab === 'options'">
                        <LinkedChoicesEditor v-if="enums.linked_choice_types?.includes(field.field_type)" :config="field.config" :sources="choiceSources" :filter-sources="props.store.linkableSources" :form-id="store.formId" :field-type="field.field_type" @update:config="field.config = $event; props.store.touch(field.uid, 'field')" /><ChoicesEditor v-if="choiceSourceOf(field.config) === 'typed'" :options="choices" :allow-short-label="enums.short_label_types?.includes(field.field_type) === true" :allow-exclusive="enums.choice_limit_types?.includes(field.field_type) ?? false" @update:options="setConfig('options', $event)" /><OtherSpecifyControl :store="props.store" />
                        <MdsFormField
                            v-if="layoutOptions.length > 0"
                            label="Choice layout"
                            help="How the choices are arranged on the form. Side by side and in columns suit short choices."
                            :error="fieldSaveErrors.inline.appearance"
                            v-slot="{ id, describedby, invalid }"
                        >
                            <MdsSelect
                                :id="id" :describedby="describedby" :invalid="invalid"
                                :model-value="field.appearance ?? ''"
                                :options="layoutSelectOptions"
                                @update:model-value="setField('appearance', $event || null)"
                            />
                        </MdsFormField>
                    </template>

                    <template v-else-if="activeTab === 'cascading'">
                        <CascadingEditor
                            :levels="cascadeLevels"
                            :options="cascadeOptions"
                            :form-id="store.formId"
                            :psgc="props.store.psgc"
                            :skip-single="field.config.skip_single_choice_levels === true"
                            :sources="props.store.linkableSources"
                            @update:levels="setConfig('levels', $event)"
                            @update:options="setConfig('options', $event)"
                            @patch="patchConfig($event)"
                        />
                    </template>

                    <template v-else-if="activeTab === 'grid' && configEditor === 'matrix'">
                        <MatrixEditor :config="field.config" :sources="choiceSources" :form-id="store.formId" @update:config="field.config = $event; props.store.touch(field.uid, 'field')"
                            :catalogue="catalogue" :references="formulaReferences" :palette="props.store.palette.flatMap((g) => g.types)" :named-by="gridNamedBy"
                            :rows="gridRows"
                            :columns="gridColumns"
                            :cells="gridCells"
                            :layout="gridLayout"
                            @update:rows="setConfig('rows', $event)"
                            @update:columns="setConfig('columns', $event)"
                            @update:cells="setConfig('cells', $event)"
                            @update:layout="setConfig('layout', $event)"
                        />
                    </template>

                    <template v-else-if="activeTab === 'grid'">
                        <LikertMatrixEditor :config="field.config" :sources="choiceSources" :form-id="store.formId" @update:config="field.config = $event; props.store.touch(field.uid, 'field')"
                            :catalogue="catalogue" :references="formulaReferences" :named-by="gridNamedBy"
                            :rows="gridRows"
                            :columns="gridColumns"
                            :layout="gridLayout"
                            @update:rows="setConfig('rows', $event)"
                            @update:columns="setConfig('columns', $event)"
                            @update:layout="setConfig('layout', $event)"
                        />
                    </template>

                    <template v-else-if="activeTab === 'geo'">
                        <GeoEditor
                            :field-type="field.field_type"
                            :capture-altitude="geoCaptureAltitude"
                            :accuracy-threshold="geoAccuracyThreshold"
                            :default-center="geoDefaultCenter"
                            :default-zoom="geoDefaultZoom"
                            @update:captureAltitude="setConfig('capture_altitude', $event)"
                            @update:accuracyThreshold="setConfig('accuracy_threshold', $event)"
                            @update:defaultCenter="setConfig('default_center', $event)"
                            @update:defaultZoom="setConfig('default_zoom', $event)"
                        />
                    </template>

                    <template v-else-if="activeTab === 'media'">
                        <MediaEditor
                            :field-type="field.field_type"
                            :accepted-types="mediaAcceptedTypes"
                            :max-file-size-bytes="mediaMaxFileSizeBytes"
                            :max-count="mediaMaxCount"
                            :min-count="mediaMinCount"
                            :capture-source="mediaCaptureSource"
                            @update:acceptedTypes="setConfig('accepted_types', $event)"
                            @update:maxFileSizeBytes="setConfig('max_file_size_bytes', $event)"
                            @update:maxCount="setConfig('max_count', $event)"
                            @update:minCount="setConfig('min_count', $event)"
                            @update:captureSource="setConfig('capture_source', $event)"
                        />
                    </template>

                    <template v-else-if="activeTab === 'prefill'">
                        <PrefillEditor
                            :field-key="field.key"
                            :source="prefillSource"
                            :url-param="prefillUrlParam"
                            :default-value="field.default_value"
                            @update:source="setConfig('prefill_source', $event)"
                            @update:urlParam="setConfig('url_param', $event)"
                            @update:defaultValue="setField('default_value', $event)"
                        />
                    </template>

                    <template v-else-if="activeTab === 'content'">
                        <ContentBlocksEditor :blocks="contentBlocks" :form-id="store.formId" @update:blocks="setContent" />
                    </template>

                    <template v-else-if="activeTab === 'validation'">
                        <AnswerLimitsEditor
                            v-if="answerLimitKind"
                            :kind="answerLimitKind"
                            :min="answerLimit('min')"
                            :max="answerLimit('max')"
                            @update:min="setConfig(`min_${answerLimitKind}`, $event)"
                            @update:max="setConfig(`max_${answerLimitKind}`, $event)"
                        />
                        <ValidationEditor
                            :validations="field.validations" combinator-family="constraint"
                            :rule-types="enums.validation_rule_types"
                            :operators="enums.comparison_operators"
                            :value-shape="valueShape"
                            :comparable-fields="comparableFields" :references="formulaReferences"
                            @update:validations="setValidations"
                        />
                    </template>

                    <template v-else-if="activeTab === 'advanced'">
                        <MdsFormField label="Field key" help="This question's short name in exports, formulas and conditions. Lowercase letters, numbers and _ only." :error="fieldSaveErrors.inline.key" v-slot="{ id, describedby, invalid }">
                            <MdsTextInput
                                :id="id"
                                :describedby="describedby" :invalid="invalid"
                                :model-value="field.key"
                                @update:model-value="setField('key', $event)"
                            />
                        </MdsFormField>
                        <div v-if="keyClash" class="config__kept" data-key-clash role="status">
                            <p class="config__kept-text">
                                Used by “{{ keyClash.holder }}”. It will be saved as <code>{{ keyClash.free }}</code>.
                            </p>
                            <MdsButton size="sm" variant="secondary" @click="setField('key', keyClash.free)">Use {{ keyClash.free }}</MdsButton>
                        </div>
                        <p v-else-if="keyNotice" class="config__kept-text" data-key-notice role="status">
                            “{{ keyNotice.wanted }}” is used by another question or section, so this one was saved as “{{ keyNotice.kept }}”.
                        </p>
                        <div v-if="carryLines.length > 0" class="config__kept" data-carry-notice role="status">
                            <p v-for="line in carryLines" :key="line" class="config__kept-text">{{ line }}</p>
                        </div>
                        <MdsFormField label="Section" v-slot="{ id }">
                            <MdsSelect
                                :id="id"
                                :model-value="field.form_section_id ?? ''"
                                :options="sectionOptions"
                                @update:model-value="reparent($event)"
                            />
                        </MdsFormField>
                        <fieldset v-if="!showModeFixed(field.field_type)" class="config__show" data-show-to-respondents>
                            <legend class="config__group-label">Show to respondents</legend>
                            <div class="config__show-options">
                                <MdsRadio
                                    v-for="option in SHOW_OPTIONS"
                                    :key="option.value"
                                    :model-value="showMode"
                                    :value="option.value"
                                    :label="option.label"
                                    :name="`show-${field.uid}`"
                                    @update:model-value="setShowMode"
                                />
                            </div>
                            <p v-if="showMode === 'never' && field.relevant_expression" class="config__when-note">
                                Its condition below is kept. Choose Only when… to use it again.
                            </p>
                        </fieldset>
                        <ConditionEditor
                            :key="`field-${field.uid}-${conditionMount}`"
                            :expression="field.relevant_expression"
                            :catalogue="catalogue" :references="formulaReferences"
                            legend="Show this question only when…"
                            @update:expression="setField('relevant_expression', $event)"
                        />
                        <div v-if="layoutOptions.length === 0 && keptAppearance !== null" class="config__kept" data-kept-appearance>
                            <p class="config__kept-text">
                                Appearance <code>{{ keptAppearance }}</code> is kept from an earlier setting or an import. It
                                goes back out in XLSForm exports and does not change how this form looks.
                            </p>
                            <MdsButton size="sm" variant="secondary" @click="setField('appearance', null)">Remove appearance</MdsButton>
                        </div>
                        <div v-if="takesDefault" class="config__default">
                            <MdsSegmentedControl
                                compact
                                :model-value="field.default_value_is_expression ? 'formula' : 'fixed'"
                                :options="defaultKindOptions"
                                ariaLabel="Default value kind"
                                @update:model-value="setDefaultKind($event)"
                            />
                            <MdsFormField
                                label="Default value"
                                :help="field.default_value_is_expression ? 'Worked out once, when the form opens. Click Insert a question, or type @, to use an earlier answer or a date.' : 'Filled in when the form opens. The respondent can change it.'"
                                :error="fieldSaveErrors.inline.default_value"
                                v-slot="{ id, describedby, invalid }"
                            >
                                <ReferenceInput
                                    v-if="field.default_value_is_expression"
                                    :id="id" :describedby="describedby" :invalid="invalid" :candidates="defaultReferences" :rows="2"
                                    :model-value="field.default_value ?? ''" placeholder="e.g. today()"
                                    @update:model-value="setField('default_value', $event || null)"
                                />
                                <MdsSelect
                                    v-else-if="defaultChoices !== null"
                                    :id="id" :describedby="describedby" :invalid="invalid" :options="defaultChoices" placeholder="No default"
                                    :model-value="field.default_value ?? ''"
                                    @update:model-value="setField('default_value', $event || null)"
                                />
                                <MdsTextInput
                                    v-else
                                    :id="id" :describedby="describedby" :invalid="invalid"
                                    :model-value="field.default_value ?? ''"
                                    @update:model-value="setField('default_value', $event || null)"
                                />
                            </MdsFormField>
                        </div>
                        <div class="config__checks">
                            <MdsCheckbox
                                :model-value="field.is_pii"
                                label="Contains personal data (PII)"
                                @update:model-value="setField('is_pii', $event)"
                            />
                            <MdsCheckbox
                                :model-value="field.is_sensitive"
                                label="Sensitive"
                                @update:model-value="setField('is_sensitive', $event)"
                            />
                            <MdsCheckbox
                                :model-value="field.is_queryable"
                                label="Indexed for reporting"
                                @update:model-value="setField('is_queryable', $event)"
                            />
                        </div>
                        <MdsFormField v-if="field.is_queryable" label="Indexed data type" :error="fieldSaveErrors.inline.indexed_data_type" v-slot="{ id, describedby, invalid }">
                            <MdsSelect
                                :id="id" :describedby="describedby" :invalid="invalid"
                                :model-value="field.indexed_data_type ?? ''"
                                :options="enums.indexed_data_types"
                                placeholder="Choose a type"
                                @update:model-value="setField('indexed_data_type', $event || null)"
                            />
                        </MdsFormField>

                        <!-- Save this field to the reusable question library (Increment G9b) — one click; the item
                             is named from the label and appears in the left-pane Library. Gated on the plan
                             (M90) the same way Builder.vue gates the Fields⇄Library toggle: the route refuses
                             it either way, this only spares the click. -->
                        <div v-if="feature('field_library')" class="config__library">
                            <MdsButton
                                variant="secondary"
                                icon-left="plus"
                                :disabled="saving"
                                @click="saveToLibrary"
                            >
                                Save to library
                            </MdsButton>
                            <p v-if="librarySaved" class="config__library-note" role="status" aria-live="polite">
                                Saved “{{ librarySaved }}” to your library.
                            </p>
                        </div>
                    </template>

                    <template v-else-if="activeTab === 'history'">
                        <FieldHistory :store="store" :field="field" :words="historyWords" />
                    </template>
                </template>

                <!-- ── Section editor ───────────────────────────────────────── -->
                <template v-else-if="section">
                    <template v-if="activeTab === 'basics'">
                        <MdsFormField label="Section title" v-slot="{ id }">
                            <ReferenceInput single-line :id="id" :candidates="sectionTextReferences" :model-value="section.label" @update:model-value="setSection('label', $event)" />
                        </MdsFormField>
                        <!-- M249 (`progress-chapters`, `D233`): the page's short name on the progress bar, and the chapter it starts. -->
                        <MdsFormField label="Progress label" help="A short name for this page on the progress bar, shown there instead of the title. Leave it empty to use the title." v-slot="{ id, describedby }">
                            <MdsTextInput :id="id" :describedby="describedby" :model-value="section.progress_label ?? ''" data-section-progress-label @update:model-value="setSection('progress_label', $event === '' ? null : $event)" />
                        </MdsFormField>
                        <MdsCheckbox :model-value="section.chapter != null" label="Starts a chapter" data-section-starts-chapter @update:model-value="setSection('chapter', $event ? chapterSeed(section.label) : null)" />
                        <MdsFormField v-if="section.chapter != null" label="Chapter name" help="Shown on the progress bar. The pages after this one belong to this chapter until the next page that starts one. Plain words only." v-slot="{ id, describedby }">
                            <MdsTextInput :id="id" :describedby="describedby" :model-value="section.chapter" data-section-chapter @update:model-value="setSection('chapter', $event)" />
                        </MdsFormField>
                        <MdsFormField label="Section key" help="This section's short name in exports and conditions. Lowercase letters, numbers and _ only." v-slot="{ id, describedby }">
                            <MdsTextInput
                                :id="id"
                                :describedby="describedby"
                                :model-value="section.key"
                                @update:model-value="setSection('key', $event)"
                            />
                        </MdsFormField>
                        <div v-if="sectionKeyClash" class="config__kept" data-key-clash role="status">
                            <p class="config__kept-text">
                                Used by “{{ sectionKeyClash.holder }}”. It will be saved as <code>{{ sectionKeyClash.free }}</code>.
                            </p>
                            <MdsButton size="sm" variant="secondary" @click="setSection('key', sectionKeyClash.free)">Use {{ sectionKeyClash.free }}</MdsButton>
                        </div>
                        <p v-else-if="sectionKeyNotice" class="config__kept-text" data-key-notice role="status">
                            “{{ sectionKeyNotice.wanted }}” is used by another question or section, so this one was saved as “{{ sectionKeyNotice.kept }}”.
                        </p>
                        <div v-if="sectionCarryLines.length > 0" class="config__kept" data-carry-notice role="status">
                            <p v-for="line in sectionCarryLines" :key="line" class="config__kept-text">{{ line }}</p>
                        </div>
                        <MdsFormField label="Description" v-slot="{ id }">
                            <ReferenceInput
                                :id="id" :candidates="sectionTextReferences"
                                :model-value="section.description ?? ''"
                                :rows="2"
                                @update:model-value="setSection('description', $event || null)"
                            />
                        </MdsFormField>
                    </template>

                    <template v-else-if="activeTab === 'advanced'">
                        <MdsCheckbox
                            :model-value="section.is_repeatable"
                            label="Repeatable group"
                            @update:model-value="setSection('is_repeatable', $event)"
                        />
                        <div v-if="section.is_repeatable" class="config__row">
                            <MdsFormField label="Min instances" v-slot="{ id }">
                                <MdsNumberInput
                                    :id="id"
                                    :model-value="section.min_instances"
                                    :min="0"
                                    @update:model-value="setSection('min_instances', $event)"
                                />
                            </MdsFormField>
                            <MdsFormField label="Max instances" v-slot="{ id }">
                                <MdsNumberInput
                                    :id="id"
                                    :model-value="section.max_instances"
                                    :min="0"
                                    @update:model-value="setSection('max_instances', $event)"
                                />
                            </MdsFormField>
                        </div><RepeatLayoutSelect v-if="section.is_repeatable" :layout="section.repeat_layout" :members="props.store.fields.value.filter((f) => f.form_section_id === section?.id).sort((a, b) => a.sequence - b.sequence)" :palette="props.store.palette" @update:layout="setSection('repeat_layout', $event)" /><MdsCheckbox :model-value="section.page_width === 'wide'" label="Wide page — for big tables" data-section-page-width @update:model-value="setSection('page_width', $event ? 'wide' : null)" /><p class="config__note" data-section-page-width-note>While this section is on screen the page uses the whole width of a big screen, so a wide grid is drawn as a table. Phones, and the Preview pane here, are unchanged.</p>
                        <ConditionEditor
                            :key="`section-${section.uid}`"
                            :expression="section.relevant_expression"
                            :catalogue="catalogue" :references="formulaReferences"
                            legend="Show this section only when…"
                            @update:expression="setSection('relevant_expression', $event)"
                        />
                    </template>

                    <!-- M281 (`R-ed3b1699`): a section's history, as a question's; `historyWords` names its condition's questions. -->
                    <template v-else-if="activeTab === 'history'">
                        <FieldHistory :store="store" :section="section" :words="historyWords" />
                    </template>
                </template>
            </MdsTabs>
        </template>
    </div>
</template>

<style scoped>
.config {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-4);
    padding: var(--mds-space-4);
    height: 100%;
    overflow-y: auto;
}

.config__empty {
    margin: auto;
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-md-font-size);
    text-align: center;
}

/*
 * `.config__tabs`, `.config__tab` and `.config__panel` are DELETED, not left behind — a migration removes
 * the old scoped CSS with the markup, or dead rules for an element that is no longer on the page read to
 * the next author as a component still in use (DSR §3.4's own as-built rule, learned twice on breadcrumbs).
 *
 * Three defects went with them, and none was cosmetic. The selected tab's 2px underline was
 * `action-primary-bg` — a FILL, guaranteed only against the text printed on it, on a non-text indicator
 * that owes 3:1 against the surface behind it; the same substitution J2a measured on MdsTabNav and J4a
 * measured on the personalization accent bar. The panel carried a tabindex of 0 while being full of form
 * controls, which the APG reserves for panels holding nothing focusable, so it was a redundant stop in the
 * app's tightest pane. And it then suppressed its own focus ring, so the stop it had just minted was
 * invisible to whoever landed on it.
 */

.config__error {
    margin: 0;
    padding: var(--mds-space-2) var(--mds-space-3);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-sunken);
    color: var(--mds-color-danger-text);
    font-size: var(--mds-type-body-sm-font-size);
}

.config__show {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    margin: 0;
    padding: 0;
    border: 0;
}

.config__show > legend {
    padding: 0;
}

.config__show-options {
    display: flex;
    flex-wrap: wrap;
    gap: var(--mds-space-2) var(--mds-space-4);
}

.config__note {
    margin: 0;
    padding: var(--mds-space-2) var(--mds-space-3);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-sunken);
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-sm-font-size);
}

.config__group {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
}

/* D28 guards this spill at the host, and the affordance that works is the WRAP — not the
   `min-width: 0; max-width: 100%` D28 first illustrated, which is inert here. This host is a flex
   COLUMN, so the control is already exactly container-width; what overflows is the control's own
   flex LINE, whose `__seg` carries `min-width: auto` and never shrinks below its longest word plus
   its padding. `.config` is `overflow-y: auto`, so the spill became a real horizontal scrollbar that
   the document-level overflow assertion files as `absorbed` and never reports. */
.config__group .mds-segmented {
    flex-wrap: wrap;
}

.config__group-label {
    font-size: var(--mds-type-label-font-size);
    font-weight: var(--mds-font-weight-medium);
    color: var(--mds-color-text-body);
}

/* M116 — the "Required when…" reveal. `min-width: 0` for the same reason the segmented control above
   wraps: this column is `overflow-y: auto`, so anything that refuses to shrink becomes a real horizontal
   scrollbar rather than a clipped edge, and a fieldset's default `min-width: min-content` refuses. */
.config__when {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    padding: 0;
    border: 0;
    min-width: 0;
    margin-top: var(--mds-space-2);
}

/* Copied verbatim from `ConditionEditor.vue`'s `.cond__legend`, which the builder axe scan already covers
   on the Advanced tab — this one is not scanned (no spec drives the segmented control to Conditional
   mid-loop), so matching an already-proved set of tokens is what stands in for the scan. */
.config__when-legend {
    padding: 0;
    margin-bottom: var(--mds-space-1);
    font-size: var(--mds-type-body-sm-font-size);
    font-weight: var(--mds-font-weight-medium);
    color: var(--mds-color-text-body);
}

/* ⚠️ `text-secondary`, NOT `text-muted`: the latter is not a token in this design system — it exists in two
   places in the tree and one of them is a comment saying so — and an undefined custom property silently
   inherits rather than erroring, so the note would have rendered at body colour and nothing would have said. */
.config__when-note {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    color: var(--mds-color-text-secondary);
}

.config__checks {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
}
/* M180: the Default value — its Fixed · Formula switch above its box. */
.config__default {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
}

/* Save-to-library affordance (Increment G9b) — set off from the field settings above it. */
.config__library {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    margin-top: var(--mds-space-3);
    padding-top: var(--mds-space-3);
    border-top: 1px solid var(--mds-color-border-default);
}

.config__library-note {
    margin: 0;
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-sm-font-size);
}

.config__row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--mds-space-3);
}

/* M128 (`R-d001de0c`): the alert now holds the save sentence and, under it, every refused setting the panel
   cannot mark in place. Appended at the end because this stylesheet is cited by line from the backlog. */
.config__error p,
.config__error ul {
    margin: 0;
}

.config__retry {
    margin-top: var(--mds-space-2);
}

.config__error ul {
    padding-left: var(--mds-space-4);
}

/* M130 (`R-6c76bed2`): an appearance the type has no layout setting for, shown as kept rather than editable.
   `text-secondary` for the same reason `.config__when-note` gives; the column is `overflow-y: auto`, so the
   value wraps rather than pushing a horizontal scrollbar. */
.config__kept {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: var(--mds-space-2);
    min-width: 0;
}

.config__kept-text {
    margin: 0;
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-sm-font-size);
    overflow-wrap: anywhere;
}
</style>
