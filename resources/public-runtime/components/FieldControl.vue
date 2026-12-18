<script setup lang="ts">
/**
 * Adapts a public-runtime `RenderField` + the store's live value onto the SHARED F4b `FieldInput.vue` — the
 * exact same control set the authenticated manual-encode channel uses (UX §1 parity). Translation resolution
 * (label/hint/option text) and the engine-derived error message + required marker are computed here so
 * `FieldInput` receives already-resolved, presentation-ready props.
 */
import { computed, inject } from 'vue';
import FieldInput, { type AnswerValue, type EncodeField } from '@/components/submissions/FieldInput.vue';
import { controlOption, resolveCascade, resolveMatrix } from '../lib/schema-mapping';
import { useRuntime, AmendModeKey, OfflineMediaKey, UploadUrlKey } from '../composables/context';
import type { RenderField } from '../lib/types';

const props = defineProps<{ field: RenderField }>();
const runtime = useRuntime();
const resolveUploadUrl = inject(UploadUrlKey, null);
const stashOffline = inject(OfflineMediaKey, null);
// M248 (`D232`) — changing a SENT response: its photos, files and signatures show what was sent (`AmendModeKey`).
const amendMode = inject(AmendModeKey, false);

const marker = computed(() => runtime.requiredMarkerFor(props.field));

const encodeField = computed<EncodeField>(() => ({
    key: props.field.key,
    field_type: props.field.fieldType,
    // Increment H6b — label/hint/placeholder are TEMPLATE-BEARING (§6's closed list), so they go through
    // the store's piping seam: locale variant first, then holes. Option labels deliberately do NOT — they
    // are excluded from that list, the publish gate never validates a hole in one, and rendering one would
    // create a permanent blank publish could never refuse.
    label: runtime.labelFor(props.field),
    hint: runtime.hintFor(props.field),
    placeholder: runtime.placeholderFor(props.field),
    required: marker.value === 'required',
    // M249 (`D233`): a choice keeps its short label — what a closed dropdown shows — when the locale may show it.
    options: props.field.options.map((o) => controlOption(o, runtime.locale.value)),
    cascade: resolveCascade(props.field.cascade, runtime.locale.value),
    matrix: resolveMatrix(props.field.matrix, runtime.locale.value),
    // Geo capture config (Increment G5b2) is labels-free, so it passes straight through with no resolution.
    geo: props.field.geo,
    // Media capture config (Increment G6) is labels-free too; the upload URL is the token-scoped guest endpoint.
    // Increment G8b threads the offline stash so a pick survives a dropped connection.
    media: props.field.media,
    upload:
        props.field.media !== null && resolveUploadUrl !== null
            ? { url: resolveUploadUrl(), ...(stashOffline !== null ? { stashOffline } : {}) }
            : null,
    // M130 — the author's choice layout, read by FieldInput; carried by all three adapters (EncodeFieldAdapterParityTest).
    appearance: props.field.appearance,
    // M130 — a note's content blocks, raw; FieldInput draws them and, with any, keeps the label for the author.
    content: props.field.content,
    // M180 (`R-f77aa45d`) — a calculation set to Always shows its value by its Type.
    calculation: props.field.calculation,
    // M184 (`R-596d6afd`) — a Short text's suggestions, offered as the person types.
    suggestions: props.field.suggestions,
    // M186 (`R-ed7f3127`) — what narrows the choices shown by what another form recorded.
    choice_filter: props.field.choiceFilter ?? null,
    // M243 (`R-1da063f4`) — the word count and the choice locks, as the encode page's presenter sends them.
    limits: props.field.limits ?? null,
    supported: props.field.supported,
}));

const value = computed<AnswerValue>(() => {
    // M177 (`R-f44e9d00`): a calculation set to Always shows what the engine worked out; it is never an answer typed.
    if (props.field.fieldType === 'calculated') {
        return (runtime.result.value.computed[props.field.key] ?? null) as AnswerValue;
    }
    const current = runtime.answers[props.field.key];
    if (current === undefined || current === null) {
        return null;
    }
    if (Array.isArray(current)) {
        // A media answer (Increment G6) is a list of attachment-ref OBJECTS — pass it through untouched; a
        // multi-select / cascading answer is a list of scalars — normalise each to a string.
        return current.every((v) => v !== null && typeof v === 'object') ? (current as AnswerValue) : current.map(String);
    }
    // A composite grid (Increment G4b) or a geo envelope (Increment G5b2) is an object; pass it through
    // untouched (grid cells are already strings; a geo envelope is the frozen GeoJSON shape).
    if (typeof current === 'object') {
        return current as AnswerValue;
    }
    return current;
});

function onUpdate(next: AnswerValue): void {
    runtime.setAnswer(props.field.key, next);
}

// M246: a grid shows each cell's own error, and its whole-grid line only for a refusal that is not a cell's.
const isGrid = computed<boolean>(() => props.field.fieldType === 'matrix' || props.field.fieldType === 'likert_matrix');
</script>

<template>
    <FieldInput
        :field="encodeField"
        :model-value="value"
        :required-marker="marker"
        :error="isGrid ? runtime.gridErrorFor(field.key) : runtime.errorFor(field.key)"
        :grid-relevance="isGrid ? runtime.gridRelevanceFor(field.key) : null"
        :cell-errors="isGrid ? runtime.cellErrorsFor(field.key) : undefined"
        :read-only="amendMode"
        read-only-audience="respondent"
        @update:model-value="onUpdate"
        @cell-touched="(path: string) => runtime.markTouched(`${field.key}.${path}`)"
    />
</template>
