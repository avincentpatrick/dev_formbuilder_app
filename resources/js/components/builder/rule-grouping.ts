/**
 * AND/OR over a field's rules, as one all/any switch per rule list (M131, `R-799d60f5`, `D80`), and since M269
 * (`R-33c044d2`) as groups inside the list.
 *
 * ── WHAT THE ENGINES DO, WHICH IS WHAT THIS MAPS ONTO ────────────────────────────────────────────────
 * Both engines first split a field's rules into three FAMILIES — required (`required_if`/`required_with`), skip
 * (`skip_if`/`skip_with`) and constraint (everything else, raw expressions included) — then fold each `logic_group`
 * WITHIN its family, flat and left to right, each later member joining by its own `logic_operator`. Units then
 * combine by family: required and skip as ANY (one holding is enough), constraints as ALL (each is checked and
 * each failure is its own error). So "Required when ALL of these hold" is one `and` group, ANY is no group at
 * all; "the answer must pass ANY of these" is one `or` group, ALL is no group. No new column, no new grammar.
 *
 * ── THE PAYLOAD IS A TOKEN PER ROW, NOT A COMBINATOR PER LIST ───────────────────────────────────────
 * A combinator could not carry a grouping it does not understand, and a template or the question library can
 * make one (a group of some rules but not others, two groups, a group with AND and OR mixed). That grouping is
 * shown as `custom`, kept EXACTLY as it is, and only an explicit "Ungroup these rules" changes it (`D80`). A new
 * group gets a family token (`new-required`, …) that the server maps to `uuid5(field id, token)`, so it is the same
 * group on every save without the builder ever re-reading the field.
 *
 * ── GROUPS INSIDE A LIST (M269) ──────────────────────────────────────────────────────────────────────
 * The engines have exactly two levels: a family's units combine by its default, and a group folds its members. So
 * groups sit UNDER the default — "any of" single conditions and groups for required and skip, "all of" single rules
 * and groups for constraints — and only a group holding the whole family can change the default, which is the
 * switch above. That is complete, at worst by repeating a condition: "(A or B) and C" under Required when… is
 * "(A and C) or (B and C)". A group mixing AND and OR folds left to right, which no nesting of groups can show
 * without changing what it means, so it stays `custom`.
 *
 * A group of two or more rules that holds EVERY rule of its family is read as the switch (`grouped`), never as a box:
 * it means exactly what "all of these hold" says, and after a reload its uuid cannot tell a box from the switch.
 * Adding a group beside it keeps it as group 1. So that no group turns into the switch under the author's hands, the
 * editor offers "Add group" only once the list holds a rule, and a removal that leaves one grouped rule ungroups it.
 *
 * A new group's token is random and minted ONCE, when the group is added, then kept like any other. A counter would
 * not do: after a reload the group's uuid is `uuid5(field id, token)`, which the same counter would mint again and
 * merge a new group into the old one.
 *
 * ── ABSENT IS NOT NULL ───────────────────────────────────────────────────────────────────────────────
 * `logic_group`/`logic_operator` are optional on `BuilderValidation`: a row this client built without knowing about
 * groups (the negative-number floor) has neither, and the payload then omits them, which the server reads as
 * "keep what is stored". This module always reads them with `?? null`, and writes both, together.
 */
import type { BuilderValidation, RuleTypeOption } from './types';

export type RuleFamily = 'required' | 'skip' | 'constraint';

export type Combinator = 'all' | 'any';

/** One group of a `nested` family: its token and how its members join. */
export interface RuleGroup {
    token: string;
    combinator: Combinator;
}

export type Grouping =
    | { kind: 'plain'; combinator: Combinator }
    | { kind: 'grouped'; combinator: Combinator; token: string }
    /** M269 — groups under the family default, beside single rules, each joined one way. */
    | { kind: 'nested'; groups: RuleGroup[] }
    | { kind: 'custom'; reason: string };

/** What the editor draws, in order: a rule on its own, or a group holding its rules (indices into the list shown). */
export type LayoutItem = { kind: 'rule'; index: number } | { kind: 'group'; token: string; combinator: Combinator; indices: number[] };

/** Makes the random part of a new group's token. */
export type TokenMint = () => string;

/** How a family's ungrouped units combine — and therefore which setting needs no group at all. */
export const FAMILY_DEFAULT: Readonly<Record<RuleFamily, Combinator>> = { required: 'any', skip: 'any', constraint: 'all' };

/** The token a family's NEW group is minted with; the server maps it to a uuid per field. */
export const NEW_GROUP_TOKEN: Readonly<Record<RuleFamily, string>> = {
    required: 'new-required',
    skip: 'new-skip',
    constraint: 'new-constraint',
};

const CONNECTIVE: Readonly<Record<Combinator, 'and' | 'or'>> = { all: 'and', any: 'or' };

const OTHER: Readonly<Record<Combinator, Combinator>> = { all: 'any', any: 'all' };

/** How a group's NEW members join it — the other way from the family default, since a group the same way says nothing. */
export function newGroupCombinator(family: RuleFamily): Combinator {
    return OTHER[FAMILY_DEFAULT[family]];
}

const groupOf = (row: BuilderValidation): string | null => row.logic_group ?? null;
const connectiveOf = (row: BuilderValidation): 'and' | 'or' | null => row.logic_operator ?? null;

/**
 * The family a row is folded in, read off the TRANSMITTED facts (`governs_requiredness`, `governs_relevance`). A raw
 * expression is a constraint whatever its rule column says, which is the order `SemanticValidator::family()` tests.
 */
export function familyOf(row: BuilderValidation, ruleTypes: RuleTypeOption[]): RuleFamily {
    if (row.expression !== null && row.expression !== '') return 'constraint';

    const rule = ruleTypes.find((candidate) => candidate.value === row.rule_type);

    if (rule?.governs_requiredness === true) return 'required';
    if (rule?.governs_relevance === true) return 'skip';

    return 'constraint';
}

/**
 * What the editor can say about one family's rules in `rows` (the field's WHOLE array, so a group reaching into
 * another family is seen): `plain` — no group, the family's default; `grouped` — one group holding every rule of the
 * family (two or more) and nothing else, every later member joined the same way, which is the switch; `nested` — groups
 * under the default, beside single rules (M269); or `custom`, with the reason in words.
 */
export function describeGrouping(rows: BuilderValidation[], family: RuleFamily, ruleTypes: RuleTypeOption[]): Grouping {
    const members = rows.filter((row) => familyOf(row, ruleTypes) === family);
    const grouped = members.filter((row) => groupOf(row) !== null);

    if (grouped.length === 0) return { kind: 'plain', combinator: FAMILY_DEFAULT[family] };

    const groups: RuleGroup[] = [];

    for (const token of new Set(grouped.map((row) => row.logic_group as string))) {
        if (rows.some((row) => familyOf(row, ruleTypes) !== family && groupOf(row) === token)) {
            return { kind: 'custom', reason: 'the group also holds rules of another kind' };
        }

        const inGroup = grouped.filter((row) => groupOf(row) === token).sort((a, b) => a.sequence - b.sequence);
        const joins = inGroup.slice(1).map(connectiveOf);

        if (joins.some((join) => join === null)) return { kind: 'custom', reason: 'one of them does not say how it joins the others' };
        if (new Set(joins).size > 1) return { kind: 'custom', reason: 'they mix AND and OR' };

        // A group of one has no join to read: it says how it was made, or else it is a new group's way.
        const join = joins[0] ?? connectiveOf(inGroup[0]);
        groups.push({ token, combinator: join === null ? newGroupCombinator(family) : join === 'and' ? 'all' : 'any' });
    }

    if (groups.length === 1 && grouped.length === members.length && members.length >= 2) {
        return { kind: 'grouped', combinator: groups[0].combinator, token: groups[0].token };
    }

    return { kind: 'nested', groups };
}

/**
 * What the editor draws for `rows` (the list it shows), in order: a `nested` family's groups where their first rule
 * stands, holding every rule of the group; every other rule on its own — rules of other families, and every rule of
 * a family that is plain, one switch, or `custom`. `allRows` is the field's whole array, as for `describeGrouping()`.
 */
export function layoutOf(rows: BuilderValidation[], family: RuleFamily, ruleTypes: RuleTypeOption[], allRows: BuilderValidation[] = rows): LayoutItem[] {
    const grouping = describeGrouping(allRows, family, ruleTypes);
    const groups = new Map(grouping.kind === 'nested' ? grouping.groups.map((group) => [group.token, group] as const) : []);
    const items: LayoutItem[] = [];
    const placed = new Map<string, Extract<LayoutItem, { kind: 'group' }>>();

    rows.forEach((row, index) => {
        const group = familyOf(row, ruleTypes) === family ? groups.get(groupOf(row) ?? '') : undefined;

        if (group === undefined) {
            items.push({ kind: 'rule', index });

            return;
        }

        const item = placed.get(group.token);

        if (item !== undefined) {
            item.indices.push(index);

            return;
        }

        const added = { kind: 'group' as const, token: group.token, combinator: group.combinator, indices: [index] };
        placed.set(group.token, added);
        items.push(added);
    });

    return items;
}

/** The combinator the switch shows: a plain or whole-family-grouped family's, and none for groups or `custom`. */
export function combinatorOf(grouping: Grouping): Combinator | null {
    return grouping.kind === 'plain' || grouping.kind === 'grouped' ? grouping.combinator : null;
}

/**
 * Set one family's combinator, touching no row of another family. The family's default ungroups it; the other
 * setting puts every rule of the family in one group, reusing the family's own token when it has one that no
 * other family shares, and writing the connective on every member — the first's is never read, but a group whose
 * members all agree is one `describeGrouping()` can read back.
 */
export function applyCombinator(
    rows: BuilderValidation[],
    family: RuleFamily,
    combinator: Combinator,
    ruleTypes: RuleTypeOption[],
): BuilderValidation[] {
    const inFamily = (row: BuilderValidation): boolean => familyOf(row, ruleTypes) === family;

    if (combinator === FAMILY_DEFAULT[family]) {
        return rows.map((row) => (inFamily(row) ? { ...row, logic_group: null, logic_operator: null } : row));
    }

    const own = rows.filter(inFamily).map(groupOf).find((token) => token !== null) ?? null;
    const shared = own !== null && rows.some((row) => !inFamily(row) && groupOf(row) === own);
    const token = own !== null && !shared ? own : NEW_GROUP_TOKEN[family];

    return rows.map((row) => (inFamily(row) ? { ...row, logic_group: token, logic_operator: CONNECTIVE[combinator] } : row));
}

/**
 * The group fields a row should carry after it was added to, or moved into, `family`: the family's group when the
 * family is grouped, nothing when it is plain. A `custom` family is left exactly as it is, so the new row stands
 * on its own and the notice keeps saying why.
 */
export function joinFamily(
    rows: BuilderValidation[],
    family: RuleFamily,
    ruleTypes: RuleTypeOption[],
): Pick<BuilderValidation, 'logic_group' | 'logic_operator'> {
    const grouping = describeGrouping(rows, family, ruleTypes);

    return grouping.kind === 'grouped'
        ? { logic_group: grouping.token, logic_operator: CONNECTIVE[grouping.combinator] }
        : { logic_group: null, logic_operator: null };
}

// ── M269 (`R-33c044d2`) — groups inside a list ───────────────────────────────────────────────────────────────

/**
 * Sixteen random hex digits. `crypto.getRandomValues()`, not `randomUUID()`: the second needs a secure context, and
 * CI's browser runs the app on an origin that is not one (`R-157257e5`).
 */
export const randomToken: TokenMint = () => {
    const bytes = new Uint8Array(8);
    globalThis.crypto.getRandomValues(bytes);

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
};

/**
 * Every row's `sequence` set to its position. The engines fold a group by `sequence`, and so does the Preview's
 * snapshot (`draft-snapshot.ts`), so a rule inserted into a group must not keep a number from elsewhere.
 */
function renumber(rows: BuilderValidation[]): BuilderValidation[] {
    return rows.map((row, index) => (row.sequence === index ? row : { ...row, sequence: index }));
}

/**
 * Add a group of one rule (`seed`) to `family`, under a token no rule of the field holds. A whole-family group on the
 * family's default says nothing single rules do not, so it is ungrouped first; on the other combinator it means "all
 * of these" (or "any of these"), and it stays as the first group, which under the default means the same.
 */
export function addGroup(
    rows: BuilderValidation[],
    family: RuleFamily,
    ruleTypes: RuleTypeOption[],
    seed: BuilderValidation,
    allRows: BuilderValidation[] = rows,
    mint: TokenMint = randomToken,
): BuilderValidation[] {
    const grouping = describeGrouping(allRows, family, ruleTypes);
    const base =
        grouping.kind === 'grouped' && grouping.combinator === FAMILY_DEFAULT[family]
            ? rows.map((row) => (familyOf(row, ruleTypes) === family ? { ...row, logic_group: null, logic_operator: null } : row))
            : rows;

    const taken = new Set([...allRows, ...rows].map(groupOf));
    let token = `new-${family}-${mint()}`;

    for (let attempt = 0; taken.has(token) && attempt < 8; attempt++) token = `new-${family}-${mint()}`;
    for (let suffix = 2; taken.has(token); suffix++) token = `${token}-${suffix}`;

    return renumber([...base, { ...seed, logic_group: token, logic_operator: CONNECTIVE[newGroupCombinator(family)] }]);
}

/** Add `seed` to a group, right after its last rule and joined the group's way. */
export function addToGroup(rows: BuilderValidation[], token: string, combinator: Combinator, seed: BuilderValidation): BuilderValidation[] {
    const last = rows.reduce((found, row, index) => (groupOf(row) === token ? index : found), -1);
    const added: BuilderValidation = { ...seed, logic_group: token, logic_operator: CONNECTIVE[combinator] };

    return renumber(last < 0 ? [...rows, added] : [...rows.slice(0, last + 1), added, ...rows.slice(last + 1)]);
}

/** Join one group's rules one way, writing the connective on every member so the group reads back as one way. */
export function setGroupCombinator(rows: BuilderValidation[], token: string, combinator: Combinator): BuilderValidation[] {
    return rows.map((row) => (groupOf(row) === token ? { ...row, logic_operator: CONNECTIVE[combinator] } : row));
}

/** Take one group's rules out of it; each becomes a rule on its own. */
export function ungroupGroup(rows: BuilderValidation[], token: string): BuilderValidation[] {
    return rows.map((row) => (groupOf(row) === token ? { ...row, logic_group: null, logic_operator: null } : row));
}

/**
 * Remove one rule and renumber the rest. When one rule of the family is left and it is in a group, it is ungrouped: a
 * group of one with nothing beside it says nothing. Kept under the switch, it made the next rule added beside it read
 * as "only some of them are grouped" — the notice that blames a template (the defect `R-33c044d2` understated); kept
 * as a box, it would hold the whole family, and a second rule added to it would turn it into the switch (M269).
 * A grouping the editor cannot show is left exactly as it is.
 */
export function removeRule(
    rows: BuilderValidation[],
    index: number,
    family: RuleFamily | undefined,
    ruleTypes: RuleTypeOption[],
    allRows: BuilderValidation[] = rows,
): BuilderValidation[] {
    const next = renumber(rows.filter((_, i) => i !== index));

    if (family === undefined || describeGrouping(allRows, family, ruleTypes).kind === 'custom') return next;

    const left = next.filter((row) => familyOf(row, ruleTypes) === family);

    return left.length === 1 && groupOf(left[0]) !== null
        ? next.map((row) => (row === left[0] ? { ...row, logic_group: null, logic_operator: null } : row))
        : next;
}
