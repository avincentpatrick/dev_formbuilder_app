/**
 * M299 (`R-ef0d47d7`) — what the integrations client says when a request fails.
 *
 * Before M299 every refusal read as a dropped connection ("Check your connection and try again") or as nothing at all,
 * and a connection that really dropped threw past every caller, leaving a picker spinning. Each of the four calls is
 * driven here against the three refusals these routes can answer — signed out (419), not allowed (403) and the plan's
 * gate (402) — and against a `fetch` that rejects, which is what a dropped connection looks like.
 */

import { afterEach, describe, expect, it, vi } from 'vitest';

import { SIGNED_OUT_MESSAGE } from '@/components/builder/builderClient';
import { createDestination, fetchChannels, fetchMappableColumns, inspectDestination } from './integrationsClient';

const CONNECTION = 'We couldn’t reach iConnect Collection just then. Check your connection and try again.';
const PLAN = 'Your plan does not include native integrations like Slack.';

function jsonResponse(status: number, body: unknown): Response {
    return { status, ok: status >= 200 && status < 300, json: () => Promise.resolve(body) } as unknown as Response;
}

const failures: Array<[string, () => Promise<Response>, string]> = [
    ['a 419 (the session ended)', () => Promise.resolve(jsonResponse(419, { message: 'CSRF token mismatch.' })), SIGNED_OUT_MESSAGE],
    ['a 403 (not allowed)', () => Promise.resolve(jsonResponse(403, { message: 'This action is unauthorized.' })), 'This action is unauthorized.'],
    ['a 402 (the plan’s gate)', () => Promise.resolve(jsonResponse(402, { message: PLAN, code: 'feature_not_available' })), PLAN],
    ['a dropped connection', () => Promise.reject(new TypeError('Failed to fetch')), CONNECTION],
];

function answer(next: () => Promise<Response>): void {
    vi.stubGlobal('fetch', vi.fn().mockImplementation(next));
}

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('integrationsClient says what went wrong (M299, R-ef0d47d7)', () => {
    it.each(failures)('fetchChannels after %s: no channels, and the sentence', async (_, next, sentence) => {
        answer(next);

        await expect(fetchChannels('c1')).resolves.toEqual({ channels: [], truncated: false, error: sentence });
    });

    it.each(failures)('inspectDestination after %s: no destination, and the sentence', async (_, next, sentence) => {
        answer(next);

        await expect(inspectDestination('c1', 'sheet-1')).resolves.toEqual({ destination: null, error: sentence });
    });

    it.each(failures)('createDestination after %s: no destination, and the sentence', async (_, next, sentence) => {
        answer(next);

        await expect(createDestination('c1', 'Responses', ['Name'])).resolves.toEqual({ destination: null, error: sentence });
    });

    it.each(failures)('fetchMappableColumns after %s: null, never a throw', async (_, next) => {
        answer(next);

        await expect(fetchMappableColumns('c1', null)).resolves.toBeNull();
    });

    it('keeps "check your connection" for a request that never got an answer, and only for that', async () => {
        answer(() => Promise.resolve(jsonResponse(403, { message: 'This action is unauthorized.' })));
        const refused = await inspectDestination('c1', 'sheet-1');

        answer(() => Promise.reject(new TypeError('Failed to fetch')));
        const dropped = await inspectDestination('c1', 'sheet-1');

        expect(refused.error).not.toContain('Check your connection');
        expect(dropped.error).toBe(CONNECTION);
    });

    it('still throws a defect rather than wording it', async () => {
        answer(() => Promise.reject(new RangeError('a bug, not a network failure')));

        await expect(fetchChannels('c1')).rejects.toThrow(RangeError);
    });

    it('passes a provider’s own failure through untouched', async () => {
        answer(() => Promise.resolve(jsonResponse(200, { channels: [], truncated: false, error: 'Slack said the token was revoked.' })));

        await expect(fetchChannels('c1')).resolves.toEqual({ channels: [], truncated: false, error: 'Slack said the token was revoked.' });
    });
});
