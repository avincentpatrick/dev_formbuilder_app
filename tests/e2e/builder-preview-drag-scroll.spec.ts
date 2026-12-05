import { test, expect, type Page } from '@playwright/test';
import { archive, createForm, reorderSent, saved } from './support/builder';
import { showBuilderPane } from './support/navigate';

/*
 * M263 (`R-480b2be5`) — "A question dragged in the Preview does not scroll the pane when the pointer nears its edge." On a
 * page taller than the pane, a question could reach a place below the fold only by scrolling with the wheel mid-drag, or by
 * keyboard. Now a question held at the pane's bottom edge scrolls it, and is dropped at the end of the page — a place that
 * was off screen when the drag began — with a real mouse, at each width, and after a reload.
 *
 * ⚠️ THE PLACE IS THE PAGE'S OWN "Add a question here" ZONE, NOT THE LAST QUESTION, AND THAT WAS MEASURED: held until the
 * pane can scroll no further, the last question had gone up past the pane's top (at 1440 × 560 its top was at 152 and the
 * pane's at 244), because the zone and the "What this preview does not do" footer below it are taller than the pane. The
 * zone is a drop target ("at the end of …"), it is on screen at the end, and nothing moves while the pointer goes to it.
 *
 * The window is made short so that six questions overflow the pane at every width; the form makes no sections, so all six
 * are one page of the (stepped) preview.
 *
 * ── STATE: IT MAKES ITS OWN FORM, AND ARCHIVES IT ─────────────────────────────────────────────────────
 * Every spec shares one seeded database across three viewport projects (`builder-preview-authoring.spec.ts`'s reason).
 */

const QUESTIONS = 6;

async function settled(page: Page): Promise<void> {
    await page.waitForTimeout(800);
    await saved(page);
}

async function openPreview(page: Page): Promise<void> {
    await showBuilderPane(page, 'canvas');
    await page.locator('.builder__centre-tabs').getByText('Preview').click();
    await expect(page.locator('[data-builder-preview]')).toBeVisible({ timeout: 15_000 });
}

test('Builder — a question held at the preview’s bottom edge scrolls the pane, and drops at the end of the page, off screen when it began', async ({ page }, info) => {
    test.setTimeout(300_000);
    const width = page.viewportSize()?.width ?? 1440;
    await page.setViewportSize({ width, height: 560 });
    const formId = await createForm(page, `Preview drag scroll ${info.project.name} ${Date.now()}`);

    try {
        for (let i = 0; i < QUESTIONS; i++) {
            await showBuilderPane(page, 'fields');
            await page.locator('.palette').getByRole('button', { name: 'Text', exact: true }).click();
            await settled(page);
        }
        await openPreview(page);

        const pane = page.locator('.builder-preview');
        const rows = page.locator('[data-builder-preview] [data-preview-field]');
        await expect(rows).toHaveCount(QUESTIONS, { timeout: 15_000 });
        const moving = await rows.first().getAttribute('data-preview-field');
        const pageEnd = page.locator('[data-builder-preview] [data-preview-author]').first();
        const box = await pane.boundingBox();
        const endBefore = await pageEnd.boundingBox();
        if (box === null || endBefore === null || moving === null) throw new Error('the preview is not on screen');
        expect(await pane.evaluate((el) => el.scrollTop)).toBe(0);
        expect(endBefore.y, 'the end of the page must start below the pane for this case to mean anything').toBeGreaterThan(box.y + box.height);

        // Press the first question's grip and carry it to the pane's bottom edge, then hold still.
        const grip = await rows.first().locator('[data-preview-grip]').boundingBox();
        if (grip === null) throw new Error('the grip is not on screen');
        const x = grip.x + grip.width / 2;
        await page.mouse.move(x, grip.y + grip.height / 2);
        await page.mouse.down();
        await page.mouse.move(x, grip.y + grip.height / 2 + 12, { steps: 3 });
        await expect(page.locator('.builder-preview__sr')).toContainText('Dragging');
        await page.mouse.move(x, box.y + box.height - 6, { steps: 8 });

        // Held there, the pane scrolls on its own until the end of the page is on screen.
        await expect
            .poll(() => pane.evaluate((el) => el.scrollTop + el.clientHeight >= el.scrollHeight - 1), { timeout: 10_000 })
            .toBe(true);
        const end = await pageEnd.boundingBox();
        if (end === null) throw new Error('the end of the page is not on screen');
        expect(end.y).toBeGreaterThanOrEqual(box.y);
        expect(end.y + end.height / 2).toBeLessThanOrEqual(box.y + box.height);

        // Dropped there: written once, and shown last at once.
        const sent = reorderSent(page, formId);
        await page.mouse.move(x, end.y + end.height / 2, { steps: 4 });
        await expect(pageEnd).toHaveClass(/preview__drop--active/);
        await page.mouse.up();
        await sent;
        await expect(page.locator('.builder-preview__sr')).toContainText(`Dropped`);
        await expect(rows.last()).toHaveAttribute('data-preview-field', moving);
        await saved(page);

        await page.reload({ waitUntil: 'networkidle' });
        await openPreview(page);
        await expect(rows).toHaveCount(QUESTIONS, { timeout: 15_000 });
        await expect(rows.last()).toHaveAttribute('data-preview-field', moving);
    } finally {
        await archive(page, formId);
    }
});
