import { test, expect, type Page, type Response } from '@playwright/test';
import { archive, createForm, saved } from './support/builder';
import { showBuilderPane } from './support/navigate';

/*
 * M269 (`R-33c044d2`) — "Rules cannot be nested, so '(A and B) or C' cannot be built in the editor."
 *
 * Basics → Requiredness "Conditional" → Required when…: one condition (C), then "Add group" and "Add to this group" (A and
 * B). The engines already fold a group inside a family's units, so the proof is end to end: the PATCH carries one group
 * beside a lone condition, a reload draws the group again, and the Preview marks the question required exactly when
 * (A and B) or C. The Validation tab builds "(A or B) and C" the same way.
 *
 * ⚠️ IT WAITS ON THE PATCH, NEVER ON THE LABEL ALONE: "All changes saved" is also what an untouched builder says.
 * It makes its own form and archives it (M139's reason: one seeded database, three projects).
 */

type Rule = { rule_type: string | null; related_field_key: string | null; rule_value: string | null; logic_group?: string | null; logic_operator?: string | null };

async function configTab(page: Page, name: string): Promise<void> {
    await showBuilderPane(page, 'settings');
    await page.getByRole('tab', { name, exact: true }).click();
}

/** The autosave debounces 600 ms, so "All changes saved" read earlier than that is the PREVIOUS save's. */
async function settled(page: Page): Promise<void> {
    await page.waitForTimeout(800);
    await saved(page);
}

async function addText(page: Page, label: string, key: string): Promise<void> {
    await showBuilderPane(page, 'fields');
    await page.locator('.palette').getByRole('button', { name: 'Text', exact: true }).click();
    await settled(page);

    // Adding selects the new question, so the config panel is already on it.
    await configTab(page, 'Basics');
    await page.getByLabel('Label', { exact: true }).fill(label);
    await configTab(page, 'Advanced');
    await page.getByLabel('Field key', { exact: true }).fill(key);
    await settled(page);
}

async function selectField(page: Page, label: string): Promise<void> {
    await showBuilderPane(page, 'canvas');
    await page.locator('.builder__centre-tabs').getByText('Structure').click();
    await page.locator('.canvas__field-main', { hasText: label }).first().click();
}

/** The next PATCH of a question on this form whose rules satisfy `carries` — start waiting BEFORE the change. */
function patched(page: Page, formId: string, carries: (rules: Rule[]) => boolean): Promise<Response> {
    return page.waitForResponse(
        (response) => {
            const request = response.request();
            if (request.method() !== 'PATCH' || !response.url().includes(`/forms/${formId}/fields/`)) return false;
            const body = request.postDataJSON() as { validations?: Rule[] } | null;

            return Array.isArray(body?.validations) && carries(body.validations);
        },
        { timeout: 20_000 },
    );
}

/** Fill one condition: "<question> is <value>". */
async function condition(page: Page, n: number, key: string, value: string): Promise<void> {
    await page.getByLabel(`Rule ${n} compared field`, { exact: true }).selectOption(key);
    await page.getByLabel(`Rule ${n} operator`, { exact: true }).selectOption('eq');
    await page.getByLabel(`Rule ${n} value`, { exact: true }).fill(value);
}

const group = (page: Page, n: number) => page.getByRole('group', { name: `Group ${n}`, exact: true });

/** Builds "(A and B) or C" under Required when… on Code, and resolves once the save that carries it has landed. */
async function buildRequiredWhen(page: Page, formId: string): Promise<void> {
    await selectField(page, 'Code');
    await configTab(page, 'Basics');
    await page.getByRole('group', { name: 'Requiredness' }).getByText('Conditional', { exact: true }).click();

    await page.getByRole('button', { name: 'Add condition', exact: true }).click();
    await condition(page, 1, 'urgent', 'yes');
    await page.getByRole('button', { name: 'Add group', exact: true }).click();
    await expect(group(page, 1)).toBeVisible();
    await condition(page, 2, 'adult', 'yes');
    await group(page, 1).getByRole('button', { name: 'Add to this group', exact: true }).click();

    const sent = patched(page, formId, (rules) => {
        const done = rules.length === 3 && rules.every((r) => r.rule_type === 'required_if' && r.rule_value === 'yes');

        return done && (rules[0].logic_group ?? null) === null && !!rules[1].logic_group && rules[1].logic_group === rules[2].logic_group;
    });
    await condition(page, 3, 'consent', 'yes');
    const response = await sent;
    expect(response.ok(), 'the save carrying one group beside one condition').toBe(true);

    const rules = (response.request().postDataJSON() as { validations: Rule[] }).validations;
    expect(rules.map((r) => [r.related_field_key, r.logic_operator ?? null])).toEqual([
        ['urgent', null],
        ['adult', 'and'],
        ['consent', 'and'],
    ]);
    await settled(page);
}

async function answer(page: Page, key: string, value: string): Promise<void> {
    await page.locator(`[data-preview-field="${key}"]`).getByRole('textbox').fill(value);
}

test('Builder — "(A and B) or C" is built under Required when…, kept by a reload, and the Preview requires the question exactly then', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'the phone case below covers 375px');
    test.setTimeout(240_000);
    const formId = await createForm(page, `Rule groups ${info.project.name} ${Date.now()}`);

    try {
        await addText(page, 'Urgent', 'urgent');
        await addText(page, 'Adult', 'adult');
        await addText(page, 'Consent', 'consent');
        await addText(page, 'Code', 'code');
        page.setDefaultTimeout(15_000);

        await buildRequiredWhen(page, formId);

        // A reload reads the group back from the server: its token is a uuid now, and it is still one group of two.
        await page.reload({ waitUntil: 'networkidle' });
        await selectField(page, 'Code');
        await configTab(page, 'Basics');
        await expect(page.getByText('Required when any of these holds')).toBeVisible();
        await expect(group(page, 1).locator('.validations__row')).toHaveCount(2);
        await expect(page.getByLabel('Rule 1 compared field', { exact: true })).toHaveValue('urgent');
        await expect(group(page, 1).getByLabel('Rule 3 compared field', { exact: true })).toHaveValue('consent');

        // The Preview runs the respondent's engine on the draft.
        await showBuilderPane(page, 'canvas');
        await page.locator('.builder__centre-tabs').getByText('Preview').click();
        await expect(page.locator('[data-builder-preview]')).toBeVisible({ timeout: 15_000 });
        const code = page.locator('[data-preview-field="code"]');

        await answer(page, 'adult', 'yes');
        await expect(code, 'A alone').not.toContainText('(required)');
        await answer(page, 'consent', 'yes');
        await expect(code, 'A and B').toContainText('(required)');
        await answer(page, 'adult', 'no');
        await expect(code, 'B alone').not.toContainText('(required)');
        await answer(page, 'urgent', 'yes');
        await expect(code, 'C').toContainText('(required)');
    } finally {
        await archive(page, formId);
    }
});

test('Builder — "(A or B) and C" is built on the Validation tab and kept by a reload', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'the phone case below covers 375px');
    test.setTimeout(150_000);
    const formId = await createForm(page, `Rule groups validation ${info.project.name} ${Date.now()}`);

    try {
        await addText(page, 'Code', 'code');
        page.setDefaultTimeout(15_000);
        await configTab(page, 'Validation');

        // A group starts beside a rule (the editor offers Add group only then), so C comes first.
        await expect(page.getByRole('button', { name: 'Add group', exact: true })).toHaveCount(0);
        await page.getByRole('button', { name: 'Add rule', exact: true }).click();
        await page.getByLabel('Rule 1 check', { exact: true }).selectOption('max_length');
        await page.getByLabel('Rule 1 value', { exact: true }).fill('10');
        await page.getByRole('button', { name: 'Add group', exact: true }).click();
        await page.getByLabel('Rule 2 check', { exact: true }).selectOption('min_length');
        await page.getByLabel('Rule 2 value', { exact: true }).fill('5');
        await group(page, 1).getByRole('button', { name: 'Add to this group', exact: true }).click();
        await page.getByLabel('Rule 3 check', { exact: true }).selectOption('pattern');

        const sent = patched(page, formId, (rules) => rules.length === 3 && rules[2].rule_value === '^X');
        await page.getByLabel('Rule 3 value', { exact: true }).fill('^X');
        const rules = (await sent).request().postDataJSON().validations as Rule[];
        expect(rules.map((r) => [r.rule_type, r.logic_operator ?? null])).toEqual([
            ['max_length', null],
            ['min_length', 'or'],
            ['pattern', 'or'],
        ]);
        expect(rules[0].logic_group ?? null).toBeNull();
        expect(rules[1].logic_group).toBeTruthy();
        expect(rules[2].logic_group).toBe(rules[1].logic_group);
        await settled(page);

        await page.reload({ waitUntil: 'networkidle' });
        await selectField(page, 'Code');
        await configTab(page, 'Validation');
        await expect(page.getByText('The answer must pass all of these rules')).toBeVisible();
        await expect(group(page, 1).locator('.validations__row')).toHaveCount(2);
        await expect(page.getByLabel('Rule 1 check', { exact: true })).toHaveValue('max_length');
        await expect(group(page, 1).getByLabel('Rule 3 value', { exact: true })).toHaveValue('^X');
    } finally {
        await archive(page, formId);
    }
});

test('Builder — a rule group fits a phone screen and saves there', async ({ page }, info) => {
    test.skip(info.project.name !== 'mobile', 'the desktop cases above cover the rest');
    test.setTimeout(240_000);
    const formId = await createForm(page, `Rule groups ${info.project.name} ${Date.now()}`);

    try {
        await addText(page, 'Urgent', 'urgent');
        await addText(page, 'Adult', 'adult');
        await addText(page, 'Consent', 'consent');
        await addText(page, 'Code', 'code');
        page.setDefaultTimeout(15_000);

        await buildRequiredWhen(page, formId);

        const box = await group(page, 1).boundingBox();
        const width = page.viewportSize()?.width ?? 0;
        expect(box, 'the group is drawn').not.toBeNull();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width, 'the group stays inside the screen').toBeLessThanOrEqual(width + 1);
    } finally {
        await archive(page, formId);
    }
});
