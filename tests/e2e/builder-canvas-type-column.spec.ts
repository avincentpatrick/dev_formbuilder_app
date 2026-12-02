import { test, expect, type Page } from '@playwright/test';
import { openBuilder, showBuilderPane } from './support/navigate';

/*
 * M257 (`R-c1eaa8b5`) — the builder canvas's question labels start at one edge, whatever the question type.
 *
 * Before it, `.canvas__field-type` was `min-width: 84px` and `flex-shrink: 0`: "SHORT TEXT" fitted the column and
 * "SINGLE CHOICE", "WHOLE NUMBER" or "CASCADING SELECT" pushed their labels 20–50px further right, so the column of
 * labels read ragged. And at 375px the row's own chrome (grip, tick, three action buttons: 184px measured) left the
 * type and the label about 127px together, so the label got 31px — 7px beside "WHOLE NUMBER".
 *
 * Now the column is as wide as the longest type name in the catalogue, in `em` of the caption so it follows the
 * type scale, and a canvas too narrow to give a label room beside it puts the type on its own line above the label.
 * Only a real browser lays text out, so this is an e2e spec; it runs at every project, because which of the two
 * layouts applies is a width question.
 *
 * ── STATE: READ ONLY ──────────────────────────────────────────────────────────────────────────────────────────
 * It opens the seeded `Community Health Survey` (Short text and Single choice in a section, Whole number outside
 * it) and changes nothing, so it needs no form of its own. Other specs add questions to that form; every case
 * below holds for any number of rows, and the anti-vacuity checks need only two different types.
 */

/** The canvas of the seeded survey, with the builder's own props on the page (`script[data-page]` holds the FIRST
 *  page a visit loaded, so the builder is reloaded once it is reached through the forms list). */
async function openCanvas(page: Page): Promise<void> {
    await openBuilder(page, 'Community Health Survey');
    await page.reload({ waitUntil: 'load' });
    await showBuilderPane(page, 'canvas');
    await expect(page.locator('.canvas__field-type').first()).toBeVisible({ timeout: 10_000 });
}

/** Every type name the builder can show, retired ones included: an old form may still carry one. */
async function catalogue(page: Page): Promise<string[]> {
    const json = await page.locator('script[data-page]').first().textContent();
    const palette =
        (JSON.parse(json ?? '{}') as { props?: { palette?: Array<{ types: Array<{ label: string }> }> } }).props?.palette ?? [];

    return palette.flatMap((group) => group.types.map((type) => type.label));
}

test('every question label on the canvas starts at one left edge, whatever its type', async ({ page }) => {
    await openCanvas(page);

    const types = await page.locator('.canvas__field-type').allTextContents();
    expect(new Set(types).size, `the survey should show at least two question types; it shows ${types.join(', ')}`).toBeGreaterThan(1);

    const lefts = await page.locator('.canvas__field-label').evaluateAll((labels) => labels.map((label) => label.getBoundingClientRect().left));
    expect(lefts.length).toBe(types.length);
    expect(
        Math.max(...lefts) - Math.min(...lefts),
        `labels start at ${[...new Set(lefts.map((left) => left.toFixed(1)))].join(', ')}px for types ${types.join(', ')}`,
    ).toBeLessThanOrEqual(0.5);
});

test('every type name in the catalogue is shown whole, and the type column keeps one width', async ({ page }, testInfo) => {
    await openCanvas(page);
    const labels = await catalogue(page);
    // 31 types when this was written; a catalogue read as empty would pass the loop below vacuously.
    expect(labels.length, 'the builder page should carry its palette').toBeGreaterThan(20);

    // Each name is drawn in a clone of a real row's type caption, in that row, so it takes the row's own width,
    // font and layout. The clone is removed before the next name.
    const drawn = await page.locator('.canvas__field-type').first().evaluate((type, names) => {
        return names.map((name) => {
            const clone = type.cloneNode(false) as HTMLElement;
            clone.textContent = name;
            type.after(clone);
            const result = { name, width: clone.getBoundingClientRect().width, scroll: clone.scrollWidth, client: clone.clientWidth, height: clone.getBoundingClientRect().height };
            clone.remove();

            return result;
        });
    }, labels);

    const truncated = drawn.filter((d) => d.scroll > d.client);
    expect(truncated.map((d) => `${d.name} (${d.scroll}px in ${d.client}px)`), 'a type name wider than its column').toEqual([]);

    const widths = drawn.map((d) => d.width);
    const narrow = drawn.find((d) => d.width === Math.min(...widths));
    const wide = drawn.find((d) => d.width === Math.max(...widths));
    expect(
        Math.max(...widths) - Math.min(...widths),
        `the column should keep one width; "${narrow?.name}" draws it ${narrow?.width.toFixed(1)}px and "${wide?.name}" ${wide?.width.toFixed(1)}px`,
    ).toBeLessThanOrEqual(0.5);

    // Beside the label a name must stay on one line, or its row grows and a second line could hide behind the
    // label. On its own line, at 375px, it may wrap instead of being cut short: the button is 127px there and
    // "CASCADING SELECT" 133px, measured.
    if (testInfo.project.name !== 'mobile') {
        const heights = drawn.map((d) => d.height);
        expect(Math.max(...heights) - Math.min(...heights), 'a type name beside its label should never wrap onto a second line').toBeLessThanOrEqual(0.5);
    }
});

test('on a phone the type sits above the question; on a wider canvas, beside it', async ({ page }, testInfo) => {
    await openCanvas(page);

    const rows = await page.locator('.canvas__field-main').evaluateAll((mains) =>
        mains.map((main) => {
            const type = main.querySelector('.canvas__field-type')!.getBoundingClientRect();
            const label = main.querySelector('.canvas__field-label')!.getBoundingClientRect();

            return { type: { left: type.left, right: type.right, top: type.top, bottom: type.bottom }, label: { left: label.left, top: label.top, bottom: label.bottom } };
        }),
    );
    expect(rows.length).toBeGreaterThan(1);

    for (const { type, label } of rows) {
        if (testInfo.project.name === 'mobile') {
            // 375px: the row is 311px and its chrome 184px, too narrow for a column and a readable label side by side.
            expect(type.bottom, 'at 375px the type should sit on its own line above the question').toBeLessThanOrEqual(label.top + 0.5);
            expect(Math.abs(type.left - label.left), 'and the question should start where the type does, with the whole row').toBeLessThanOrEqual(0.5);
        } else {
            expect(type.right, `at ${testInfo.project.name} the type should sit beside the question`).toBeLessThanOrEqual(label.left);
            expect(type.top, 'on the same line').toBeLessThan(label.bottom);
        }
    }
});
