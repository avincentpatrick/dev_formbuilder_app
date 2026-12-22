import { test, expect, type Locator, type Page } from '@playwright/test';
import { archive, createForm, saved } from './support/builder';
import { showBuilderPane } from './support/navigate';

/*
 * M267 (`R-987239b6`) — a keyboard grab on the builder canvas belongs to the question that was grabbed.
 *
 * Before it, the arrow and drop keys acted on whichever grip received them: grab the first question, move focus to the
 * second's grip, press ArrowDown, and the SECOND question stepped into the section below, inside the first one's reorder
 * session (measured in Chromium on the unfixed bundle). Now a key on any other grip is ignored, and focus landing anywhere
 * but the grabbed question's grip cancels the grab.
 *
 * ⚠️ THE CANCEL IS ON `focusin` ELSEWHERE, NOT ON THE GRIP'S BLUR, and the first half of this test is why. A step can move
 * the grabbed row's node within its list or rebuild the row in another section; both take focus off the grip until
 * `refocusGrip()` (M150) puts it back. Both steps below must keep the grab — a blur rule would cancel the second one.
 *
 * ── STATE: IT MAKES ITS OWN FORM, AND ARCHIVES IT ─────────────────────────────────────────────────────
 * `builder-content-axe.spec.ts`'s reason: every spec shares one seeded database across three viewport projects.
 */

async function structure(page: Page): Promise<void> {
    await showBuilderPane(page, 'canvas');
    await page.locator('.builder__centre-tabs').getByText('Structure').click();
}

/** Each question's uid and whether it sits at the top level or in the section, in the canvas's order. */
async function rows(page: Page): Promise<string[]> {
    return page
        .locator('[data-field-uid]')
        .evaluateAll((els) =>
            els.map((el) => `${el.getAttribute('data-field-uid')}@${el.closest('[data-drop-group]')?.getAttribute('data-drop-group') === 'ungrouped' ? 'top' : 'section'}`),
        );
}

test('Builder — a keyboard grab stays with its question, and ends when focus leaves its grip', async ({ page }, info) => {
    test.setTimeout(150_000);
    const formId = await createForm(page, `Keyboard grab ${info.project.name} ${Date.now()}`);

    try {
        // Two questions at the top level, then an empty section below them.
        for (let i = 0; i < 2; i++) {
            await showBuilderPane(page, 'fields');
            await page.locator('.palette').getByRole('button', { name: 'Text', exact: true }).click();
            // The autosave debounces 600 ms, so "All changes saved" read earlier than that is the PREVIOUS save's.
            await page.waitForTimeout(800);
            await saved(page);
        }
        await showBuilderPane(page, 'canvas');
        await page.locator('.builder__centre-tabs').getByText('Preview').click();
        await page.locator('[data-preview-add-section]').click();
        await expect(page.locator('[data-preview-empty-section]')).toBeVisible({ timeout: 15_000 });
        await saved(page);

        await structure(page);
        await expect(page.locator('[data-field-uid] .canvas__grip')).toHaveCount(2);
        const start = await rows(page);
        expect(start.map((row) => row.split('@')[1])).toEqual(['top', 'top']);
        const [first, second] = start.map((row) => row.split('@')[0]);
        const grip = (uid: string): Locator => page.locator(`[data-field-uid="${uid}"] .canvas__grip`);
        const sr = page.locator('.canvas__sr');

        // Both kinds of step keep the grab: a move within the list, then a step into the section, which rebuilds the row.
        await grip(first).focus();
        await page.keyboard.press('Enter');
        await expect(sr).toContainText('Grabbed');
        await page.keyboard.press('ArrowDown');
        await expect(sr).toHaveText(/^position 2 of 2 in the top level\.$/);
        await expect(grip(first)).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(sr).toHaveText(/^position 1 of 1 in /);
        await expect(page.locator(`[data-drop-group]:not([data-drop-group="ungrouped"]) [data-field-uid="${first}"]`)).toHaveCount(1);
        await expect(grip(first)).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(sr).toHaveText('Reorder cancelled.');
        expect(await rows(page)).toEqual(start);

        // The defect: the first question grabbed, focus moved to the second's grip. Moving focus ends the grab…
        await grip(first).focus();
        await page.keyboard.press('Enter');
        await expect(sr).toContainText('Grabbed');
        await grip(second).focus();
        await expect(sr).toHaveText('Reorder cancelled.');

        // …so ArrowDown there moves nothing, and Enter grabs the second where it still is: second of two, at the top level.
        // Unfixed, ArrowDown moved the second into the section and Enter announced it dropped there.
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(sr).toHaveText(/^Grabbed .+, position 2 of 2 in the top level\. /);
        await page.keyboard.press('Escape');
        await expect(sr).toHaveText('Reorder cancelled.');
        expect(await rows(page)).toEqual(start);
    } finally {
        await archive(page, formId);
    }
});
