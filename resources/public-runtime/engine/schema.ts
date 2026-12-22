/**
 * The plain-data schema shapes the semantic validator consumes — the TS analogue of the `FormField` /
 * `FormSection` / `FormFieldValidation` model attributes the PHP `SemanticInput` carries. The SPA builds
 * these from the frozen `schema_snapshot` (id == key there, since the snapshot is FK-by-key); the golden
 * runner builds them from a vector fragment. Unset columns are `null`, matching the PHP models' magic-get.
 */

import type { EngineValue } from './coercion';
import type { ComparisonOperator, LogicOperator, RequiredMode, ValidationRuleType } from './enums';

/** One cascading-select level's option pool (Increment G4a): a flat list keyed by level + parent. */
export interface CascadeConfig {
    levels: string[];
    options: { value: string; level: string; parent: string | null }[];
}

/**
 * Composite grid membership sets (Increment G4b): the declared row/column (and, for `matrix`, cell) VALUE
 * keys — the engine reads only these to prune + membership-check the object answer. `cells` is absent for
 * `likert_matrix` (its per-row score is drawn from `columns`). Absent ⇒ no composite check (byte-identical).
 */
export interface GridConfig {
    rows: string[];
    columns: string[];
    cells?: string[];
    /** M183 (`R-5033e87e`): a matrix column's own type, choices and required flag, keyed by column value. */
    column_specs?: Record<string, GridColumnSpec> | null;
    /** M246 (`grid-question-table`): a row's own show-when and (a Grid's) "Not needed" columns, keyed by row value. */
    row_rules?: Record<string, GridRowRule> | null;
}

/** M246: a grid row's own rules (mirror of PHP `SemanticValidator::gridRowRules`). */
export interface GridRowRule {
    relevant?: string | null;
    not_needed?: string[] | null;
}

/**
 * A matrix column's answer rule (M183, `R-5033e87e`; mirror of PHP `SemanticValidator::columnSpecs`). No `type` is a
 * single choice; a choice column with no `options` of its own draws from the grid's `cells`; `required` demands the
 * column's cell in every row. A column with no spec at all is exactly a pre-M183 column.
 */
export interface GridColumnSpec {
    type?: string | null;
    options?: string[] | null;
    required?: boolean | null;
    /** M246: show this column only when…, in each row needed only when…, in each row required when… */
    relevant?: string | null;
    needed_when?: string | null;
    required_when?: string | null;
}

/** A likert_matrix answer `{row: score}` (Increment G4b). */
export type LikertMatrixAnswer = Record<string, EngineValue>;
/** A matrix answer `{row: {col: cell}}` (Increment G4b). */
export type MatrixAnswer = Record<string, Record<string, EngineValue>>;
/** Either object-valued grid answer shape — deliberately OUTSIDE `EngineValue` (never scalar-coerced). */
export type CompositeAnswer = LikertMatrixAnswer | MatrixAnswer;

/**
 * A geospatial answer (Increment G5b1 / ADR-0006): a GeoJSON geometry envelope
 * `{type, coordinates:[lon,lat(,alt)], accuracy?}`. Object-valued and deliberately OUTSIDE `EngineValue`
 * (never scalar-coerced) — validated structurally by `processGeo`. `coordinates` is `unknown` because its
 * nesting depth varies by geometry type (Point / LineString / Polygon).
 */
export type GeoAnswer = { type: string; coordinates: unknown; accuracy?: number };

/**
 * A media answer (Increment G6): a list of attachment-reference envelopes `[{id, mime?, size?, …}]`, each
 * pointing at a staged `attachments` row. The `id` is authoritative; `mime`/`size`/`name`/`width`/`height`/
 * `duration` are display metadata. Object-valued and deliberately OUTSIDE `EngineValue` (never scalar-coerced)
 * — validated (required + min/max count) by `processMedia`; existence/ownership/scan are the server's
 * PHP-only concern, so this shape carries no security-bearing member.
 */
export type MediaAnswer = { id: string; mime?: string; size?: number; name?: string; width?: number; height?: number; duration?: number }[];

export interface SchemaField {
    id: string;
    key: string;
    sequence: number;
    field_type?: string;
    is_required: RequiredMode;
    form_section_id: string | null;
    relevant_expression: string | null;
    /** Grammar v2.0: a calculated field's formula (from `config.calculated_formula`); null / omitted otherwise. */
    calculate?: string | null;
    /**
     * Choice-membership option values (Increment G4a): the `config.options[].value` set for single/multi/
     * dropdown/likert_scale. Absent / empty ⇒ no membership check (keeps pre-G4a vectors byte-identical).
     */
    options?: string[] | null;
    /** Cascading-select hierarchy (Increment G4a): drives per-level membership + parent-consistency. */
    cascade?: CascadeConfig | null;
    /** Composite grid config (Increment G4b: matrix / likert_matrix). Absent ⇒ no composite check. */
    grid?: GridConfig | null;
    /** Media count bounds (Increment G6): min/max attachment count for `processMedia`. Absent ⇒ no bounds. */
    media?: { maxCount: number | null; minCount: number | null } | null;
    /** M177 (`R-f44e9d00`): Show to respondents (`config.visibility`). Absent / null ⇒ the type's own rule. */
    visibility?: 'hidden' | 'shown' | null;
    /** M243 (`R-1da063f4`): a text question's word limits (`config.min_words`/`max_words`). Absent ⇒ none. */
    words?: AnswerBounds | null;
    /** M243: a multi-select's choice limits (`config.min_choices`/`max_choices`). Absent ⇒ none. */
    choices?: AnswerBounds | null;
    /** M243: a multi-select's "only answer" choices (`config.options[].exclusive`), with the label its message names. */
    exclusive?: { value: string; label: string }[] | null;
}

/** M243: a lower and upper limit, each a whole number of at least 1 or null for none. */
export interface AnswerBounds {
    min: number | null;
    max: number | null;
}

export interface SchemaSection {
    id: string;
    key: string;
    sequence: number;
    relevant_expression: string | null;
    /** Repeat groups (Increment G1). Omitted / false on a plain section — treated as non-repeatable. */
    is_repeatable?: boolean;
    min_instances?: number | null;
    max_instances?: number | null;
}

/** One repeat-group instance: a field-key => value map (same frozen per-field shapes as flat answers). */
export type InstanceAnswers = Record<string, EngineValue>;

export interface ValidationRow {
    id: string;
    form_field_id: string;
    sequence: number;
    rule_type: ValidationRuleType | null;
    operator: ComparisonOperator | null;
    related_form_field_id: string | null;
    rule_value: string | null;
    expression: string | null;
    logic_group: string | null;
    logic_operator: LogicOperator | null;
    error_message: string | null;
    error_message_translations: Record<string, string> | null;
}

export interface SemanticInput {
    fields: SchemaField[];
    sections: SchemaSection[];
    validations: ValidationRow[];
    /**
     * Field key => value, plus (Increment G1) repeatable-section key => list of instance answer maps, plus
     * (Increment G4b) a composite grid field key => its object-valued answer, plus (Increment G5b1) a geo
     * field key => its GeoJSON envelope, plus (Increment G6) a media field key => its AttachmentRef list.
     */
    answers: Record<string, EngineValue | InstanceAnswers[] | CompositeAnswer | GeoAnswer | MediaAnswer>;
    locale: string;
    /** Grammar v2.0: the injected clock (ISO-8601) that `today()`/`now()` read; null / omitted → unset. */
    now?: string | null;
}
