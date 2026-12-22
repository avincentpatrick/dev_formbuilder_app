import { test, expect, type Page } from '@playwright/test';
import { forcePersonalization } from './support/axe';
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
 * type scale — wider under the dyslexia-friendly font, whose names measured 17.21em against 11.07em — and a canvas
 * too narrow to give a label room beside it puts the type on its own line above the label. Only a real browser lays
 * text out, so this is an e2e spec; it runs at every project, in both body fonts, because which layout applies is a
 * question of width and of font.
 *
 * ── STATE: READ ONLY ──────────────────────────────────────────────────────────────────────────────────────────
 * It opens the seeded `Community Health Survey` (Short text and Single choice in a section, Whole number outside
 * it) and changes nothing, so it needs no form of its own. Other specs add questions to that form; every case
 * below holds for any number of rows, and the anti-vacuity checks need only two different types.
 */

const FONTS = [
    { name: 'the default font', dyslexia: false },
    { name: 'the dyslexia-friendly font', dyslexia: true },
] as const;

/** The room a label must keep beside the type column, or the type belongs on its own line: about 140px at each
 *  font's threshold, measured, less a little for rounding. */
const LABEL_ROOM_PX = 128;

/** The canvas of the seeded survey, in the given body font, with the builder's own props on the page
 *  (`script[data-page]` holds the FIRST page a visit loaded, so the builder is reloaded once it is reached through
 *  the forms list). */
async function openCanvas(page: Page, dyslexia: boolean): Promise<void> {
    await openBuilder(page, 'Community Health Survey');
    await page.reload({ waitUntil: 'load' });
    if (dyslexia) {
        await forcePersonalization(page, { dyslexia: true });
        // `forcePersonalization`'s `document.fonts.ready` resolves before the face is fetched (it is fetched only once
        // text needs it), and every width read here would then be the FALLBACK font's — measured: identical to the
        // default to the tenth of a pixel. So the face is loaded outright, and the check below proves it was.
        const loaded = await page.evaluate(async () => (await document.fonts.load('12px OpenDyslexic')).length > 0 && document.fonts.check('12px OpenDyslexic'));
        expect(loaded, 'the OpenDyslexic face should load, or this case measures the fallback font').toBe(true);
    }
    await showBuilderPane(page, 'canvas');
    await expect(page.locator('.canvas__field-type').first()).toBeVisible({ timeout: 10_000 });
    const family = await page.locator('.canvas__field-type').first().evaluate((el) => getComputedStyle(el).fontFamily);
    expect(family.startsWith('OpenDyslexic'), `the type caption's font is ${family}`).toBe(dyslexia);
}

/** Every type name the builder can show, retired ones included: an old form may still carry one. */
async function catalogue(page: Page): Promise<string[]> {
    const json = await page.locator('script[data-page]').first().textContent();
    const palette =
        (JSON.parse(json ?? '{}') as { props?: { palette?: Array<{ types: Array<{ label: string }> }> } }).props?.palette ?? [];

    return palette.flatMap((group) => group.types.map((type) => type.label));
}

for (const font of FONTS) {
    test(`every question label on the canvas starts at one left edge, whatever its type — ${font.name}`, async ({ page }) => {
        await openCanvas(page, font.dyslexia);

        const types = await page.locator('.canvas__field-type').allTextContents();
        expect(new Set(types).size, `the survey should show at least two question types; it shows ${types.join(', ')}`).toBeGreaterThan(1);

        const lefts = await page.locator('.canvas__field-label').evaluateAll((labels) => labels.map((label) => label.getBoundingClientRect().left));
        expect(lefts.length).toBe(types.length);
        expect(
            Math.max(...lefts) - Math.min(...lefts),
            `labels start at ${[...new Set(lefts.map((left) => left.toFixed(1)))].join(', ')}px for types ${types.join(', ')}`,
        ).toBeLessThanOrEqual(0.5);
    });

    test(`every type name in the catalogue is shown whole, and the type column keeps one width — ${font.name}`, async ({ page }) => {
        await openCanvas(page, font.dyslexia);
        const labels = await catalogue(page);
        // 31 types when this was written; a catalogue read as empty would pass the loop below vacuously.
        expect(labels.length, 'the builder page should carry its palette').toBeGreaterThan(20);

        // Each name is drawn in a clone of a real row's type caption, in that row, so it takes the row's own width,
        // font and layout. The clone is removed before the next name.
        const drawn = await page.locator('.canvas__field-type').first().evaluate((type, names) => {
            // Stacked when the type ends above the label; the two are centred on one line otherwise, so their tops differ.
            const beside = type.getBoundingClientRect().bottom > type.parentElement!.querySelector('.canvas__field-label')!.getBoundingClientRect().top + 0.5;

            return {
                beside,
                names: names.map((name) => {
                    const clone = type.cloneNode(false) as HTMLElement;
                    clone.textContent = name;
                    type.after(clone);
                    const box = clone.getBoundingClientRect();
                    const result = { name, width: box.width, height: box.height, scroll: clone.scrollWidth, client: clone.clientWidth };
                    clone.remove();

                    return result;
                }),
            };
        }, labels);

        const truncated = drawn.names.filter((d) => d.scroll > d.client);
        expect(truncated.map((d) => `${d.name} (${d.scroll}px in ${d.client}px)`), 'a type name wider than its column').toEqual([]);

        const widths = drawn.names.map((d) => d.width);
        const narrow = drawn.names.find((d) => d.width === Math.min(...widths));
        const wide = drawn.names.find((d) => d.width === Math.max(...widths));
        expect(
            Math.max(...widths) - Math.min(...widths),
            `the column should keep one width; "${narrow?.name}" draws it ${narrow?.width.toFixed(1)}px and "${wide?.name}" ${wide?.width.toFixed(1)}px`,
        ).toBeLessThanOrEqual(0.5);

        // Beside the label a name must stay on one line, or its row grows. On its own line it may wrap instead of
        // being cut short: at 375px the button is 127px and "CASCADING SELECT" 133px, measured.
        if (drawn.beside) {
            const heights = drawn.names.map((d) => d.height);
            expect(Math.max(...heights) - Math.min(...heights), 'a type name beside its label should never wrap onto a second line').toBeLessThanOrEqual(0.5);
        }
    });

    test(`the type sits beside the question only where the question keeps room, and always above it on a phone — ${font.name}`, async ({ page }, testInfo) => {
        await openCanvas(page, font.dyslexia);

        const rows = await page.locator('.canvas__field-main').evaluateAll((mains) =>
            mains.map((main) => {
                const box = (selector: string): DOMRect => main.querySelector(selector)!.getBoundingClientRect();
                const type = box('.canvas__field-type');
                const label = box('.canvas__field-label');

                return {
                    mainRight: main.getBoundingClientRect().right,
                    type: { left: type.left, right: type.right, bottom: type.bottom },
                    label: { left: label.left, top: label.top },
                };
            }),
        );
        expect(rows.length).toBeGreaterThan(1);

        for (const { mainRight, type, label } of rows) {
            const stacked = type.bottom <= label.top + 0.5;
            if (testInfo.project.name === 'mobile') {
                // 375px: the row is 311px and its chrome 184px — no column fits beside a readable label, in either font.
                expect(stacked, `at 375px the type should sit on its own line above the question (${font.name})`).toBe(true);
            }
            if (stacked) {
                expect(Math.abs(type.left - label.left), 'a stacked question should start where its type does, with the whole row').toBeLessThanOrEqual(0.5);
            } else {
                expect(type.right, 'beside, the type should end before the question starts').toBeLessThanOrEqual(label.left);
                expect(
                    mainRight - label.left,
                    `beside the type column the question should keep at least ${LABEL_ROOM_PX}px, or the type belongs above it (${testInfo.project.name}, ${font.name})`,
                ).toBeGreaterThanOrEqual(LABEL_ROOM_PX);
            }
        }
    });
}
