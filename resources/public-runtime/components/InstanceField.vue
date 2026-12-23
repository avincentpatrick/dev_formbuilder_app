<script setup lang="ts">
/**
 * One repeat-instance field slot (Increment G2) — the per-instance analogue of `FieldRow` + `FieldControl`.
 * It adapts a repeatable-section member field + the store's instance-addressed value/relevance/error onto the
 * SHARED F4b `FieldInput.vue` (the same control set the flat runtime + manual encoding use — UX §1 parity).
 *
 * Owns the same per-slot concerns as `FieldRow`, but addressed by `(sectionKey, index, fieldKey)`: the
 * relevance show/hide with retain-and-restore (the value stays in the store while hidden and reappears intact),
 * the touched-on-blur wiring for the hybrid validation UX, focus rescue when a focused field is hidden, and the
 * `field-<address>` jump anchor the summary banner scrolls to.
 */
import { computed, nextTick, ref, watch } from 'vue';
import FieldInput, { type AnswerValue, type EncodeField, type GeoEnvelope, type MediaAttachmentRef } from '@/components/submissions/FieldInput.vue';
import { announcementFor } from '@/components/submissions/note-content';
import { controlOption, resolveCascade } from '../lib/schema-mapping';
import { useAnnouncer, useRuntime } from '../composables/context';
import type { RenderField } from '../lib/types';

const props = defineProps<{ sectionKey: string; index: number; field: RenderField }>();
const runtime = useRuntime();
const announcer = useAnnouncer();

const rootEl = ref<HTMLElement | null>(null);

const relevant = computed(() =>
    runtime.instanceFieldRelevant(props.sectionKey, props.index, props.field.key),
);
const anchorId = computed(() => `field-${runtime.instanceAddress(props.sectionKey, props.index, props.field.key)}`);
const marker = computed(() => runtime.instanceRequiredMarkerFor(props.sectionKey, props.index, props.field));

/**
 * Increment H6b — this instance's piping scope. Doc #26 §3.3 rule 2 lets a member's label name a
 * SAME-INSTANCE sibling ("Age of ${member_name}"), so instance 2's label must read instance 2's answer.
 * The store merges `{ ...base, ...instance }` behind this, memoised per instance.
 */
const scope = computed(() => ({ sectionKey: props.sectionKey, index: props.index }));

const label = computed(() => runtime.labelFor(props.field, scope.value));

const encodeField = computed<EncodeField>(() => ({
    key: props.field.key,
    field_type: props.field.fieldType,
    label: label.value,
    hint: runtime.hintFor(props.field, scope.value),
    placeholder: runtime.placeholderFor(props.field, scope.value),
    required: marker.value === 'required',
    // M249 (`D233`): a choice keeps its short label — what a closed dropdown shows — when the locale may show it.
    options: props.field.options.map((o) => controlOption(o, runtime.locale.value)),
    cascade: resolveCascade(props.field.cascade, runtime.locale.value),
    // M130 — the author's choice layout and a note's content blocks, as FieldControl carries them.
    appearance: props.field.appearance,
    content: props.field.content,
    // M293 (`R-1c31e7cf`) — a calculation set to Always shows each entry's value by its Type, as FieldControl does.
    calculation: props.field.calculation,
    // M184 (`R-596d6afd`) — a Short text inside a repeat offers its suggestions in every instance.
    suggestions: props.field.suggestions,
    // M186 (`R-ed7f3127`) — what narrows the choices shown, as the flat adapter carries it.
    choice_filter: props.field.choiceFilter ?? null,
    // M243 (`R-1da063f4`) — the word count and the choice locks, as the encode page's presenter sends them.
    limits: props.field.limits ?? null,
    supported: props.field.supported,
}));

const value = computed<AnswerValue>(() => {
    // M293 (`R-1c31e7cf`): a calculation shows what the engine worked out for THIS entry; it is never an answer typed.
    if (props.field.fieldType === 'calculated') {
        return runtime.instanceComputed(props.sectionKey, props.index, props.field.key) as AnswerValue;
    }
    const current = runtime.instanceValue(props.sectionKey, props.index, props.field.key);
    if (current === undefined || current === null) {
        return null;
    }
    if (Array.isArray(current)) {
        return current.map(String);
    }
    return current;
});

const error = computed(() => runtime.instanceErrorFor(props.sectionKey, props.index, props.field.key));

watch(relevant, (isRelevant, wasRelevant) => {
    if (wasRelevant && !isRelevant) {
        const hadFocus = rootEl.value?.contains(document.activeElement) ?? false;
        if (hadFocus) {
            void nextTick(rescueFocus);
        }
    } else if (!wasRelevant && isRelevant) {
        // The SCOPED label, so a screen-reader user hears the same question a sighted one reads — and
        // never a raw `${key}` token, which §3.4 forbids on every surface, this one included. A note with
        // content blocks is announced by what it says instead (M130, `D69`).
        const message = announcementFor(props.field.fieldType, props.field.content, label.value);
        if (message !== null) announcer.announce(message);
    }
});

function rescueFocus(): void {
    const instance = rootEl.value?.closest<HTMLElement>('[data-repeat-instance]');
    const legend = instance?.querySelector<HTMLElement>('[data-instance-heading]');
    const fallback = legend ?? document.querySelector<HTMLElement>('[data-runtime-main]');
    fallback?.focus();
}

function onUpdate(next: AnswerValue): void {
    // A composite grid (G4b), a geo field (G5b2), and a media field (G6) are all banned from a repeatable
    // section by the publish gate, so an instance answer is always a scalar/list EngineValue — the cast narrows
    // the shared AnswerValue union (minus the grid objects, the geo envelope, and the media ref list) to what
    // setInstanceAnswer stores.
    runtime.setInstanceAnswer(
        props.sectionKey,
        props.index,
        props.field.key,
        next as Exclude<AnswerValue, Record<string, string> | Record<string, Record<string, string | number | string[]>> | GeoEnvelope | MediaAttachmentRef[]>,
    );
}

function onFocusout(): void {
    runtime.markInstanceTouched(props.sectionKey, props.index, props.field.key);
}
</script>

<template>
    <Transition name="field-collapse">
        <div v-if="relevant" :id="anchorId" ref="rootEl" class="instance-field" @focusout="onFocusout">
            <FieldInput
                :field="encodeField"
                :model-value="value"
                :required-marker="marker"
                :error="error"
                @update:model-value="onUpdate"
            />
        </div>
    </Transition>
</template>

<style scoped>
.instance-field {
    display: block;
}

/* Match FieldRow's expand/collapse so a relevance change inside an instance doesn't visibly jump (UX §4.1). */
.field-collapse-enter-active,
.field-collapse-leave-active {
    transition:
        opacity var(--mds-duration-base) var(--mds-ease-standard),
        transform var(--mds-duration-base) var(--mds-ease-standard);
}
.field-collapse-enter-from,
.field-collapse-leave-to {
    opacity: 0;
    transform: translateY(-4px);
}

@media (prefers-reduced-motion: reduce) {
    .field-collapse-enter-active,
    .field-collapse-leave-active {
        transition: none;
    }
}
</style>
