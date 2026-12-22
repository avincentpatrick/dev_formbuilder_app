import { describe, expect, it } from 'vitest';
import type { BuilderValidation, RuleTypeOption } from './types';
import {
    addGroup,
    addToGroup,
    applyCombinator,
    describeGrouping,
    familyOf,
    joinFamily,
    layoutOf,
    randomToken,
    removeRule,
    setGroupCombinator,
    ungroupGroup,
} from './rule-grouping';

/**
 * M131 (`R-799d60f5`, `D80`) — one all/any switch per family, mapped onto the engines' flat groups: what the switch
 * can show, what it writes, and that it never touches another family or a grouping it cannot show.
 */

function rule(value: string, family: 'required' | 'skip' | 'constraint'): RuleTypeOption {
    return {
        value,
        label: value,
        shapes: ['text', 'number'],
        takes_operator: family !== 'constraint',
        takes_related_field: family !== 'constraint',
        operator_may_be_empty: false,
        governs_requiredness: family === 'required',
        governs_relevance: family === 'skip',
        related_comparison: null,
    };
}

const RULES = [rule('required_if', 'required'), rule('skip_if', 'skip'), rule('min_length', 'constraint'), rule('max_length', 'constraint')];

function row(rule_type: string | null, sequence: number, extra: Partial<BuilderValidation> = {}): BuilderValidation {
    return {
        rule_type,
        operator: null,
        rule_value: null,
        expression: null,
        error_message: null,
        related_field_key: null,
        logic_group: null,
        logic_operator: null,
        sequence,
        ...extra,
    };
}

describe('the family a rule is folded in', () => {
    it('reads the transmitted facts, and a raw expression is a constraint', () => {
        expect(familyOf(row('required_if', 0), RULES)).toBe('required');
        expect(familyOf(row('skip_if', 0), RULES)).toBe('skip');
        expect(familyOf(row('min_length', 0), RULES)).toBe('constraint');
        expect(familyOf(row(null, 0, { expression: '. > 1' }), RULES)).toBe('constraint');
    });
});

describe('what the switch can show', () => {
    it('reads no group as the family default: ANY for required, ALL for constraints', () => {
        const rows = [row('required_if', 0), row('required_if', 1), row('min_length', 2), row('max_length', 3)];

        expect(describeGrouping(rows, 'required', RULES)).toEqual({ kind: 'plain', combinator: 'any' });
        expect(describeGrouping(rows, 'constraint', RULES)).toEqual({ kind: 'plain', combinator: 'all' });
    });

    it('reads one group of the whole family, joined one way, as that combinator', () => {
        const rows = [
            row('required_if', 0, { logic_group: 'g', logic_operator: 'and' }),
            row('required_if', 1, { logic_group: 'g', logic_operator: 'and' }),
        ];

        expect(describeGrouping(rows, 'required', RULES)).toEqual({ kind: 'grouped', combinator: 'all', token: 'g' });
    });

    it('calls every other shape custom, with the reason in words', () => {
        const reason = (rows: BuilderValidation[]): string => {
            const g = describeGrouping(rows, 'constraint', RULES);
            return g.kind === 'custom' ? g.reason : 'not custom';
        };

        expect(reason([row('min_length', 0, { logic_group: 'a' }), row('max_length', 1, { logic_group: 'a', logic_operator: 'or' }), row('required_if', 2, { logic_group: 'a', logic_operator: 'or' })])).toContain('another kind');
        expect(reason([row('min_length', 0, { logic_group: 'a' }), row('max_length', 1, { logic_group: 'a' })])).toContain('does not say how it joins');
        expect(
            reason([
                row('min_length', 0, { logic_group: 'a' }),
                row('max_length', 1, { logic_group: 'a', logic_operator: 'or' }),
                row(null, 2, { expression: '. != 1', logic_group: 'a', logic_operator: 'and' }),
            ]),
        ).toContain('mix AND and OR');
    });

    // M269 (`R-33c044d2`): a group the author has just added starts with one rule, and it must show as a group so that
    // a second can be added to it. Until M269 a one-rule group read as a plain rule.
    it('reads a one-rule group as a group, joined the way its rule says or else the other way from the default', () => {
        expect(describeGrouping([row('min_length', 0, { logic_group: 'a', logic_operator: 'and' })], 'constraint', RULES)).toEqual({
            kind: 'nested',
            groups: [{ token: 'a', combinator: 'all' }],
        });
        expect(describeGrouping([row('min_length', 0, { logic_group: 'a' })], 'constraint', RULES)).toEqual({
            kind: 'nested',
            groups: [{ token: 'a', combinator: 'any' }],
        });
    });

    it('reads several groups, and a group beside single rules, as groups under the family default (M269)', () => {
        const twoGroups = [
            row('min_length', 0, { logic_group: 'a', logic_operator: 'or' }),
            row('max_length', 1, { logic_group: 'a', logic_operator: 'or' }),
            row('min_length', 2, { logic_group: 'b', logic_operator: 'and' }),
            row('max_length', 3, { logic_group: 'b', logic_operator: 'and' }),
        ];
        const someGrouped = [row('required_if', 0, { logic_group: 'g', logic_operator: 'and' }), row('required_if', 1, { logic_group: 'g', logic_operator: 'and' }), row('required_if', 2)];

        expect(describeGrouping(twoGroups, 'constraint', RULES)).toEqual({
            kind: 'nested',
            groups: [
                { token: 'a', combinator: 'any' },
                { token: 'b', combinator: 'all' },
            ],
        });
        expect(describeGrouping(someGrouped, 'required', RULES)).toEqual({ kind: 'nested', groups: [{ token: 'g', combinator: 'all' }] });
    });
});

describe('what the switch writes', () => {
    it('groups the family under its new-family token with the connective on every member, and touches no other row', () => {
        const required = row('required_if', 0);
        const rows = [required, row('min_length', 1), row('max_length', 2)];

        const next = applyCombinator(rows, 'constraint', 'any', RULES);

        expect(next[0]).toBe(required);
        expect(next.slice(1).map((r) => [r.logic_group, r.logic_operator])).toEqual([
            ['new-constraint', 'or'],
            ['new-constraint', 'or'],
        ]);
        expect(describeGrouping(next, 'constraint', RULES)).toEqual({ kind: 'grouped', combinator: 'any', token: 'new-constraint' });
    });

    it('keeps the family’s own group uuid when it switches combinator', () => {
        const rows = [row('required_if', 0, { logic_group: 'uuid-1', logic_operator: 'and' }), row('required_if', 1, { logic_group: 'uuid-1', logic_operator: 'and' })];

        const next = applyCombinator(rows, 'required', 'all', RULES);

        expect(next.map((r) => r.logic_group)).toEqual(['uuid-1', 'uuid-1']);
    });

    it('ungroups the family on its default, writing null on both columns', () => {
        const rows = [row('min_length', 0, { logic_group: 'g', logic_operator: 'or' }), row('max_length', 1, { logic_group: 'g', logic_operator: 'or' })];

        expect(applyCombinator(rows, 'constraint', 'all', RULES).map((r) => [r.logic_group, r.logic_operator])).toEqual([
            [null, null],
            [null, null],
        ]);
    });

    it('never reuses a token another family also holds', () => {
        const rows = [
            row('required_if', 0, { logic_group: 'shared', logic_operator: 'and' }),
            row('min_length', 1, { logic_group: 'shared' }),
            row('max_length', 2),
        ];

        const next = applyCombinator(rows, 'constraint', 'any', RULES);

        expect(next[1].logic_group).toBe('new-constraint');
        expect(next[0].logic_group).toBe('shared');
    });
});

describe('a rule joining its family', () => {
    it('joins a grouped family, and stands alone in a plain or custom one', () => {
        const grouped = [row('min_length', 0, { logic_group: 'g', logic_operator: 'or' }), row('max_length', 1, { logic_group: 'g', logic_operator: 'or' })];

        expect(joinFamily(grouped, 'constraint', RULES)).toEqual({ logic_group: 'g', logic_operator: 'or' });
        expect(joinFamily([row('min_length', 0), row('max_length', 1)], 'constraint', RULES)).toEqual({ logic_group: null, logic_operator: null });
        expect(joinFamily([row('min_length', 0, { logic_group: 'a' }), row('max_length', 1)], 'constraint', RULES)).toEqual({ logic_group: null, logic_operator: null });
    });
});

// ── M269 (`R-33c044d2`) — groups inside a rule list ─────────────────────────────────────────────────────────────────

/** A mint that answers from a list, so a test names every token it expects. */
function mints(...tokens: string[]): () => string {
    let next = 0;

    return () => tokens[Math.min(next++, tokens.length - 1)];
}

describe('what the editor lays out', () => {
    it('lays a group out where its first rule stands, holding every rule of it, and other kinds of rule on their own', () => {
        const rows = [
            row('min_length', 0),
            row('required_if', 1, { logic_group: 'r', logic_operator: 'and' }),
            row('max_length', 2, { logic_group: 'a', logic_operator: 'or' }),
            row('min_length', 3),
            row('max_length', 4, { logic_group: 'a', logic_operator: 'or' }),
        ];

        expect(layoutOf(rows, 'constraint', RULES)).toEqual([
            { kind: 'rule', index: 0 },
            { kind: 'rule', index: 1 },
            { kind: 'group', token: 'a', combinator: 'any', indices: [2, 4] },
            { kind: 'rule', index: 3 },
        ]);
    });

    it('lays every rule out on its own when the family is plain, one switch, or a grouping it cannot show', () => {
        const switched = [row('min_length', 0, { logic_group: 'g', logic_operator: 'or' }), row('max_length', 1, { logic_group: 'g', logic_operator: 'or' })];
        const mixed = [row('min_length', 0, { logic_group: 'g' }), row('max_length', 1, { logic_group: 'g', logic_operator: 'or' }), row('min_length', 2, { logic_group: 'g', logic_operator: 'and' })];

        for (const rows of [[row('min_length', 0), row('max_length', 1)], switched, mixed]) {
            expect(layoutOf(rows, 'constraint', RULES)).toEqual([
                { kind: 'rule', index: 0 },
                { kind: 'rule', index: 1 },
                ...(rows.length === 3 ? [{ kind: 'rule', index: 2 }] : []),
            ]);
        }
    });
});

describe('adding a group', () => {
    const seed = row('required_if', 99);

    it('adds a group of one rule under a fresh token, joined the other way from the family default, numbered by position', () => {
        const rows = [row('required_if', 0), row('required_if', 1)];

        const next = addGroup(rows, 'required', RULES, seed, rows, mints('abc'));

        expect(next.map((r) => [r.sequence, r.logic_group, r.logic_operator])).toEqual([
            [0, null, null],
            [1, null, null],
            [2, 'new-required-abc', 'and'],
        ]);
        expect(describeGrouping(next, 'required', RULES)).toEqual({ kind: 'nested', groups: [{ token: 'new-required-abc', combinator: 'all' }] });
        // A constraint group starts the other way: constraints combine as ALL, so a group is worth having as ANY.
        expect(addGroup([], 'constraint', RULES, row('min_length', 0), [], mints('x'))[0]).toMatchObject({ logic_group: 'new-constraint-x', logic_operator: 'or' });
    });

    it('never mints a token the field already holds, in any family', () => {
        const rows = [row('required_if', 0, { logic_group: 'new-required-abc', logic_operator: 'and' })];
        const whole = [row('min_length', 0, { logic_group: 'new-required-def', logic_operator: 'or' }), ...rows];

        const next = addGroup(rows, 'required', RULES, seed, whole, mints('abc', 'def', 'ghi'));

        expect(next.at(-1)!.logic_group).not.toBe('new-required-abc');
        expect(next.at(-1)!.logic_group).not.toBe('new-required-def');
        expect(next[0].logic_group).toBe('new-required-abc');
    });

    it('mints a different token every time by default, one the server accepts', () => {
        const tokens = new Set(Array.from({ length: 20 }, () => `new-constraint-${randomToken()}`));

        expect(tokens.size).toBe(20);
        for (const token of tokens) expect(token).toMatch(/^[A-Za-z0-9-]{1,64}$/);
    });

    it('keeps a whole-family group on the other combinator as the first group, so "all of these" still means all of these', () => {
        const rows = [row('required_if', 0, { logic_group: 'u', logic_operator: 'and' }), row('required_if', 1, { logic_group: 'u', logic_operator: 'and' })];

        const next = addGroup(rows, 'required', RULES, seed, rows, mints('n'));

        expect(next.map((r) => r.logic_group)).toEqual(['u', 'u', 'new-required-n']);
        expect(describeGrouping(next, 'required', RULES)).toEqual({
            kind: 'nested',
            groups: [
                { token: 'u', combinator: 'all' },
                { token: 'new-required-n', combinator: 'all' },
            ],
        });
    });

    it('ungroups a whole-family group on the default first, since it says nothing single rules do not', () => {
        const rows = [row('required_if', 0, { logic_group: 'u', logic_operator: 'or' }), row('required_if', 1, { logic_group: 'u', logic_operator: 'or' })];

        const next = addGroup(rows, 'required', RULES, seed, rows, mints('n'));

        expect(next.map((r) => [r.logic_group, r.logic_operator])).toEqual([
            [null, null],
            [null, null],
            ['new-required-n', 'and'],
        ]);
    });
});

describe('editing a group', () => {
    const rows = [
        row('required_if', 0, { logic_group: 'a', logic_operator: 'and' }),
        row('required_if', 1, { logic_group: 'a', logic_operator: 'and' }),
        row('required_if', 2),
        row('required_if', 3, { logic_group: 'b', logic_operator: 'and' }),
    ];

    it('adds a rule right after the group’s last rule, with the group’s connective, renumbering every rule', () => {
        const next = addToGroup(rows, 'a', 'all', row('required_if', 99));

        expect(next.map((r) => [r.sequence, r.logic_group, r.logic_operator])).toEqual([
            [0, 'a', 'and'],
            [1, 'a', 'and'],
            [2, 'a', 'and'],
            [3, null, null],
            [4, 'b', 'and'],
        ]);
    });

    it('changes one group’s connective on every rule of it, and nothing else', () => {
        const next = setGroupCombinator(rows, 'a', 'any');

        expect(next.map((r) => r.logic_operator)).toEqual(['or', 'or', null, 'and']);
        expect(next[2]).toBe(rows[2]);
    });

    it('ungroups one group and leaves the others', () => {
        expect(ungroupGroup(rows, 'a').map((r) => [r.logic_group, r.logic_operator])).toEqual([
            [null, null],
            [null, null],
            [null, null],
            ['b', 'and'],
        ]);
    });
});

describe('removing a rule', () => {
    it('renumbers what is left, and keeps the groups of a family that has them', () => {
        const rows = [row('required_if', 0, { logic_group: 'a', logic_operator: 'and' }), row('required_if', 1, { logic_group: 'a', logic_operator: 'and' }), row('required_if', 2)];

        expect(removeRule(rows, 0, 'required', RULES).map((r) => [r.sequence, r.logic_group])).toEqual([
            [0, 'a'],
            [1, null],
        ]);
    });

    it('ungroups the one rule left of a whole-family group', () => {
        const rows = [row('required_if', 0, { logic_group: 'u', logic_operator: 'and' }), row('required_if', 1, { logic_group: 'u', logic_operator: 'and' })];

        expect(removeRule(rows, 1, 'required', RULES)).toEqual([row('required_if', 0)]);
    });

    // The defect R-33c044d2 understated: under "all of these hold", removing one of two conditions and adding one put up
    // the notice that blames a template, because the rule left kept its group and the new one joined none.
    it('never turns "all of these hold" into the template notice by a removal and an addition', () => {
        const rows = [row('required_if', 0, { logic_group: 'u', logic_operator: 'and' }), row('required_if', 1, { logic_group: 'u', logic_operator: 'and' })];

        const left = removeRule(rows, 1, 'required', RULES);
        const added = [...left, { ...row('required_if', 1), ...joinFamily(left, 'required', RULES) }];

        expect(describeGrouping(added, 'required', RULES).kind).not.toBe('custom');
    });

    // M269: kept, a group of one holding the whole family turns into the switch on its second rule, and the next rule added
    // joins it — "(A or B) and C" built that way came out "A or B or C".
    it('ungroups a group of one left with nothing beside it, and keeps one that has a rule beside it', () => {
        const rows = [row('required_if', 0), row('required_if', 1, { logic_group: 'g', logic_operator: 'and' }), row('required_if', 2)];

        expect(removeRule(rows, 0, 'required', RULES).map((r) => r.logic_group)).toEqual(['g', null]);
        expect(removeRule(removeRule(rows, 0, 'required', RULES), 1, 'required', RULES)).toEqual([row('required_if', 0)]);
    });

    it('leaves a grouping it cannot show exactly as it is', () => {
        const rows = [row('required_if', 0, { logic_group: 'x', logic_operator: 'and' }), row('min_length', 1, { logic_group: 'x', logic_operator: 'and' }), row('required_if', 2)];

        expect(removeRule(rows, 2, 'required', RULES).map((r) => r.logic_group)).toEqual(['x', 'x']);
    });

    it('takes the family from the whole field, not only the rows this list shows', () => {
        const constraint = row('min_length', 0);
        const r1 = row('required_if', 1, { logic_group: 'u', logic_operator: 'and' });
        const r2 = row('required_if', 2, { logic_group: 'u', logic_operator: 'and' });

        expect(removeRule([r1, r2], 1, 'required', RULES, [constraint, r1, r2])[0]).toMatchObject({ logic_group: null, logic_operator: null });
    });
});

describe('a rule joining a family that has groups', () => {
    it('stands alone, beside the groups', () => {
        const rows = [row('required_if', 0, { logic_group: 'a', logic_operator: 'and' }), row('required_if', 1)];

        expect(joinFamily(rows, 'required', RULES)).toEqual({ logic_group: null, logic_operator: null });
    });
});
