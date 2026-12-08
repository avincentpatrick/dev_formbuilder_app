import { test, expect, type Locator, type Page } from '@playwright/test';
import { forcePersonalization } from './support/axe';
import { formEntry, openBuilder, showBuilderPane } from './support/navigate';

/**
 * M266 (`R-db28b120`) — the segmented-control wrap guards, read at every width.
 *
 * `M109` declared `flex-wrap: wrap` at four hosts of `MdsSegmentedControl`, because a segment is a flex item that
 * shrinks no further than its longest word and the control otherwise spills out of a narrow host. Only `.config`
 * had a read, at 375 alone, and `M233` gave `.sheets-fields` its own (`integrations-rule-modal.spec.ts`). These are
 * the other three, so that deleting any of the rules moves a gate at every width.
 *
 * ⛔ MEASURED BEFORE A READ WAS WRITTEN (M266), with OpenDyslexic loaded outright — the overflow of each host with its
 * rule disarmed:
 * - `.mds-field` (Members → Invite member → Role), extra_large: 56px at 375; 0 at 834 and 1440, even with every label
 *   unbreakable — the dialog is 520px wide there.
 * - `.config__group` (the builder's Requiredness): 30px at 375 at extra_large (`personalization-axe.spec.ts`); 6px at
 *   1440 at STANDARD text, the one size where the builder is wide and its settings column narrow; 0 at 834 at every
 *   size, where the builder is always compact and the column about 770px.
 * - `.encode-field` (Encode → a Yes/No question): 0 at every width, unbreakable or not. "Yes" and "No" never fill a
 *   row, so no width can make this one spill.
 *
 * So an OVERFLOW read sits where a spill was measured, each with a guard that the labels really are under pressure
 * (they wrap onto a second row), and a STRUCTURAL read — the host's computed `flex-wrap` — sits at every width. ⚠️ The
 * structural read is the weaker one and says only that the rule is in force: it is what makes deleting a rule fail
 * at a width where nothing can spill, and it cannot tell a needed rule from a redundant one.
 */

/**
 * `forcePersonalization()` waits for `document.fonts.ready`, which resolves before OpenDyslexic is fetched, so a width
 * read straight after it is the fallback font's (`R-8d8a4929`). Load the face outright and refuse to measure without it.
 */
async function personalizeWithDyslexiaFont(page: Page, fontSize: 'standard' | 'extra_large'): Promise<void> {
    await forcePersonalization(page, { fontSize, dyslexia: true });
    const loaded = await page.evaluate(async () => {
        await document.fonts.load('12px OpenDyslexic');
        return document.fonts.check('12px OpenDyslexic');
    });
    expect(loaded, 'OpenDyslexic did not load, so every width below would be the fallback font').toBe(true);
}

async function flexWrap(control: Locator): Promise<string> {
    return control.evaluate((el) => getComputedStyle(el).flexWrap);
}

async function sidewaysSpill(el: Locator): Promise<number> {
    return el.evaluate((node) => node.scrollWidth - node.clientWidth);
}

/** True when the control's segments sit on more than one row — the proof that its labels are under pressure. */
async function wrapsOntoTwoRows(control: Locator): Promise<boolean> {
    const tops = await control
        .locator('.mds-segmented__seg')
        .evaluateAll((els) => els.map((el) => Math.round(el.getBoundingClientRect().top)));
    return new Set(tops).size > 1;
}

test('Members → Invite member: the Role picker wraps inside the dialog rather than spilling out of it', async ({ page }, info) => {
    await page.goto('/members', { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Invite member' }).click();
    const dialog = page.getByRole('dialog', { name: 'Invite a member' });
    await expect(dialog).toBeVisible();
    await personalizeWithDyslexiaFont(page, 'extra_large');

    const role = dialog.locator('.mds-field .mds-segmented');
    await expect(role, 'the Role picker did not render, so the reads below would be vacuous').toBeVisible();
    expect(await flexWrap(role), "the `.mds-field` host's wrap rule is not in force").toBe('wrap');

    if (info.project.name === 'mobile') {
        expect(await wrapsOntoTwoRows(role), 'the four roles fit on one row, so the spill read below proves nothing').toBe(true);
        expect(await sidewaysSpill(dialog.locator('.mds-modal__body')), 'the Role picker spills the dialog sideways').toBeLessThanOrEqual(1);
    }
});

test('Encode → a Yes/No question: the wrap rule is in force', async ({ page }) => {
    // Structural only, at every width: measured at 0px with the rule disarmed and the labels unbreakable.
    await page.goto('/forms', { waitUntil: 'networkidle' });
    await formEntry(page, 'Clinic Intake').getByRole('button', { name: 'New submission' }).click();
    await page.waitForURL('**/submissions/create', { timeout: 30_000 });
    await page.getByRole('button', { name: 'Submit response' }).waitFor({ state: 'visible', timeout: 10_000 });

    const yesNo = page.locator('.encode-field .mds-segmented').first();
    await expect(yesNo, 'no Yes/No question rendered on the encode page, so the read would be vacuous').toBeVisible();
    expect(await flexWrap(yesNo), "the `.encode-field` host's wrap rule is not in force").toBe('wrap');
});

test('Builder → Requiredness: the wrap rule is in force, and the wide layout does not scroll the settings pane sideways', async ({ page }, info) => {
    await openBuilder(page, 'Community Health Survey');
    // STANDARD text: the one size at which the desktop builder is wide, with its settings column about 340px.
    await personalizeWithDyslexiaFont(page, 'standard');
    await showBuilderPane(page, 'settings');

    const config = page.locator('.config');
    await expect(config, 'the settings pane is not on screen, so the reads below would be vacuous').toBeVisible();
    const requiredness = config.getByRole('group', { name: 'Requiredness' });
    await expect(requiredness, 'the Requiredness control did not render').toBeVisible();
    expect(await flexWrap(config.locator('.config__group .mds-segmented').first()), "the `.config__group` host's wrap rule is not in force").toBe('wrap');

    if (info.project.name === 'desktop') {
        expect(await wrapsOntoTwoRows(requiredness), 'Requiredness fits on one row, so the spill read below proves nothing').toBe(true);
        expect(await sidewaysSpill(config), 'the settings pane scrolls sideways in the wide layout').toBeLessThanOrEqual(1);
    }
});
