import { expect, type Page } from '@playwright/test';
import { createForm } from './builder';

/*
 * A published, shared form whose one question is a required Signature, made through the routes the builder itself calls
 * (the `calculations-and-defaults` precedent). Moved here from `signature.spec.ts` by M264, when a second spec — the typed
 * signature's, `signature-typed.spec.ts` — needed the same form.
 */

async function xsrf(page: Page): Promise<Record<string, string>> {
    const token = (await page.context().cookies()).find((cookie) => cookie.name === 'XSRF-TOKEN')?.value ?? '';

    return { 'X-XSRF-TOKEN': decodeURIComponent(token), Accept: 'application/json' };
}

async function draftHeader(page: Page, formId: string): Promise<Record<string, string>> {
    await page.goto(`/forms/${formId}/builder`, { waitUntil: 'load' });
    const json = await page.locator('script[data-page]').first().textContent();
    const draftId = (JSON.parse(json ?? '{}') as { props?: { draft?: { id?: string } } }).props?.draft?.id ?? '';
    expect(draftId, 'the builder page names its draft').not.toBe('');

    return { 'X-Builder-Draft': draftId };
}

/** A published, shared form whose one question is a required Signature; returns its id. */
export async function signatureForm(page: Page, slug: string): Promise<string> {
    const formId = await createForm(page, `Signature ${slug}`);
    const draft = await draftHeader(page, formId);

    const created = await page.request.post(`/forms/${formId}/fields`, { headers: { ...(await xsrf(page)), ...draft }, data: { field_type: 'signature', section_id: null } });
    expect(created.status(), 'a signature question is added').toBeLessThan(400);
    const field = await created.json();
    const saved = await page.request.patch(`/forms/${formId}/fields/${field.id}`, {
        headers: { ...(await xsrf(page)), ...draft },
        data: { key: 'signed', label: 'Signature of the respondent', is_required: 'required', config: field.config ?? {}, validations: [], version: field.version },
    });
    expect(saved.status(), `the signature question is saved: ${await saved.text()}`).toBeLessThan(400);

    const published = await page.request.post(`/forms/${formId}/publish`, { headers: await xsrf(page), data: {} });
    expect(published.status(), `the form is published: ${await published.text()}`).toBeLessThan(400);
    const shared = await page.request.patch(`/forms/${formId}/share`, {
        headers: await xsrf(page),
        data: { allow_guest_submissions: true, bot_challenge: 'off', guest_rate_limit_per_minute: null, public_slug: slug },
        // It answers with a redirect back to the builder, and a followed redirect would re-send PATCH to a GET page.
        maxRedirects: 0,
    });
    expect(shared.status(), `the form is shared: ${await shared.text()}`).toBeLessThan(400);

    return formId;
}
