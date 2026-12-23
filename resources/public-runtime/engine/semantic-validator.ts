/**
 * The semantic-validation authority — the mirror of `app/Services/Validation/SemanticValidator.php`
 * (technical-architecture.md §4.1 §4.3). Given a published version's schema + a respondent's answers it
 * produces a {@link SemanticResult}: the relevance mask, per-field constraint/required errors, the
 * relevance-pruned answers, and (grammar v2.0 / Increment G3) the `computed` map of every relevant
 * calculated field's formula result. PHP is the sole authority at submit time; this client mirror must stay
 * byte-identical to it (the golden `validation` suite is the guard).
 *
 * Relevance is settled to a bounded FIXED POINT: pruning a field's answer can change another field's or
 * section's relevance, so the mask is recomputed over the shrinking effective answer set until it stops
 * changing (a field hidden upstream reads as empty downstream — XLSForm/Kobo semantics). It never throws
 * for a validation FAILURE (a false constraint is a result); only a malformed rule raises.
 *
 * Repeat groups (Increment G1): repeatable-section members are pulled out of the flat pass so top-level
 * relevance/answers/errors stay exactly as pre-G1, then each instance is settled + error-checked in its own
 * scope (the outside scope merged over that instance, so a member expression may reference an outside gate
 * field and a same-instance sibling). Instance count is enforced against min/max on the relevant section.
 */

import { ABSENT, isEmpty, isNumericLike, toNumber, toStr, yesNoAnswer, type EngineValue, type MaybeAbsent } from './coercion';
import { calculationOrder, type CalculationSource } from './calculation-order';
import { EvaluationContext, type Answers } from './context';
import { ExpressionSyntaxError } from './errors';
import { ExpressionEvaluator, makeExpressionEvaluator } from './evaluator';
import { fieldRendersNothing } from './field-roles';
import { StructuredRuleLowering, type FieldKeysById } from './lowering';
import { StructuredRuleEvaluator } from './structured-rule-evaluator';
import { wordCount } from './words';
import type { CompositeAnswer, GeoAnswer, InstanceAnswers, MediaAnswer, SchemaField, SchemaSection, SemanticInput, ValidationRow } from './schema';

/** The full effective-answers map: scalars/lists, repeat instances (G1), composite grids (G4b), geo (G5b1), media (G6). */
type EffectiveAnswers = Record<string, EngineValue | InstanceAnswers[] | CompositeAnswer | GeoAnswer | MediaAnswer>;

/** M180: the top-level calculations — the keys to work out in order with their formulas, every calculation's key, and those keys in field order. */
type CalculationPlan = { order: [string, string][]; keys: Record<string, true>; fields: string[] };

/** M180: the calculations' values and every calculation's key, laid over an expression context's answers. */
type Calculated = { keys: Record<string, true>; values: Record<string, EngineValue> };

/** M180: one relevant repeatable section, settled — what checkRepeats() reads. */
type SettledRepeat = { section: SchemaSection; members: SchemaField[]; plan: CalculationPlan; count: number; instances: [Record<string, boolean>, InstanceAnswers][] };

/** The five media field types (Increment G6) — mirror of PHP `FieldType::isMedia()`. */
const MEDIA_FIELD_TYPES = new Set(['file_upload', 'image_capture', 'audio_capture', 'video_capture', 'signature']);

function isMediaType(fieldType: string | undefined): boolean {
    return fieldType !== undefined && MEDIA_FIELD_TYPES.has(fieldType);
}

const DEFAULT_CONSTRAINT_MESSAGE = 'This value is not valid.';
const DEFAULT_REQUIRED_MESSAGE = 'This field is required.';

export interface SemanticError {
    fieldKey: string;
    rule: string;
    message: string;
    /** Repeat-group address (Increment G1): the owning section + 0-based instance; null on a flat error. */
    sectionKey?: string | null;
    instanceIndex?: number | null;
    /** Sub-field address (Increment G4): a cascading level index (later a matrix cell); null on a whole-field error. */
    cellPath?: string | null;
}

/**
 * The stable address the surface + the 422 envelope key on: `field`, `section`, `section[i].field`, or any
 * of those suffixed with `.cellPath` for a sub-field (composite) failure.
 */
export function errorPath(error: SemanticError): string {
    const base = baseAddress(error);
    const cellPath = error.cellPath ?? null;

    return cellPath === null ? base : `${base}.${cellPath}`;
}

function baseAddress(error: SemanticError): string {
    const sectionKey = error.sectionKey ?? null;
    const instanceIndex = error.instanceIndex ?? null;
    if (sectionKey === null) {
        return error.fieldKey;
    }
    if (instanceIndex === null) {
        return sectionKey;
    }

    return `${sectionKey}[${instanceIndex}].${error.fieldKey}`;
}

export class SemanticResult {
    readonly fieldRelevance: Record<string, boolean>;
    readonly sectionRelevance: Record<string, boolean>;
    readonly errors: SemanticError[];
    readonly effectiveAnswers: EffectiveAnswers;
    readonly computed: Record<string, EngineValue>;
    readonly repeatFieldRelevance: Record<string, Record<string, boolean>[]>;
    /** M246: each relevant grid's asked rows, columns and (a Grid's) cells — the mirror of PHP `SemanticResult::$gridRelevance`. */
    readonly gridRelevance: Record<string, GridRelevance>;
    /**
     * M293 (`R-1c31e7cf`): each repeatable section's calculations, one map per entry, index-aligned with the instances in
     * `effectiveAnswers` — the mirror of PHP `SemanticResult::$repeatComputed`. A section with none is absent.
     */
    readonly repeatComputed: Record<string, Record<string, EngineValue>[]>;

    constructor(
        fieldRelevance: Record<string, boolean>,
        sectionRelevance: Record<string, boolean>,
        errors: SemanticError[],
        effectiveAnswers: EffectiveAnswers,
        computed: Record<string, EngineValue>,
        repeatFieldRelevance: Record<string, Record<string, boolean>[]> = {},
        gridRelevance: Record<string, GridRelevance> = {},
        repeatComputed: Record<string, Record<string, EngineValue>[]> = {},
    ) {
        this.fieldRelevance = fieldRelevance;
        this.sectionRelevance = sectionRelevance;
        this.errors = errors;
        this.effectiveAnswers = effectiveAnswers;
        this.computed = computed;
        this.repeatFieldRelevance = repeatFieldRelevance;
        this.gridRelevance = gridRelevance;
        this.repeatComputed = repeatComputed;
    }

    passed(): boolean {
        return this.errors.length === 0;
    }

    errorsFor(fieldKey: string): SemanticError[] {
        return this.errors.filter((error) => error.fieldKey === fieldKey);
    }
}

/**
 * M246: one relevant grid's asked rows, columns and (a Grid's) cells — `cells` holds a shown row's shown columns only.
 * The mirror of PHP `SemanticResult::$gridRelevance`'s value shape.
 */
export type GridRelevance = { rows: Record<string, boolean>; columns: Record<string, boolean>; cells: Record<string, Record<string, boolean>> };

/** M246: a grid rule's own entry, read on own properties only — a row named `constructor` has no rule. */
function ownRule<T>(rules: Record<string, T> | null | undefined, key: string): T | undefined {
    return rules !== null && rules !== undefined && Object.prototype.hasOwnProperty.call(rules, key) ? rules[key] : undefined;
}

/** M246: a rule's text, null when blank — the mirror of PHP `SemanticValidator::ruleText()`. */
function ruleText(text: unknown): string | null {
    return typeof text === 'string' && text.trim() !== '' ? text : null;
}

type RuleFamilies = { constraint: ValidationRow[][]; required: ValidationRow[][]; skip: ValidationRow[][] };
type RuleSets = Record<string, RuleFamilies>;

export class SemanticValidator {
    private readonly evaluator: ExpressionEvaluator;
    private readonly rules: StructuredRuleEvaluator;

    constructor(evaluator: ExpressionEvaluator, rules: StructuredRuleEvaluator) {
        this.evaluator = evaluator;
        this.rules = rules;
    }

    /** The pure core (also the golden-vector runner's entry) — no I/O. */
    evaluate(input: SemanticInput): SemanticResult {
        input = this.canonicalizeYesNo(input);
        const fieldKeyById: FieldKeysById = {};
        for (const field of input.fields) {
            fieldKeyById[field.id] = field.key;
        }

        // Increment H21a — every field key in the version, relevant or not. Sections and fields carry
        // INDEPENDENT `(tenant_id, form_version_id, key)` unique indexes and every application-level
        // enforcer is table-scoped, so a section key may collide with a field key; this set is the guard
        // that keeps `relevanceContext()` from re-admitting a pruned field's answer under a section's name
        // (Doc #27 amendment A7). Mirrors `SemanticValidator::evaluate()`.
        const fieldKeys: Record<string, true> = {};
        for (const key of Object.values(fieldKeyById)) {
            fieldKeys[key] = true;
        }

        const ruleSets = this.buildRuleSets(input);
        const now = input.now ?? null;

        const [topLevelFields, repeatMembersBySectionId] = this.partitionFields(input);

        // M180 (`R-39dbce5b`, `D149`): conditions and rules read a calculation. The calculations are worked out in
        // dependency order (`calculation-order.ts`) wherever an expression is evaluated, a calculation's own key never
        // reads a raw answer, and each pass returns its own error list, so working them out earlier moves no error.
        // Mirrors `SemanticValidator::evaluate()`.
        const plan = this.calculationPlan(topLevelFields);

        // Relevance (fields, sections, skip rules — and each repeat member's) reads the calculations as an inline
        // formula would: over the raw repeat instances, inside the fixed point (settleRelevance()).
        const [fieldRelevance, sectionRelevance, settledValues] = this.settleRelevance(input, topLevelFields, ruleSets, fieldKeyById, fieldKeys, plan, now);
        const flatEffective = this.effectiveAnswers(input.answers, fieldRelevance);

        const settledRepeats = this.settleRepeats(
            input,
            repeatMembersBySectionId,
            ruleSets,
            sectionRelevance,
            this.layered(flatEffective, { keys: plan.keys, values: settledValues }),
            fieldKeyById,
            fieldKeys,
            now,
        );

        const repeatEffective: Record<string, InstanceAnswers[]> = {};
        const repeatRelevance: Record<string, Record<string, boolean>[]> = {};
        for (const settled of settledRepeats) {
            for (const [instanceRelevance, instanceEffective] of settled.instances) {
                (repeatEffective[settled.section.key] ??= []).push(instanceEffective);
                (repeatRelevance[settled.section.key] ??= []).push(instanceRelevance);
            }
        }

        const effectiveAnswers: EffectiveAnswers = { ...flatEffective };
        for (const [sectionKey, instances] of Object.entries(repeatEffective)) {
            effectiveAnswers[sectionKey] = instances;
        }

        // Calculated fields (grammar v2.0) are worked out over the full effective answers (flat + repeat instance
        // arrays merged above, so a calc can `count(${section})`). Since M180 a calculation reads an earlier one, and
        // every RULE below reads these values — the flat ones, a repeat member's, a grid's, a map's and a media
        // question's required-when alike. See computeCalculated().
        const computed = this.computeCalculated(plan, effectiveAnswers, fieldRelevance, now);
        const calculated: Calculated = { keys: plan.keys, values: computed };

        // M293 (`R-1c31e7cf`): a calculation inside a repeatable section is worked out for each entry, over the final
        // outside values and that entry's pruned answers, and every member rule of the entry reads it.
        const repeatComputed = this.computeRepeatCalculated(settledRepeats, this.layered(flatEffective, calculated), effectiveAnswers, fieldKeys, now);

        const errors = this.collectErrors(topLevelFields, ruleSets, fieldRelevance, flatEffective, this.layered(flatEffective, calculated), fieldKeyById, input.locale, now);
        const repeatErrors = this.checkRepeats(input, settledRepeats, ruleSets, this.layered(flatEffective, calculated), fieldKeyById, repeatComputed);

        // Composite (grid) fields (Increment G4b) are validated + pruned in their own pass, never routed
        // through the scalar collectFieldErrors path (isEmpty diverges on an empty object between the engines:
        // PHP isEmpty([]) === true vs TS isEmpty({}) === false). The pruned object replaces the raw answer.
        // M246 (`grid-question-table`): which of each relevant grid's rows, columns and cells are asked, read by the runtime.
        const gridRelevance: Record<string, GridRelevance> = {};
        const compositeErrors = this.processComposites(topLevelFields, fieldRelevance, effectiveAnswers, ruleSets, fieldKeyById, input.locale, now, calculated, gridRelevance);

        // Geospatial fields (Increment G5b1) are validated in their own pass (same reason as composites: an
        // object answer must not hit scalar isEmpty). Structural geometry checks only — no grammar change; an
        // empty envelope is deleted so effective answers stay byte-identical across the engines ({} vs []).
        const geoErrors = this.processGeo(topLevelFields, fieldRelevance, effectiveAnswers, ruleSets, fieldKeyById, input.locale, now, calculated);

        // Media fields (Increment G6) are validated in their own pass (same reason as geo/composites: a
        // list-of-objects answer must not hit scalar isEmpty). DB-free rules only — required + min/max count;
        // an empty list is deleted so effective answers stay byte-identical across the engines. Existence/
        // ownership/scan are the server's PHP-only AttachmentReferenceValidator, not part of this mirror.
        const mediaErrors = this.processMedia(topLevelFields, fieldRelevance, effectiveAnswers, ruleSets, fieldKeyById, input.locale, now, calculated);

        return new SemanticResult(fieldRelevance, sectionRelevance, [...errors, ...repeatErrors, ...compositeErrors, ...geoErrors, ...mediaErrors], effectiveAnswers, computed, repeatRelevance, gridRelevance, repeatComputed);
    }

    /**
     * Split fields into the flat (top-level) set and the repeatable-section members grouped by section id.
     * A field is a repeat member iff its `form_section_id` points at a repeatable section.
     */
    private partitionFields(input: SemanticInput): [SchemaField[], Record<string, SchemaField[]>] {
        const repeatSectionIds: Record<string, boolean> = {};
        for (const section of input.sections) {
            if (section.is_repeatable === true) {
                repeatSectionIds[section.id] = true;
            }
        }

        const topLevel: SchemaField[] = [];
        const membersBySectionId: Record<string, SchemaField[]> = {};
        for (const field of input.fields) {
            const sectionId = field.form_section_id;
            if (sectionId !== null && repeatSectionIds[sectionId] === true) {
                (membersBySectionId[sectionId] ??= []).push(field);
            } else {
                topLevel.push(field);
            }
        }

        return [topLevel, membersBySectionId];
    }

    private buildRuleSets(input: SemanticInput): RuleSets {
        const byField: Record<string, Record<string, ValidationRow[]>> = {};
        for (const row of input.validations) {
            const family = this.family(row);
            (byField[row.form_field_id] ??= {})[family] ??= [];
            byField[row.form_field_id][family].push(row);
        }

        const result: RuleSets = {};
        for (const fieldId of Object.keys(byField)) {
            const families = byField[fieldId];
            result[fieldId] = {
                constraint: this.toUnits(families['constraint'] ?? []),
                required: this.toUnits(families['required'] ?? []),
                skip: this.toUnits(families['skip'] ?? []),
            };
        }

        return result;
    }

    private family(row: ValidationRow): 'constraint' | 'required' | 'skip' {
        if (row.expression !== null) {
            return 'constraint';
        }

        switch (row.rule_type) {
            case 'required_if':
            case 'required_with':
                return 'required';
            case 'skip_if':
            case 'skip_with':
                return 'skip';
            default:
                return 'constraint';
        }
    }

    /** A standalone row is its own unit; rows sharing a `logic_group` fold together as one unit. */
    private toUnits(rows: ValidationRow[]): ValidationRow[][] {
        const units: ValidationRow[][] = [];
        const groups = new Map<string, ValidationRow[]>();

        for (const row of rows) {
            if (row.logic_group === null) {
                units.push([row]);
            } else {
                const group = groups.get(row.logic_group) ?? [];
                group.push(row);
                groups.set(row.logic_group, group);
            }
        }

        for (const group of groups.values()) {
            units.push(group);
        }

        return units;
    }

    private settleRelevance(input: SemanticInput, fields: SchemaField[], ruleSets: RuleSets, fieldKeyById: FieldKeysById, fieldKeys: Record<string, true>, plan: CalculationPlan, now: string | null): [Record<string, boolean>, Record<string, boolean>, Record<string, EngineValue>] {
        let relevant: Record<string, boolean> = {};
        for (const field of fields) {
            relevant[field.key] = true; // start optimistic; prune from here
        }

        const maxIterations = fields.length + input.sections.length + 2;
        let sectionRelevance: Record<string, boolean> = {};
        let sectionRelevantById: Record<string, boolean> = {};

        for (let iteration = 0; iteration < maxIterations; iteration++) {
            // M180: the calculations relevant under this mask, worked out over this context. The context stays a pure
            // function of the answers and the mask, so the fixed-point compare below still tests the mask alone.
            const [answers] = this.withCalculations(this.relevanceContext(input, relevant, fieldKeys), plan, relevant, now);
            const context = new EvaluationContext(answers, undefined, now);

            [sectionRelevance, sectionRelevantById] = this.sectionMasks(input, context);

            const next: Record<string, boolean> = {};
            for (const field of fields) {
                const sectionOk = field.form_section_id === null
                    ? true
                    : (sectionRelevantById[field.form_section_id] ?? true);
                const ownOk = this.evaluateRelevance(field.relevant_expression, context);
                const skipped = this.anyUnitHolds(ruleSets[field.id]?.skip ?? [], context, fieldKeyById);

                if (sectionOk && ownOk && !skipped) {
                    next[field.key] = true;
                }
            }

            if (this.sameKeySet(next, relevant)) {
                break;
            }
            relevant = next;
        }

        // Increment H21a / Doc #27 §3.2 (amendment A3). The loop assigns the newer FIELD mask while
        // `sectionRelevance` still holds the verdict computed from the PREVIOUS one, so on BOUND EXHAUSTION
        // the two are returned one iteration apart — invisible to every consumer that reads one of them,
        // and the step model is the first to read both. Recompute the section mask from the FINAL field
        // mask, then TIGHTEN the field mask by that gate so `field ⊆ section` holds by construction.
        //
        // Recomputing alone would NOT be enough: it pairs a fresh section mask with a field mask derived
        // under the stale one, flipping the inconsistency's sign rather than removing it.
        //
        // Both halves are provably no-ops on the fixed-point path, which is why no golden vector moves: the
        // break fires BEFORE `relevant = next`, so `relevant` is exactly the map this context and this
        // section mask were already built from, and every key in it already passed the section gate.
        const [settledAnswers] = this.withCalculations(this.relevanceContext(input, relevant, fieldKeys), plan, relevant, now);
        const settled = new EvaluationContext(settledAnswers, undefined, now);
        [sectionRelevance, sectionRelevantById] = this.sectionMasks(input, settled);

        for (const field of fields) {
            if (field.form_section_id === null) {
                continue;
            }
            if ((sectionRelevantById[field.form_section_id] ?? true) !== true) {
                delete relevant[field.key];
            }
        }

        // M180: what a repeat member's condition reads — the calculations under the FINAL mask, over the raw instances.
        const [, settledValues] = this.withCalculations(this.relevanceContext(input, relevant, fieldKeys), plan, relevant, now);

        return [this.fullMask(fields, relevant), sectionRelevance, settledValues];
    }

    /**
     * Every section's relevance under one context, keyed both ways — by `key` for the returned mask that
     * consumers read, and by `id` for the field loop's section-cascade gate.
     */
    private sectionMasks(input: SemanticInput, context: EvaluationContext): [Record<string, boolean>, Record<string, boolean>] {
        const byKey: Record<string, boolean> = {};
        const byId: Record<string, boolean> = {};
        for (const section of input.sections) {
            const ok = this.evaluateRelevance(section.relevant_expression, context);
            byKey[section.key] = ok;
            byId[section.id] = ok;
        }

        return [byKey, byId];
    }

    private fullMask(fields: SchemaField[], relevant: Record<string, boolean>): Record<string, boolean> {
        const mask: Record<string, boolean> = {};
        for (const field of fields) {
            mask[field.key] = Object.prototype.hasOwnProperty.call(relevant, field.key);
        }

        return mask;
    }

    /** A blank expression means "always relevant" / "no condition" — short-circuit before the engine. */
    private evaluateRelevance(expression: string | null, context: EvaluationContext): boolean {
        if (expression === null || expression.trim() === '') {
            return true;
        }

        return this.evaluator.evaluateBoolean(expression, context);
    }

    private anyUnitHolds(units: ValidationRow[][], context: EvaluationContext, fieldKeyById: FieldKeysById): boolean {
        for (const unit of units) {
            const holds = unit.length === 1
                ? this.rules.conditionHolds(unit[0], context, fieldKeyById)
                : this.rules.conditionGroupHolds(unit, context, fieldKeyById);

            if (holds) {
                return true;
            }
        }

        return false;
    }

    /**
     * The answer map a relevance expression is evaluated against: every CURRENTLY-relevant top-level field's
     * answer, plus every REPEATABLE section's raw instance array so `count(${roster})` is answerable inside a
     * `relevant_expression` (Doc #27 §3.3, amendment A2). The PHP twin is `relevanceContext()`.
     *
     * Three things here are deliberate, and each one is a bug if reversed.
     *
     * 1. The section keys are unioned into the INTERSECT set, never into `relevant` itself. `relevant` is
     *    what `sameKeySet` tests, and it is built from fields only — seeding a section key into it makes the
     *    fixed point unreachable, so every form would run to `maxIterations` on every keystroke and §3.2's
     *    exhaustion artifact would become the default rather than the exotic case.
     * 2. Only REPEATABLE sections are seeded. A non-repeatable section key is never an answer key, so seeding
     *    it resolves ABSENT and leaves `count()` at 0 forever — the same always-false trap this exists to
     *    close, wearing the appearance of a fix.
     * 3. A section key that COLLIDES with a field key is skipped (amendment A7 — the two tables carry
     *    independent unique indexes, so a collision is reachable). Seeding it would re-admit the answer of a
     *    field relevance had just pruned.
     *
     * `count()` therefore reads the RAW instance array, because repeats are processed after this loop, where
     * `computeCalculated` runs last and sees the relevance-PRUNED instances. Both engines do exactly this.
     */
    private relevanceContext(input: SemanticInput, relevant: Record<string, boolean>, fieldKeys: Record<string, true>): Answers {
        const keys: Record<string, boolean> = { ...relevant };
        for (const section of input.sections) {
            if (section.is_repeatable === true && !Object.prototype.hasOwnProperty.call(fieldKeys, section.key)) {
                keys[section.key] = true;
            }
        }

        // Walking the ANSWER map (not the key set) is what makes the context ordering match PHP's
        // `array_intersect_key`, which preserves its first argument's order.
        const out: Answers = {};
        for (const [key, value] of Object.entries(input.answers)) {
            if (Object.prototype.hasOwnProperty.call(keys, key)) {
                out[key] = value as EngineValue;
            }
        }

        return out;
    }

    private effectiveAnswers(answers: EffectiveAnswers, fieldRelevance: Record<string, boolean>): Answers {
        const effective: Answers = {};
        for (const [key, value] of Object.entries(answers)) {
            if (fieldRelevance[key] === true) {
                effective[key] = value as EngineValue;
            }
        }

        return effective;
    }

    private collectErrors(fields: SchemaField[], ruleSets: RuleSets, fieldRelevance: Record<string, boolean>, effectiveAnswers: Answers, contextAnswers: Answers, fieldKeyById: FieldKeysById, locale: string, now: string | null): SemanticError[] {
        const errors: SemanticError[] = [];

        for (const field of fields) {
            if (fieldRelevance[field.key] !== true) {
                continue;
            }

            this.collectFieldErrors(field, effectiveAnswers, contextAnswers, ruleSets, fieldKeyById, locale, now, errors, null, null);
        }

        return errors;
    }

    private collectFieldErrors(
        field: SchemaField,
        answerScope: Answers,
        contextAnswers: Answers,
        ruleSets: RuleSets,
        fieldKeyById: FieldKeysById,
        locale: string,
        now: string | null,
        errors: SemanticError[],
        sectionKey: string | null,
        instanceIndex: number | null,
    ): void {
        // A calculated field is a server-computed OUTPUT, never a respondent input — no required/constraint.
        //
        // A hidden field (Increment H7) is skipped for a different reason with the same shape: the respondent
        // can neither see it, reach it, nor repair it, so any error on one is an unfixable dead end — and it
        // is what makes dropping hidden fields from `visibleSteps` safe rather than merely tidy, since an
        // error here would put an entry in the summary banner addressing a row that does not render.
        //
        // Both are NARROWINGS, so neither can invent a divergence with PHP. Twin of
        // `SemanticValidator::collectFieldErrors()`; pinned in both engines by golden/validation/hidden.json.
        //
        // M177 (`R-f44e9d00`): a question set to Never is the hidden field's case exactly — nobody sees it, so nobody can
        // repair an error on it. Pinned by golden/validation/visibility.json.
        if (field.field_type === 'calculated' || field.field_type === 'hidden' || field.visibility === 'hidden') {
            return;
        }

        // Composite (grid) fields (Increment G4b) hold object answers — validated by processComposites, never
        // here, where isEmpty on the whole object would diverge from the PHP authority.
        if (field.field_type === 'matrix' || field.field_type === 'likert_matrix') {
            return;
        }

        // Geospatial fields (Increment G5b1) hold an object-valued GeoJSON envelope — validated by processGeo,
        // never here, for the same reason (isEmpty on the object diverges from the PHP authority).
        if (field.field_type === 'geopoint' || field.field_type === 'geotrace' || field.field_type === 'geoshape') {
            return;
        }

        // Media fields (Increment G6) hold a list of attachment-reference objects — validated by processMedia
        // (required + count), never here; existence/scan is the server's PHP-only AttachmentReferenceValidator.
        if (isMediaType(field.field_type)) {
            return;
        }

        const context = new EvaluationContext(contextAnswers, undefined, now);
        const answer: MaybeAbsent = Object.prototype.hasOwnProperty.call(answerScope, field.key) ? answerScope[field.key] : ABSENT;
        const sets: Partial<RuleFamilies> = ruleSets[field.id] ?? {};

        if (isEmpty(answer)) {
            const [required, trigger] = this.requiredState(field, sets.required ?? [], context, fieldKeyById);
            if (required) {
                const message = trigger !== null
                    ? this.resolveMessage(trigger, locale, DEFAULT_REQUIRED_MESSAGE)
                    : DEFAULT_REQUIRED_MESSAGE;
                errors.push({ fieldKey: field.key, rule: 'field_required', message, sectionKey, instanceIndex });
            }

            return; // an empty field's constraints are not evaluated
        }

        const selfContext = new EvaluationContext(contextAnswers, answer as EngineValue, now);
        for (const unit of sets.constraint ?? []) {
            const passes = unit.length === 1
                ? this.rules.passesConstraint(unit[0], field.key, answer, selfContext, fieldKeyById)
                : this.rules.passesConstraintGroup(unit, field.key, answer, selfContext, fieldKeyById);

            if (!passes) {
                const representative = this.representative(unit);
                errors.push({
                    fieldKey: field.key,
                    rule: this.ruleId(representative),
                    message: this.resolveMessage(representative, locale, DEFAULT_CONSTRAINT_MESSAGE),
                    sectionKey,
                    instanceIndex,
                });
            }
        }

        this.collectMembershipErrors(field, answer, errors, sectionKey, instanceIndex);
        this.collectWholeNumberError(field, answer, errors, sectionKey, instanceIndex);
        this.collectAnswerLimitErrors(field, answer, errors, sectionKey, instanceIndex);
    }

    /**
     * A whole-number question holds a whole number (Increment M134, `R-b21da9f3`) — the mirror of PHP
     * `SemanticValidator::collectWholeNumberError`. `"7.0"` is whole; a non-number is Stage 2's refusal on the server.
     */
    private collectWholeNumberError(field: SchemaField, answer: MaybeAbsent, errors: SemanticError[], sectionKey: string | null, instanceIndex: number | null): void {
        if (field.field_type !== 'integer' || !isNumericLike(answer)) return;

        if (!Number.isInteger(toNumber(answer))) {
            errors.push({ fieldKey: field.key, rule: 'not_a_whole_number', message: 'Enter a whole number.', sectionKey, instanceIndex });
        }
    }

    /**
     * Choice-membership + cascading integrity for an answered, relevant choice-family field (Increment G4a) —
     * the byte-identical mirror of PHP `SemanticValidator::collectMembershipErrors`. A single/dropdown/
     * likert_scale/multi_select answer must be drawn from `field.options`; a cascading answer's per-level
     * values must each be a known option at that level whose `parent` matches the previous level's choice.
     * Enforced only when the field declares an option set (an unconfigured field checks nothing, keeping
     * every pre-G4a golden vector byte-identical). Errors carry the repeat address + (cascading) a per-level
     * `cellPath`.
     */
    private collectMembershipErrors(field: SchemaField, answer: MaybeAbsent, errors: SemanticError[], sectionKey: string | null, instanceIndex: number | null): void {
        switch (field.field_type) {
            case 'single_select':
            case 'dropdown':
            case 'likert_scale': {
                const allowed = field.options ?? [];
                if (allowed.length === 0 || Array.isArray(answer)) {
                    return;
                }
                if (!allowed.includes(toStr(answer))) {
                    errors.push({ fieldKey: field.key, rule: 'choice_not_in_options', message: 'The selected option is not available.', sectionKey, instanceIndex });
                }

                return;
            }

            case 'multi_select': {
                const allowed = field.options ?? [];
                if (allowed.length === 0 || !Array.isArray(answer)) {
                    return;
                }
                for (const element of answer) {
                    if (!allowed.includes(toStr(element))) {
                        errors.push({ fieldKey: field.key, rule: 'choice_not_in_options', message: 'A selected option is not available.', sectionKey, instanceIndex });

                        return; // one membership error per field is enough
                    }
                }

                return;
            }

            case 'cascading_select':
                this.collectCascadeErrors(field, answer, errors, sectionKey, instanceIndex);

                return;

            default:
                return;
        }
    }

    /**
     * Cascading select (G4a) — the mirror of PHP `collectCascadeErrors`. The answer is an ordered list of one
     * chosen value per level; each must be a known option at its positional level, and (below the root) its
     * option's `parent` must equal the previous level's chosen value. Per-level errors are addressed by the
     * 0-based level index (`cellPath`). Skipped when the field declares no levels/options; an interior blank
     * level is not itself a violation.
     */
    private collectCascadeErrors(field: SchemaField, answer: MaybeAbsent, errors: SemanticError[], sectionKey: string | null, instanceIndex: number | null): void {
        const cascade = field.cascade ?? null;
        if (cascade === null || cascade.levels.length === 0 || cascade.options.length === 0 || !Array.isArray(answer)) {
            return;
        }

        const byLevel: Record<string, Record<string, string | null>> = {};
        for (const option of cascade.options) {
            const level = toStr(option.level);
            const value = toStr(option.value);
            const parent = option.parent === null || option.parent === undefined ? null : toStr(option.parent);
            (byLevel[level] ??= {})[value] = parent;
        }

        answer.forEach((rawValue, i) => {
            const value = toStr(rawValue);
            if (value === '') {
                return;
            }

            const levelKey = cascade.levels[i] ?? null;
            const optionsAtLevel = levelKey !== null ? (byLevel[levelKey] ?? {}) : {};
            if (!Object.prototype.hasOwnProperty.call(optionsAtLevel, value)) {
                errors.push({ fieldKey: field.key, rule: 'cascading_choice_invalid', message: 'This selection is not available at this level.', sectionKey, instanceIndex, cellPath: String(i) });

                return;
            }

            const expectedParent = optionsAtLevel[value];
            const previous = i > 0 ? toStr(answer[i - 1]) : null;
            if (i > 0 && expectedParent !== null && expectedParent !== previous) {
                errors.push({ fieldKey: field.key, rule: 'cascading_parent_mismatch', message: 'This selection does not belong under the parent choice.', sectionKey, instanceIndex, cellPath: String(i) });
            }
        });
    }

    /**
     * Validate every relevant top-level composite (grid) field (Increment G4b) — the byte-identical mirror of
     * PHP `SemanticValidator::processComposites`. `matrix` holds `{row:{col:cell}}`, `likert_matrix` holds
     * `{row:score}`. The object is NEVER routed through the scalar path (`isEmpty` diverges on an empty
     * object between the engines). Instead this reads the field's declared rows/columns/cells, prunes the
     * submitted object to the KNOWN cells (dropping empties, coercing each surviving scalar) IN CONFIG ORDER
     * — so both engines emit identical key ordering — and applies required-completeness (a required grid
     * demands every row (likert) / every row×column cell (matrix) be answered → per-cell `field_required`
     * addressed by `cellPath`) + cell-membership (`choice_not_in_options`). The pruned object replaces the
     * field's raw effective answer, or the key is deleted when nothing survives. Object-emptiness is decided
     * by counting surviving cells, never by `isEmpty(object)`.
     */
    private processComposites(
        fields: SchemaField[],
        fieldRelevance: Record<string, boolean>,
        effectiveAnswers: EffectiveAnswers,
        ruleSets: RuleSets,
        fieldKeyById: FieldKeysById,
        locale: string,
        now: string | null,
        calculated: Calculated,
        gridRelevance: Record<string, GridRelevance> = {},
    ): SemanticError[] {
        const errors: SemanticError[] = [];
        const context = new EvaluationContext(this.layered(effectiveAnswers, calculated), undefined, now);

        for (const field of fields) {
            if (field.field_type !== 'matrix' && field.field_type !== 'likert_matrix') {
                continue;
            }
            if (fieldRelevance[field.key] !== true) {
                continue; // hidden composite: already pruned from effectiveAnswers, enforce nothing
            }

            const sets: Partial<RuleFamilies> = ruleSets[field.id] ?? {};
            const [required, trigger] = this.requiredState(field, sets.required ?? [], context, fieldKeyById);
            const requiredMessage = trigger !== null
                ? this.resolveMessage(trigger, locale, DEFAULT_REQUIRED_MESSAGE)
                : DEFAULT_REQUIRED_MESSAGE;

            const raw = effectiveAnswers[field.key];
            const relevance: GridRelevance = { rows: {}, columns: {}, cells: {} };
            const pruned = field.field_type === 'matrix'
                ? this.processMatrix(field, raw, required, requiredMessage, errors, context, relevance)
                : this.processLikertMatrix(field, raw, required, requiredMessage, errors, context, relevance);
            gridRelevance[field.key] = relevance;

            if (Object.keys(pruned).length === 0) {
                delete effectiveAnswers[field.key];
            } else {
                effectiveAnswers[field.key] = pruned;
            }
        }

        return errors;
    }

    /**
     * Likert-matrix (`{row:score}`): each declared row must carry a score drawn from the column scale.
     * Returns the pruned `{row:score}` (empty when nothing survives). `cellPath = "<rowKey>"`.
     */
    private processLikertMatrix(field: SchemaField, raw: unknown, required: boolean, requiredMessage: string, errors: SemanticError[], context: EvaluationContext, relevance: GridRelevance): Record<string, EngineValue> {
        const rowKeys = this.compositeValues(field, 'rows');
        const scoreSet = new Set(this.compositeValues(field, 'columns'));
        const rawMap = this.asObjectMap(raw);
        const rowRules = field.grid?.row_rules ?? {};

        const pruned: Record<string, EngineValue> = {};
        for (const rowKey of rowKeys) {
            // M246: a row whose show-when does not hold is not asked — pruned and never required.
            relevance.rows[rowKey] = this.evaluateRelevance(ownRule(rowRules, rowKey)?.relevant ?? null, context);
            if (!relevance.rows[rowKey]) {
                continue;
            }
            const has = Object.prototype.hasOwnProperty.call(rawMap, rowKey);
            const score = (has ? rawMap[rowKey] : ABSENT) as MaybeAbsent;
            if (!has || isEmpty(score)) {
                if (required) {
                    errors.push({ fieldKey: field.key, rule: 'field_required', message: requiredMessage, sectionKey: null, instanceIndex: null, cellPath: rowKey });
                }

                continue;
            }

            const value = toStr(score);
            pruned[rowKey] = value;
            if (scoreSet.size > 0 && !scoreSet.has(value)) {
                errors.push({ fieldKey: field.key, rule: 'choice_not_in_options', message: 'The selected option is not available.', sectionKey: null, instanceIndex: null, cellPath: rowKey });
            }
        }

        return pruned;
    }

    /**
     * Matrix (`{row:{col:cell}}`): each declared row×column cell may carry a value its column accepts. Returns the
     * pruned `{row:{col:cell}}` (rows with no surviving cell dropped). `cellPath = "<rowKey>.<colKey>"`.
     *
     * M183 (`R-5033e87e`; mirror of PHP `SemanticValidator::processMatrix`): a column may carry its own type, choices
     * and required flag (`grid.column_specs`). A choice cell (no type, or a single choice) is a string from its
     * column's own list, else from `cells`; a multiple-choice cell is a list, each element from that list; a
     * whole-number cell refuses a fraction; a text, decimal or date cell keeps its value as sent.
     */
    private processMatrix(field: SchemaField, raw: unknown, required: boolean, requiredMessage: string, errors: SemanticError[], context: EvaluationContext, relevance: GridRelevance): Record<string, Record<string, EngineValue>> {
        const rowKeys = this.compositeValues(field, 'rows');
        const colKeys = this.compositeValues(field, 'columns');
        const cells = this.compositeValues(field, 'cells');
        const specs = this.columnSpecs(field);
        const rawMap = this.asObjectMap(raw);
        const rowRules = field.grid?.row_rules ?? {};
        const columnRules = field.grid?.column_specs ?? {};

        // M246 (mirror of PHP `processMatrix`): a grid's own rules decide which cells are asked, over the settled
        // context. Columns first, then each shown row's shown cells left to right, `${.col}` reading the cells kept so far.
        for (const colKey of colKeys) {
            relevance.columns[colKey] = this.evaluateRelevance(ruleText(ownRule(columnRules, colKey)?.relevant), context);
        }

        const pruned: Record<string, Record<string, EngineValue>> = {};
        for (const rowKey of rowKeys) {
            const rowRule = ownRule(rowRules, rowKey);
            relevance.rows[rowKey] = this.evaluateRelevance(ruleText(rowRule?.relevant), context);
            if (!relevance.rows[rowKey]) {
                continue;
            }
            relevance.cells[rowKey] = {};
            const notNeeded = new Set((rowRule?.not_needed ?? []).filter((column): column is string => typeof column === 'string' && column !== ''));
            const rowMap = this.asObjectMap(rawMap[rowKey]);
            const prunedRow: Record<string, EngineValue> = {};
            for (const colKey of colKeys) {
                if (!relevance.columns[colKey]) {
                    continue;
                }
                const rules = ownRule(columnRules, colKey);
                const rowContext = new EvaluationContext(context.answers, undefined, context.now, { ...prunedRow });
                const needed = !notNeeded.has(colKey) && this.evaluateRelevance(ruleText(rules?.needed_when), rowContext);
                relevance.cells[rowKey][colKey] = needed;
                if (!needed) {
                    continue;
                }

                const spec = specs.get(colKey) ?? { type: null, options: [], required: false };
                const path = `${rowKey}.${colKey}`;
                const has = Object.prototype.hasOwnProperty.call(rowMap, colKey);
                const cell = (has ? rowMap[colKey] : ABSENT) as MaybeAbsent;
                if (!has || isEmpty(cell)) {
                    const requiredWhenText = ruleText(rules?.required_when);
                    const requiredWhen = requiredWhenText !== null && this.evaluator.evaluateBoolean(requiredWhenText, rowContext);
                    if (required || spec.required || requiredWhen) {
                        errors.push({ fieldKey: field.key, rule: 'field_required', message: requiredMessage, sectionKey: null, instanceIndex: null, cellPath: path });
                    }

                    continue;
                }

                const choiceSet = new Set(spec.options.length > 0 ? spec.options : cells);

                if (spec.type === 'multi_select') {
                    prunedRow[colKey] = cell as EngineValue;
                    for (const element of Array.isArray(cell) ? cell : [cell]) {
                        if (choiceSet.size > 0 && !choiceSet.has(toStr(element as MaybeAbsent))) {
                            errors.push({ fieldKey: field.key, rule: 'choice_not_in_options', message: 'A selected option is not available.', sectionKey: null, instanceIndex: null, cellPath: path });

                            break; // one membership error per cell, as a multiple-choice question gives one per field
                        }
                    }

                    continue;
                }

                if (spec.type === null || spec.type === 'single_select') {
                    const value = toStr(cell);
                    prunedRow[colKey] = value;
                    if (choiceSet.size > 0 && !choiceSet.has(value)) {
                        errors.push({ fieldKey: field.key, rule: 'choice_not_in_options', message: 'The selected option is not available.', sectionKey: null, instanceIndex: null, cellPath: path });
                    }

                    continue;
                }

                prunedRow[colKey] = cell as EngineValue;
                if (spec.type === 'integer' && isNumericLike(cell) && !Number.isInteger(toNumber(cell))) {
                    errors.push({ fieldKey: field.key, rule: 'not_a_whole_number', message: 'Enter a whole number.', sectionKey: null, instanceIndex: null, cellPath: path });
                }
            }

            if (Object.keys(prunedRow).length > 0) {
                pruned[rowKey] = prunedRow;
            }
        }

        return pruned;
    }

    /**
     * The ordered `grid.<key>` value list (rows/columns/cells) for a composite field, de-duplicated + empties
     * dropped — the mirror of PHP `compositeValues` (which reads `config.<key>[].value`). Drives both the
     * config-ordered prune and the membership sets.
     */
    private compositeValues(field: SchemaField, key: 'rows' | 'columns' | 'cells'): string[] {
        const list = field.grid?.[key] ?? [];
        const seen = new Set<string>();
        const out: string[] = [];
        for (const value of list) {
            if (value !== '' && !seen.has(value)) {
                seen.add(value);
                out.push(value);
            }
        }

        return out;
    }

    /**
     * A matrix's per-column answer rules (M183, `R-5033e87e`), keyed by column value — the mirror of PHP
     * `SemanticValidator::columnSpecs`: `type` (null = a single choice), the column's own choice values (empty = the
     * grid's `cells`), and whether its cell is required in every row.
     */
    private columnSpecs(field: SchemaField): Map<string, { type: string | null; options: string[]; required: boolean }> {
        const specs = new Map<string, { type: string | null; options: string[]; required: boolean }>();
        for (const [value, spec] of Object.entries(field.grid?.column_specs ?? {})) {
            if (value === '' || specs.has(value)) {
                continue;
            }
            const options: string[] = [];
            for (const option of spec?.options ?? []) {
                if (option !== '' && !options.includes(option)) {
                    options.push(option);
                }
            }
            specs.set(value, {
                type: typeof spec?.type === 'string' && spec.type !== '' ? spec.type : null,
                options,
                required: spec?.required === true,
            });
        }

        return specs;
    }

    /** Coerce a raw answer to an object map, mirror-safe: a non-object / list / null becomes `{}` (empty). */
    private asObjectMap(value: unknown): Record<string, unknown> {
        return value !== null && typeof value === 'object' && !Array.isArray(value)
            ? (value as Record<string, unknown>)
            : {};
    }

    /**
     * Geospatial pass (Increment G5b1 / ADR-0006), the object-valued sibling of processComposites and the
     * mirror of PHP `processGeo`. Each relevant geo field's GeoJSON envelope is validated structurally
     * (never through scalar isEmpty): the geometry `type` must match the field, coordinates must be in
     * range, a line needs ≥ 2 points, a polygon ring needs ≥ 4 points and must be closed. A
     * structurally-empty envelope is a required error (if required) and is deleted so effective answers
     * stay identical across the engines ({} in TS vs [] in PHP). Whole-field faults → no cellPath.
     */
    private processGeo(
        fields: SchemaField[],
        fieldRelevance: Record<string, boolean>,
        effectiveAnswers: EffectiveAnswers,
        ruleSets: RuleSets,
        fieldKeyById: FieldKeysById,
        locale: string,
        now: string | null,
        calculated: Calculated,
    ): SemanticError[] {
        const errors: SemanticError[] = [];
        const context = new EvaluationContext(this.layered(effectiveAnswers, calculated), undefined, now);

        for (const field of fields) {
            if (field.field_type !== 'geopoint' && field.field_type !== 'geotrace' && field.field_type !== 'geoshape') {
                continue;
            }
            if (fieldRelevance[field.key] !== true) {
                continue; // hidden geo: already pruned from effectiveAnswers, enforce nothing
            }

            const sets: Partial<RuleFamilies> = ruleSets[field.id] ?? {};
            const [required, trigger] = this.requiredState(field, sets.required ?? [], context, fieldKeyById);
            const requiredMessage = trigger !== null
                ? this.resolveMessage(trigger, locale, DEFAULT_REQUIRED_MESSAGE)
                : DEFAULT_REQUIRED_MESSAGE;

            const raw = effectiveAnswers[field.key];
            if (!this.validateGeo(field, raw, required, requiredMessage, errors)) {
                delete effectiveAnswers[field.key]; // empty envelope — keep engines byte-identical
            }
        }

        return errors;
    }

    /**
     * Validate one geo envelope; append any faults. Returns whether the answer is a non-empty envelope
     * (kept in effective answers) vs structurally empty (the caller deletes it). `geopoint` → `Point`,
     * `geotrace` → `LineString` (≥ 2 pts), `geoshape` → closed `Polygon` (≥ 4 pts, first == last).
     */
    private validateGeo(field: SchemaField, raw: unknown, required: boolean, requiredMessage: string, errors: SemanticError[]): boolean {
        const expectedType = field.field_type === 'geotrace' ? 'LineString' : field.field_type === 'geoshape' ? 'Polygon' : 'Point';

        // Structural emptiness — decided WITHOUT scalar isEmpty (which diverges on {} across engines).
        const envelope = this.asObjectMap(raw);
        const coordinates = envelope.coordinates;
        if (!Array.isArray(coordinates) || coordinates.length === 0) {
            if (required) {
                errors.push({ fieldKey: field.key, rule: 'field_required', message: requiredMessage, sectionKey: null, instanceIndex: null });
            }

            return false;
        }

        if (envelope.type !== expectedType) {
            errors.push({ fieldKey: field.key, rule: 'geo_type_mismatch', message: 'This location value has the wrong geometry type.', sectionKey: null, instanceIndex: null });

            return true;
        }

        let positions: unknown[];
        if (expectedType === 'Point') {
            positions = [coordinates];
        } else if (expectedType === 'LineString') {
            positions = coordinates;
            if (positions.length < 2) {
                errors.push({ fieldKey: field.key, rule: 'geo_too_few_points', message: 'A line needs at least two points.', sectionKey: null, instanceIndex: null });
            }
        } else { // Polygon — validate the first (outer) ring
            const ring = coordinates[0];
            positions = Array.isArray(ring) ? ring : [];
            if (positions.length < 4) {
                errors.push({ fieldKey: field.key, rule: 'geo_too_few_points', message: 'An area needs at least four points to close a ring.', sectionKey: null, instanceIndex: null });
            } else if (!this.samePosition(positions[0], positions[positions.length - 1])) {
                errors.push({ fieldKey: field.key, rule: 'geo_not_closed', message: 'The area boundary must be closed: the first and last points must match.', sectionKey: null, instanceIndex: null });
            }
        }

        for (const position of positions) {
            if (!this.positionInRange(position)) {
                errors.push({ fieldKey: field.key, rule: 'geo_out_of_range', message: 'A coordinate is out of range (longitude ±180, latitude ±90).', sectionKey: null, instanceIndex: null });
                break;
            }
        }

        return true;
    }

    /**
     * A `[lon, lat]` position is in range when both ordinates are numeric and within WGS84 bounds. A
     * non-array position or a non-numeric ordinate (→ NaN via the shared Coercion primitive, identical in
     * the PHP authority) is out of range.
     */
    private positionInRange(position: unknown): boolean {
        if (!Array.isArray(position)) {
            return false;
        }

        const lon = toNumber(position[0] as MaybeAbsent);
        const lat = toNumber(position[1] as MaybeAbsent);

        if (Number.isNaN(lon) || Number.isNaN(lat)) {
            return false;
        }

        return lon >= -180 && lon <= 180 && lat >= -90 && lat <= 90;
    }

    /**
     * Two positions are equal when their numeric lon/lat coincide (NaN never equals NaN, so a malformed
     * endpoint reads as unequal — identical to the PHP authority).
     */
    private samePosition(a: unknown, b: unknown): boolean {
        if (!Array.isArray(a) || !Array.isArray(b)) {
            return false;
        }

        return toNumber(a[0] as MaybeAbsent) === toNumber(b[0] as MaybeAbsent)
            && toNumber(a[1] as MaybeAbsent) === toNumber(b[1] as MaybeAbsent);
    }

    /**
     * Media pass (Increment G6), the list-valued sibling of processGeo/processComposites and the mirror of
     * PHP `processMedia`. Each relevant media field's answer is a `list<AttachmentRef>`; the DB-free checks
     * are required (an empty/absent list is a required error, if required) and the min/max count bounds from
     * `field.media`. An empty list is deleted so effective answers stay byte-identical across engines.
     * Existence/ownership/scan are the server's PHP-only AttachmentReferenceValidator — never in this mirror.
     */
    private processMedia(
        fields: SchemaField[],
        fieldRelevance: Record<string, boolean>,
        effectiveAnswers: EffectiveAnswers,
        ruleSets: RuleSets,
        fieldKeyById: FieldKeysById,
        locale: string,
        now: string | null,
        calculated: Calculated,
    ): SemanticError[] {
        const errors: SemanticError[] = [];
        const context = new EvaluationContext(this.layered(effectiveAnswers, calculated), undefined, now);

        for (const field of fields) {
            if (!isMediaType(field.field_type)) {
                continue;
            }
            if (fieldRelevance[field.key] !== true) {
                continue; // hidden media: already pruned from effectiveAnswers, enforce nothing
            }

            const raw = effectiveAnswers[field.key];
            const count = Array.isArray(raw) ? raw.length : 0;

            if (count === 0) {
                const sets: Partial<RuleFamilies> = ruleSets[field.id] ?? {};
                const [required, trigger] = this.requiredState(field, sets.required ?? [], context, fieldKeyById);
                if (required) {
                    const message = trigger !== null
                        ? this.resolveMessage(trigger, locale, DEFAULT_REQUIRED_MESSAGE)
                        : DEFAULT_REQUIRED_MESSAGE;
                    errors.push({ fieldKey: field.key, rule: 'field_required', message, sectionKey: null, instanceIndex: null });
                }
                delete effectiveAnswers[field.key]; // empty list — keep engines byte-identical

                continue;
            }

            const [min, max] = this.mediaCountBounds(field);
            if (min !== null && count < min) {
                errors.push({ fieldKey: field.key, rule: 'media_too_few', message: `Attach at least ${min} file(s).`, sectionKey: null, instanceIndex: null });
            }
            if (max !== null && count > max) {
                errors.push({ fieldKey: field.key, rule: 'media_too_many', message: `Attach no more than ${max} file(s).`, sectionKey: null, instanceIndex: null });
            }
        }

        return errors;
    }

    /**
     * The `[min, max]` attachment-count bounds from a media field's `media` config, each null when unset or
     * non-positive — the mirror of PHP `mediaCountBounds` (which reads `config.min_count`/`config.max_count`).
     */
    private mediaCountBounds(field: SchemaField): [number | null, number | null] {
        const min = field.media?.minCount ?? null;
        const max = field.media?.maxCount ?? null;

        return [
            typeof min === 'number' && min > 0 ? min : null,
            typeof max === 'number' && max > 0 ? max : null,
        ];
    }

    /**
     * Settle every relevant repeatable section's instances — the mirror of `SemanticValidator::settleRepeats()`. A
     * hidden repeatable section drops its whole array and enforces nothing (section-cascade). M180 split the old
     * single pass in two: the calculations a member RULE reads need every group's pruned instances first
     * (computeCalculated()), so the errors are collected afterwards by checkRepeats(), in the same order as before —
     * per section, `max`, each instance's members, then `min`.
     */
    private settleRepeats(
        input: SemanticInput,
        repeatMembersBySectionId: Record<string, SchemaField[]>,
        ruleSets: RuleSets,
        sectionRelevance: Record<string, boolean>,
        baseEffective: Answers,
        fieldKeyById: FieldKeysById,
        fieldKeys: Record<string, true>,
        now: string | null,
    ): SettledRepeat[] {
        const settled: SettledRepeat[] = [];

        for (const section of input.sections) {
            if (section.is_repeatable !== true) {
                continue;
            }

            const sectionKey = section.key;
            if (sectionRelevance[sectionKey] !== true) {
                continue; // hidden repeatable section: drop the whole group, enforce nothing
            }

            const members = repeatMembersBySectionId[section.id] ?? [];
            // M293 (`R-1c31e7cf`): the section's own calculations, ordered as the top-level ones are.
            const plan = this.calculationPlan(members);
            const rawInstances = input.answers[sectionKey];
            const instances: InstanceAnswers[] = Array.isArray(rawInstances)
                ? (rawInstances.filter((instance) => typeof instance === 'object' && instance !== null && !Array.isArray(instance)) as InstanceAnswers[])
                : [];

            const results = instances.map((instanceAnswers) =>
                this.settleInstanceRelevance(members, ruleSets, baseEffective, instanceAnswers, fieldKeyById, fieldKeys, sectionKey, instances, plan, now),
            );

            settled.push({ section, members, plan, count: instances.length, instances: results });
        }

        return settled;
    }

    /**
     * The errors of every settled repeatable section — the mirror of `SemanticValidator::checkRepeats()`: the
     * instance count against min/max and each instance's members, each checked in its own scope — the outside scope
     * (now with the calculations' final values, M180) merged over that instance. Since M293 the entry's own
     * calculations are laid over it too.
     */
    private checkRepeats(
        input: SemanticInput,
        settledRepeats: SettledRepeat[],
        ruleSets: RuleSets,
        baseEffective: Answers,
        fieldKeyById: FieldKeysById,
        repeatComputed: Record<string, Record<string, EngineValue>[]>,
    ): SemanticError[] {
        const errors: SemanticError[] = [];

        for (const settled of settledRepeats) {
            const sectionKey = settled.section.key;
            const count = settled.count;

            // `max` stays AHEAD of the per-instance errors — the abuse guard — and needs no step-visibility
            // narrowing: a max violation means instances were submitted, so the respondent was shown the group.
            const max = settled.section.max_instances ?? null;
            if (max !== null && count > max) {
                errors.push({ fieldKey: sectionKey, rule: 'max_instances', message: this.maxInstancesMessage(max), sectionKey, instanceIndex: null });
            }

            const instanceMasks: Record<string, boolean>[] = [];

            settled.instances.forEach(([instanceRelevance, instanceEffective], index) => {
                const contextAnswers: Answers = { ...baseEffective, ...instanceEffective, ...(repeatComputed[sectionKey]?.[index] ?? {}) };
                for (const field of settled.members) {
                    if (instanceRelevance[field.key] !== true) {
                        continue;
                    }
                    this.collectFieldErrors(field, instanceEffective, contextAnswers, ruleSets, fieldKeyById, input.locale, input.now ?? null, errors, sectionKey, index);
                }

                instanceMasks.push(instanceRelevance);
            });

            // `min` runs LAST, gated on whether the respondent's step list would show this group at all
            // (Doc #27 §4.3, amendment A4). It needs the instance masks, which is why it sits here and not
            // beside `max`. Without the gate a repeatable section that vanished from `visibleSteps` still
            // demands instances — a permanent blocker that is INVISIBLE, because the error-summary banner
            // iterates the visible step list and the step is not in it.
            const min = settled.section.min_instances ?? null;
            if (min !== null && min > 0 && count < min && this.repeatStepIsVisible(settled.members, instanceMasks)) {
                errors.push({ fieldKey: sectionKey, rule: 'min_instances', message: this.minInstancesMessage(min), sectionKey, instanceIndex: null });
            }
        }

        return errors;
    }

    /**
     * Whether the respondent's step list would SHOW this repeatable section — the twin of PHP's
     * `repeatStepIsVisible()` and of the SPA store's `visibleSteps` emptiness test (Doc #27 §2.2
     * predicates 2 and 3, amendment A4).
     *
     * Zero instances is VACUOUSLY visible: the step is what lets the respondent add the first one, so a
     * `min_instances` of 2 on an empty group is a real, reachable, VISIBLE blocker and must still fire.
     */
    private repeatStepIsVisible(members: SchemaField[], instanceMasks: Record<string, boolean>[]): boolean {
        // `field_type` is optional on the engine's minimal `SchemaField` (a golden vector may omit it), and an
        // unspecified type renders something — which is what PHP sees too, where the column is a non-nullable
        // `FieldType` and the runner defaults an omitted one to `short_text`.
        const rendering = members.filter((member) => !fieldRendersNothing(member));

        if (rendering.length === 0) {
            return false; // predicate 2 — nothing in the group renders a question at all
        }

        if (instanceMasks.length === 0) {
            return true;
        }

        for (const mask of instanceMasks) {
            for (const member of rendering) {
                if (mask[member.key] === true) {
                    return true; // predicate 3 — at least one instance still asks something
                }
            }
        }

        return false;
    }

    private settleInstanceRelevance(
        members: SchemaField[],
        ruleSets: RuleSets,
        baseAnswers: Answers,
        instanceAnswers: InstanceAnswers,
        fieldKeyById: FieldKeysById,
        fieldKeys: Record<string, true>,
        sectionKey: string,
        groupInstances: InstanceAnswers[],
        plan: CalculationPlan,
        now: string | null,
    ): [Record<string, boolean>, InstanceAnswers] {
        // M293 (`R-1c31e7cf`): a calculation is never an answer. A stored document carries each entry's worked-out
        // values, and they must not come back as if the respondent had typed them.
        const ownAnswers: InstanceAnswers = {};
        for (const [key, value] of Object.entries(instanceAnswers)) {
            if (!hasOwn(plan.keys, key)) {
                ownAnswers[key] = value;
            }
        }

        let relevant: Record<string, boolean> = {};
        for (const field of members) {
            relevant[field.key] = true; // start optimistic; prune from here
        }

        // Doc #27 §3.3 (amendment A2) at the SECOND scope. `baseAnswers` is the top-level effective map
        // captured BEFORE the repeat arrays are merged into it, so without this the group's own key reads
        // ABSENT and `count(${roster})` inside a MEMBER's relevant_expression is 0 forever — the identical
        // always-false trap at a second scope, and "ask this only when the household has more than one
        // member" is the idiom that hits it. Same collision guard as the top-level seed.
        const groupScope: Answers = Object.prototype.hasOwnProperty.call(fieldKeys, sectionKey)
            ? {}
            : { [sectionKey]: groupInstances as unknown as EngineValue };

        const maxIterations = members.length + 2;

        for (let iteration = 0; iteration < maxIterations; iteration++) {
            const prunedInstance = this.pickRelevant(ownAnswers, relevant);
            // The group scope sits BENEATH the instance's own answers so a member key that collides with
            // the section key still shadows it, exactly as it does without this seed. M293: the entry's relevant
            // calculations are worked out over that context, so a member's condition may read one, as at the top level.
            const [contextAnswers] = this.withCalculations({ ...baseAnswers, ...groupScope, ...prunedInstance }, plan, relevant, now);
            const context = new EvaluationContext(contextAnswers, undefined, now);

            const next: Record<string, boolean> = {};
            for (const field of members) {
                const ownOk = this.evaluateRelevance(field.relevant_expression, context);
                const skipped = this.anyUnitHolds(ruleSets[field.id]?.skip ?? [], context, fieldKeyById);
                if (ownOk && !skipped) {
                    next[field.key] = true;
                }
            }

            if (this.sameKeySet(next, relevant)) {
                break;
            }
            relevant = next;
        }

        const mask: Record<string, boolean> = {};
        for (const field of members) {
            mask[field.key] = Object.prototype.hasOwnProperty.call(relevant, field.key);
        }

        return [mask, this.pickRelevant(ownAnswers, mask)];
    }

    private pickRelevant(answers: InstanceAnswers, mask: Record<string, boolean>): InstanceAnswers {
        const out: InstanceAnswers = {};
        for (const [key, value] of Object.entries(answers)) {
            if (mask[key] === true) {
                out[key] = value;
            }
        }

        return out;
    }

    /**
     * Evaluate every relevant top-level calculated field's formula over the full effective answers (flat +
     * repeat instance arrays, so a calc can `count(${section})`). A hidden calc, a non-calc field, and a
     * blank formula contribute nothing; a blank/NaN result is omitted rather than stored as null. A calculated
     * field inside a repeatable section is a repeat member, worked out per entry by computeRepeatCalculated().
     *
     * Since M180 (`D149`) a calculation reads an earlier one: they are worked out in the plan's dependency order,
     * and a calculation never worked out (a cycle, or downstream of one) reads as blank. The map is returned in
     * field order, as before. Mirrors `SemanticValidator::computeCalculated()`.
     */
    private computeCalculated(plan: CalculationPlan, effectiveAnswers: EffectiveAnswers, fieldRelevance: Record<string, boolean>, now: string | null): Record<string, EngineValue> {
        const [, values] = this.withCalculations(effectiveAnswers as Answers, plan, fieldRelevance, now);

        const computed: Record<string, EngineValue> = {};
        for (const key of plan.fields) {
            if (hasOwn(values, key)) {
                computed[key] = values[key];
            }
        }

        return computed;
    }

    /**
     * M293 (`R-1c31e7cf`): each repeatable section's calculations, worked out for each settled entry — index-aligned
     * with the stored instances — over the outside scope with the top-level calculations' FINAL values, the group's
     * pruned entries (so `count(${roster})` reads here as it does at the top level), and the entry's pruned answers,
     * which shadow both. A top-level formula never reads these, so nothing computed here can move a top-level value.
     * Mirrors `SemanticValidator::computeRepeatCalculated()`.
     */
    private computeRepeatCalculated(
        settledRepeats: SettledRepeat[],
        baseEffective: Answers,
        effectiveAnswers: EffectiveAnswers,
        fieldKeys: Record<string, true>,
        now: string | null,
    ): Record<string, Record<string, EngineValue>[]> {
        const out: Record<string, Record<string, EngineValue>[]> = {};

        for (const settled of settledRepeats) {
            const plan = settled.plan;
            if (plan.fields.length === 0) {
                continue;
            }

            const sectionKey = settled.section.key;
            const groupScope: Answers = hasOwn(fieldKeys, sectionKey)
                ? {}
                : { [sectionKey]: (effectiveAnswers[sectionKey] ?? []) as unknown as EngineValue };

            out[sectionKey] = settled.instances.map(([mask, instanceEffective]) => {
                const [, values] = this.withCalculations({ ...baseEffective, ...groupScope, ...instanceEffective }, plan, mask, now);

                const entry: Record<string, EngineValue> = {};
                for (const key of plan.fields) {
                    if (hasOwn(values, key)) {
                        entry[key] = values[key];
                    }
                }

                return entry;
            });
        }

        return out;
    }

    /**
     * A set of fields' calculations — the top level's, or since M293 one repeatable section's: the keys to work out
     * in dependency order with their formulas (`calculation-order.ts`),
     * every calculation's key (none of them may read a raw answer), and those keys in field order (M180). A formula the
     * parser refuses names nothing here, so it is evaluated — and throws — exactly when it was before. Mirrors
     * `SemanticValidator::calculationPlan()`.
     */
    private calculationPlan(fields: SchemaField[]): CalculationPlan {
        const calculations: CalculationSource[] = [];
        const formulas: Record<string, string> = {};
        for (const field of fields) {
            if (field.field_type !== 'calculated') {
                continue;
            }

            const formula = field.calculate ?? null;
            const usable = formula === null || formula.trim() === '' ? null : formula;
            calculations.push({ key: field.key, formula: usable });
            if (usable !== null) {
                formulas[field.key] = usable;
            }
        }

        const references = (formula: string): string[] => {
            try {
                return this.evaluator.referencedKeys(formula);
            } catch (error) {
                if (error instanceof ExpressionSyntaxError) {
                    return [];
                }
                throw error;
            }
        };

        const keys: Record<string, true> = {};
        for (const calculation of calculations) {
            keys[calculation.key] = true;
        }

        return {
            order: calculationOrder(calculations, references).map((key): [string, string] => [key, formulas[key]]),
            keys,
            fields: Object.keys(keys),
        };
    }

    /**
     * The answers with every calculation's key taken out and the relevant calculations worked out back in, in the
     * plan's order — each over the answers and the calculations before it. A calculation that is not relevant, or
     * comes out blank, stays absent and reads as blank downstream (M180). Mirrors `SemanticValidator::withCalculations()`.
     */
    private withCalculations(answers: Answers, plan: CalculationPlan, relevant: Record<string, boolean>, now: string | null): [Answers, Record<string, EngineValue>] {
        const out: Answers = {};
        for (const [key, value] of Object.entries(answers)) {
            if (!hasOwn(plan.keys, key)) {
                out[key] = value;
            }
        }

        const values: Record<string, EngineValue> = {};
        for (const [key, formula] of plan.order) {
            if (relevant[key] !== true) {
                continue;
            }

            const value = this.evaluator.evaluate(formula, new EvaluationContext({ ...out }, undefined, now));
            if (value !== null) {
                out[key] = value;
                values[key] = value;
            }
        }

        return [out, values];
    }

    /** An expression context's answers with the calculations' values laid over them (M180). Mirrors `SemanticValidator::layered()`. */
    private layered(answers: Answers | EffectiveAnswers, calculated: Calculated): Answers {
        const out: Answers = {};
        for (const [key, value] of Object.entries(answers)) {
            if (!hasOwn(calculated.keys, key)) {
                out[key] = value as EngineValue;
            }
        }

        return { ...out, ...calculated.values };
    }

    private minInstancesMessage(min: number): string {
        return `Provide at least ${min} ${min === 1 ? 'entry' : 'entries'}.`;
    }

    private maxInstancesMessage(max: number): string {
        return `Provide at most ${max} ${max === 1 ? 'entry' : 'entries'}.`;
    }

    private requiredState(field: SchemaField, units: ValidationRow[][], context: EvaluationContext, fieldKeyById: FieldKeysById): [boolean, ValidationRow | null] {
        if (field.is_required === 'required') {
            return [true, null];
        }

        for (const unit of units) {
            const holds = unit.length === 1
                ? this.rules.conditionHolds(unit[0], context, fieldKeyById)
                : this.rules.conditionGroupHolds(unit, context, fieldKeyById);

            if (holds) {
                return [true, this.representative(unit)];
            }
        }

        return [false, null];
    }

    private representative(unit: ValidationRow[]): ValidationRow {
        return [...unit].sort((a, b) => (a.sequence - b.sequence) || (a.id < b.id ? -1 : a.id > b.id ? 1 : 0))[0];
    }

    private ruleId(row: ValidationRow): string {
        if (row.expression !== null) {
            return 'constraint';
        }

        return row.rule_type ?? 'constraint';
    }

    private resolveMessage(row: ValidationRow, locale: string, fallback: string): string {
        const translations = row.error_message_translations ?? {};
        if (typeof translations[locale] === 'string') {
            return translations[locale];
        }

        return row.error_message ?? fallback;
    }

    private sameKeySet(a: Record<string, boolean>, b: Record<string, boolean>): boolean {
        const aKeys = Object.keys(a);
        const bKeys = Object.keys(b);
        if (aKeys.length !== bKeys.length) {
            return false;
        }

        return aKeys.every((key) => Object.prototype.hasOwnProperty.call(b, key));
    }

    /**
     * `M124` — the mirror of `SemanticValidator::canonicalizeYesNo()`. The browser runs no Stage 2, so its
     * Yes/No control's `'yes'`/`'no'` arrive here as strings while the server's normalizer hands PHP a
     * boolean, and `${consent} = 'yes'` held here while the server pruned the answer it guarded. Every
     * non-empty scalar yes/no answer, top level and inside each repeat instance, is read through
     * {@link yesNoAnswer} — the normalizer's own table — so both engines evaluate the same boolean. '' stays
     * unanswered, an array or object is left alone, and a version with no yes/no question returns its input
     * untouched. It never mutates the input: the runtime passes flat answers by reference.
     */
    private canonicalizeYesNo(input: SemanticInput): SemanticInput {
        const repeatKeyById: Record<string, string> = {};
        for (const section of input.sections) {
            if (section.is_repeatable === true) {
                repeatKeyById[section.id] = section.key;
            }
        }

        const topLevel: Record<string, true> = {};
        // repeatable section key => its yes/no member keys
        const members: Record<string, Record<string, true>> = {};
        for (const field of input.fields) {
            if (field.field_type !== 'yes_no') {
                continue;
            }

            const sectionKey =
                field.form_section_id !== null && hasOwn(repeatKeyById, field.form_section_id)
                    ? repeatKeyById[field.form_section_id]
                    : null;
            if (sectionKey === null) {
                topLevel[field.key] = true;
            } else {
                (members[sectionKey] ??= {})[field.key] = true;
            }
        }

        if (Object.keys(topLevel).length === 0 && Object.keys(members).length === 0) {
            return input;
        }

        const answers: SemanticInput['answers'] = { ...input.answers };
        for (const [key, value] of Object.entries(answers)) {
            // A section key may equal a field key (the H21a guard in evaluate()), so an instance list is
            // recognised by its section first; a list is never a scalar yes/no answer.
            if (hasOwn(members, key) && Array.isArray(value)) {
                const keys = members[key];
                answers[key] = (value as unknown[]).map((instance) =>
                    isPlainObject(instance) ? yesNoInstance(instance, keys) : instance,
                ) as InstanceAnswers[];
            } else if (hasOwn(topLevel, key)) {
                answers[key] = yesNoValue(value);
            }
        }

        return { ...input, answers };
    }

    /**
     * A question's answer limits (M243, `R-1da063f4`) on an answered, relevant question — the twin of PHP
     * `SemanticValidator::collectAnswerLimitErrors()`, pinned by golden/validation/answer_rules.json. A text answer's
     * word count against `words`; a multi-select's number of different choices against `choices`, and an "only answer"
     * choice chosen beside another. A single "only answer" choice is a whole answer, so the minimum is not asked of it.
     */
    private collectAnswerLimitErrors(field: SchemaField, answer: MaybeAbsent, errors: SemanticError[], sectionKey: string | null, instanceIndex: number | null): void {
        if (field.field_type === 'short_text' || field.field_type === 'long_text') {
            const min = wholeBound(field.words?.min);
            const max = wholeBound(field.words?.max);
            if ((min === null && max === null) || Array.isArray(answer)) {
                return;
            }

            const words = wordCount(toStr(answer));
            if (min !== null && words < min) {
                errors.push({ fieldKey: field.key, rule: 'words_too_few', message: `Use at least ${grouped(min)} words.`, sectionKey, instanceIndex });
            }
            if (max !== null && words > max) {
                errors.push({ fieldKey: field.key, rule: 'words_too_many', message: `Use ${grouped(max)} words or fewer.`, sectionKey, instanceIndex });
            }

            return;
        }

        if (field.field_type !== 'multi_select' || !Array.isArray(answer)) {
            return;
        }

        const chosen = [...new Set(answer.map((element) => toStr(element)))];
        const exclusive = new Map((field.exclusive ?? []).map((option) => [option.value, option.label]));
        const alone = chosen.length === 1 && exclusive.has(chosen[0]);

        const min = wholeBound(field.choices?.min);
        const max = wholeBound(field.choices?.max);
        if (min !== null && !alone && chosen.length < min) {
            errors.push({ fieldKey: field.key, rule: 'choices_too_few', message: `Choose at least ${grouped(min)}.`, sectionKey, instanceIndex });
        }
        if (max !== null && chosen.length > max) {
            errors.push({ fieldKey: field.key, rule: 'choices_too_many', message: `Choose no more than ${grouped(max)}.`, sectionKey, instanceIndex });
        }

        if (chosen.length > 1) {
            const first = chosen.find((value) => exclusive.has(value));
            if (first !== undefined) {
                errors.push({ fieldKey: field.key, rule: 'choice_exclusive', message: `“${exclusive.get(first)}” can only be chosen on its own.`, sectionKey, instanceIndex });
            }
        }
    }
}

function hasOwn(map: object, key: string): boolean {
    return Object.prototype.hasOwnProperty.call(map, key);
}

function isPlainObject(value: unknown): value is Record<string, EngineValue> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function yesNoInstance(instance: Record<string, EngineValue>, keys: Record<string, true>): Record<string, EngineValue> {
    const out = { ...instance };
    for (const memberKey of Object.keys(out)) {
        if (hasOwn(keys, memberKey)) {
            out[memberKey] = yesNoValue(out[memberKey]);
        }
    }

    return out;
}

/** A non-empty scalar yes/no answer read as a boolean; '' and every array or object pass through untouched. */
function yesNoValue<T>(value: T): T | boolean {
    return (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') && !isEmpty(value)
        ? yesNoAnswer(value)
        : value;
}

/** Assemble a ready-to-use validator — mirrors the Pest `makeSemanticValidator()` helper. */
export function makeSemanticValidator(): SemanticValidator {
    const engine = makeExpressionEvaluator();

    return new SemanticValidator(engine, new StructuredRuleEvaluator(engine, new StructuredRuleLowering()));
}

/**
 * M243: an answer limit as both engines read it — a whole number of at least 1, else no limit. The mirror of PHP
 * `AnswerLimits::bound()`, so one stored value is never read two ways.
 */
function wholeBound(raw: number | null | undefined): number | null {
    return typeof raw === 'number' && Number.isInteger(raw) && raw >= 1 ? raw : null;
}

/** M243: a limit as its message prints it, `1,500` — PHP's `number_format()`. */
function grouped(value: number): string {
    return value.toLocaleString('en-US');
}
