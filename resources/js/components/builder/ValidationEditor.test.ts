/**
 * The validation editor's offer — Increment M115, closing the editor half of `R-e878d49a`.
 *
 * ⛔ THIS COMPONENT HAD NO TEST FILE AT ALL BEFORE THIS ONE, and that is why the defect it fixes could
 * ship. Its only mount was through `ConfigPanel.test.ts`, which never clicks the Validation tab, and whose
 * enum fixture shipped `validation_rule_types: []` and `comparison_operators: []` — so no case in the
 * repository had ever rendered a rule row.
 *
 * ⚠️ WHAT THIS FILE GATES AND WHAT IT DOES NOT. It gates the component's BEHAVIOUR given a payload: which
 * controls appear, which options each offers, and what it emits. Whether the payload's `shapes` are the
 * right shapes is `tests/Feature/Forms/BuilderEnumsPayloadTest.php`'s job, asserted there against an
 * independent census — so the fixtures below are deliberately a small, representative subset rather than a
 * transcription of the server's eleven rule types.
 */

import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ValidationEditor from './ValidationEditor.vue';
import type { BuilderValidation, ComparableField, OperatorOption, RuleTypeOption } from './types';

const RULE_TYPES: RuleTypeOption[] = [
    { value: 'min_length', label: 'Minimum length', shapes: ['text'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, related_comparison: null },
    { value: 'pattern', label: 'Must match a pattern', shapes: ['text'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, related_comparison: null },
    { value: 'min_value', label: 'Minimum value', shapes: ['number', 'duration', 'scale'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, related_comparison: null },
    { value: 'greater_than_field', label: 'Greater than another question', shapes: ['number', 'duration'], takes_operator: false, takes_related_field: true, operator_may_be_empty: false, governs_relevance: false, related_comparison: 'gt' },
    { value: 'required_if', label: 'Required when a condition holds', shapes: ['text', 'number', 'temporal'], takes_operator: true, takes_related_field: true, operator_may_be_empty: false, governs_relevance: false, related_comparison: null },
    { value: 'required_with', label: 'Required with another question', shapes: ['text', 'number', 'temporal'], takes_operator: true, takes_related_field: true, operator_may_be_empty: true, governs_relevance: false, related_comparison: 'is_null' },
];

const OPERATORS: OperatorOption[] = [
    { value: 'gt', label: 'greater than (>)', shapes: ['number', 'duration', 'scale'] },
    { value: 'gte', label: 'at least (≥)', shapes: ['number', 'duration', 'scale'] },
    { value: 'eq', label: 'equals (=)', shapes: ['text', 'number', 'temporal', 'choice'] },
    { value: 'is_null', label: 'is blank', shapes: ['text', 'number', 'temporal', 'choice'] },
    { value: 'contains', label: 'contains', shapes: ['text', 'choice'], shape_labels: { choice: 'contains the text' } },
];

const FIELDS: ComparableField[] = [
    { key: 'age', label: 'Your age', value_shape: 'number' },
    { key: 'visit_date', label: 'Date of visit', value_shape: 'temporal' },
    { key: 'notes', label: 'Notes', value_shape: 'text' },
];

function row(overrides: Partial<BuilderValidation> = {}): BuilderValidation {
    return {
        rule_type: 'min_length',
        operator: null,
        rule_value: null,
        expression: null,
        error_message: null,
        related_field_key: null,
        sequence: 0,
        ...overrides,
    };
}

function mountEditor(valueShape: string, validations: BuilderValidation[] = []) {
    return mount(ValidationEditor, {
        props: { validations, ruleTypes: RULE_TYPES, operators: OPERATORS, valueShape, comparableFields: FIELDS },
    });
}

function control(wrapper: ReturnType<typeof mountEditor>, label: string) {
    return wrapper.get(`[aria-label="${label}"]`);
}

function optionLabels(wrapper: ReturnType<typeof mountEditor>, label: string): string[] {
    return control(wrapper, label)
        .findAll('option')
        .map((option) => option.text());
}

describe('ValidationEditor — which rules it offers', () => {
    it('offers a text field the length and format rules and never the numeric ones', () => {
        const wrapper = mountEditor('text', [row()]);

        const offered = optionLabels(wrapper, 'Rule 1 check');

        expect(offered).toContain('Minimum length');
        expect(offered).toContain('Must match a pattern');
        expect(offered).not.toContain('Minimum value');
        expect(offered).not.toContain('Greater than another question');
    });

    it('offers a date field the conditional family and no constraint at all', () => {
        // ⛔ THE MEASURED REASON, not tidiness: `min_value` on a temporal answer fails CLOSED — every
        // non-empty answer becomes invalid and the field is unanswerable — which is why M113's publish gate
        // refuses it and why offering it here was offering an unpublishable form.
        const wrapper = mountEditor('temporal', [row({ rule_type: 'required_if' })]);

        const offered = optionLabels(wrapper, 'Rule 1 check');

        expect(offered).toContain('Required when a condition holds');
        expect(offered).toContain('Required with another question');
        expect(offered).not.toContain('Minimum value');
        expect(offered).not.toContain('Minimum length');
    });

    it('cannot add a rule at all for a field whose shape allows none', () => {
        const wrapper = mountEditor('no_answer');
        const add = wrapper.findAll('button').find((b) => b.text() === 'Add rule');

        expect(add?.attributes('disabled')).toBeDefined();
    });
});

describe('ValidationEditor — the operator, which only four rules read', () => {
    it('renders no operator control for a constraint rule', () => {
        // The `operator` column is never read for `pattern`: both lowerings throw on it. A control that
        // changes nothing is worse than no control, because it reads as a setting.
        const wrapper = mountEditor('text', [row({ rule_type: 'pattern' })]);

        expect(wrapper.find('[aria-label="Rule 1 operator"]').exists()).toBe(false);
    });

    it('renders the operator and the compared-field controls for a conditional rule', () => {
        // ⛔ THE REGRESSION THIS FIXES. The compared-field control used to be gated on a client literal
        // naming the two field-comparison rules only, so `required_if` had nowhere to say WHICH question —
        // it saved, published, and then threw at evaluation.
        const wrapper = mountEditor('text', [row({ rule_type: 'required_if' })]);

        expect(wrapper.find('[aria-label="Rule 1 compared field"]').exists()).toBe(true);
        expect(wrapper.find('[aria-label="Rule 1 operator"]').exists()).toBe(true);
    });

    it('holds the operator closed until a question is named, because the compared field decides the list', () => {
        const wrapper = mountEditor('text', [row({ rule_type: 'required_if' })]);
        const operator = control(wrapper, 'Rule 1 operator');

        expect(operator.attributes('disabled')).toBeDefined();
        expect(optionLabels(wrapper, 'Rule 1 operator')).toEqual(['Choose a question first']);
    });

    it('offers the ordered operators against a number and withholds them against a date', () => {
        // ⛔ THE PREMISE CORRECTION THIS INCREMENT MADE. The operator compares the RELATED field's value,
        // so the shape that governs is the compared question's — not the field the rule is attached to.
        // Both rows below hang off the same text field.
        const numeric = mountEditor('text', [row({ rule_type: 'required_if', related_field_key: 'age' })]);
        const temporal = mountEditor('text', [row({ rule_type: 'required_if', related_field_key: 'visit_date' })]);

        expect(optionLabels(numeric, 'Rule 1 operator')).toContain('at least (≥)');
        expect(optionLabels(temporal, 'Rule 1 operator')).not.toContain('at least (≥)');
        // Equality is value-agnostic, so it survives on both — the negative case is not vacuous.
        expect(optionLabels(temporal, 'Rule 1 operator')).toContain('equals (=)');
    });

    it('labels the operators in words with their symbol, never as Gt or Lte', () => {
        const wrapper = mountEditor('text', [row({ rule_type: 'required_if', related_field_key: 'age' })]);
        const offered = optionLabels(wrapper, 'Rule 1 operator');

        expect(offered).toContain('greater than (>)');
        expect(offered.join(' ')).not.toContain('Gt');
        expect(offered.join(' ')).not.toContain('Gte');
    });

    it('calls "contains" a text match where the compared question is a single choice or dropdown (D214)', () => {
        // On one chosen value the structured contains is a substring test, so "colour contains re" holds for red
        // and green alike. D214 kept it and relabelled it, from the server's `shape_labels`.
        const comparableFields: ComparableField[] = [...FIELDS, { key: 'colour', label: 'Colour', value_shape: 'choice', computed: false }];
        const onChoice = mount(ValidationEditor, {
            props: { validations: [row({ rule_type: 'required_if', related_field_key: 'colour' })], ruleTypes: RULE_TYPES, operators: OPERATORS, valueShape: 'text', comparableFields },
        });
        const onText = mount(ValidationEditor, {
            props: { validations: [row({ rule_type: 'required_if', related_field_key: 'notes' })], ruleTypes: RULE_TYPES, operators: OPERATORS, valueShape: 'text', comparableFields },
        });

        expect(optionLabels(onChoice, 'Rule 1 operator')).toContain('contains the text');
        expect(optionLabels(onChoice, 'Rule 1 operator')).not.toContain('contains');
        expect(optionLabels(onText, 'Rule 1 operator')).toContain('contains');
        expect(optionLabels(onText, 'Rule 1 operator')).not.toContain('contains the text');
    });

    it('offers "is answered" only where an absent operator is itself a condition', () => {
        // `required_with` with no operator lowers to `isNotNull(related)`. The same absence on `required_if`
        // THROWS at evaluation, so it is offered as a prompt to choose rather than as a usable state.
        const withRule = mountEditor('text', [row({ rule_type: 'required_with', related_field_key: 'age' })]);
        const ifRule = mountEditor('text', [row({ rule_type: 'required_if', related_field_key: 'age' })]);

        expect(optionLabels(withRule, 'Rule 1 operator')).toContain('is answered');
        expect(optionLabels(ifRule, 'Rule 1 operator')).not.toContain('is answered');
        expect(optionLabels(ifRule, 'Rule 1 operator')).toContain('Choose a comparison');
    });
});

describe('ValidationEditor — what a row still asks for', () => {
    it('asks for a value where the rule compares against a literal', () => {
        const wrapper = mountEditor('text', [row({ rule_type: 'min_length' })]);

        expect(wrapper.find('[aria-label="Rule 1 value"]').exists()).toBe(true);
    });

    it('asks for no value where the rule compares two fields, or asks nothing of one', () => {
        const fieldToField = mountEditor('number', [row({ rule_type: 'greater_than_field', related_field_key: 'age' })]);
        const blankness = mountEditor('text', [row({ rule_type: 'required_if', related_field_key: 'age', operator: 'is_null' })]);

        expect(fieldToField.find('[aria-label="Rule 1 value"]').exists()).toBe(false);
        expect(blankness.find('[aria-label="Rule 1 value"]').exists()).toBe(false);
    });
});

describe('ValidationEditor — a rule the field can no longer take', () => {
    it('keeps a saved rule visible and says why it is unavailable', () => {
        // ⛔ `MdsSelect` IS A NATIVE <select> BOUND WITH `:value`, so a model value absent from the options
        // renders BLANK — the author would be looking at an empty dropdown and editing a rule they cannot
        // see. Measured before this branch was written, not assumed.
        const wrapper = mountEditor('text', [row({ rule_type: 'min_value', rule_value: '5' })]);

        const offered = optionLabels(wrapper, 'Rule 1 check');

        expect(offered[0]).toBe('Minimum value — not available for this question');
        expect(control(wrapper, 'Rule 1 check').findAll('option')[0].attributes('disabled')).toBeDefined();
        // And the rest of the list is still the field's own rules, so the author can fix it in one move.
        expect(offered).toContain('Minimum length');
    });

    it('keeps a compared field that has since been deleted visible rather than silently dropping it', () => {
        const wrapper = mountEditor('text', [row({ rule_type: 'required_if', related_field_key: 'gone_away' })]);

        // Index 1, not 0: MdsSelect renders its own placeholder as a disabled first option.
        const offered = optionLabels(wrapper, 'Rule 1 compared field');

        expect(offered).toContain('gone_away (deleted)');
        expect(control(wrapper, 'Rule 1 compared field').findAll('option')[1].attributes('disabled')).toBeDefined();
        // M178: each question with its code.
        expect(offered).toContain('Your age · age');
    });
});

describe('ValidationEditor — what it emits', () => {
    it('clears the columns the new rule kind does not read when the check changes', () => {
        // Leaving them would persist an operator on a `pattern` row and a related field on a `min_length`
        // one — columns no lowering reads, which the next person to open the row would read as intent.
        const wrapper = mountEditor('text', [
            row({ rule_type: 'required_if', related_field_key: 'age', operator: 'gt', rule_value: '18' }),
        ]);

        control(wrapper, 'Rule 1 check').setValue('min_length');

        const emitted = wrapper.emitted('update:validations');
        expect(emitted).toBeTruthy();

        const next = (emitted as BuilderValidation[][][])[0][0][0];
        expect(next.rule_type).toBe('min_length');
        expect(next.operator).toBeNull();
        expect(next.related_field_key).toBeNull();
        // The literal survives: it is the one column the new rule still reads.
        expect(next.rule_value).toBe('18');
    });

    it('keeps the operator when both kinds read one', () => {
        const wrapper = mountEditor('text', [
            row({ rule_type: 'required_if', related_field_key: 'age', operator: 'gt' }),
        ]);

        control(wrapper, 'Rule 1 check').setValue('required_with');

        const next = (wrapper.emitted('update:validations') as BuilderValidation[][][])[0][0][0];
        expect(next.operator).toBe('gt');
        expect(next.related_field_key).toBe('age');
    });

    it('seeds a new rule from what the field can actually take', () => {
        // `addRule()` used to seed `ruleTypes[0]`, which is `min_value` — a rule a text field cannot take,
        // so every new rule on a text field arrived already unpublishable.
        const wrapper = mountEditor('text');

        wrapper.findAll('button').find((b) => b.text() === 'Add rule')?.trigger('click');

        const next = (wrapper.emitted('update:validations') as BuilderValidation[][][])[0][0][0];
        expect(next.rule_type).toBe('min_length');
    });
});

/*
 * Increment M116 — the same editor, restricted to one family of rules.
 *
 * The Basics tab's "Required when…" reveal mounts a SECOND instance of this component rather than a second
 * editor, because the row it needs is byte-identical to the Validation tab's minus the mode switch. These
 * cases pin the three props that make that possible, and the one that must stay inert for the first caller.
 */

const REQUIRED_FAMILY = ['required_if', 'required_with'];

function mountRestricted(valueShape: string, validations: BuilderValidation[] = [], restrictToRuleTypes = REQUIRED_FAMILY) {
    return mount(ValidationEditor, {
        props: {
            validations,
            ruleTypes: RULE_TYPES,
            operators: OPERATORS,
            valueShape,
            comparableFields: FIELDS,
            restrictToRuleTypes,
            addLabel: 'Add condition',
            emptyText: 'No condition yet — this question stays optional until you add one.',
        },
    });
}

describe('ValidationEditor — restricted to one family (M116)', () => {
    it('offers only the restricted rules, and not a rule the shape would otherwise allow', () => {
        // ⚠️ `Minimum length` IS THE NON-VACUOUS HALF. The `text` shape allows it, so its absence proves the
        // restriction is doing the work rather than the shape filter that was already there.
        const wrapper = mountRestricted('text', [row({ rule_type: 'required_if' })]);

        expect(optionLabels(wrapper, 'Rule 1 check')).toEqual([
            'Required when a condition holds',
            'Required with another question',
        ]);
        expect(optionLabels(wrapper, 'Rule 1 check')).not.toContain('Minimum length');
    });

    it('seeds a new row from the restricted list, not from the first rule the shape allows', () => {
        const wrapper = mountRestricted('text');

        wrapper.findAll('button').find((b) => b.text() === 'Add condition')!.trigger('click');

        const emitted = wrapper.emitted('update:validations')![0][0] as BuilderValidation[];
        expect(emitted[0].rule_type).toBe('required_if');
    });

    it('hides the expression switch when restricted, keeps it when not, and keeps the remove button in both', () => {
        // ⛔ BOTH HALVES IN ONE CASE SO NEITHER IS VACUOUS. An expression row carries `rule_type: null` and
        // could never belong to a restricted partition, so offering the switch would let an author move a
        // row out of the surface that owns it into nothing. The remove button shares the row head with that
        // select, which is why gating the head instead of the select is the mistake this case catches.
        const restricted = mountRestricted('text', [row({ rule_type: 'required_if' })]);
        expect(restricted.find('[aria-label="Rule 1 type"]').exists()).toBe(false);
        expect(restricted.find('[aria-label="Remove rule 1"]').exists()).toBe(true);

        const open = mountEditor('text', [row({ rule_type: 'required_if' })]);
        expect(open.find('[aria-label="Rule 1 type"]').exists()).toBe(true);
        expect(open.find('[aria-label="Remove rule 1"]').exists()).toBe(true);
    });

    it('disables adding when the restriction and the shape intersect to nothing', () => {
        // `greater_than_field` is allowed on `number`, but it governs no requiredness — so a reveal
        // restricted to the required family on a shape whose required rules are excluded has nothing to add.
        const wrapper = mountRestricted('number', [], ['greater_than_field_that_does_not_exist']);

        const add = wrapper.findAll('button').find((b) => b.text() === 'Add condition')!;
        expect(add.attributes('disabled')).toBeDefined();
    });

    it('uses the supplied wording, while the default caller keeps the original strings', () => {
        const restricted = mountRestricted('text');
        expect(restricted.text()).toContain('No condition yet');
        expect(restricted.findAll('button').some((b) => b.text() === 'Add condition')).toBe(true);

        const open = mountEditor('text');
        expect(open.text()).toContain('No validation rules.');
        expect(open.findAll('button').some((b) => b.text() === 'Add rule')).toBe(true);
    });
});

/**
 * M131 (`R-57711a3a`) — the editor stops offering a compared question publish refuses, re-pointing clears an
 * operator the new question cannot take, and a saved question the filter hides stays visible.
 */
describe('ValidationEditor — the compared question publish will accept', () => {
    const NOTE: ComparableField = { key: 'intro', label: 'Intro note', value_shape: 'no_answer' };
    const PAIN: ComparableField = { key: 'pain', label: 'Pain (1-5)', value_shape: 'scale' };

    function mountWith(validations: BuilderValidation[], fields: ComparableField[] = FIELDS) {
        return mount(ValidationEditor, {
            props: { validations, ruleTypes: RULE_TYPES, operators: OPERATORS, valueShape: 'number', comparableFields: fields },
        });
    }

    it('offers a field comparison only the questions it can order', () => {
        const wrapper = mountWith([row({ rule_type: 'greater_than_field' })], [...FIELDS, PAIN]);
        const offered = optionLabels(wrapper, 'Rule 1 compared field');

        expect(offered).toContain('Your age · age');
        expect(offered).toContain('Pain (1-5) · pain');
        expect(offered).not.toContain('Notes');
        expect(offered).not.toContain('Date of visit');
    });

    it('never offers a note to a rule that reads an operator', () => {
        const wrapper = mountWith([row({ rule_type: 'required_if' })], [...FIELDS, NOTE]);

        expect(optionLabels(wrapper, 'Rule 1 compared field')).not.toContain('Intro note');
    });

    it('keeps a saved question the filter hides, visible and disabled', () => {
        const wrapper = mountWith([row({ rule_type: 'greater_than_field', related_field_key: 'notes' })]);
        const saved = control(wrapper, 'Rule 1 compared field').findAll('option').find((o) => o.text().startsWith('Notes'));

        expect(saved?.text()).toBe('Notes — not available for this question');
        expect(saved?.attributes('disabled')).toBeDefined();
    });

    it('clears an operator the new question cannot take, and its value, when the rule is re-pointed', async () => {
        const wrapper = mountWith([row({ rule_type: 'required_if', related_field_key: 'age', operator: 'gt', rule_value: '18' })]);

        await control(wrapper, 'Rule 1 compared field').setValue('notes');
        const emitted = wrapper.emitted('update:validations')!.at(-1)![0] as BuilderValidation[];

        expect(emitted[0]).toMatchObject({ related_field_key: 'notes', operator: null, rule_value: null });
    });

    it('drops a compared question the new rule kind cannot name', async () => {
        const wrapper = mountWith([row({ rule_type: 'required_if', related_field_key: 'notes', operator: 'eq' })]);

        await control(wrapper, 'Rule 1 check').setValue('greater_than_field');
        const emitted = wrapper.emitted('update:validations')!.at(-1)![0] as BuilderValidation[];

        expect(emitted[0]).toMatchObject({ rule_type: 'greater_than_field', related_field_key: null, operator: null });
    });

    it('offers "is answered" only where an empty comparison can read the question', () => {
        const readable = mountWith([row({ rule_type: 'required_with', related_field_key: 'age' })]);
        expect(optionLabels(readable, 'Rule 1 operator')).toContain('is answered');

        // The fixture's `is_null` does not read a scale, so an empty comparison against one is not offered.
        const unreadable = mountWith([row({ rule_type: 'required_with', related_field_key: 'pain' })], [...FIELDS, PAIN]);
        expect(optionLabels(unreadable, 'Rule 1 operator')).not.toContain('is answered');
    });
});

/**
 * M131 (`R-799d60f5`, `D80`) — one all/any switch per rule list: what it shows, what it emits, that it never
 * touches another family's rows, and that a grouping it cannot show is shown as a notice and kept.
 */
describe('ValidationEditor — the all/any switch', () => {
    const GROUP_RULES = RULE_TYPES.map((r) => (r.value === 'required_if' || r.value === 'required_with' ? { ...r, governs_requiredness: true } : r));

    function mountGrouped(validations: BuilderValidation[], family: 'required' | 'constraint', fieldValidations?: BuilderValidation[]) {
        return mount(ValidationEditor, {
            props: {
                validations,
                ruleTypes: GROUP_RULES,
                operators: OPERATORS,
                valueShape: 'number',
                comparableFields: FIELDS,
                combinatorFamily: family,
                ...(fieldValidations ? { fieldValidations } : {}),
            },
        });
    }

    const combineSelect = (wrapper: ReturnType<typeof mountGrouped>) => wrapper.get('.validations__combine select');
    const lastEmit = (wrapper: ReturnType<typeof mountGrouped>) => wrapper.emitted('update:validations')!.at(-1)![0] as BuilderValidation[];

    it('shows the constraint default, ALL, and groups the constraints under OR when ANY is chosen', async () => {
        const wrapper = mountGrouped([row({ rule_type: 'min_value', rule_value: '1' }), row({ rule_type: 'min_value', rule_value: '2', sequence: 1 })], 'constraint');

        expect(wrapper.text()).toContain('The answer must pass');
        expect((combineSelect(wrapper).element as HTMLSelectElement).value).toBe('all');

        await combineSelect(wrapper).setValue('any');

        expect(lastEmit(wrapper).map((r) => [r.logic_group, r.logic_operator])).toEqual([
            ['new-constraint', 'or'],
            ['new-constraint', 'or'],
        ]);
    });

    it('says which message a respondent sees when ANY is set', () => {
        const wrapper = mountGrouped(
            [row({ rule_type: 'min_value', logic_group: 'g', logic_operator: 'or' }), row({ rule_type: 'min_value', sequence: 1, logic_group: 'g', logic_operator: 'or' })],
            'constraint',
        );

        expect((combineSelect(wrapper).element as HTMLSelectElement).value).toBe('any');
        expect(wrapper.text()).toContain('respondents see the first rule');
    });

    it('groups only the required rules on the Basics reveal, leaving the other rules as they are', async () => {
        const constraint = row({ rule_type: 'min_value', rule_value: '1', logic_group: 'c', logic_operator: 'or' });
        const r1 = row({ rule_type: 'required_if', related_field_key: 'age', operator: 'gt', rule_value: '1', sequence: 1 });
        const r2 = row({ rule_type: 'required_if', related_field_key: 'age', operator: 'gt', rule_value: '5', sequence: 2 });
        const wrapper = mountGrouped([r1, r2], 'required', [constraint, r1, r2]);

        expect(wrapper.text()).toContain('Required when');
        await combineSelect(wrapper).setValue('all');

        // The Basics surface emits ITS rows only; ConfigPanel substitutes them back positionally.
        expect(lastEmit(wrapper).map((r) => [r.rule_type, r.logic_group, r.logic_operator])).toEqual([
            ['required_if', 'new-required', 'and'],
            ['required_if', 'new-required', 'and'],
        ]);
    });

    it('shows a grouping it cannot express as a notice, keeps it, and ungroups only on request', async () => {
        const rows = [
            row({ rule_type: 'min_value', logic_group: 'a' }),
            row({ rule_type: 'min_value', sequence: 1, logic_group: 'a', logic_operator: 'or' }),
            row({ rule_type: 'min_value', sequence: 2, logic_group: 'a', logic_operator: 'and' }),
        ];
        const wrapper = mountGrouped(rows, 'constraint');

        expect(wrapper.find('.validations__combine').exists()).toBe(false);
        expect(wrapper.text()).toContain('they mix AND and OR');
        expect(wrapper.emitted('update:validations')).toBeUndefined();

        await wrapper.findAll('button').find((b) => b.text() === 'Ungroup these rules')!.trigger('click');

        expect(lastEmit(wrapper).every((r) => r.logic_group === null && r.logic_operator === null)).toBe(true);
    });

    it('adds a new rule into a grouped family', async () => {
        const wrapper = mountGrouped(
            [row({ rule_type: 'min_value', logic_group: 'g', logic_operator: 'or' }), row({ rule_type: 'min_value', sequence: 1, logic_group: 'g', logic_operator: 'or' })],
            'constraint',
        );

        await wrapper.findAll('button').find((b) => b.text().includes('Add rule'))!.trigger('click');

        expect(lastEmit(wrapper).at(-1)).toMatchObject({ logic_group: 'g', logic_operator: 'or' });
    });

    it('takes a rule out of its group when it becomes a rule of another kind', async () => {
        const wrapper = mountGrouped(
            [
                row({ rule_type: 'min_value', logic_group: 'g', logic_operator: 'or' }),
                row({ rule_type: 'min_value', sequence: 1, logic_group: 'g', logic_operator: 'or' }),
            ],
            'constraint',
        );

        await control(wrapper, 'Rule 2 check').setValue('required_if');

        expect(lastEmit(wrapper)[1]).toMatchObject({ rule_type: 'required_if', logic_group: null, logic_operator: null });
    });

    it('shows no switch for a single rule', () => {
        const wrapper = mountGrouped([row({ rule_type: 'min_value' })], 'constraint');

        expect(wrapper.find('.validations__combine').exists()).toBe(false);
    });
});

describe('ValidationEditor — groups inside a list (M269, R-33c044d2)', () => {
    const GROUP_RULES = RULE_TYPES.map((r) => (r.value === 'required_if' || r.value === 'required_with' ? { ...r, governs_requiredness: true } : r));

    function mountGroups(validations: BuilderValidation[], family: 'required' | 'constraint' | undefined, fieldValidations?: BuilderValidation[]) {
        return mount(ValidationEditor, {
            props: {
                validations,
                ruleTypes: GROUP_RULES,
                operators: OPERATORS,
                valueShape: 'number',
                comparableFields: FIELDS,
                // The Basics reveal offers only the rules that make a question required, as ConfigPanel mounts it.
                ...(family === 'required' ? { restrictToRuleTypes: ['required_if', 'required_with'] } : {}),
                ...(family ? { combinatorFamily: family } : {}),
                ...(fieldValidations ? { fieldValidations } : {}),
            },
        });
    }

    type Mounted = ReturnType<typeof mountGroups>;

    const lastEmit = (wrapper: Mounted) => wrapper.emitted('update:validations')!.at(-1)![0] as BuilderValidation[];
    const button = (scope: Pick<Mounted, 'findAll'>, text: string) => scope.findAll('button').find((b) => b.text() === text);
    const groupBox = (wrapper: Mounted, n: number) => wrapper.get(`[role="group"][aria-label="Group ${n}"]`);

    /** The parent's half: take what the editor emitted as the new list, the way ConfigPanel does. */
    async function accept(wrapper: Mounted, fieldValidations?: (rows: BuilderValidation[]) => BuilderValidation[]): Promise<void> {
        const rows = lastEmit(wrapper);
        await wrapper.setProps({ validations: rows, ...(fieldValidations ? { fieldValidations: fieldValidations(rows) } : {}) });
    }

    const cond = (value: string, extra: Partial<BuilderValidation> = {}) =>
        row({ rule_type: 'required_if', related_field_key: 'age', operator: 'gt', rule_value: value, ...extra });

    it('adds a group of one condition under "Required when", joined by ALL, under a token of its own', async () => {
        const constraint = row({ rule_type: 'min_value', rule_value: '1' });
        const r1 = cond('1', { sequence: 1 });
        const r2 = cond('5', { sequence: 2 });
        const wrapper = mountGroups([r1, r2], 'required', [constraint, r1, r2]);

        await button(wrapper, 'Add group')!.trigger('click');

        const next = lastEmit(wrapper);
        expect(next).toHaveLength(3);
        expect(next[2]).toMatchObject({ rule_type: 'required_if', logic_operator: 'and', sequence: 2 });
        expect(next[2].logic_group).toMatch(/^new-required-[0-9a-f]{16}$/);
        expect(next.slice(0, 2).map((r) => r.logic_group ?? null)).toEqual([null, null]);
    });

    it('draws a group as a box of its own, with its own way of joining, under a fixed "any of these holds"', () => {
        const rows = [cond('1', { logic_group: 'g', logic_operator: 'and' }), cond('5', { sequence: 1, logic_group: 'g', logic_operator: 'and' }), cond('9', { sequence: 2 })];
        const wrapper = mountGroups(rows, 'required');

        const box = groupBox(wrapper, 1);
        expect(box.findAll('.validations__row')).toHaveLength(2);
        expect((box.get('select').element as HTMLSelectElement).value).toBe('all');
        expect(wrapper.text()).toContain('Required when any of these holds');
        expect(wrapper.find('.validations__combine').exists()).toBe(false);
        expect(wrapper.find('.validations__custom').exists()).toBe(false);
        // The rule outside the group is drawn on its own, after it.
        expect(wrapper.findAll('.validations__row')).toHaveLength(3);
    });

    it('adds a condition to a group right after its last one, joined the group’s way', async () => {
        const rows = [cond('1', { logic_group: 'g', logic_operator: 'and' }), cond('5', { sequence: 1, logic_group: 'g', logic_operator: 'and' }), cond('9', { sequence: 2 })];
        const wrapper = mountGroups(rows, 'required');

        await button(groupBox(wrapper, 1), 'Add to this group')!.trigger('click');

        expect(lastEmit(wrapper).map((r) => [r.sequence, r.rule_value, r.logic_group ?? null, r.logic_operator ?? null])).toEqual([
            [0, '1', 'g', 'and'],
            [1, '5', 'g', 'and'],
            [2, null, 'g', 'and'],
            [3, '9', null, null],
        ]);
    });

    it('changes one group’s way and ungroups one group, touching no other rule', async () => {
        const rows = [
            row({ rule_type: 'min_value', rule_value: '1', logic_group: 'a', logic_operator: 'or' }),
            row({ rule_type: 'min_value', rule_value: '2', sequence: 1, logic_group: 'a', logic_operator: 'or' }),
            row({ rule_type: 'min_value', rule_value: '3', sequence: 2, logic_group: 'b', logic_operator: 'or' }),
            row({ rule_type: 'min_value', rule_value: '4', sequence: 3, logic_group: 'b', logic_operator: 'or' }),
        ];
        const wrapper = mountGroups(rows, 'constraint');

        expect(wrapper.text()).toContain('The answer must pass all of these rules');
        await groupBox(wrapper, 1).get('select').setValue('all');
        expect(lastEmit(wrapper).map((r) => r.logic_operator)).toEqual(['and', 'and', 'or', 'or']);

        await button(groupBox(wrapper, 2), 'Ungroup')!.trigger('click');
        expect(lastEmit(wrapper).map((r) => [r.logic_group, r.logic_operator])).toEqual([
            ['a', 'or'],
            ['a', 'or'],
            [null, null],
            [null, null],
        ]);
    });

    it('says which message a respondent sees for a group of rules any one of which will do', () => {
        const rows = [
            row({ rule_type: 'min_value', logic_group: 'a', logic_operator: 'or' }),
            row({ rule_type: 'min_value', sequence: 1, logic_group: 'a', logic_operator: 'or' }),
            row({ rule_type: 'min_value', sequence: 2 }),
        ];

        expect(groupBox(mountGroups(rows, 'constraint'), 1).text()).toContain('respondents see its first rule’s message');
    });

    // The defect R-33c044d2 understated: under "all of these hold", removing one of two conditions and adding one put up
    // the notice that blames a template.
    it('removes a condition from "all of these hold" and adds one without the template notice', async () => {
        const constraint = row({ rule_type: 'min_value', rule_value: '1' });
        const rows = [cond('1', { sequence: 1, logic_group: 'u', logic_operator: 'and' }), cond('5', { sequence: 2, logic_group: 'u', logic_operator: 'and' })];
        const whole = (subset: BuilderValidation[]) => [constraint, ...subset];
        const wrapper = mountGroups(rows, 'required', whole(rows));

        await wrapper.get('[aria-label="Remove rule 2"]').trigger('click');
        await accept(wrapper, whole);
        await button(wrapper, 'Add rule')!.trigger('click');
        await accept(wrapper, whole);

        expect(wrapper.find('.validations__custom').exists()).toBe(false);
        expect(wrapper.find('.validations__combine select').exists()).toBe(true);
    });

    it('builds "(A and B) or C" by clicks alone: C, then a group holding A and B', async () => {
        const wrapper = mountGroups([], 'required');

        await button(wrapper, 'Add rule')!.trigger('click');
        await accept(wrapper);
        await button(wrapper, 'Add group')!.trigger('click');
        await accept(wrapper);
        await button(groupBox(wrapper, 1), 'Add to this group')!.trigger('click');
        await accept(wrapper);

        const rows = lastEmit(wrapper);
        expect(rows.map((r) => [r.sequence, r.rule_type, r.logic_operator ?? null])).toEqual([
            [0, 'required_if', null],
            [1, 'required_if', 'and'],
            [2, 'required_if', 'and'],
        ]);
        expect(rows[0].logic_group ?? null).toBeNull();
        expect(rows[1].logic_group).toMatch(/^new-required-/);
        expect(rows[2].logic_group).toBe(rows[1].logic_group);
        expect(groupBox(wrapper, 1).findAll('.validations__row')).toHaveLength(2);
        expect(wrapper.text()).toContain('Required when any of these holds');
    });

    // A group holding every condition means exactly what the "all of these hold" switch says, and after a reload the two
    // cannot be told apart, so it is drawn as the switch. Add group from there keeps it as the first group.
    it('keeps "all of these hold" as group 1 when a group is added beside it, so C can stand on its own', async () => {
        const rows = [cond('1', { logic_group: 'u', logic_operator: 'and' }), cond('5', { sequence: 1, logic_group: 'u', logic_operator: 'and' })];
        const wrapper = mountGroups(rows, 'required');
        expect((wrapper.get('.validations__combine select').element as HTMLSelectElement).value).toBe('all');

        await button(wrapper, 'Add group')!.trigger('click');
        await accept(wrapper);
        expect(groupBox(wrapper, 1).findAll('.validations__row')).toHaveLength(2);
        await button(groupBox(wrapper, 2), 'Ungroup')!.trigger('click');

        expect(lastEmit(wrapper).map((r) => [r.rule_value, r.logic_group ?? null, r.logic_operator ?? null])).toEqual([
            ['1', 'u', 'and'],
            ['5', 'u', 'and'],
            [null, null, null],
        ]);
    });

    it('offers no Add group where it cannot add one: with no family, or under the template notice', () => {
        const mixed = [
            row({ rule_type: 'min_value', logic_group: 'a' }),
            row({ rule_type: 'min_value', sequence: 1, logic_group: 'a', logic_operator: 'or' }),
            row({ rule_type: 'min_value', sequence: 2, logic_group: 'a', logic_operator: 'and' }),
        ];

        expect(button(mountGroups([row({ rule_type: 'min_value' })], undefined), 'Add group')).toBeUndefined();
        expect(button(mountGroups(mixed, 'constraint'), 'Add group')).toBeUndefined();
    });

    // M269's first E2E run: a group added to an empty list holds the whole family, so its second rule made it the switch
    // and the next "Add rule" joined it — "(A or B) and C" came out "A or B or C". A group starts beside a rule.
    it('offers Add group only once the list holds a rule of its kind', async () => {
        const wrapper = mountGroups([], 'constraint');
        expect(button(wrapper, 'Add group')).toBeUndefined();

        await button(wrapper, 'Add rule')!.trigger('click');
        await accept(wrapper);
        expect(button(wrapper, 'Add group')).toBeDefined();

        // Another kind's rule is not enough: on the Validation tab, a required condition does not start a group of rules.
        expect(button(mountGroups([cond('1')], 'constraint'), 'Add group')).toBeUndefined();
    });

    it('builds "(A or B) and C" on the Validation tab, C first, and keeps C on its own', async () => {
        const wrapper = mountGroups([], 'constraint');

        await button(wrapper, 'Add rule')!.trigger('click');
        await accept(wrapper);
        await button(wrapper, 'Add group')!.trigger('click');
        await accept(wrapper);
        await button(groupBox(wrapper, 1), 'Add to this group')!.trigger('click');
        await accept(wrapper);

        expect(lastEmit(wrapper).map((r) => [r.logic_group === lastEmit(wrapper)[1].logic_group, r.logic_operator ?? null])).toEqual([
            [false, null],
            [true, 'or'],
            [true, 'or'],
        ]);
        expect(wrapper.text()).toContain('The answer must pass all of these rules');
    });

    it('draws a rule of another kind on its own on the Validation tab, even when it is in a group', () => {
        const rows = [
            cond('1', { logic_group: 'r', logic_operator: 'and' }),
            cond('5', { sequence: 1, logic_group: 'r', logic_operator: 'and' }),
            row({ rule_type: 'min_value', sequence: 2, logic_group: 'a', logic_operator: 'or' }),
        ];
        const wrapper = mountGroups(rows, 'constraint');

        expect(wrapper.findAll('[role="group"]')).toHaveLength(1);
        expect(groupBox(wrapper, 1).findAll('.validations__row')).toHaveLength(1);
    });
});

describe('ValidationEditor — "No negative numbers" is a rule like any other (M176, R-61d43278)', () => {
    // The user (2026-10-16): "include the allow negative in the rules since it is really a validation rule". It was a Basics
    // checkbox derived from a hidden "Minimum value 0" row, so deleting that row here ticked the box back on.
    const zero = () => row({ rule_type: 'min_value', rule_value: '0' });

    it('offers it to a number, beside Minimum value, and to nothing else', () => {
        expect(optionLabels(mountEditor('number', [row({ rule_type: 'min_value' })]), 'Rule 1 check')).toContain('No negative numbers');
        expect(optionLabels(mountEditor('duration', [row({ rule_type: 'min_value' })]), 'Rule 1 check')).not.toContain('No negative numbers');
        expect(optionLabels(mountEditor('text', [row()]), 'Rule 1 check')).not.toContain('No negative numbers');
    });

    it('stores what it always stored — a minimum of 0 — when chosen', async () => {
        const wrapper = mountEditor('number', [row({ rule_type: 'greater_than_field' })]);

        await control(wrapper, 'Rule 1 check').setValue('no_negative_numbers');

        const [emitted] = wrapper.emitted('update:validations')!.at(-1) as [BuilderValidation[]];
        expect(emitted).toHaveLength(1);
        expect(emitted[0]).toMatchObject({ rule_type: 'min_value', rule_value: '0', expression: null, related_field_key: null });
    });

    it('shows an existing minimum of 0 under that name, with no value to type', () => {
        const wrapper = mountEditor('number', [zero()]);

        expect((control(wrapper, 'Rule 1 check').element as HTMLSelectElement).value).toBe('no_negative_numbers');
        expect(wrapper.find('[aria-label="Rule 1 value"]').exists()).toBe(false);
    });

    it('keeps a Minimum value chosen by the author as one, even while its value reads 0', async () => {
        // Typing "0.5" passes through "0": the row must not turn into "No negative numbers" under the author's fingers.
        const wrapper = mountEditor('number', [zero()]);

        await control(wrapper, 'Rule 1 check').setValue('min_value');
        const [chosen] = wrapper.emitted('update:validations')!.at(-1) as [BuilderValidation[]];
        expect(chosen[0]).toMatchObject({ rule_type: 'min_value', rule_value: null });

        await wrapper.setProps({ validations: [{ ...chosen[0], rule_value: '0' }] });
        expect((control(wrapper, 'Rule 1 check').element as HTMLSelectElement).value).toBe('min_value');
        expect(wrapper.find('[aria-label="Rule 1 value"]').exists()).toBe(true);
    });
});

describe('ValidationEditor — a number limit that may be another question’s answer (M178, R-917496f9)', () => {
    // The pairing is the server's `bound_counterpart` (ValidationRuleType::boundCounterpart()), never a client list.
    const BOUNDS: RuleTypeOption[] = [
        { value: 'min_value', label: 'Minimum value', shapes: ['number', 'duration', 'scale'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, governs_requiredness: false, related_comparison: null, bound_counterpart: 'at_least_field' },
        { value: 'max_value', label: 'Maximum value', shapes: ['number', 'duration', 'scale'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, governs_requiredness: false, related_comparison: null, bound_counterpart: 'at_most_field' },
        { value: 'at_least_field', label: 'At least another question', shapes: ['number', 'duration'], takes_operator: false, takes_related_field: true, operator_may_be_empty: false, governs_relevance: false, governs_requiredness: false, related_comparison: 'gte', bound_counterpart: 'min_value' },
        { value: 'at_most_field', label: 'At most another question', shapes: ['number', 'duration'], takes_operator: false, takes_related_field: true, operator_may_be_empty: false, governs_relevance: false, governs_requiredness: false, related_comparison: 'lte', bound_counterpart: 'max_value' },
    ];
    const COMPARABLE: ComparableField[] = [
        { key: 'age', label: 'Your age', value_shape: 'number', computed: false },
        { key: 'total', label: 'Total', value_shape: 'number', computed: true },
    ];
    const mountBounds = (valueShape: string, validations: BuilderValidation[]) =>
        mount(ValidationEditor, {
            props: { validations, ruleTypes: BOUNDS, operators: OPERATORS, valueShape, comparableFields: COMPARABLE },
        });
    const lastEmitted = (wrapper: ReturnType<typeof mountBounds>): BuilderValidation[] => {
        const events = wrapper.emitted('update:validations') ?? [];

        return events[events.length - 1]?.[0] as BuilderValidation[];
    };

    it('offers a Minimum row "A number · Another question’s answer", and the answer stores the counterpart with no value', async () => {
        const wrapper = mountBounds('number', [row({ rule_type: 'min_value', rule_value: '5', shown_as: 'rule' })]);

        expect(optionLabels(wrapper, 'Rule 1 compares with')).toEqual(['A number', 'Another question’s answer']);
        expect((control(wrapper, 'Rule 1 compares with').element as HTMLSelectElement).value).toBe('number');

        await control(wrapper, 'Rule 1 compares with').setValue('answer');

        const [saved] = lastEmitted(wrapper);
        expect(saved.rule_type).toBe('at_least_field');
        // A "5" left behind would come back if the author switched back — a value nobody typed for this rule.
        expect(saved.rule_value).toBeNull();
        expect(saved.related_field_key).toBeNull();
    });

    it('shows an At most row as "Another question’s answer", and switching back stores the maximum without the question', async () => {
        const wrapper = mountBounds('number', [row({ rule_type: 'at_most_field', related_field_key: 'age' })]);

        expect((control(wrapper, 'Rule 1 compares with').element as HTMLSelectElement).value).toBe('answer');

        await control(wrapper, 'Rule 1 compares with').setValue('number');

        const [saved] = lastEmitted(wrapper);
        expect(saved.rule_type).toBe('max_value');
        expect(saved.related_field_key).toBeNull();
    });

    it('offers no such choice for No negative numbers, nor where the counterpart cannot take the question (a Likert scale)', () => {
        const noNegatives = mountBounds('number', [row({ rule_type: 'min_value', rule_value: '0', shown_as: 'no_negatives' })]);
        expect(noNegatives.find('[aria-label="Rule 1 compares with"]').exists()).toBe(false);

        const scale = mountBounds('scale', [row({ rule_type: 'min_value', rule_value: '2' })]);
        expect(scale.find('[aria-label="Rule 1 compares with"]').exists()).toBe(false);
    });

    it('offers a calculation among the compared questions, now that a rule reads one (D149), and keeps one a row already names', () => {
        const fresh = mountBounds('number', [row({ rule_type: 'at_least_field' })]);
        const offered = optionLabels(fresh, 'Rule 1 compared field');
        expect(offered.some((label) => label.startsWith('Your age'))).toBe(true);
        expect(offered.some((label) => label.startsWith('Total'))).toBe(true);

        const named = mountBounds('number', [row({ rule_type: 'at_least_field', related_field_key: 'total' })]);
        expect(optionLabels(named, 'Rule 1 compared field').some((label) => label.startsWith('Total'))).toBe(true);
    });
});
