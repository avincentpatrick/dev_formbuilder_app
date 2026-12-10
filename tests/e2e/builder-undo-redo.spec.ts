import { test, expect, type Page } from '@playwright/test';
import { assertClean } from './support/axe';
import { archive, createForm, saved } from './support/builder';
import { showBuilderPane } from './support/navigate';

/*
 * M271 (`R-7b52d58b`, `D241` A) — Undo and Redo say what they will undo or redo, in a real browser.
 *
 * Every history entry has carried a label since D4a ("Edit Age", "Delete Age and 1 rule that compared with it"), and the
 * toolbar read none: its buttons said "Undo" and "Redo" and no more. Now:
 *   - each button's NAME stays the visible word (Label-in-Name, and every spec that finds it by name);
 *   - its DESCRIPTION is the label of the entry a press would reverse, through `aria-describedby`;
 *   - its hover TITLE is "Undo: <label>" (`D241`, the user, 2026-12-10);
 *   - after a press, a polite status says "Undone: <label>" or "Redone: <label>".
 *
 * ⛔ WHAT ONLY A BROWSER CAN SETTLE: the accessible name and description are computed by the browser's own rules, and
 * `Builder.vue` cannot be mounted in Vitest (`builder-layout.test.ts`'s docblock). The case that matters most is the
 * description beside the title: without `aria-describedby`, Chromium makes the title the description and Undo is said
 * twice — measured on a bare page before this spec was written.
 *
 * Desktop only: the toolbar's two buttons, their names and descriptions are the same at every width (`builder-axe.spec.ts`
 * walks all three), and the panes switcher is not what is under test. It makes its own form and archives it (M139's reason).
 */

async function settled(page: Page): Promise<void> {
    await page.waitForTimeout(800);
    await saved(page);
}

test('Builder — Undo and Redo name what they would reverse, and say what they just did', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'the toolbar is the same at every width');
    test.setTimeout(180_000);
    const formId = await createForm(page, `Undo says what ${Date.now()}`);

    try {
        const undo = page.getByRole('button', { name: 'Undo', exact: true });
        const redo = page.getByRole('button', { name: 'Redo', exact: true });
        const status = page.locator('.builder__history-status');

        // Nothing to reverse yet: the bare word. (No description is asserted here: with a title equal to its name,
        // Playwright's own computation reports the title as the description while Chromium's tree reports none —
        // measured in M271, a harness difference, not the page's.)
        await expect(undo).toHaveAttribute('title', 'Undo');
        await expect(undo).not.toHaveAttribute('aria-describedby', /./);

        await showBuilderPane(page, 'fields');
        await page.locator('.palette').getByRole('button', { name: 'Text', exact: true }).click();
        await settled(page);
        await page.getByLabel('Label', { exact: true }).fill('Household size');
        await settled(page);

        // Two finished edits of the same question: two entries with ONE label.
        const help = page.getByLabel('Help text', { exact: true });
        await help.fill('Everyone who slept here last night');
        await settled(page);
        await help.fill('Everyone who slept here last night, children too');
        await settled(page);

        // The name is still the visible word; the label is the description; the hover title says both.
        await expect(undo).toHaveAccessibleName('Undo');
        await expect(undo).toHaveAccessibleDescription('Edit Household size');
        await expect(undo).toHaveAttribute('title', 'Undo: Edit Household size');
        await expect(redo).toHaveAttribute('title', 'Redo');

        await undo.click();
        await expect(page.getByRole('status').filter({ hasText: 'Undone: Edit Household size' })).toHaveCount(1);
        await expect(status).toHaveText('Undone: Edit Household size');
        await expect(help).toHaveValue('Everyone who slept here last night');
        await saved(page);

        // The same words again must be a NEW node: a live region speaks a change, and an unchanged text says nothing.
        // Waited for, not read once: the undo puts the old text on screen at once, and the notice is written only when its
        // save has come back — and the words are the same, so the text alone cannot tell the two notices apart.
        const firstNotice = await status.locator('span').elementHandle();
        await undo.click();
        await expect(help).toHaveValue('');
        await expect
            .poll(() => firstNotice!.evaluate((node) => node.isConnected), { message: 'the second notice replaced the first node', timeout: 20_000 })
            .toBe(false);
        await expect(status).toHaveText('Undone: Edit Household size');
        await saved(page);

        // Redo names the entry it would bring back, and says it did.
        await expect(redo).toHaveAccessibleName('Redo');
        await expect(redo).toHaveAccessibleDescription('Edit Household size');
        await expect(redo).toHaveAttribute('title', 'Redo: Edit Household size');
        await redo.click();
        await expect(status).toHaveText('Redone: Edit Household size');
        await expect(help).toHaveValue('Everyone who slept here last night');
        await saved(page);

        await assertClean(page, 'the toolbar after Undo and Redo');
    } finally {
        await archive(page, formId);
    }
});
