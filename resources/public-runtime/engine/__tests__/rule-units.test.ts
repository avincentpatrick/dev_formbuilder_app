/**
 * M269 (`R-33c044d2`): a group BESIDE a rule of its own family — the shape the builder's "Add group" makes. The golden
 * vectors cover a group that holds a whole family, and a group per family, but not a group and a lone rule in one
 * family; this pins what both make: "(A and B) or C" under Required when…, and "(A or B) and C" for an answer's rules.
 * The PHP half is `tests/Feature/Forms/FieldValidationRetentionTest.php`, on rows the builder's payload saved.
 */

import { describe, expect, it } from 'vitest';

import type { EngineValue } from '../coercion';
import type { SchemaField, SemanticInput, ValidationRow } from '../schema';
import { errorPath, makeSemanticValidator } from '../semantic-validator';

type Rule = Partial<ValidationRow> & Pick<ValidationRow, 'rule_type'>;

function field(key: string, extra: Partial<SchemaField> = {}): SchemaField {
    return {
        id: key,
        key,
        sequence: 0,
        field_type: 'short_text',
        is_required: 'optional',
        form_section_id: null,
        relevant_expression: null,
        calculate: null,
        options: null,
        cascade: null,
        grid: null,
        media: null,
        visibility: null,
        ...extra,
    };
}

function rules(fieldKey: string, list: Rule[]): ValidationRow[] {
    return list.map((rule, index) => ({
        id: `${fieldKey}-${index}`,
        form_field_id: fieldKey,
        sequence: index,
        operator: null,
        related_form_field_id: null,
        rule_value: null,
        expression: null,
        logic_group: null,
        logic_operator: null,
        error_message: null,
        error_message_translations: null,
        ...rule,
    }));
}

function errors(fields: SchemaField[], validations: ValidationRow[], answers: Record<string, EngineValue>): string[] {
    const input: SemanticInput = {
        fields: fields.map((f, index) => ({ ...f, sequence: index })),
        sections: [],
        validations,
        answers,
        locale: 'en',
        now: null,
    };

    return makeSemanticValidator()
        .evaluate(input)
        .errors.map((error) => `${errorPath(error)}:${error.rule}`)
        .sort();
}

describe('a group beside a lone rule of its own family (M269)', () => {
    // As the builder saves it: every member of the group carries the group's connective, the lone rule carries none.
    const required = rules('code', [
        { rule_type: 'required_if', operator: 'eq', related_form_field_id: 'urgent', rule_value: 'yes' },
        { rule_type: 'required_if', operator: 'gt', related_form_field_id: 'age', rule_value: '17', logic_group: 'g', logic_operator: 'and' },
        { rule_type: 'required_if', operator: 'eq', related_form_field_id: 'consent', rule_value: 'yes', logic_group: 'g', logic_operator: 'and' },
    ]);
    const fields = [field('age', { field_type: 'integer' }), field('consent'), field('urgent'), field('code', { is_required: 'conditional' })];

    for (const a of [false, true]) {
        for (const b of [false, true]) {
            for (const c of [false, true]) {
                const expected = (a && b) || c;

                it(`requires the question exactly when (A and B) or C — A ${a}, B ${b}, C ${c}`, () => {
                    const answers = { age: a ? 20 : 10, consent: b ? 'yes' : 'no', urgent: c ? 'yes' : 'no' };

                    expect(errors(fields, required, answers)).toEqual(expected ? ['code:field_required'] : []);
                });
            }
        }
    }

    // Skip rules combine the way required ones do. No vector had two skip units with only one holding, so an engine that
    // combined them by ALL passed every suite (measured by a mutant, M269).
    const skip = rules('code', [
        { rule_type: 'skip_if', operator: 'eq', related_form_field_id: 'urgent', rule_value: 'yes' },
        { rule_type: 'skip_if', operator: 'gt', related_form_field_id: 'age', rule_value: '17', logic_group: 'g', logic_operator: 'and' },
        { rule_type: 'skip_if', operator: 'eq', related_form_field_id: 'consent', rule_value: 'yes', logic_group: 'g', logic_operator: 'and' },
    ]);

    it.each([
        [false, false, false],
        [true, false, false],
        [true, true, false],
        [false, false, true],
    ])('skips the question exactly when (A and B) or C — A %s, B %s, C %s', (a, b, c) => {
        const input: SemanticInput = {
            fields: fields.map((f, index) => ({ ...f, sequence: index, is_required: 'optional' })),
            sections: [],
            validations: skip,
            answers: { age: a ? 20 : 10, consent: b ? 'yes' : 'no', urgent: c ? 'yes' : 'no' },
            locale: 'en',
            now: null,
        };

        expect(makeSemanticValidator().evaluate(input).fieldRelevance.code).toBe(!((a && b) || c));
    });

    // "(A or B) and C" for an answer: at least 10 or at most 2, and at most 20.
    const constraint = rules('val', [
        { rule_type: 'min_value', rule_value: '10', logic_group: 'g', logic_operator: 'or' },
        { rule_type: 'max_value', rule_value: '2', logic_group: 'g', logic_operator: 'or' },
        { rule_type: 'max_value', rule_value: '20' },
    ]);
    const number = [field('val', { field_type: 'integer' })];

    it.each([
        [0, []],
        [5, ['val:min_value']],
        [15, []],
        [25, ['val:max_value']],
    ] as const)('takes %s only when it passes (A or B) and C', (val, expected) => {
        expect(errors(number, constraint, { val })).toEqual(expected);
    });
});
