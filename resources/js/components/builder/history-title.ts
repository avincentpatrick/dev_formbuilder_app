/**
 * M271 (`R-7b52d58b`, `D241` A) — the hover title of the builder toolbar's Undo and Redo: what a press would reverse,
 * "Undo: Edit Age", and the bare action when there is nothing to reverse.
 *
 * ── WHY IT STARTS WITH THE VISIBLE TEXT ─────────────────────────────────────────────────────────────────────────────
 * `builder-layout.test.ts` pins every compacted toolbar button's title to its visible text: below the compact threshold
 * the button is a bare glyph, and the title is a mouse user's only word for it. These two keep that word FIRST, so the
 * reason for the pin still holds; the user asked for the label on hover too (`D241`, 2026-12-10). The button's NAME stays
 * "Undo" (its `aria-label`, Label-in-Name), and its description is the label alone — given by `aria-describedby`, without
 * which the browser would make this title the description and a screen reader would say "Undo" twice (measured, M271).
 *
 * A module for one function, as `save-label.ts` is: `Builder.vue` cannot be mounted in Vitest.
 */
export function historyTitle(action: 'Undo' | 'Redo', label: string | null): string {
    return label === null || label.trim() === '' ? action : `${action}: ${label}`;
}
