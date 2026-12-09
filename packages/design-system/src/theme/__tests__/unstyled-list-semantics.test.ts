import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * The tree-wide list-semantics guard (M267, `R-545c27b5`).
 *
 * ── THE DEFECT ──────────────────────────────────────────────────────────────────────────────────────────
 * Safari drops a `<ul>`/`<ol>`'s list role when its markers are removed with `list-style: none`, so
 * VoiceOver stops saying "list, 5 items" and stops letting a reader jump from list to list. `role="list"`
 * written on the element keeps the role. `MdsBreadcrumb`, `MdsChecklist`, the sidebar and nine others
 * already carried it; `MdsPasswordStrength`, the row's first instance, did not, and neither did 45 more.
 *
 * ⚠️ NOTHING ELSE HERE CAN SEE IT. happy-dom gives a `<ul>` its implicit role whatever its CSS says, axe
 * has no rule for a browser's heuristic, and this host's Playwright runs Chromium only, which keeps the
 * role. Source text is the only place it can be held.
 *
 * ── WHY A WHOLE-TREE SCAN ───────────────────────────────────────────────────────────────────────────────
 * The row's sweep found 22 files; the per-element count made while taking it found 46 lists in 38.
 * The shape spread because nothing failed when someone wrote it. A judgement made once per element is
 * undone by the next unstyled list anyone writes, so this fails at the moment that list is written.
 *
 * ── WHAT THIS CHECKS, AND WHAT IT HONESTLY DOES NOT ─────────────────────────────────────────────────────
 * A list is "unstyled" when a rule in the SAME file's `<style>` sets `list-style: none` (or
 * `list-style-type: none`) on one of the list's static classes, or on a bare `ul`/`ol` selector. The bare
 * form is over-wide in the safe direction: `.wrap ul` flags every list in the file, not only those under
 * `.wrap`. Not seen: a list unstyled from another file (a global sheet, a parent component's `:deep()`),
 * or through a `:class` binding alone. Every real instance found so far was the same-file shape.
 *
 * A list passes if its opening tag carries any `role`. A list used only for layout may sit in
 * `LAYOUT_ONLY` with its reason written down, which is a decision, not an escape. Every list that M267
 * judged was a real list of items, so that map starts empty.
 */

const REPO_ROOT = process.cwd();
const SCAN_ROOTS = ['packages/design-system/src', 'resources/js', 'resources/public-runtime'];

/** A CSS rule: a selector run, then a brace-delimited declaration block with no nesting. */
const RULE = /([^{}]+)\{([^{}]*)\}/g;
const UNSTYLED = /list-style(?:-type)?\s*:\s*none/;
const STYLE_BLOCK = /<style[^>]*>([\s\S]*?)<\/style>/g;
const NOT_TEMPLATE = [/<style[^>]*>[\s\S]*?<\/style>/g, /<script[^>]*>[\s\S]*?<\/script>/g, /<!--[\s\S]*?-->/g];
/** An opening list tag. Quoted values are consumed whole, so `v-if="items.length > 0"` does not end it. */
const LIST_TAG = /<(ul|ol)\b((?:"[^"]*"|'[^']*'|[^'">])*)>/g;
const STATIC_CLASS = /(?<![:\w-])class="([^"]*)"/;
const HAS_ROLE = /(?:^|\s)(?::|v-bind:)?role=/;

/**
 * Lists in held files that M267 could not edit (a file another open pull request changes is not touched
 * twice), as `path tag.first-class`, one entry per element. Filed as `R-e2b101c2`, which is where each
 * gets its judgement.
 *
 * ⚠️ THIS LIST MAY ONLY EVER SHRINK. It is asserted exactly, so a list given its role without its entry
 * removed fails as loudly as a new unstyled list does.
 */
const UNDECIDED = [
    'packages/design-system/src/components/DonutChart/DonutChart.vue ul.mds-donut__legend',
    'resources/js/Layouts/AuthLayout.vue ul.auth__pitch-list',
    'resources/js/Pages/admin/Feedback.vue ol.admin-fb__comments',
    'resources/js/components/builder/BuilderCanvas.vue ul.canvas__fields',
    'resources/js/components/builder/ContentBlocksEditor.vue ol.cbe__list',
    'resources/js/components/builder/FieldHistory.vue ol.history__list',
    'resources/js/components/builder/FieldHistory.vue ul.history__changes',
    'resources/js/components/builder/LibraryPicker.vue ul.library__list',
    'resources/js/components/builder/LogicRail.vue ol.rail__nodes',
    'resources/js/components/builder/LogicRail.vue ul.rail__fields',
    'resources/js/components/builder/LogicRail.vue ul.rail__form-notices',
    'resources/js/components/builder/LogicRail.vue ul.rail__notices',
    'resources/js/components/builder/LogicRail.vue ul.rail__notices',
    'resources/js/components/builder/PreviewRuntime.vue ul.preview__silent-list',
    'resources/js/components/builder/PreviewStepStrip.vue ul.preview__strip-drop-list',
    'resources/js/components/forms/ManageFoldersModal.vue ul.folders__list',
    'resources/public-runtime/components/ProgressIndicator.vue ol.progress__steps',
];

/**
 * Lists judged to carry no list meaning, as `path tag.first-class` → why. A reason is the point of an
 * entry: "it is a grid" is not one, because a grid of cards is still a list of cards.
 */
const LAYOUT_ONLY: Record<string, string> = {};

/** Three whole-tree walks beside the other theme guards; the same allowance and reason as theirs. */
const WALK_TIMEOUT_MS = 30_000;

interface UnstyledList {
    id: string;
    roled: boolean;
}

/** Every list in one SFC that its own styles strip of markers, with whether its tag carries a role. */
function unstyledLists(source: string): UnstyledList[] {
    const css = [...source.matchAll(STYLE_BLOCK)].map((match) => match[1]).join('\n');
    const selectors = [...css.matchAll(RULE)]
        .filter(([, , body]) => UNSTYLED.test(body))
        .flatMap(([, selector]) => selector.split(',').map((one) => one.trim()));

    if (selectors.length === 0) {
        return [];
    }

    const template = NOT_TEMPLATE.reduce((text, pattern) => text.replace(pattern, ''), source);
    const found: UnstyledList[] = [];

    for (const [, tag, attrs] of template.matchAll(LIST_TAG)) {
        const classes = (STATIC_CLASS.exec(attrs)?.[1] ?? '').split(/\s+/).filter(Boolean);
        const unstyled = selectors.some((selector) => {
            const classTokens = selector.match(/\.[\w-]+/g) ?? [];
            const bareTag = selector.split(/[\s>+~]+/).some((part) => part.match(/^(ul|ol)(?![\w-])/)?.[1] === tag);

            return bareTag || classes.some((name) => classTokens.includes(`.${name}`));
        });

        if (unstyled) {
            found.push({ id: classes.length > 0 ? `${tag}.${classes[0]}` : tag, roled: HAS_ROLE.test(attrs) });
        }
    }

    return found;
}

function walk(dir: string): string[] {
    const out: string[] = [];

    for (const entry of readdirSync(dir)) {
        if (entry === 'node_modules' || entry === 'dist') {
            continue;
        }

        const full = join(dir, entry);

        if (statSync(full).isDirectory()) {
            out.push(...walk(full));
        } else if (entry.endsWith('.vue')) {
            out.push(full);
        }
    }

    return out;
}

/** Every unstyled list in the scanned trees, as `path tag.first-class` with its role flag. */
function treeLists(): UnstyledList[] {
    return SCAN_ROOTS.flatMap((root) => walk(join(REPO_ROOT, root))).flatMap((file) => {
        const path = file.slice(REPO_ROOT.length + 1).replace(/\\/g, '/');

        return unstyledLists(readFileSync(file, 'utf8')).map((list) => ({ ...list, id: `${path} ${list.id}` }));
    });
}

describe('an unstyled list keeps its list role in Safari', () => {
    it('reads the shapes it claims to, and only those', () => {
        const sfc = (template: string, style: string) => `<template>${template}</template>\n<style scoped>${style}</style>`;

        expect(unstyledLists(sfc('<ul class="a"><li>x</li></ul>', '.a { list-style: none; }'))).toEqual([{ id: 'ul.a', roled: false }]);
        expect(unstyledLists(sfc('<ol class="a b"><li>x</li></ol>', '.b{list-style-type:none}'))).toEqual([{ id: 'ol.a', roled: false }]);
        expect(unstyledLists(sfc('<ul class="a" role="list"></ul>', '.a { list-style: none; }'))).toEqual([{ id: 'ul.a', roled: true }]);
        expect(unstyledLists(sfc('<ul v-if="n > 0"\n    class="a"></ul>', '.a { list-style: none; }'))).toEqual([{ id: 'ul.a', roled: false }]);
        expect(unstyledLists(sfc('<ul></ul>', '.wrap > ul { list-style: none; }'))).toEqual([{ id: 'ul', roled: false }]);
        expect(unstyledLists(sfc('<ul class="a"></ul>', '@media (min-width: 40rem) { .a { list-style: none; } }'))).toEqual([
            { id: 'ul.a', roled: false },
        ]);

        // Markers kept, a class that merely starts the same, a list only mentioned in a comment, and a
        // role-like attribute that is not a role: none of these is the defect.
        expect(unstyledLists(sfc('<ul class="a"></ul>', '.a { margin: 0; }'))).toEqual([]);
        expect(unstyledLists(sfc('<ul class="a"></ul>', '.ab, .a__item { list-style: none; }'))).toEqual([]);
        expect(unstyledLists(sfc('<!-- <ul class="a"></ul> --><p></p>', '.a { list-style: none; }'))).toEqual([]);
        expect(unstyledLists(sfc('<ul class="a" aria-roledescription="x"></ul>', '.a { list-style: none; }'))).toEqual([
            { id: 'ul.a', roled: false },
        ]);
    });

    it('finds a non-trivial number of unstyled lists at all (the scan is actually working)', () => {
        // Without this, a path change makes the cases below iterate an empty list and pass.
        expect(treeLists().length).toBeGreaterThan(40);
    }, WALK_TIMEOUT_MS);

    it('gives every unstyled list a role, a written layout reason, or an undecided entry, and no more', () => {
        // ⚠️ IF THIS FAILS WITH AN EXTRA ENTRY, DO NOT ADD IT TO `UNDECIDED`. A new unstyled list is the bug
        // this file exists to stop: give it `role="list"`, or a reason in `LAYOUT_ONLY` if it is no list at all.
        const unroled = treeLists()
            .filter((list) => !list.roled && !(list.id in LAYOUT_ONLY))
            .map((list) => list.id)
            .sort();

        expect(unroled).toEqual([...UNDECIDED].sort());
    }, WALK_TIMEOUT_MS);

    it('keeps each layout-only entry true: the list is still there, still without a role, with a reason', () => {
        const unroled = new Set(treeLists().filter((list) => !list.roled).map((list) => list.id));

        for (const [id, reason] of Object.entries(LAYOUT_ONLY)) {
            expect(unroled.has(id), id).toBe(true);
            expect(reason.trim().length, id).toBeGreaterThan(20);
        }
    }, WALK_TIMEOUT_MS);
});
