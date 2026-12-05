import { test, expect, type Locator, type Page } from '@playwright/test';
import { archive } from './support/builder';
import { assertNoHorizontalOverflow } from './support/axe';
import { signatureForm } from './support/signature';

/*
 * M264 (`R-82eda4dc`) — a Signature answered without drawing, by the keyboard alone, in a real browser.
 *
 * ⛔ WHAT ONLY A BROWSER SETTLES: happy-dom has no canvas and no FontFace, so the unit tests stub both. Here the pad
 * really loads the bundled handwriting face from its own bytes, really sets the typed name in it, really exports a PNG
 * named `signature-typed.png`, and the response page really serves back a picture with ink on it. Nothing is clicked:
 * every step is Tab, Enter or typing — the path a screen-reader or switch user has. It runs at all three widths.
 */

/** Press Tab until `target` has the focus, as a keyboard user reaches it. */
async function tabTo(page: Page, target: Locator, what: string): Promise<void> {
    for (let i = 0; i < 80; i += 1) {
        await page.keyboard.press('Tab');
        if (await target.evaluate((el) => el === document.activeElement).catch(() => false)) {
            return;
        }
    }
    throw new Error(`Tab never reached ${what}`);
}

/** Switch a Signature question to typing, and type a name into it — keys only. */
async function typeSignature(page: Page, question: Locator, name: string): Promise<void> {
    await tabTo(page, question.getByRole('button', { name: 'Type your name instead' }), 'Type your name instead');
    await page.keyboard.press('Enter');

    const box = question.getByLabel('Your full name');
    await expect(box, 'the keyboard lands in the name box').toBeFocused();
    await page.keyboard.type(name, { delay: 30 });
    await expect(question.getByRole('img', { name: /Your typed signature/ })).toBeVisible();
}

test('Signature — a guest types their name instead of drawing, with the keyboard alone', async ({ page }, info) => {
    test.setTimeout(180_000);
    const slug = `m264-typed-${info.project.name}-${Date.now()}`;
    const formId = await signatureForm(page, slug);

    try {
        // Manual entry offers it too, and saves through the member upload endpoint.
        await page.goto(`/forms/${formId}/submissions/create`, { waitUntil: 'networkidle' });
        const staffQuestion = page.getByRole('group', { name: /Signature of the respondent/ });
        await typeSignature(page, staffQuestion, 'Ana Reyes');
        await expect(staffQuestion.getByText('Saved', { exact: true })).toBeVisible({ timeout: 20_000 });

        // The guest form.
        await page.goto(`/f/${slug}`, { waitUntil: 'networkidle' });
        const question = page.getByRole('group', { name: /Signature of the respondent/ });
        await expect(question.getByRole('img', { name: /Signature pad/ })).toBeVisible();

        const upload = page.waitForResponse((response) => response.request().method() === 'POST' && /attachments/.test(response.url()));
        await typeSignature(page, question, 'Juan dela Cruz Niño');
        await assertNoHorizontalOverflow(page, `the guest form with the name box (${info.project.name})`);

        // The file says how it was signed, and never carries the name. Read from what the server STORED (the reply to
        // the upload), because Playwright does not expose a multipart body that carries a file.
        const stored = ((await (await upload).json()) as { data?: { name?: string } }).data;
        expect(stored?.name, 'the staged file is named for how it was signed').toBe('signature-typed.png');
        expect(JSON.stringify(stored)).not.toContain('Cruz');
        await expect(question.getByText('Saved', { exact: true })).toBeVisible({ timeout: 20_000 });
        await expect(question.locator('p[aria-live="polite"]').last()).toHaveText('Signature saved.');

        // The handwriting face really loaded — built from the chunk's bytes, with no request a policy could refuse.
        const faceLoaded = await page.evaluate(() =>
            [...document.fonts].some((face) => face.family.replace(/"/g, '') === 'Meridian Signature' && face.status === 'loaded'),
        );
        expect(faceLoaded, 'the bundled handwriting face is loaded').toBe(true);

        await tabTo(page, page.getByRole('button', { name: 'Submit' }), 'Submit');
        await page.keyboard.press('Enter');
        await expect(page.getByRole('heading', { name: 'Thanks — your response has been recorded.' })).toBeVisible({ timeout: 15_000 });

        // The response page draws the saved picture: 900 wide, and with ink on it — a name, not blank paper.
        await page.goto(`/forms/${formId}/submissions`, { waitUntil: 'networkidle' });
        const hrefs = await page.locator('a[href*="/submissions/"]').evaluateAll((links) => links.map((a) => a.getAttribute('href') ?? ''));
        const href = hrefs.find((h) => /\/submissions\/[0-9a-f]{8}-[0-9a-f-]{27}$/.test(h)) ?? null;
        expect(href, `the response is listed among ${hrefs.join(', ')}`).not.toBeNull();

        await expect(async () => {
            await page.goto(href!, { waitUntil: 'networkidle' });
            const picture = page.getByRole('img', { name: 'Signature' });
            await expect(picture).toBeVisible({ timeout: 2_000 });
            const ink = await picture.evaluate((img) => {
                const image = img as HTMLImageElement;
                if (!image.complete || image.naturalWidth !== 900) {
                    return -1;
                }
                const canvas = document.createElement('canvas');
                canvas.width = image.naturalWidth;
                canvas.height = image.naturalHeight;
                const ctx = canvas.getContext('2d')!;
                ctx.drawImage(image, 0, 0);
                const { data } = ctx.getImageData(0, 0, canvas.width, canvas.height);
                let dark = 0;
                for (let i = 0; i < data.length; i += 4) {
                    if (data[i] < 128 && data[i + 1] < 128 && data[i + 2] < 128) {
                        dark += 1;
                    }
                }

                return dark;
            });
            expect(ink, 'the picture loaded at 900 px and has the name drawn on it').toBeGreaterThan(500);
        }).toPass({ timeout: 60_000, intervals: [2_000] });
    } finally {
        await archive(page, formId);
    }
});
