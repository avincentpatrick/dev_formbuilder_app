<script setup lang="ts">
/**
 * Config sub-editor for a field's validation rules (data-dictionary §6). Each row is EITHER a structured
 * rule (type + optional operator + value) OR a free-text expression — mirroring the DB's expression-XOR-
 * rule_type CHECK. Expressions are persisted UNVALIDATED here; the expression engine (ADR-0004) evaluates
 * them later. Emits a fresh array on every change so the store records one debounced history entry.
 *
 * ⛔ WHAT M115 CHANGED, AND WHY IT IS NOT A DISPLAY TWEAK. This editor used to offer all eleven rule types
 * and all eight operators to all thirty-one field types, labelled `Gt` / `Lte` / `Neq`. Since M113 the
 * publish gate REFUSES the combinations that cannot work — `min_value` on a date fails closed, making the
 * field unanswerable — so the editor was inviting an author to build exactly the form that would then be
 * refused. It now offers what the field's `ValueShape` can actually take, from the same table the gate
 * refuses on (`ValueShape::allows()`, shipped through `BuilderPresenter::enums()` as `shapes`).
 *
 * ⛔ AND THE OPERATOR IS FILTERED BY THE *RELATED* FIELD, NOT THIS ONE. Measured at both lowerings: the
 * `operator` column is read only by the four conditional rule types, where it compares the value of the
 * field the rule NAMES (`StructuredRuleLowering::lowerCondition()` → `conditionForOperator()`, and its
 * TypeScript twin). For the other seven it is never read at all. So the control renders only where it is
 * read, and its options come from the compared field's shape.
 *
 * ⛔ THE FOUR CONDITIONAL RULES WERE UNCOMPLETABLE HERE BEFORE THIS INCREMENT. The compared-field input was
 * gated on a client-side literal naming `greater_than_field` / `less_than_field` only — so an author could
 * pick "Required when a condition holds" and had nowhere to say WHICH question. The rule then saved, passed
 * publish, and threw `missing_related_field` at evaluation, which the respondent met as a generic failure.
 * `ValidationRuleType::takesRelatedField()` replaces that literal; the publish-gate half is filed.
 *
 * ⚠️ NOTHING IS EVER HIDDEN OUT FROM UNDER A SAVED ROW. A value the filters would exclude but the row
 * already holds stays in its own `<select>`, disabled and labelled — because `MdsSelect` is a native
 * `<select>` bound with `:value`, so a model value absent from the options renders BLANK and the author
 * would be editing a rule they cannot see. Same posture as `ConditionRow.vue`'s disabled `selected()`
 * options, and the same reason.
 *
 * M269 (`R-33c044d2`) — GROUPS INSIDE THE LIST. "Add group" makes a box of rules with its own all/any choice, beside
 * single rules, so "(A and B) or C" can be built. `rule-grouping.ts` says why groups sit under the family's default
 * and what each change writes; this file only draws `layoutOf()` and routes every click through that module. Each
 * item of the layout is one wrapper, so a rule row is written once whether or not it is in a group.
 */
import { MdsButton, MdsCallout, MdsFormField, MdsIconButton, MdsSelect, MdsTextInput } from '@meridian/design-system';
import { computed } from 'vue';
import type { BuilderValidation, ComparableField, EnumOption, OperatorOption, RuleTypeOption } from './types';
import { isNoNegativesRule, NEGATIVE_FLOOR_RULE, NO_NEGATIVES_LABEL } from './field-conversion';
import { mayCompare, operatorReads, repointPatch, ruleChangePatch } from './validation-options';
import ReferenceInput from './ReferenceInput.vue';
import type { ReferenceCandidate } from './reference-candidates';
import {
    FAMILY_DEFAULT,
    addGroup,
    addToGroup,
    applyCombinator,
    combinatorOf,
    describeGrouping,
    familyOf,
    joinFamily,
    layoutOf,
    newGroupCombinator,
    removeRule,
    setGroupCombinator,
    ungroupGroup,
    type Combinator,
    type LayoutItem,
    type RuleFamily,
} from './rule-grouping';

const props = withDefaults(
    defineProps<{
        validations: BuilderValidation[];
        ruleTypes: RuleTypeOption[];
        operators: OperatorOption[];
        /** The OWNING field's `ValueShape` — what may be asserted about the answer this rule constrains. */
        valueShape: string;
        /** Every other field in the draft, for the rules that name one. */
        comparableFields: ComparableField[];
        /** M178 (`R-75719ac4`) — what an Expression rule's "Insert a question" picker offers; none, no picker. */
        references?: ReferenceCandidate[];
        disabled?: boolean;
        /**
         * Narrow this instance to a subset of rule kinds (M116). Undefined — the Validation tab — means
         * every rule the shape allows, which is the behaviour every existing caller gets.
         *
         * ⛔ THIS IS WHY THE BASICS REVEAL IS NOT A SECOND EDITOR. The "Required when…" surface renders the
         * same row as the Validation tab minus the mode switch: the same rule select, the same compared
         * question, the same operator filtered by the RELATED field's shape, the same `is answered`
         * pseudo-option. Duplicating that would duplicate five option-building functions M115 spent an
         * increment establishing, and the two copies would disagree on the first change.
         *
         * Everything follows from the one intersection below: `addRule()`'s seed, `setMode()`'s fallback
         * and the Add button's disabled state all already read `allowedRuleTypes`.
         */
        restrictToRuleTypes?: string[];
        /** The Add button's wording, so a restricted instance can say what it adds. */
        addLabel?: string;
        /** The empty-state sentence. The default describes constraints, which is wrong under a condition. */
        emptyText?: string;
        /**
         * M131 (`R-799d60f5`, `D80`) — which family's all/any switch this instance shows: `required` for the Basics
         * "Required when…" reveal, `constraint` for the Validation tab. Undefined shows none.
         */
        combinatorFamily?: RuleFamily;
        /**
         * The field's WHOLE rule array, when `validations` is a subset (the Basics reveal), so a group reaching into
         * another family is seen and no token another family holds is reused. Defaults to `validations`.
         */
        fieldValidations?: BuilderValidation[];
    }>(),
    {
        addLabel: 'Add rule',
        emptyText: 'No validation rules. Add one to constrain what respondents can enter.',
    },
);

const emit = defineEmits<{ 'update:validations': [value: BuilderValidation[]] }>();

// ── M131 (`R-799d60f5`, `D80`) — one all/any switch per rule list ─────────────────────────────────────────
// `rule-grouping.ts` holds the mapping onto the engines' groups and says why it is a token per row. This block
// only decides what to show and routes every change through that module, touching no other family's rows.

const allRows = computed<BuilderValidation[]>(() => props.fieldValidations ?? props.validations);

const grouping = computed(() =>
    props.combinatorFamily === undefined ? null : describeGrouping(allRows.value, props.combinatorFamily, props.ruleTypes),
);

/**
 * The switch appears once there is something to combine: two or more rules of its family in this list. With groups
 * (M269) the list combines by the family's default, which is said in words rather than offered as a switch.
 */
const showCombinator = computed<boolean>(
    () =>
        props.combinatorFamily !== undefined &&
        grouping.value?.kind !== 'nested' &&
        props.validations.filter((row) => familyOf(row, props.ruleTypes) === props.combinatorFamily).length >= 2,
);

const COMBINE_COPY: Record<RuleFamily, { label: string; all: string; any: string }> = {
    required: { label: 'Required when', all: 'all of these hold', any: 'any of these holds' },
    skip: { label: 'Skipped when', all: 'all of these hold', any: 'any of these holds' },
    constraint: { label: 'The answer must pass', all: 'all of these rules', any: 'any one of these rules' },
};

const combineCopy = computed(() => COMBINE_COPY[props.combinatorFamily ?? 'constraint']);

const combineOptions = computed<EnumOption[]>(() => {
    const family = props.combinatorFamily ?? 'constraint';
    const first: Combinator = FAMILY_DEFAULT[family];
    const second: Combinator = first === 'all' ? 'any' : 'all';

    // The family's default first: it is what the rules already do with no group at all.
    return [first, second].map((value) => ({ value, label: combineCopy.value[value] }));
});

// ── M269 (`R-33c044d2`) — groups inside the list ─────────────────────────────────────────────────────────────

/** "Required when any of these holds" — what a list with groups means, said once above it. */
const defaultSentence = computed<string>(() => {
    const family = props.combinatorFamily ?? 'constraint';

    return `${combineCopy.value.label} ${combineCopy.value[FAMILY_DEFAULT[family]]}`;
});

const GROUP_COPY: Record<RuleFamily, string> = { required: 'holds when', skip: 'holds when', constraint: 'passes when the answer passes' };

const groupCopy = computed<string>(() => GROUP_COPY[props.combinatorFamily ?? 'constraint']);

/** A group's own choice: the way a new group starts first, since a group the default way says nothing. */
const groupOptions = computed<EnumOption[]>(() => {
    const first = newGroupCombinator(props.combinatorFamily ?? 'constraint');
    const second: Combinator = first === 'all' ? 'any' : 'all';

    return [first, second].map((value) => ({ value, label: combineCopy.value[value] }));
});

interface Block {
    key: string;
    group: { token: string; combinator: Combinator; n: number } | null;
    entries: { i: number; row: BuilderValidation }[];
}

/** What is drawn, in order: each rule on its own, or each group with its rules (indices into `validations`). */
const blocks = computed<Block[]>(() => {
    const items: LayoutItem[] =
        props.combinatorFamily === undefined
            ? props.validations.map((_, index) => ({ kind: 'rule', index }))
            : layoutOf(props.validations, props.combinatorFamily, props.ruleTypes, allRows.value);
    let n = 0;

    return items.map((item) =>
        item.kind === 'rule'
            ? { key: `r${item.index}`, group: null, entries: [{ i: item.index, row: props.validations[item.index] }] }
            : {
                  key: `g:${item.token}`,
                  group: { token: item.token, combinator: item.combinator, n: ++n },
                  entries: item.indices.map((i) => ({ i, row: props.validations[i] })),
              },
    );
});

/** A new rule of this list's family, as "Add group" and "Add to this group" start one: the first kind it may take. */
function seedRow(): BuilderValidation | null {
    const family = props.combinatorFamily;
    const blank: BuilderValidation = {
        rule_type: null,
        operator: null,
        rule_value: null,
        expression: null,
        error_message: null,
        related_field_key: null,
        logic_group: null,
        logic_operator: null,
        sequence: props.validations.length,
    };
    const rule = allowedRuleTypes.value.find((candidate) => family !== undefined && familyOf({ ...blank, rule_type: candidate.value }, props.ruleTypes) === family);

    return rule === undefined ? null : { ...blank, rule_type: rule.value };
}

/**
 * Groups can be added to a list that shows a family, can take a rule of it, and is not under the template notice — and
 * already holds a rule of that family. A group added to an empty list would hold the whole family, which reads as the
 * all/any switch as soon as it has two rules, so the next "Add rule" would join it: "(A or B) and C" built group first
 * came out "A or B or C" in the browser (M269's first E2E run). A group always starts beside something.
 */
const canAddGroup = computed<boolean>(
    () =>
        props.combinatorFamily !== undefined &&
        grouping.value?.kind !== 'custom' &&
        seedRow() !== null &&
        props.validations.some((row) => familyOf(row, props.ruleTypes) === props.combinatorFamily),
);

function addGroupClick(): void {
    const seed = seedRow();
    if (props.combinatorFamily === undefined || seed === null) return;
    emit('update:validations', addGroup(props.validations, props.combinatorFamily, props.ruleTypes, seed, allRows.value));
}

function addToGroupClick(group: { token: string; combinator: Combinator }): void {
    const seed = seedRow();
    if (seed === null) return;
    emit('update:validations', addToGroup(props.validations, group.token, group.combinator, seed));
}

function setGroupWay(token: string, combinator: Combinator): void {
    emit('update:validations', setGroupCombinator(props.validations, token, combinator));
}

function ungroupOne(token: string): void {
    emit('update:validations', ungroupGroup(props.validations, token));
}

/** Emit `rows` regrouped over the WHOLE array, mapped back onto the rows this instance edits by identity. */
function emitRegrouped(regrouped: BuilderValidation[]): void {
    const byRow = new Map(allRows.value.map((row, i) => [row, regrouped[i]] as const));

    emit('update:validations', props.validations.map((row) => byRow.get(row) ?? row));
}

function setCombinator(value: Combinator): void {
    if (props.combinatorFamily === undefined) return;
    emitRegrouped(applyCombinator(allRows.value, props.combinatorFamily, value, props.ruleTypes));
}

/** The only way out of a grouping the switch cannot show — explicit, never a side effect of another edit (`D80`). */
function ungroup(): void {
    if (props.combinatorFamily === undefined) return;
    emitRegrouped(applyCombinator(allRows.value, props.combinatorFamily, FAMILY_DEFAULT[props.combinatorFamily], props.ruleTypes));
}

/**
 * A row that has just changed family leaves its old group and joins the new family's, when that one is grouped.
 * `rest` is every other row, so the row's own stale group cannot decide what it joins.
 */
function regroupFor(row: BuilderValidation, patched: BuilderValidation): Partial<BuilderValidation> {
    const before = familyOf(row, props.ruleTypes);
    const after = familyOf(patched, props.ruleTypes);

    if (before === after) return {};

    const rest = allRows.value.filter((candidate) => candidate !== row);

    return joinFamily(rest, after, props.ruleTypes);
}

/** `value: ''` on a native <select> is the placeholder slot, so an "is answered" choice reads as empty. */
const OPERATOR_ANSWERED = '';

/** Appended to an option the current field type cannot take, so a saved row stays legible. */
const UNAVAILABLE = ' — not available for this question';

type SelectOption = EnumOption & { disabled?: boolean };

const allowedRuleTypes = computed<RuleTypeOption[]>(() =>
    props.ruleTypes.filter(
        (rule) =>
            rule.shapes.includes(props.valueShape) &&
            (props.restrictToRuleTypes === undefined || props.restrictToRuleTypes.includes(rule.value)),
    ),
);

/**
 * Whether this instance may hold a raw-expression row (M116). A restricted instance may not: an expression
 * row carries `rule_type: null`, so it can never belong to a restricted partition, and offering the switch
 * would let an author move a row out of the surface that owns it and into nothing.
 *
 * ⚠️ IT GATES THE MODE SELECT ONLY, NEVER THE ROW HEAD — the remove button lives in the same element and
 * must survive.
 */
const allowsExpression = computed<boolean>(() => props.restrictToRuleTypes === undefined);

function ruleTypeOf(row: BuilderValidation): RuleTypeOption | null {
    return props.ruleTypes.find((rule) => rule.value === row.rule_type) ?? null;
}

function shapeOfRelated(row: BuilderValidation): string | null {
    return props.comparableFields.find((field) => field.key === row.related_field_key)?.value_shape ?? null;
}

/**
 * M176 (`R-61d43278`) — "No negative numbers" as a kind of its own in the rule <select>, stored as a minimum of 0. A
 * client-only value: the server knows only `min_value`, so nothing in either engine or the mirror changes. Offered to a
 * NUMBER only, where the minimum is offered — a duration or a scale is never negative, and a text has no minimum.
 */
const NO_NEGATIVES = 'no_negative_numbers';
const offersNoNegatives = computed<boolean>(
    () => props.valueShape === 'number' && allowedRuleTypes.value.some((rule) => rule.value === NEGATIVE_FLOOR_RULE),
);

/** The value the rule <select> shows for a row. */
function kindOf(row: BuilderValidation): string {
    return offersNoNegatives.value && isNoNegativesRule(row) ? NO_NEGATIVES : (row.rule_type ?? '');
}

/**
 * The rule <select>'s options: what this field type can take, plus whatever the row already holds. The
 * second half is what keeps a rule saved before a type change (or before this increment) visible.
 */
function ruleOptionsFor(row: BuilderValidation): SelectOption[] {
    const options: SelectOption[] = allowedRuleTypes.value.flatMap((rule) =>
        rule.value === NEGATIVE_FLOOR_RULE && offersNoNegatives.value
            ? [{ value: rule.value, label: rule.label }, { value: NO_NEGATIVES, label: NO_NEGATIVES_LABEL }]
            : [{ value: rule.value, label: rule.label }],
    );

    if (row.rule_type !== null && !options.some((option) => option.value === row.rule_type)) {
        const current = ruleTypeOf(row);
        options.unshift({
            value: row.rule_type,
            label: (current?.label ?? row.rule_type) + UNAVAILABLE,
            disabled: true,
        });
    }

    return options;
}

/**
 * The compared-question options: only the questions this rule can be judged by (M131, `R-57711a3a`) — see
 * `validation-options.ts`. Publish refuses the rest, so offering them was inviting a refusal.
 */
function relatedOptionsFor(row: BuilderValidation): SelectOption[] {
    const rule = ruleTypeOf(row);
    // M180 (`D149`): a rule reads a calculation now, so one is offered like any other number (M178 left it out).
    const readable = props.comparableFields;
    const offered = rule === null ? readable : readable.filter((field) => mayCompare(rule, props.operators, field));
    const options: SelectOption[] = offered.map((field) => ({ value: field.key, label: codedLabel(field) }));

    const key = row.related_field_key;

    if (key !== null && key !== '' && !options.some((o) => o.value === key)) {
        const existing = props.comparableFields.find((field) => field.key === key);

        // A key pointing at a field that has since been deleted or renamed, or one this rule can no longer be
        // judged by: shown rather than silently dropped, because the row is broken and the author is the only one
        // who can decide what it should say.
        options.unshift(
            existing === undefined
                ? { value: key, label: `${key} (deleted)`, disabled: true }
                : { value: key, label: existing.label + UNAVAILABLE, disabled: true },
        );
    }

    return options;
}

/** M178 (`R-75719ac4`) — a question as a list names it: its label and its code, or the code alone when it has no label. */
function codedLabel(field: ComparableField): string {
    return field.label === field.key ? field.key : `${field.label} · ${field.key}`;
}

/**
 * The operator <select>'s options — the compared field's shape decides them, so the list is empty until a
 * field is named. Where an ABSENT operator is itself a condition, that choice is offered explicitly rather
 * than left as a blank nobody can read.
 */
function operatorOptionsFor(row: BuilderValidation): SelectOption[] {
    const rule = ruleTypeOf(row);
    const shape = shapeOfRelated(row);

    if (rule === null || shape === null) {
        return [];
    }

    const options: SelectOption[] = [];

    // "is answered" is the empty operator, judged as `is_null` — offered only where that can read the question.
    if (rule.operator_may_be_empty && operatorReads('is_null', shape, props.operators)) {
        options.push({ value: OPERATOR_ANSWERED, label: 'is answered' });
    }

    for (const operator of props.operators) {
        if (operator.shapes.includes(shape)) {
            // D214: the compared question's shape may name the operator more narrowly ("contains the text").
            options.push({ value: operator.value, label: operator.shape_labels?.[shape] ?? operator.label });
        }
    }

    if (row.operator !== null && !options.some((option) => option.value === row.operator)) {
        const current = props.operators.find((operator) => operator.value === row.operator);
        options.unshift({
            value: row.operator,
            label: (current?.label ?? row.operator) + UNAVAILABLE,
            disabled: true,
        });
    }

    return options;
}

function operatorPlaceholderFor(row: BuilderValidation): string | undefined {
    if (shapeOfRelated(row) === null) {
        return 'Choose a question first';
    }

    // `required_if` / `skip_if` with no operator THROWS at evaluation, so the absence is a broken row and
    // not a default. Say so here instead of rendering an innocent blank.
    return ruleTypeOf(row)?.operator_may_be_empty === true ? undefined : 'Choose a comparison';
}

/** Whether this row still needs a literal to compare against. `is_null` asks nothing of a value. */
function takesRuleValue(row: BuilderValidation): boolean {
    const rule = ruleTypeOf(row);

    if (rule === null) {
        return true;
    }
    if (!rule.takes_operator) {
        // A constraint's threshold, or nothing at all for a rule that compares two fields.
        return !rule.takes_related_field;
    }

    return row.operator !== null && row.operator !== OPERATOR_ANSWERED && row.operator !== 'is_null';
}

/**
 * ⛔ M170 (`R-7ebfb08e`) — AN EMPTY EXPRESSION IS STILL EXPRESSION MODE. `setMode()` starts a row in that mode as
 * `expression: ''`, and reading `''` as rule mode hid the very box the author had just asked for, leaving a row with
 * neither a check nor an expression that refused every save of the question. `null` is the only "not an expression":
 * the server never stores `''` (it arrives as null), and `addRule()` starts a row with `null`.
 */
function mode(row: BuilderValidation): 'rule' | 'expression' {
    return row.expression !== null ? 'expression' : 'rule';
}

function update(index: number, patch: Partial<BuilderValidation>): void {
    emit(
        'update:validations',
        props.validations.map((row, i) => (i === index ? { ...row, ...patch } : row)),
    );
}

/**
 * Changing the rule kind clears the columns the new kind does not read. Leaving them would persist an
 * operator on a `pattern` row and a related field on a `min_length` one — columns no lowering reads, which
 * makes them dead data that reads as intent to the next person opening the row.
 */
function setRuleType(index: number, chosen: string): void {
    // M176: "No negative numbers" is the minimum with its value fixed at 0; "Minimum value" chosen for such a row clears the
    // value, so the author types one — and both say how the author chose, so the row keeps that kind while it is edited.
    const noNegatives = chosen === NO_NEGATIVES;
    const value = noNegatives ? NEGATIVE_FLOOR_RULE : chosen;
    const extra: Partial<BuilderValidation> = noNegatives
        ? { rule_value: '0', shown_as: 'no_negatives' }
        : value === NEGATIVE_FLOOR_RULE
          ? { shown_as: 'rule', ...(isNoNegativesRule(props.validations[index]) ? { rule_value: null } : {}) }
          : {};
    const rule = props.ruleTypes.find((candidate) => candidate.value === value) ?? null;
    // M178: a rule comparing two answers reads no value, so one left from a Minimum would return on switching back.
    const comparesAnswers = rule !== null && rule.takes_related_field && !rule.takes_operator ? { rule_value: null } : {};

    // M131: the compared question survives only if the NEW kind can be judged by it, and the operator only if
    // the new kind reads one that can read that question — `required_if` on text → `greater_than_field` used to
    // keep the text question, which publish refuses.
    const current = props.validations[index];
    const patch = { ...ruleChangePatch(current, rule, props.comparableFields, props.operators), rule_type: value, ...comparesAnswers, ...extra };

    update(index, { ...patch, ...regroupFor(current, { ...current, ...patch }) });
}

/**
 * M178 (`R-917496f9`) — a Minimum or Maximum compares with "A number" or "Another question's answer". The second is the
 * row's counterpart rule (`bound_counterpart`: `min_value` ↔ `at_least_field`, `max_value` ↔ `at_most_field`), so the
 * choice switches the stored rule. Offered only where the counterpart can take this question (not a Likert scale, whose
 * minimum has no field comparison) and never for "No negative numbers", whose value is fixed.
 */
const COMPARE_NUMBER = 'number';
const COMPARE_ANSWER = 'answer';
const compareOptions: EnumOption[] = [
    { value: COMPARE_NUMBER, label: 'A number' },
    { value: COMPARE_ANSWER, label: 'Another question’s answer' },
];

function counterpartOf(row: BuilderValidation): RuleTypeOption | null {
    const counterpart = ruleTypeOf(row)?.bound_counterpart ?? null;

    if (counterpart === null || kindOf(row) === NO_NEGATIVES) return null;

    return allowedRuleTypes.value.find((rule) => rule.value === counterpart) ?? null;
}

function compareSourceOf(row: BuilderValidation): string {
    return ruleTypeOf(row)?.takes_related_field === true ? COMPARE_ANSWER : COMPARE_NUMBER;
}

function setCompareSource(index: number, source: string): void {
    const row = props.validations[index];
    const counterpart = counterpartOf(row);

    if (counterpart !== null && source !== compareSourceOf(row)) setRuleType(index, counterpart.value);
}

/** Re-pointing clears an operator the new question cannot take, and the value it compared against (M131). */
function setRelated(index: number, key: string | null): void {
    update(index, repointPatch(props.validations[index], key, props.comparableFields, props.operators));
}

function setMode(index: number, next: 'rule' | 'expression'): void {
    const current = props.validations[index];
    const patch: Partial<BuilderValidation> =
        next === 'expression'
            ? { expression: '', rule_type: null, operator: null, rule_value: null, related_field_key: null }
            : { expression: null, rule_type: allowedRuleTypes.value[0]?.value ?? null };

    // An expression row is a constraint whatever it was before (M131) — `familyOf` reads `expression` first.
    update(index, { ...patch, ...regroupFor(current, { ...current, ...patch, expression: next === 'expression' ? '.' : null }) });
}

function addRule(): void {
    const added: BuilderValidation = {
        rule_type: allowedRuleTypes.value[0]?.value ?? null,
        operator: null,
        rule_value: null,
        expression: null,
        error_message: null,
        related_field_key: null,
        logic_group: null,
        logic_operator: null,
        sequence: props.validations.length,
    };

    // A new rule joins its family's group when that family is grouped (M131), so "all" stays all.
    emit('update:validations', [...props.validations, { ...added, ...joinFamily(allRows.value, familyOf(added, props.ruleTypes), props.ruleTypes) }]);
}

/** M269: the last rule left of a whole-family group leaves it, so the next one added is not "only some grouped". */
function remove(index: number): void {
    emit('update:validations', removeRule(props.validations, index, props.combinatorFamily, props.ruleTypes, allRows.value));
}

const modeOptions: EnumOption[] = [
    { value: 'rule', label: 'Structured rule' },
    { value: 'expression', label: 'Expression' },
];
</script>

<template>
    <div class="validations">
        <!-- M131 (`D80`) — how this list's rules combine, or why they cannot be shown as one switch. -->
        <MdsCallout v-if="grouping?.kind === 'custom'" tone="info" class="validations__custom">
            <p class="validations__custom-text">
                These rules were grouped by a template or the question library in a way this editor cannot show:
                {{ grouping.reason }}. They are kept exactly as they are.
            </p>
            <MdsButton variant="secondary" size="sm" :disabled="disabled" @click="ungroup">Ungroup these rules</MdsButton>
        </MdsCallout>
        <div v-else-if="showCombinator" class="validations__combine">
            <MdsFormField v-slot="{ id }" :label="combineCopy.label">
                <MdsSelect
                    :id="id"
                    :model-value="grouping === null ? '' : (combinatorOf(grouping) ?? '')"
                    :options="combineOptions"
                    :disabled="disabled"
                    @update:model-value="setCombinator($event as Combinator)"
                />
            </MdsFormField>
            <p v-if="combinatorFamily === 'constraint' && grouping !== null && combinatorOf(grouping) === 'any'" class="validations__combine-note">
                If the answer passes none of them, respondents see the first rule's message.
            </p>
        </div>
        <p v-else-if="grouping?.kind === 'nested'" class="validations__combine-fixed">{{ defaultSentence }}:</p>

        <div
            v-for="block in blocks"
            :key="block.key"
            :class="block.group ? 'validations__group' : 'validations__single'"
            :role="block.group ? 'group' : undefined"
            :aria-label="block.group ? `Group ${block.group.n}` : undefined"
        >
        <div v-if="block.group" class="validations__group-head">
            <MdsFormField v-slot="{ id }" class="validations__group-way" :label="`Group ${block.group.n} ${groupCopy}`">
                <MdsSelect
                    :id="id"
                    :model-value="block.group.combinator"
                    :options="groupOptions"
                    :disabled="disabled"
                    @update:model-value="setGroupWay(block.group.token, $event as Combinator)"
                />
            </MdsFormField>
            <MdsButton variant="tertiary" size="sm" :disabled="disabled" @click="ungroupOne(block.group.token)">Ungroup</MdsButton>
        </div>

        <div v-for="{ i, row } in block.entries" :key="i" class="validations__row">
            <div class="validations__head">
                <MdsSelect
                    v-if="allowsExpression"
                    class="validations__mode"
                    :model-value="mode(row)"
                    :options="modeOptions"
                    :disabled="disabled"
                    :aria-label="`Rule ${i + 1} type`"
                    @update:model-value="setMode(i, $event as 'rule' | 'expression')"
                />
                <MdsIconButton
                    icon="trash"
                    :label="`Remove rule ${i + 1}`"
                    variant="danger"
                    size="sm"
                    :disabled="disabled"
                    @click="remove(i)"
                />
            </div>

            <template v-if="mode(row) === 'rule'">
                <MdsSelect
                    :model-value="kindOf(row)"
                    :options="ruleOptionsFor(row)"
                    :disabled="disabled"
                    :aria-label="`Rule ${i + 1} check`"
                    @update:model-value="setRuleType(i, $event)"
                />
                <MdsSelect
                    v-if="counterpartOf(row) !== null"
                    :model-value="compareSourceOf(row)"
                    :options="compareOptions"
                    :disabled="disabled"
                    :aria-label="`Rule ${i + 1} compares with`"
                    @update:model-value="setCompareSource(i, $event)"
                />
                <MdsSelect
                    v-if="ruleTypeOf(row)?.takes_related_field"
                    :model-value="row.related_field_key ?? ''"
                    :options="relatedOptionsFor(row)"
                    placeholder="Choose a question"
                    :disabled="disabled"
                    :aria-label="`Rule ${i + 1} compared field`"
                    @update:model-value="setRelated(i, $event || null)"
                />
                <MdsSelect
                    v-if="ruleTypeOf(row)?.takes_operator"
                    :model-value="row.operator ?? ''"
                    :options="operatorOptionsFor(row)"
                    :placeholder="operatorPlaceholderFor(row)"
                    :disabled="disabled || shapeOfRelated(row) === null"
                    :aria-label="`Rule ${i + 1} operator`"
                    @update:model-value="update(i, { operator: $event === '' ? null : $event })"
                />
                <MdsTextInput
                    v-if="takesRuleValue(row) && kindOf(row) !== NO_NEGATIVES"
                    :model-value="row.rule_value ?? ''"
                    placeholder="Value"
                    :disabled="disabled"
                    :aria-label="`Rule ${i + 1} value`"
                    @update:model-value="update(i, { rule_value: $event || null, shown_as: 'rule' })"
                />
            </template>

            <ReferenceInput
                v-else :candidates="references ?? []"
                :model-value="row.expression ?? ''"
                :rows="2"
                placeholder="e.g. ${age} >= 18"
                :disabled="disabled"
                :aria-label="`Rule ${i + 1} expression`"
                @update:model-value="update(i, { expression: $event })"
            />

            <MdsTextInput
                :model-value="row.error_message ?? ''"
                placeholder="Error message shown to the respondent"
                :disabled="disabled"
                :aria-label="`Rule ${i + 1} error message`"
                @update:model-value="update(i, { error_message: $event || null })"
            />
        </div>

        <p v-if="block.group && combinatorFamily === 'constraint' && block.group.combinator === 'any'" class="validations__combine-note">
            If the answer passes none of this group’s rules, respondents see its first rule’s message.
        </p>
        <div v-if="block.group">
            <MdsButton variant="tertiary" size="sm" icon-left="plus" :disabled="disabled" @click="addToGroupClick(block.group)">
                Add to this group
            </MdsButton>
        </div>
        </div>

        <p v-if="validations.length === 0" class="validations__empty">{{ emptyText }}</p>
        <div class="validations__adds">
            <MdsButton
                variant="tertiary"
                size="sm"
                icon-left="plus"
                :disabled="disabled || allowedRuleTypes.length === 0"
                @click="addRule"
            >
                {{ addLabel }}
            </MdsButton>
            <MdsButton v-if="canAddGroup" variant="tertiary" size="sm" icon-left="plus" :disabled="disabled" @click="addGroupClick">
                Add group
            </MdsButton>
        </div>
    </div>
</template>

<style scoped>
.validations__combine {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-1);
}

.validations__combine-note,
.validations__combine-fixed,
.validations__custom-text {
    margin: 0;
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
}

.validations__custom-text {
    margin-bottom: var(--mds-space-2);
    color: var(--mds-color-text-body);
}

.validations {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-3);
}

/* M269 — a rule on its own is laid out by the list itself; a group is a column carried by a left rule, the
   LogicRail idiom `ConditionRows.vue` uses, rather than padding that compounds. */
.validations__single {
    display: contents;
}

.validations__group {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    min-width: 0;
    padding-left: var(--mds-space-3);
    border-left: 2px solid var(--mds-color-border-default);
}

.validations__group-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: var(--mds-space-2);
}

.validations__group-way {
    flex: 1 1 auto;
    min-width: 0;
}

.validations__combine-fixed {
    color: var(--mds-color-text-body);
}

.validations__adds {
    display: flex;
    flex-wrap: wrap;
    gap: var(--mds-space-2);
}

.validations__row {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    padding: var(--mds-space-3);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-surface);
}

.validations__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--mds-space-2);
}

.validations__mode {
    max-width: 200px;
}

.validations__empty {
    margin: 0;
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-sm-font-size);
    font-style: italic;
}
</style>
