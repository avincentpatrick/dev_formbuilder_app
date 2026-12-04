<script setup lang="ts">
/**
 * The builder's centre pane: the form's structure as an ordered list of sections + fields. Selection
 * drives the config pane. **Reordering (Increment D4b)** is via the left drag grip on each row —
 * hand-rolled pointer drag AND a keyboard grab-mode (Enter to grab → arrow keys move up/down across
 * section boundaries → Enter to drop, Escape to cancel), both announced through an assertive aria-live
 * region (see useCanvasReorder). A field can also be reparented from its config panel's Section select
 * (covers empty sections). No third-party DnD library — those inject aria-hidden mirror DOM and fail axe.
 *
 * M150 (`D103`, the user's Round 2 notes): the grip is drawn heavier, rows GLIDE to their new places
 * (useFlipReorder), and a question's label is edited in place — "Edit label" or a double-click swaps the row's
 * main button for an InlineLabelEdit, since an input cannot live inside a button.
 */
import { computed, nextTick, ref } from 'vue';
import { MdsBadge, MdsButton, MdsCheckbox, MdsEmptyState, MdsFormField, MdsIcon, MdsIconButton, MdsSelect, statusVariant } from '@meridian/design-system';
import AddQuestionHere from './AddQuestionHere.vue';
import DeleteFieldDialog from './DeleteFieldDialog.vue';
import InlineLabelEdit from './InlineLabelEdit.vue';
import type { LocalField, Selection } from './types';
import type { BuilderStore } from './useBuilderStore';
import { useAnsweredDelete } from './useAnsweredDelete';
import { useCanvasReorder } from './useCanvasReorder';
import { useFlipReorder } from './useFlipReorder';

const props = defineProps<{ store: BuilderStore; fieldTypeLabels: Record<string, string> }>();
// M139 (`R-598b9100`) offered "Add a question here" on an empty section; M176 (`R-5354b4b9`, `D142`) makes it add one —
// the types open in place, and the chosen one lands in that section — instead of handing the builder a selection.
const emit = defineEmits<{ picked: [] }>();

const store = props.store;
const groups = store.groups;
const selection = store.selection;

const canvasRoot = ref<HTMLElement | null>(null);

// ── Several questions at once (M177, `R-4a6f004f`, `D146` A) ─────────────────────────────────────────────────────────
// A tick box on every row and, once one is ticked, a bar that moves them all to a section. Shift held as a tick box is
// pressed (pointer or keyboard) ticks the range from the last one ticked — read from the press, because the change event
// the box emits carries no modifier keys. The bar holds a native select, never `MdsMenu`, which may not live inside this
// scrolling pane (DSR §3.4b).
const checked = store.checkedFields;
let shiftHeld = false;
const bulkTarget = ref('');
const sectionTargets = computed(() => [
    { value: '', label: 'No section (top level)' },
    ...store.sections.value
        .slice()
        .sort((a, b) => a.sequence - b.sequence)
        .map((section) => ({ value: section.id, label: section.label || section.key })),
]);

function onTick(uid: string, value: boolean): void {
    store.setChecked(uid, value, shiftHeld);
    shiftHeld = false;
}

async function moveChecked(): Promise<void> {
    await store.moveFieldsToSection([...checked.value], bulkTarget.value === '' ? null : bulkTarget.value);
}

// M240 (`D224`): copies of the ticked questions, every link between them pointing at the copies; the ticks move to the copies.
async function duplicateChecked(): Promise<void> {
    await store.duplicateFields([...checked.value]);
}

// ── A label edited in place (M150, `R-34edf1f5`) ────────────────────────────────────────────────────────────────────
const editingUid = ref<string | null>(null);
const editor = ref<InstanceType<typeof InlineLabelEdit> | null>(null);

function setEditor(instance: unknown): void {
    editor.value = (instance as InstanceType<typeof InlineLabelEdit> | null) ?? null;
}

const reorder = useCanvasReorder(store, () => canvasRoot.value, {
    // A drag's pointerdown is cancelled, so it never blurs an open editor: end the edit as a blur would.
    onDragStart: () => editor.value?.commit('blur'),
});
const {
    draggingUid,
    grabbedUid,
    announcement,
    isReordering,
    onFieldPointerDown,
    onFieldKeydown,
    onSectionPointerDown,
    onSectionKeydown,
} = reorder;

/**
 * A question or section row tapped (M161, `R-313c232d`): selected, and the builder told, so that at a phone's width it can bring the
 * settings pane on screen. Only a tap says so — {@see startEdit()} selects too, and its editor lives in THIS pane.
 */
function pick(next: Selection): void {
    store.select(next);
    emit('picked');
}

function startEdit(uid: string): void {
    if (isReordering.value) return;
    // Selecting first flushes a pending settings-pane edit, and puts a refused save where its message shows.
    store.select({ kind: 'field', uid });
    editingUid.value = uid;
}

function endEdit(uid: string, refocus: boolean): void {
    editingUid.value = null;
    if (!refocus) return;
    void nextTick(() => canvasRoot.value?.querySelector<HTMLElement>(`[data-field-uid="${uid}"] .canvas__field-main`)?.focus());
}

function commitLabel(uid: string, value: string, via: 'key' | 'blur'): void {
    store.renameField(uid, value);
    // Enter keeps the keyboard on the row; a blur went somewhere the user chose, and focus stays there.
    endEdit(uid, via === 'key');
}

// ── A section's title edited in place (M221, `R-18d9f001`) ──────────────────────────────────────────────────────────
// The same editor and the same rules as a question's label above, against the server's own cap on a title
// (`UpdateSectionRequest`, `max:255`) rather than the question label's.
const SECTION_TITLE_MAX = 255;
const editingSectionUid = ref<string | null>(null);

function startSectionEdit(uid: string): void {
    if (isReordering.value) return;
    store.select({ kind: 'section', uid });
    editingSectionUid.value = uid;
}

function endSectionEdit(uid: string, refocus: boolean): void {
    editingSectionUid.value = null;
    if (!refocus) return;
    void nextTick(() => canvasRoot.value?.querySelector<HTMLElement>(`[data-section-uid="${uid}"] .canvas__section-head`)?.focus());
}

function commitSectionTitle(uid: string, value: string, via: 'key' | 'blur'): void {
    store.renameSection(uid, value);
    endSectionEdit(uid, via === 'key');
}

// ── The glide (M150, `R-adce6e14`) ──────────────────────────────────────────────────────────────────────────────────
const order = computed(() =>
    groups.value.map((group) => `${group.section?.uid ?? '-'}:${group.fields.map((field) => field.uid).join(',')}`).join('|'),
);
useFlipReorder(() => canvasRoot.value, order);

function isSelectedField(uid: string): boolean {
    return selection.value?.kind === 'field' && selection.value.uid === uid;
}
function isSelectedSection(uid: string): boolean {
    return selection.value?.kind === 'section' && selection.value.uid === uid;
}
function isActive(uid: string): boolean {
    return grabbedUid.value === uid || draggingUid.value === uid;
}
function typeLabel(field: LocalField): string {
    return props.fieldTypeLabels[field.field_type] ?? field.field_type;
}
function requiredBadge(field: LocalField): string | null {
    return field.is_required === 'required' ? 'Required' : field.is_required === 'conditional' ? 'Conditional' : null;
}

const hasContent = (): boolean => groups.value.some((g) => g.fields.length > 0) || groups.value.length > 1;

/**
 * M172 (`R-a44638b6`, `D133`) — a delete asks first only when responses hold answers to the question, and says how many
 * and that they keep them. With none it deletes at once, as it always has (undo still brings it back). M177: the
 * asking lives in `useAnsweredDelete`, shared with the "Other, please specify" switch.
 */
const deletion = useAnsweredDelete(props.store);
const pendingDelete = deletion.pending;

async function requestDelete(field: LocalField): Promise<void> {
    await deletion.request(field.uid, field.label || field.key, () => void props.store.deleteField(field.uid));
}
</script>

<template>
    <div ref="canvasRoot" class="canvas" :class="{ 'canvas--dragging': draggingUid !== null }">
        <!-- Assertive status region for drag/keyboard-reorder announcements (visually hidden). -->
        <div class="canvas__sr" role="status" aria-live="assertive">{{ announcement }}</div>

        <div v-if="checked.size > 0" class="canvas__bulk" role="region" aria-label="Selected questions" data-bulk-bar>
            <span class="canvas__bulk-count">{{ checked.size }} selected</span>
            <MdsFormField label="Move to" v-slot="{ id, describedby }">
                <MdsSelect :id="id" :describedby="describedby" :model-value="bulkTarget" :options="sectionTargets" @update:model-value="bulkTarget = $event" />
            </MdsFormField>
            <MdsButton size="sm" :disabled="isReordering" @click="moveChecked">Move</MdsButton>
            <MdsButton size="sm" variant="secondary" :disabled="isReordering" data-bulk-duplicate @click="duplicateChecked">Duplicate</MdsButton>
            <MdsButton size="sm" variant="tertiary" @click="store.clearChecked()">Clear</MdsButton>
        </div>

        <div v-if="!hasContent()" class="canvas__empty">
            <MdsEmptyState
                headline="An empty form"
                description="Add a field from the left, or start with a section to group related questions."
            >
                <template #action>
                    <MdsButton variant="secondary" icon-left="layout" @click="store.addSection()">
                        Add a section
                    </MdsButton>
                </template>
            </MdsEmptyState>
        </div>

        <template v-else>
            <div
                v-for="group in groups"
                :key="group.section?.uid ?? 'ungrouped'"
                class="canvas__group"
                :data-group-key="group.section?.uid ?? 'ungrouped'"
            >
                <!-- Section header (skip the implicit ungrouped bucket) -->
                <div
                    v-if="group.section"
                    class="canvas__section"
                    :class="{ 'is-selected': isSelectedSection(group.section.uid), 'is-active': isActive(group.section.uid) }"
                    :data-section-uid="group.section.uid"
                >
                    <button
                        type="button"
                        class="canvas__grip"
                        :aria-label="`Reorder section ${group.section.label}. Press Enter or Space to grab, then arrow keys; or drag.`"
                        @pointerdown="onSectionPointerDown($event, group.section.uid)"
                        @keydown="onSectionKeydown($event, group.section.uid)"
                    >
                        <MdsIcon name="grip" size="md" />
                    </button>
                    <div v-if="editingSectionUid === group.section.uid" class="canvas__section-editing">
                        <InlineLabelEdit
                            :ref="setEditor"
                            :value="group.section.label"
                            label="Section title"
                            :maxlength="SECTION_TITLE_MAX"
                            @commit="(value, via) => commitSectionTitle(group.section!.uid, value, via)"
                            @cancel="endSectionEdit(group.section!.uid, true)"
                        />
                    </div>
                    <button
                        v-else
                        type="button"
                        class="canvas__section-head"
                        :aria-pressed="isSelectedSection(group.section.uid)"
                        @click="pick({ kind: 'section', uid: group.section.uid })"
                        @dblclick="startSectionEdit(group.section.uid)"
                    >
                        <MdsIcon name="layout" size="sm" />
                        <span class="canvas__section-label" :title="group.section.label">{{ group.section.label }}</span>
                        <MdsBadge v-if="group.section.is_repeatable" v-bind="statusVariant('draft')" label="Repeatable" />
                    </button>
                    <div class="canvas__section-actions">
                        <MdsIconButton
                            v-if="editingSectionUid !== group.section.uid"
                            icon="edit"
                            :label="`Edit title of ${group.section.label || 'this section'}`"
                            size="sm"
                            :disabled="isReordering"
                            @click="startSectionEdit(group.section.uid)"
                        />
                        <!-- M240 (`D224`): named per section, so each button says which one it copies. -->
                        <MdsIconButton
                            icon="copy"
                            :label="`Duplicate section ${group.section.label || 'without a title'}`"
                            size="sm"
                            :disabled="isReordering"
                            data-section-duplicate
                            @click="store.duplicateSection(group.section.uid)"
                        />
                        <MdsIconButton
                            icon="trash"
                            label="Delete section"
                            variant="danger"
                            size="sm"
                            @click="store.deleteSection(group.section.uid)"
                        />
                    </div>
                </div>

                <!-- Fields in this group (a drop zone; empty groups keep a droppable min-height) -->
                <ul class="canvas__fields" :data-drop-group="group.section ? group.section.id : 'ungrouped'">
                    <li
                        v-for="field in group.fields"
                        :key="field.uid"
                        :data-field-uid="field.uid"
                        :data-dragging="draggingUid === field.uid ? 'true' : undefined"
                    >
                        <div class="canvas__field" :class="{ 'is-selected': isSelectedField(field.uid), 'is-active': isActive(field.uid) }">
                            <button
                                type="button"
                                class="canvas__grip"
                                :aria-label="`Reorder ${field.label || 'field'}. Press Enter or Space to grab, then arrow keys; or drag.`"
                                @pointerdown="onFieldPointerDown($event, field.uid)"
                                @keydown="onFieldKeydown($event, field.uid)"
                            >
                                <MdsIcon name="grip" size="md" />
                            </button>
                            <MdsCheckbox
                                class="canvas__tick"
                                data-field-tick
                                hide-label
                                :label="`Select ${field.label || 'this question'}`"
                                :model-value="checked.has(field.uid)"
                                @pointerdown="shiftHeld = $event.shiftKey"
                                @keydown="shiftHeld = $event.shiftKey"
                                @update:model-value="onTick(field.uid, $event)"
                            />
                            <!-- No type caption while editing, so the input has the whole row: at 375px the old 84px floor
                                 left it about 50px wide, and the caption's column is wider now (M257). -->
                            <div v-if="editingUid === field.uid" class="canvas__field-editing">
                                <InlineLabelEdit
                                    :ref="setEditor"
                                    :value="field.label"
                                    label="Question label"
                                    @commit="(value, via) => commitLabel(field.uid, value, via)"
                                    @cancel="endEdit(field.uid, true)"
                                />
                            </div>
                            <button
                                v-else
                                type="button"
                                class="canvas__field-main"
                                :aria-pressed="isSelectedField(field.uid)"
                                @click="pick({ kind: 'field', uid: field.uid })"
                                @dblclick="startEdit(field.uid)"
                            >
                                <span class="canvas__field-type" :title="typeLabel(field)">{{ typeLabel(field) }}</span>
                                <span class="canvas__field-label" :title="field.label || '(untitled)'">{{ field.label || '(untitled)' }}</span>
                                <MdsBadge
                                    v-if="requiredBadge(field)"
                                    v-bind="statusVariant('published')"
                                    :label="requiredBadge(field) ?? ''"
                                />
                            </button>
                            <div class="canvas__field-actions">
                                <MdsIconButton
                                    v-if="editingUid !== field.uid"
                                    icon="edit"
                                    :label="`Edit label of ${field.label || 'this question'}`"
                                    size="sm"
                                    :disabled="isReordering"
                                    @click="startEdit(field.uid)"
                                />
                                <MdsIconButton icon="copy" label="Duplicate field" size="sm" @click="store.duplicateField(field.uid)" />
                                <MdsIconButton
                                    icon="trash"
                                    label="Delete field"
                                    variant="danger"
                                    size="sm"
                                    @click="requestDelete(field)"
                                />
                            </div>
                        </div>
                    </li>
                    <!-- M139 (R-598b9100): the drag into an empty section always worked; the words never said so. -->
                    <li v-if="group.section && group.fields.length === 0" class="canvas__section-empty" data-section-empty>
                        <span>No questions in this section yet. Drag one in by its handle, or add one.</span>
                        <AddQuestionHere
                            :palette="store.palette"
                            label="Add a question here"
                            @add="(type) => void store.addField(type, group.section!.id, 0)"
                        />
                    </li>
                </ul>
            </div>

            <div class="canvas__foot">
                <MdsButton variant="tertiary" icon-left="layout" @click="store.addSection()">Add section</MdsButton>
            </div>
        </template>
        <DeleteFieldDialog
            :open="pendingDelete !== null"
            :label="pendingDelete?.label ?? ''"
            :count="pendingDelete?.count ?? null"
            @confirm="deletion.confirm"
            @cancel="deletion.cancel"
        />
    </div>
</template>

<style scoped>
.canvas {
    /* M177: the containing block for `.canvas__sr`, its one absolutely positioned node — so the 1px announcement region
       resolves inside this scroller rather than adding scroll to the page (clipped-node-containment.test.ts). No
       z-index, so no stacking context; the sticky bulk bar is its only other positioned child. */
    position: relative;
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-4);
    padding: var(--mds-space-6);
    height: 100%;
    overflow-y: auto;
}

/* M177: the bar stays in view at the top of this scrolling pane while ticked rows scroll beneath it. */
.canvas__bulk {
    position: sticky;
    top: calc(-1 * var(--mds-space-6));
    z-index: 2;
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: var(--mds-space-2) var(--mds-space-3);
    padding: var(--mds-space-3);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-surface);
}

.canvas__bulk-count {
    align-self: center;
    font-weight: var(--mds-font-weight-semibold);
    color: var(--mds-color-text-body);
}

.canvas__tick {
    flex-shrink: 0;
}

.canvas__sr {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0 0 0 0);
    white-space: nowrap;
    border: 0;
}

.canvas__empty {
    margin: auto;
    max-width: 420px;
}

.canvas__group {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
}

.canvas__section {
    display: flex;
    align-items: center;
    gap: var(--mds-space-2);
    padding: var(--mds-space-1) var(--mds-space-2);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-surface);
}

.canvas__section.is-selected,
.canvas__field.is-selected {
    border-color: var(--mds-color-action-primary-bg);
    box-shadow: 0 0 0 1px var(--mds-color-action-primary-bg);
}

.canvas__section.is-active,
.canvas__field.is-active {
    border-color: var(--mds-color-action-primary-bg);
    box-shadow: 0 0 0 2px var(--mds-color-action-primary-bg);
}

/* Drag grip — the reorder affordance for both pointer and keyboard. touch-action:none keeps a
   touch-drag from scrolling the canvas. */
/* M150 (`R-91c1792e`, "the icon for the draggable … is not noticeable"): the colour was never the problem
   (text-secondary is about 6:1 on the surface) — the design system's grip is six zero-length strokes at 1.5,
   dots about a pixel across. The builder draws it at md with its own stroke of 3, about 2.5px dots. The glyph
   itself is shared (ScopeTree, the scopes page) and is filed against the design system rather than changed here. */
.canvas__grip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    padding: 0;
    border: 0;
    border-radius: var(--mds-radius-sm);
    background: transparent;
    color: var(--mds-color-text-secondary);
    cursor: grab;
    touch-action: none;
}
.canvas__grip :deep(svg) {
    stroke-width: 3;
}
.canvas__grip:hover {
    background-color: var(--mds-color-bg-sunken);
    color: var(--mds-color-text-body);
}
.canvas--dragging,
.canvas--dragging .canvas__grip {
    cursor: grabbing;
}
.canvas__grip:focus-visible {
    outline: 2px solid var(--mds-color-focus-ring);
    outline-offset: 1px;
}

.canvas__section-head {
    display: inline-flex;
    align-items: center;
    gap: var(--mds-space-2);
    flex: 1;
    min-width: 0;
    padding: var(--mds-space-1) 0;
    border: 0;
    background: transparent;
    color: var(--mds-color-text-heading);
    font-family: var(--mds-font-family-body);
    font-size: var(--mds-type-body-lg-font-size);
    font-weight: var(--mds-font-weight-semibold);
    text-align: left;
    cursor: pointer;
}

.canvas__section-label {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.canvas__section-head:focus-visible,
.canvas__field-main:focus-visible {
    outline: 2px solid var(--mds-color-focus-ring);
    outline-offset: 2px;
    border-radius: var(--mds-radius-sm);
}

.canvas__section-actions,
.canvas__field-actions {
    display: inline-flex;
    gap: var(--mds-space-0-5);
    flex-shrink: 0;
}

.canvas__fields {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    min-height: var(--mds-space-6);
    margin: 0;
    padding: 0 0 0 var(--mds-space-4);
    list-style: none;
    /* M257 (`R-c1eaa8b5`): the container `.canvas__field-type` asks whether a question label still has room beside the
       type column. On the list rather than on `.canvas`, which deliberately opens no stacking context (its comment
       above), and containment opens one. Every group's list has this same padding and is stretched by its column-flex
       group, so every row on the canvas gets the same answer, and the list's width never comes from its content. */
    container: canvas-fields / inline-size;
}

/* While a pointer drag is active, outline every drop zone so empty groups are visibly droppable. */
.canvas--dragging .canvas__fields {
    outline: 1px dashed var(--mds-color-border-default);
    outline-offset: 2px;
    border-radius: var(--mds-radius-sm);
}

.canvas__field {
    display: flex;
    align-items: center;
    gap: var(--mds-space-2);
    padding: var(--mds-space-2) var(--mds-space-3);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    background-color: var(--mds-color-bg-surface);
}

/* The row being pointer-dragged: dimmed + click-through so elementFromPoint sees the drop zone. */
li[data-dragging='true'] {
    pointer-events: none;
}
li[data-dragging='true'] .canvas__field {
    opacity: 0.5;
}

.canvas__field-main {
    display: flex;
    align-items: center;
    gap: var(--mds-space-3);
    flex: 1;
    min-width: 0;
    padding: var(--mds-space-1) 0;
    border: 0;
    background: transparent;
    color: var(--mds-color-text-body);
    font-family: var(--mds-font-family-body);
    text-align: left;
    cursor: pointer;
}

/* The row while its label is edited: the main button's footprint, all of it given to the input. M221: a section's head
   while its title is edited takes the same footprint. */
.canvas__field-editing,
.canvas__section-editing {
    display: flex;
    align-items: center;
    flex: 1;
    min-width: 0;
}

/* M257 (`R-c1eaa8b5`): one width for every type, so every question label starts at the same edge. The old
   `min-width: 84px` fitted "SHORT TEXT" and let "SINGLE CHOICE" or "CASCADING SELECT" push their labels up to 50px
   right. 12em of the caption is the longest name in the catalogue ("CASCADING SELECT", measured at 11.07em in
   Chromium) plus room for a wider font, and `em` follows the user's text size. `builder-canvas-type-column.spec.ts`
   draws every catalogue name in it, in both body fonts; the ellipsis (and the element's `title`) is only a backstop
   for a font wider than that. */
.canvas__field-type {
    flex: none;
    inline-size: 12em;
    overflow: hidden;
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-caption-font-size);
    text-overflow: ellipsis;
    text-transform: uppercase;
    white-space: nowrap;
    letter-spacing: var(--mds-tracking-wide);
}

/* The dyslexia-friendly body font (`theme-overrides.css`'s `:root[data-dyslexia-font='true']`) is far wider: the same
   name measured 17.21em in OpenDyslexic. `html[…]` as `ThemeQuickToggle.vue` keys on `html[data-font-size]`. */
html[data-dyslexia-font='true'] .canvas__field-type {
    inline-size: 18.5em;
}

/* A canvas too narrow to give a label room beside the column puts the type on its own line above the label, so the
   label has the whole row. Each row's grip, tick and three actions take 184px (measured), so at 30em a label beside
   the column keeps about 140px, and at 35em beside the dyslexia font's column the same; at 375px, before M257, a
   label kept 31px. On its own line the type may wrap rather than be cut short: at 375px the button is 127px and
   "CASCADING SELECT" 133px, so it reads as two lines there. A container query cannot read the root's attribute, so
   the wider font's threshold is its own block. */
@container canvas-fields (max-width: 30em) {
    .canvas__field-main {
        flex-wrap: wrap;
        row-gap: var(--mds-space-1);
    }

    .canvas__field-type {
        flex-basis: 100%;
        inline-size: auto;
        white-space: normal;
    }
}

@container canvas-fields (max-width: 35em) {
    html[data-dyslexia-font='true'] .canvas__field-main {
        flex-wrap: wrap;
        row-gap: var(--mds-space-1);
    }

    html[data-dyslexia-font='true'] .canvas__field-type {
        flex-basis: 100%;
        inline-size: auto;
        white-space: normal;
    }
}

.canvas__field-label {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: var(--mds-type-body-lg-font-size);
}

.canvas__section-empty {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--mds-space-2);
    padding: var(--mds-space-2) var(--mds-space-3);
    color: var(--mds-color-text-secondary);
    font-size: var(--mds-type-body-sm-font-size);
    font-style: italic;
}

.canvas__foot {
    padding-top: var(--mds-space-2);
}
</style>
