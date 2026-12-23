// Sidecar fetches for the Integrations page (H15b): three reads and, since H16b, one write.
//
// Reuses `builderClient` for the same reasons scopesClient does — it is the repo's only fetch client and it
// already carries the XSRF-cookie handling, same-origin credentials and non-ok error shape. This is its third
// consumer.
//
// Rule mutations on /integrations are Inertia visits. That was first FORCED: until M90 a domain exception on a
// web route rendered as `back()->with('toast')`, a 302, even for an XHR, which builderClient would follow and
// choke on. Since M90 a JSON caller gets a flat JSON refusal and no flash, and since M299 (`R-ef0d47d7`) every
// call below passes that refusal's own sentence through: a 419 reads as signed out, a 403 as not allowed, the
// plan's 402 as the plan — never as "check your connection", which is kept for a request that never arrived.
//
// The channel endpoint answers 200 even when the listing failed, carrying `error` in the body. That is what
// lets the picker show WHY it is empty; a 502 would arrive here as a thrown BuilderRequestError and the reason
// would be gone by the time the modal rendered.

import { builderClient, BuilderRequestError } from '@/components/builder/builderClient';
import type { ChannelsPayload, MappableColumnsPayload, TabularDestinationPayload } from './types';
import { currentAppName } from '@/composables/useAppName';

/**
 * The destinations this grant can deliver into. A provider-side failure comes back from the server as a normal
 * payload with `error` set; a failed REQUEST (a refusal, or no connection) comes back the same shape, no
 * channels and {@link requestFailure}'s sentence, so every caller renders one field and never spins forever.
 */
export async function fetchChannels(connectionId: string): Promise<ChannelsPayload> {
    try {
        const result = await builderClient.get<ChannelsPayload>(
            `/integrations/connections/${connectionId}/channels`,
        );
        return result.conflict ? { channels: [], truncated: false, error: requestFailure(null) } : result.data;
    } catch (error) {
        return { channels: [], truncated: false, error: requestFailure(error) };
    }
}

// ── H16b: ONE WRITE LIVES HERE ─────────────────────────────────────────────────────────────────────────────
// `createDestination` is a POST. The read-only rule it seemed to break was made when a domain exception on a
// web route was a 302 even to a fetch, and that stopped at M90. `TabularDestinationDirectory` never throws and
// answers 200 with a nullable `error` for every outcome; the one domain refusal that can reach these endpoints
// is their `feature:native_connectors` gate, now a readable 402 whose own sentence `requestFailure()` passes through.
//
// An Inertia visit was the alternative and is wrong here on BEHAVIOUR, not taste: this produces a value the
// OPEN, UNSAVED form needs (the new id, its tab, its header row), so a redirect would have to round-trip the
// tenant's half-written rule through the session to survive. Every rule MUTATION is still an Inertia visit.

/**
 * Everything a destination column can be bound to for the form this rule is scoped to. Null on a request
 * failure — the caller degrades to "we couldn't load your fields", the same shape as {@link fetchChannels}.
 */
export async function fetchMappableColumns(
    connectionId: string,
    formId: string | null,
): Promise<MappableColumnsPayload | null> {
    const query = formId ? `?form_id=${encodeURIComponent(formId)}` : '';

    try {
        const result = await builderClient.get<MappableColumnsPayload>(
            `/integrations/connections/${connectionId}/columns${query}`,
        );
        return result.conflict ? null : result.data;
    } catch (error) {
        requestFailure(error); // re-throws anything that is neither a refusal nor a dropped connection
        return null;
    }
}

/** Read an existing document's tabs and header row — a Google spreadsheet's tabs or an Airtable base's tables. */
export async function inspectDestination(
    connectionId: string,
    reference: string,
    sheetName?: string | null,
): Promise<TabularDestinationPayload> {
    const query = new URLSearchParams({ reference });

    if (sheetName) {
        query.set('sheet_name', sheetName);
    }

    try {
        const result = await builderClient.get<TabularDestinationPayload>(
            `/integrations/connections/${connectionId}/destinations?${query.toString()}`,
        );
        return result.conflict ? { destination: null, error: requestFailure(null) } : result.data;
    } catch (error) {
        return { destination: null, error: requestFailure(error) };
    }
}

/**
 * Create a document in the tenant's provider account with `headers` in row 1.
 *
 * Only offered for a provider that can provision — Airtable deliberately cannot (ADR-0009 §D8), and its editor
 * renders no create control, so this is never called for one.
 */
export async function createDestination(
    connectionId: string,
    title: string,
    headers: string[],
): Promise<TabularDestinationPayload> {
    try {
        const result = await builderClient.post<TabularDestinationPayload>(
            `/integrations/connections/${connectionId}/destinations`,
            { title, headers },
        );
        return result.conflict ? { destination: null, error: requestFailure(null) } : result.data;
    } catch (error) {
        return { destination: null, error: requestFailure(error) };
    }
}

/**
 * The sentence for a request that failed rather than a provider that said no (M299, `R-ef0d47d7`).
 *
 * - A refusal ({@link BuilderRequestError}) is the server's own sentence: `builderClient` has already worded a 419/401
 *   as signed out, and reads the JSON `message` of a 403 or the plan's 402.
 * - A `TypeError` is what `fetch` rejects with when the request never got an answer — a dropped connection. Only
 *   that one is "check your connection".
 * - `null` is a 409 conflict, which none of these routes answers; it reads as a plain retry.
 *
 * Anything else is a defect in this code, not a failure to report, so it is thrown rather than worded.
 */
function requestFailure(error: unknown): string {
    if (error === null) return 'Something went wrong. Try again.';
    if (error instanceof BuilderRequestError) return error.message;
    if (error instanceof TypeError) return `We couldn’t reach ${currentAppName()} just then. Check your connection and try again.`;
    throw error;
}
