import { test, expect, type Page } from '@playwright/test';
import { archive, createForm, saved } from './support/builder';
import { showBuilderPane } from './support/navigate';

/*
 * M263 (`R-9121ee82`) — "The page shifts about 24px when a drag begins in a stepped Preview." While a question moves, the
 * strip of pages above the preview becomes a list of places to drop it (M151, `D105`), and its "Move to the end of:" hint
 * sat on a line of its own, so the strip grew and every question below it moved down under the pointer at the moment the
 * drag began. The hint now sits beside the pages, and the strip keeps its height.
 *
 * Measured in a real browser at each width, because the shift is layout: the strip's height and the top of the first
 * question, before the press and once the drag has begun.
 *
 * ⚠️ AT THE PHONE'S WIDTH THE HINT STILL WRAPS, AND THAT IS FILED (`R-1de9322a`), NOT HIDDEN. At 375 the strip is 335px
 * wide; the hint beside "1. First questions" and "2. New section" does not fit, so it takes a line of its own and the strip
 * grows 24px. So the height is held wherever the hint and the pages share one line — read off the page, not off the
 * project's name — and a wrap anywhere wider than the phone fails. The question under the pointer is held at every width:
 * at the phone because the pane is scrolled there and Chrome's scroll anchoring absorbs the growth (its `scrollTop` went
 * 108 → 132), which is what the author sees in this case and not a promise for an unscrolled pane — the row says so.
 *
 * ── STATE: IT MAKES ITS OWN FORM, AND ARCHIVES IT ─────────────────────────────────────────────────────
 * Every spec shares one seeded database across three viewport projects (`builder-preview-authoring.spec.ts`'s reason).
 */

async function settled(page: Page): Promise<void> {
    await page.waitForTimeout(800);
    await saved(page);
}

async function openPreview(page: Page): Promise<void> {
    await showBuilderPane(page, 'canvas');
    await page.locator('.builder__centre-tabs').getByText('Preview').click();
    await expect(page.locator('[data-builder-preview]')).toBeVisible({ timeout: 15_000 });
}

test('Builder — a drag begun in a stepped preview leaves the strip and the questions where they were', async ({ page }, info) => {
    test.setTimeout(180_000);
    const formId = await createForm(page, `Strip height ${info.project.name} ${Date.now()}`);

    try {
        // Page 1: a question in no section. Page 2: a section added from the preview, with a question of its own.
        await showBuilderPane(page, 'fields');
        await page.locator('.palette').getByRole('button', { name: 'Text', exact: true }).click();
        await settled(page);
        await openPreview(page);
        await page.locator('[data-preview-add-section]').click();
        const placeholder = page.locator('[data-preview-empty-section]');
        await expect(placeholder).toBeVisible({ timeout: 15_000 });
        await saved(page);
        const sectionTitle = (await placeholder.locator('h3').innerText()).trim();
        await placeholder.getByRole('button', { name: `Add a question to ${sectionTitle}` }).click();
        await placeholder.getByRole('group', { name: 'Choose a question type' }).getByRole('button', { name: 'Text', exact: true }).click();
        await settled(page);
        await openPreview(page);

        const strip = page.locator('[data-preview-strip]');
        await expect(strip.locator('label')).toHaveCount(2, { timeout: 15_000 });
        const row = page.locator('[data-builder-preview] [data-preview-field]').first();
        await row.scrollIntoViewIfNeeded();
        const pane = page.locator('.builder-preview');
        const scrollBefore = await pane.evaluate((el) => el.scrollTop);
        const stripBefore = await strip.boundingBox();
        const rowBefore = await row.boundingBox();
        const grip = await row.locator('[data-preview-grip]').boundingBox();
        if (stripBefore === null || rowBefore === null || grip === null) throw new Error('the strip or the question is not on screen');

        // Begin a drag — past the 4px threshold, and no further than a hand would in the first moment.
        await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2);
        await page.mouse.down();
        await page.mouse.move(grip.x + grip.width / 2, grip.y + grip.height / 2 + 12, { steps: 3 });
        await expect(page.locator('[data-preview-drop-strip]')).toBeVisible();
        await expect(page.locator('[data-preview-drop-strip]')).toContainText('Move to the end of:');

        const stripDuring = await strip.boundingBox();
        const rowDuring = await row.boundingBox();
        const scrollDuring = await pane.evaluate((el) => el.scrollTop);
        const lines = await page.locator('[data-preview-drop-strip]').evaluate((el) => {
            // Centres, not tops: the row centres its items, so the hint's top sits below the taller pages' on one line.
            const centres = Array.from(el.querySelectorAll('.preview__strip-drop-hint, [data-drop-zone]')).map((n) => {
                const r = n.getBoundingClientRect();

                return Math.round(r.top + r.height / 2);
            });

            return { centres, width: Math.round(el.getBoundingClientRect().width), labels: Array.from(el.querySelectorAll('[data-drop-zone]')).map((n) => n.textContent?.trim()) };
        });
        await page.keyboard.press('Escape');
        await page.mouse.up();
        if (stripDuring === null || rowDuring === null) throw new Error('the strip or the question left the screen');

        console.log(
            `M263 strip ${info.project.name}: height ${stripBefore.height} -> ${stripDuring.height}, first question top ${rowBefore.y} -> ${rowDuring.y}, pane scrollTop ${scrollBefore} -> ${scrollDuring}, drop strip ${JSON.stringify(lines)}`,
        );
        if (Math.max(...lines.centres) - Math.min(...lines.centres) <= 2) {
            expect(Math.abs(stripDuring.height - stripBefore.height), 'the strip changed height as the drag began').toBeLessThanOrEqual(1);
        } else {
            info.annotations.push({ type: 'R-1de9322a', description: `the hint wrapped at ${lines.width}px: strip ${stripBefore.height} -> ${stripDuring.height}` });
            expect(info.project.name, 'the hint and the pages wrapped wider than a phone').toBe('mobile');
        }
        expect(Math.abs(rowDuring.y - rowBefore.y), 'the question under the pointer moved as the drag began').toBeLessThanOrEqual(1);
        await expect(page.locator('[data-preview-drop-strip]')).toHaveCount(0);
    } finally {
        await archive(page, formId);
    }
});
