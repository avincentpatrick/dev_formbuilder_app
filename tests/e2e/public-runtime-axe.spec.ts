import { expect, test, type Page } from '@playwright/test';
import { assertClean, forceTheme } from './support/axe';

// The guest public runtime (Increment F6b). A STANDALONE Vue 3 SPA (not Inertia) served at /f/{slug} on the
// tenant subdomain with NO auth, rendering the seeded, guest-enabled "Clinic Intake" form (E2eSeeder) from the
// F5 /api/v1/public schema endpoint and using the F6a engine for relevance + validation. This spec bypasses
// the shared AUTHENTICATED storageState (the guest has no session) and scans the composed page for WCAG 2.2 AA
// + no horizontal overflow at all three viewports in light and dark — the merge-blocking a11y gate for F6b.

test.use({ storageState: { cookies: [], origins: [] } });

const themes = ['light', 'dark'] as const;

for (const theme of themes) {
    test(`Public runtime (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/clinic-intake', { waitUntil: 'networkidle' });
        // Wait for the SPA to fetch the schema and render the form heading.
        await page
            .getByRole('heading', { name: 'Clinic Intake', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);
        await assertClean(page, 'Public runtime');
    });
}

// M131 (`R-6017d6d8`, `D65`) — a guest form in a PRESET THEME (E2eSeeder's "Themed Intake", Graphite). The E2E
// workspace is unbranded on purpose, so this is the first scan of a generated ramp on a real page; `D65` asked
// that every preset hold in light AND dark, and this is where a pairing the engine does not measure would show.
// A choice is selected first, so the selected state of a round button is scanned with the rest.
for (const theme of themes) {
    test(`Public runtime, preset theme (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/themed-intake', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Themed Intake', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);

        // The preset painted this page, documented lines included — not the (absent) workspace ramp.
        await expect(page.locator('style#form-theme')).toHaveCount(1);
        await expect(page.locator('style#tenant-brand')).toHaveCount(0);
        const radiusXl = await page.evaluate(() =>
            getComputedStyle(document.documentElement).getPropertyValue('--mds-radius-xl').trim(),
        );
        expect(radiusXl).toBe('12px');

        // The label, as a person clicks it: the native input is visually hidden under the drawn circle.
        await page.getByText('Weekend', { exact: true }).click();
        await expect(page.getByRole('radio', { name: 'Weekend' })).toBeChecked();

        await assertClean(page, `Public runtime, Graphite preset (${theme})`);
    });
}

// The save-and-resume UI (Increment H10). Clinic Intake opts into save-and-resume (E2eSeeder), so the multi-step
// runtime renders a "Save and finish later" control; opening it upserts a server draft and shows a resume link in
// a modal. Scan the open dialog for WCAG 2.2 AA + no horizontal overflow in light and dark.
for (const theme of themes) {
    test(`Public runtime save-for-later dialog (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/clinic-intake', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Clinic Intake', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);

        await page.getByRole('button', { name: 'Save and finish later' }).click();
        // The dialog saves the draft then shows the copyable resume link — wait for the ready state.
        await page.getByRole('button', { name: 'Copy link' }).waitFor({ state: 'visible', timeout: 15_000 });
        await assertClean(page, 'Save for later dialog');
    });
}

// The repeat-group runtime (Increment G2). The guest-enabled "Household Roster" (E2eSeeder) has a repeatable
// section; adding an instance renders a fieldset of member inputs. Scan both the initial (empty) state and a
// populated instance for WCAG 2.2 AA + no horizontal overflow, in light and dark.
for (const theme of themes) {
    test(`Public runtime repeat group (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/household-roster', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Household Roster', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);
        await assertClean(page, 'Household Roster (empty)');

        // Add an instance → a member fieldset with inputs renders; scan again.
        await page.getByRole('button', { name: 'Add Household members' }).click();
        await page.getByRole('textbox', { name: 'Member name' }).waitFor({ state: 'visible', timeout: 10_000 });
        await assertClean(page, 'Household Roster (one instance)');
    });
}

// The G4a/G4b/G5b2 field-type controls. The guest-enabled "Field Types Showcase" (E2eSeeder) renders a Likert
// rating scale (radio group), an N-level cascading (dependent) select, a Likert MATRIX (a radio group per
// row over a shared scale), a MATRIX (a per-cell single-select), and the geo controls (geopoint/geotrace/
// geoshape — labelled coordinate inputs + a progressive-enhancement Leaflet map). Scan the initial state (the
// grids + the map are the reflow risk — none may force horizontal scroll at 375px), then interact with the
// cascade + both grids + a geo point and scan again, in light and dark at all three viewports.
for (const theme of themes) {
    test(`Public runtime field types (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        // Block the OSM tile network so the map degrades deterministically (no flaky external fetch); the
        // always-present manual coordinate inputs are the a11y baseline the scan asserts on regardless.
        await page.route('**/*.tile.openstreetmap.org/**', (route) => route.abort());

        await page.goto('/f/field-types', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Field Types Showcase', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);
        await assertClean(page, 'Field Types Showcase (initial)');

        // Choose a region → the dependent province select enables + lists NCR's children.
        await page.getByRole('combobox', { name: 'Region' }).selectOption('ncr');

        // M183 (`R-1c1d7266`, `R-f03cf999`): a grid is a TABLE wherever the grid itself has 30em — the tablet and the
        // desktop here — and a card per row on the phone; the column headers are drawn only by the table (they stay
        // in the DOM as every control's name). A Likert scale is the joined line at every width.
        const wide = (page.viewportSize()?.width ?? 0) >= 834;
        for (const head of await page.locator('[data-matrix-grid] .mds-grid__head').all()) {
            expect(await head.evaluate((el) => getComputedStyle(el).position)).toBe(wide ? 'static' : 'absolute');
        }
        // M247 (`grid-wide-sticky-explorer`): in the table the first column is pinned, and opaque so nothing scrolls
        // through it — in both themes; on the phone it is an ordinary card heading.
        for (const label of await page.locator('[data-matrix-grid] .mds-grid__row-label').all()) {
            const style = await label.evaluate((el) => ({ position: getComputedStyle(el).position, background: getComputedStyle(el).backgroundColor }));
            expect(style.position).toBe(wide ? 'sticky' : 'static');
            if (wide) expect(style.background).not.toMatch(/rgba\(0, 0, 0, 0\)|transparent/);
        }
        await expect(page.locator('[data-likert-line]').first()).toBeVisible();

        // Likert matrix: pick a score in one row. Every control is named by its row and its column, in either
        // drawing; `exact` avoids "Good" ⊂ "Very good".
        await page.getByRole('radio', { name: 'Cleanliness Good', exact: true }).check();
        // Matrix: a cell of each kind — an untyped choice, a whole number, a tick box of a column's own choices.
        await page.getByRole('combobox', { name: 'Consultation Morning', exact: true }).selectOption('available');
        await page.getByRole('spinbutton', { name: 'Consultation Doctors on duty', exact: true }).fill('3');
        await page.getByRole('group', { name: 'Consultation Payment taken' }).getByText('Cash', { exact: true }).click();
        await expect(page.getByRole('group', { name: 'Consultation Payment taken' }).getByRole('checkbox', { name: 'Cash' })).toBeChecked();

        // Geo (G5b2): type a coordinate into the geopoint's manual inputs, and add a geotrace vertex — the
        // interactive vertex list + accuracy readout must stay axe-clean.
        await page.getByRole('group', { name: 'Pin your location' }).getByRole('spinbutton', { name: 'Latitude' }).fill('14.6');
        await page.getByRole('group', { name: 'Trace your route' }).getByRole('button', { name: 'Add point' }).click();

        await assertClean(page, 'Field Types Showcase (cascade + grids + geo interacted)');

        // M246 (`grid-question-table`): the question table. B03's cut-off reads "Not needed"; C09 is hidden until the Likert
        // grid rates Cleanliness Excellent; A01's comment is asked only once its cut-off says "Change it", and left blank
        // it shows its own error on that cell — not one for the whole grid. A01 carries its details under its label.
        const table = page.locator('[data-matrix-grid]').filter({ hasText: 'Indicators to review' });
        await expect(table.getByText('Clinic visits per 1,000 people each year.')).toBeVisible();
        await expect(table.locator('[data-grid-not-needed]').first()).toBeVisible();
        await expect(table.getByText('C09 Follow-up')).toHaveCount(0);
        await page.getByRole('combobox', { name: 'A01 Visits Cut-off', exact: true }).selectOption('change');
        const why = page.getByRole('textbox', { name: 'A01 Visits Why', exact: true });
        await expect(why).toBeVisible();
        await why.focus();
        await page.getByRole('combobox', { name: 'A01 Visits Cut-off', exact: true }).focus();
        await expect(table.locator('[data-grid-cell-error]')).toHaveCount(1);
        await expect(why).toHaveAttribute('aria-invalid', 'true');
        await page.getByRole('radio', { name: 'Cleanliness Excellent', exact: true }).check();
        await expect(table.getByText('C09 Follow-up')).toBeVisible();

        await assertClean(page, 'Field Types Showcase (question table: a row shown, a cell not needed, a cell error)');
    });
}

// The scheduled-form closed state (Increment H12b). "Closed Survey" (E2eSeeder) has a past close time, so the
// public runtime replaces the fill session with a full-screen "This form is closed" state (the schema is still
// served — H12a). Scan that state for WCAG 2.2 AA + no horizontal overflow in light and dark.
for (const theme of themes) {
    test(`Public runtime closed form (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/closed-survey', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'This form is closed' })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);
        await assertClean(page, 'Public runtime closed form');
    });
}

// A note's content blocks (M130, `R-c9f50df2`). "Before Your Visit" (E2eSeeder) holds one note with every block —
// two heading levels, every mark, a link, a callout, a divider and a picture read from the token-scoped image route.
// ⚠️ THE PICTURE MUST ACTUALLY LOAD. A refused image is replaced by its description, which also scans clean, so a
// scan alone proves nothing about the route; the natural width does.
for (const theme of themes) {
    test(`Public runtime note content (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/visit-guide', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Before Your Visit', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });

        // The blocks, at the levels the page gives them: the section title is an h2.
        await expect(page.getByRole('heading', { name: 'Before you arrive', level: 3 })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Finding the entrance', level: 4 })).toBeVisible();
        await expect(page.getByRole('note')).toContainText('do not eat for 8 hours');
        await expect(page.getByRole('link', { name: /Read the clinic guide/ })).toHaveAttribute('target', '_blank');
        // "(opens in a new tab)" is for screen readers only. Measured in M130: the styles that clip it never reached
        // the elements the renderer draws with `h()`, and the words showed; now they must be clipped to one pixel.
        await expect(page.locator('.note-content__sr').first()).toHaveCSS('position', 'absolute');
        await expect(page.locator('.note-content__sr').first()).toHaveCSS('width', '1px');
        // The note's label is the author's alone (`D69`).
        await expect(page.getByText('Visit guide (for the team)')).toHaveCount(0);

        const picture = page.getByRole('img', { name: /a blue building facing the road/ });
        await picture.scrollIntoViewIfNeeded();
        await expect.poll(() => picture.evaluate((img: HTMLImageElement) => (img.complete ? img.naturalWidth : 0))).toBe(240);

        await forceTheme(page, theme);
        await assertClean(page, 'Before Your Visit (note content)');

        // M245: a list, a details block that opens, and a glossary word whose meaning opens in a dialog and gives focus
        // back to the word; then the Glossary button's whole list. Each state is scanned.
        await expect(page.locator('[data-note-content] ul > li')).toHaveText(['Your clinic card', 'A list of the medicines you take']);
        const toggle = page.getByRole('button', { name: 'Why we ask you to fast' });
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await expect(page.getByText('Food changes what a blood test measures')).toBeHidden();
        await toggle.click();
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        await expect(page.getByText('Food changes what a blood test measures')).toBeVisible();
        await assertClean(page, 'Before Your Visit (details open)');

        const word = page.locator('[data-glossary-term="BHW"]');
        await word.click();
        const meaning = page.getByRole('dialog', { name: 'BHW' });
        await expect(meaning).toContainText('a trained volunteer who visits households');
        await assertClean(page, 'Before Your Visit (glossary word open)');
        await page.keyboard.press('Escape');
        await expect(meaning).toHaveCount(0);
        await expect(word).toBeFocused();

        await page.getByRole('button', { name: 'Glossary', exact: true }).click();
        const list = page.getByRole('dialog', { name: 'Glossary', exact: true });
        await expect(list.locator('dt')).toHaveText(['BHW', 'Fasting']);
        await assertClean(page, 'Before Your Visit (glossary list open)');
        await page.keyboard.press('Escape');
        await expect(list).toHaveCount(0);
    });
}

// M138 (`R-10c9e1bc`, `D92` = A) — a form's reference files are NOT shown to respondents. "Before Your Visit" (E2eSeeder)
// still holds a PDF checklist and a map for staff; neither the schema nor the page carries them (the read route's 404 is
// pinned by GuestReferenceFileTest). The page itself is scanned above (note content), so this asserts absence only.
test('Public runtime — a form\'s reference files are not shown to respondents', async ({ page }) => {
    const schema = page.waitForResponse((response) => response.url().includes('/api/v1/public/f/') && response.request().method() === 'GET');
    await page.goto('/f/visit-guide', { waitUntil: 'networkidle' });
    await page
        .getByRole('heading', { name: 'Before Your Visit', level: 1 })
        .waitFor({ state: 'visible', timeout: 15_000 });

    await expect(page.getByRole('list', { name: 'Reference files' })).toHaveCount(0);
    await expect(page.locator('[data-reference-files]')).toHaveCount(0);
    const body = (await (await schema).json()) as { data?: { version?: Record<string, unknown> } };
    expect(body.data?.version).toBeDefined();
    expect(body.data?.version).not.toHaveProperty('reference_files');
});
// A question that takes its choices from another form (M133, `R-5da4a30f`). "Field Visit Referral" (E2eSeeder) offers the
// districts "Programme Uptake" responses name, read beside the schema (`D60` = A): distinct, sorted, the empty answer
// left out. A district is chosen first, so the scan covers the control with a value in it.
for (const theme of themes) {
    test(`Public runtime linked choices (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/visit-referral', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Field Visit Referral', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);

        const district = page.getByLabel('District visited');
        // M249 (`dropdown-cannot-clear`): an optional dropdown's empty choice can be chosen to clear it, so the choices are
        // the enabled options that have a value.
        await expect(district.locator('option:not([disabled]):not([value=""])')).toHaveText(['Malate', 'Sampaloc', 'Tondo']);
        await district.selectOption('Sampaloc');
        // M184 (`R-3e7c81bb`): a Dropdown whose choices came from a list file at publish — plain choices in the schema.
        await expect(page.getByLabel('Facility visited').locator('option:not([disabled]):not([value=""])')).toHaveText(['Malate BHS', 'Poblacion BHS', 'San Jose RHU']);
        await assertClean(page, 'Field Visit Referral (linked choices)');
    });
}

// After the thank-you (M130, `R-db169c29`, `D76`). "Before Your Visit" (E2eSeeder) sends a respondent on to
// https://visit.example.org/next: the screen names it, counts down from 20 seconds, and offers Stay. The scan runs
// WHILE it counts — the countdown is the new surface — and Stay comes straight after, well inside the 20 seconds.
for (const theme of themes) {
    test(`Public runtime after-submit destination (${theme}) — accessible & no horizontal overflow`, async ({ page }) => {
        await page.goto('/f/visit-guide', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Before Your Visit', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);

        await page.getByRole('button', { name: 'Submit' }).click();
        // Exact: the screen-reader announcement begins with the same words.
        await expect(page.getByText('Next: visit.example.org', { exact: true })).toBeVisible({ timeout: 15_000 });
        await expect(page.getByText(/Continuing in \d+ seconds?\./)).toBeVisible();
        await assertClean(page, 'After-submit destination, counting');

        await page.getByRole('button', { name: 'Stay on this page' }).click();
        await expect(page.getByText(/Continuing in/)).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Continue now' })).toBeFocused();
        await assertClean(page, 'After-submit destination, stayed');
    });
}

test('Public runtime — Continue now goes on to the destination', async ({ page }) => {
    // The destination is outside the test's world, so it is answered here: arriving is the assertion.
    await page.route('https://visit.example.org/**', (route) =>
        route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>Next</title><h1>After your visit</h1>' }),
    );
    await page.goto('/f/visit-guide', { waitUntil: 'networkidle' });
    await page.getByRole('heading', { name: 'Before Your Visit', level: 1 }).waitFor({ state: 'visible', timeout: 15_000 });

    await page.getByRole('button', { name: 'Submit' }).click();
    await page.getByRole('link', { name: 'Continue now' }).click();

    await page.waitForURL('https://visit.example.org/next', { timeout: 15_000 });
    await expect(page.getByRole('heading', { name: 'After your visit', level: 1 })).toBeVisible();
});

// A full guest submit (Clinic Intake's fields are all optional) drives the F5 guest submit endpoint end-to-end
// and lands on the post-submit confirmation, which is itself scanned for accessibility.
test('Public runtime — submit reaches an accessible confirmation', async ({ page }) => {
    await page.goto('/f/clinic-intake', { waitUntil: 'networkidle' });
    await page
        .getByRole('heading', { name: 'Clinic Intake', level: 1 })
        .waitFor({ state: 'visible', timeout: 15_000 });

    await page.getByRole('button', { name: 'Submit' }).click();

    await page
        .getByRole('heading', { name: /your response has been recorded/i })
        .waitFor({ state: 'visible', timeout: 15_000 });
    await expect(page.getByText(/Reference:/)).toBeVisible();
    await assertClean(page, 'Public runtime confirmation');
});

// The branching runtime (Increment H21b, Doc #27). "Branching Router" (E2eSeeder) puts a URL-prefilled hidden
// field in a section of its own, so predicate 2 drops that section and every remaining section is gated on it.
// Visited bare, the entire step graph is EMPTY — §4.1's specified terminal state, which before H21b rendered
// "Step 1 of 0" over a live Submit. Scanned in light and dark, and asserted positively (the panel + the
// explicitly-labelled Submit) as well as negatively, because an empty-graph assertion passes trivially against
// a page that renders nothing at all.
for (const theme of themes) {
    test(`Public runtime empty step graph (${theme}) — accessible terminal state`, async ({ page }) => {
        await page.goto('/f/branching-router', { waitUntil: 'networkidle' });
        await page
            .getByRole('heading', { name: 'Branching Router', level: 1 })
            .waitFor({ state: 'visible', timeout: 15_000 });
        await forceTheme(page, theme);

        await expect(page.getByRole('heading', { name: 'Nothing further to complete' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Submit my answers' })).toBeVisible();
        await expect(page.getByRole('navigation', { name: 'Form progress' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Next' })).toHaveCount(0);

        await assertClean(page, 'Public runtime empty step graph');
    });
}

// The same form taken down one branch: `?role=staff` prefills the hidden gate (Increment H7), so exactly one
// section becomes relevant and the ordinary step machinery returns — the control that stops the scan above
// from passing against a runtime that can only ever render a terminal panel.
test('Public runtime — a URL-prefilled gate opens exactly one branch', async ({ page }) => {
    await page.goto('/f/branching-router?role=staff', { waitUntil: 'networkidle' });
    await page
        .getByRole('heading', { name: 'Branching Router', level: 1 })
        .waitFor({ state: 'visible', timeout: 15_000 });

    await expect(page.getByRole('heading', { name: 'Staff details' })).toBeVisible();
    await expect(page.getByText('Step 1 of 1')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Nothing further to complete' })).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Visitor details' })).toHaveCount(0);

    await assertClean(page, 'Public runtime single branch');
});

// M248 (`D118` A, `D232`) — the three screens a respondent meets around their own answers, scanned in both themes.
// The seeded forms all offer another response, so the guest page is told otherwise by answering its own schema and
// submit reads here: a page-level fixture, not a seeder change, because the seeder's published-form count is pinned.
//
// ⚠️ BOTH THEMES ARE SCANNED ON ONE PAGE, AND A 429 IS WAITED OUT, because every load of a guest link mints a token on
// `throttle:guest-mint` (30 a minute per address by default) and this file already loads guest links back to back: CI
// run 44914567216 answered a 429 to the first of these cases. Fewer loads, and the server's own Retry-After honoured once.
async function gotoGuest(page: Page, path: string): Promise<void> {
    const response = await page.goto(path, { waitUntil: 'networkidle' });
    if (response?.status() === 429) {
        const wait = Number.parseInt(response.headers()['retry-after'] ?? '60', 10);
        await page.waitForTimeout((Number.isFinite(wait) ? wait : 60) * 1000 + 1000);
        await page.goto(path, { waitUntil: 'networkidle' });
    }
}

async function offerChangeMyAnswers(page: Page): Promise<void> {
    await page.route('**/api/v1/public/f/*', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.data.form.after_submit = 'amend';
        await route.fulfill({ response, json: body });
    });
    await page.route('**/api/v1/public/f/*/submissions', async (route) => {
        const response = await route.fetch();
        const body = await response.json();
        body.data.amend = { token: 'v1.axe.fixture', url: `${new URL(page.url()).origin}/f/amend/v1.axe.fixture`, until: null };
        await route.fulfill({ response, json: body });
    });
}

async function scanBothThemes(page: Page, label: string): Promise<void> {
    for (const theme of themes) {
        await forceTheme(page, theme);
        await assertClean(page, `${label} (${theme})`);
    }
}

test('Public runtime — Continue where you left off — accessible & no horizontal overflow, light and dark', async ({ page, context }) => {
    await gotoGuest(page, '/f/clinic-intake');
    await page.getByRole('heading', { name: 'Clinic Intake', level: 1 }).waitFor({ state: 'visible', timeout: 15_000 });
    await page.locator('section[data-section] input[type="text"]').first().fill('An answer left on this device');
    await expect(page.locator('.saved-indicator')).toHaveText('Saved', { timeout: 15_000 });

    // A new tab is a new visit: the answers are on the device, and the page asks before showing any of them.
    const again = await context.newPage();
    await page.close();
    await gotoGuest(again, '/f/clinic-intake');
    await expect(again.locator('[data-continue-choice]')).toBeVisible({ timeout: 15_000 });
    await scanBothThemes(again, 'Continue or start over');
});

// ⚠️ SERVICE WORKERS BLOCKED, and the reason is measured: `page.route()` never sees a request the worker makes, so the
// reload below — served through the worker that the first visit installed — read the real schema, which offers another
// response, and "Already answered" never appeared. Blocked, every request is the page's own and the fixture holds.
test.describe('change my answers after sending', () => {
    test.use({ serviceWorkers: 'block' });

    test('Public runtime — change my answers after sending — accessible & no horizontal overflow, light and dark', async ({ page }) => {
        await offerChangeMyAnswers(page);
        await gotoGuest(page, '/f/visit-guide');
        await page.getByRole('heading', { name: 'Before Your Visit', level: 1 }).waitFor({ state: 'visible', timeout: 15_000 });

        await page.getByRole('button', { name: 'Submit' }).click();
        await expect(page.locator('[data-amend-link]')).toBeVisible({ timeout: 15_000 });
        // The link is on screen, so nothing counts down to the destination.
        await expect(page.getByText(/Continuing in/)).toHaveCount(0);
        await scanBothThemes(page, 'Thank-you with Change my answers');

        // Reopening the link on this device: the device remembers it answered.
        await gotoGuest(page, '/f/visit-guide');
        await expect(page.locator('[data-already-answered]')).toBeVisible({ timeout: 15_000 });
        await expect(page.getByRole('button', { name: 'Change my answers' })).toBeVisible();
        await scanBothThemes(page, 'Already answered');
    });
});
