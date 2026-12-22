// The builder's state core (Increment D4a, locked decision). A client-side edit-history stack is the
// builder from the first line: every add / delete / duplicate / move / config-edit is a reversible command
// pushed onto an undo stack (redo is symmetric — its UI affordance may surface in D4b, but the model
// cannot be retrofitted, so it is built now). Fields/sections carry a stable client `uid` decoupled from
// the server `id`, so a delete→undo cycle (which mints a brand-new server row) still resolves in history.
//
// Persistence is optimistic + serialized: the local model updates immediately, and a single promise queue
// pushes each change to the server so calls never interleave. Content edits carry the row's `updated_at`
// token; a 409 opens the ConflictDialog with BOTH sides (the in-flight edit is never silently discarded).
// Structural edits (add/delete/move) are serialized server-side by the form-row lock and carry no token.

import { computed, reactive, ref, shallowReactive, type Ref } from 'vue';
import { builderFor, BuilderRequestError, DraftSupersededError, type BuilderResult, type SupersedingDraft } from './builderClient';
import { editJournal, isOlderToken } from './edit-journal';
import { canonical } from './row-compare';
import type {
    BuilderPageProps,
    CanvasGroup,
    FieldHistoryChange,
    FieldHistoryPage,
    LibraryItem,
    LocalField,
    LocalSection,
    SectionHistoryPage,
    Selection,
    ServerField,
    SaveState,
    ServerSection,
    Uid,
} from './types';

let uidSeq = 0;
const nextUid = (): Uid => `u${++uidSeq}`;

// The editable content of a field (everything the config panel can change) — the unit of history + the
// optimistic-concurrency payload. Excludes id/uid/version/sequence/section (structural, moved separately).
type FieldSnapshot = Omit<LocalField, 'uid' | 'id' | 'version' | 'sequence' | 'section_sequence' | 'form_section_id'>;
type SectionSnapshot = Omit<LocalSection, 'uid' | 'id' | 'version' | 'sequence'>;

interface HistoryEntry {
    label: string;
    undo: () => Promise<void>;
    redo: () => Promise<void>;
}

interface OrderSnapshot {
    fields: { uid: Uid; sequence: number; section: string | null }[];
    sections: { uid: Uid; sequence: number }[];
}

/** M240 — the draft's whole order, as the server placed it after a copy. Applied as it stands, never saved back. */
interface ServerOrder {
    sections: { id: string; sequence: number }[];
    fields: { id: string; form_section_id: string | null; sequence: number; section_sequence: number | null }[];
}

/** M240 (`D224`) — what a copy's reply carries: the new section, each copy beside its source's id, and the order. */
interface CopyReply {
    section: ServerSection | null;
    copies: { source_id: string; field: ServerField }[];
    order: ServerOrder;
}

/** M240 — what one copy made on screen: the new section's uid, and each copy's uid in source order (a redo reuses them). */
interface CopyMade {
    sectionUid: Uid | null;
    copyUids: Uid[];
}

/** M242 (`R-ade0b598`) — a text that named a renamed key but could not be read, so the server left it as written. */
export interface CarryUnread {
    kind: 'field' | 'section';
    id: string;
    label: string;
    column: string;
}

/**
 * M242 — what a rename's reply carries beside the saved row: every row of the draft whose text named the old key and now
 * names the new one, each with its new token; what could not be read; and the thank-you message's outcome (`D227`).
 */
interface CarriedReply {
    from: string;
    to: string;
    fields: ServerField[];
    sections: ServerSection[];
    unread: CarryUnread[];
    confirmation: 'carried' | 'left' | null;
}

/** M242 — what the panel says under the key after a rename carried its references: how many OTHER rows followed. */
export interface CarryNotice {
    from: string;
    to: string;
    fields: number;
    sections: number;
    unread: CarryUnread[];
    confirmation: 'carried' | 'left' | null;
}

export interface ConflictState {
    kind: 'field' | 'section';
    uid: Uid;
    mine: LocalField | LocalSection;
    theirs: ServerField | ServerSection;
}

function clone<T>(value: T): T {
    return JSON.parse(JSON.stringify(value)) as T;
}

export function useBuilderStore(props: BuilderPageProps) {
    const base = `/forms/${props.form.id}`;
    // M172 (`R-81756e95`): every write names the draft this page was loaded with, so a page left open across a publish
    // is refused (409 `draft_superseded`) instead of being told "The key has already been taken".
    const client = builderFor(props.draft?.id ?? null);

    const fields = ref<LocalField[]>(props.fields.map(toLocalField));
    const sections = ref<LocalSection[]>(props.sections.map(toLocalSection));
    const selection = ref<Selection>(null);
    const conflict = ref<ConflictState | null>(null);
    // M176 (`R-164579e8`): the author closed the dialog without choosing. The conflict stays pending — the edit on screen
    // and in the journal, publish held — and the builder's notice brings the dialog back (`reviewConflict()`).
    const conflictDeferred = ref(false);
    // M172 (`R-81756e95`): the form was published since this page loaded. Every id the page holds is the old draft's, so
    // nothing more is sent; the dialog offers the reload, and the journal puts each kept edit back into the new draft.
    const superseded = ref<{ draft: SupersedingDraft | null } | null>(null);
    // M172 (`R-733eff09`, `D132`): the key a save asked for and the one the server kept instead, per row, while they differ.
    const keyNotices = ref<Record<Uid, { wanted: string; kept: string }>>({});
    // M242 (`R-ade0b598`): after a rename, what it carried into the rest of the draft, per renamed row, until its next save.
    const carryNotices = ref<Record<Uid, CarryNotice>>({});
    // M242: the server's copy of a saved row whose OWN text the rename rewrote (`${age} > 0` on `age`), for the commit or
    // replay that sent it to take as what the server holds. Consumed by that caller; cleared at every send.
    const ownCarried = new Map<Uid, FieldSnapshot | SectionSnapshot>();
    // M242 (`D227`): bumped when a rename rewrote the thank-you message, so the page reloads the settings it holds — a
    // later save of the message from a stale copy would otherwise put the old key back.
    const confirmationCarried = ref(0);
    // M176 (`R-c4802b60`): every payload this page sent for a row since the server last confirmed one — so a 409 whose
    // `current` is one of them is read as THIS page's own landed write (its reply lost), never as someone else's.
    // In memory, not the journal: the journal's storage can be refused, and this is about the page's own requests.
    const sentSinceHeld = new Map<Uid, Record<string, unknown>[]>();
    const undoStack = ref<HistoryEntry[]>([]);
    const redoStack = ref<HistoryEntry[]>([]);

    // Question library (Increment G9b): the picker list, seeded from the Inertia prop and kept fresh by an
    // optimistic bump on insert + a prepend on save (refreshLibrary() refetches for cross-session freshness).
    // `librarySaved` is a transient "Saved to library" confirmation the config panel shows then clears.
    const library = ref<LibraryItem[]>(props.library ?? []);
    const librarySaved = ref<string | null>(null);

    // Last-persisted content per uid — the "before" for the next edit's history entry + the equality base
    // that keeps a no-op blur from recording an empty command. M291 (`R-0109d166`): shallow-reactive, so the panel's
    // key warning, which reads the saved key (`savedKey()`), follows a save that lands after the author typed on.
    // The map is tracked, never its snapshots; nothing else in the store reads it inside a computed or a watcher.
    const baselines = shallowReactive(new Map<Uid, FieldSnapshot | SectionSnapshot>());
    fields.value.forEach((f) => baselines.set(f.uid, fieldSnapshot(f)));
    sections.value.forEach((s) => baselines.set(s.uid, sectionSnapshot(s)));

    // ── Serialized persistence queue + the EXPLICIT save verdict ──────────────
    // ⚠️ THE VERDICT IS NEVER INFERRED FROM "NOTHING IN FLIGHT", AND THAT INFERENCE WAS THE DEFECT. This used
    // to be an in-flight COUNTER read as a verdict, decremented in a `.finally()`. Because `guard()` catches
    // the throw, a FAILED write returned that counter to zero exactly as a successful one did, so the
    // toolbar's polite live region announced "All changes saved" at the instant a write failed, beside an
    // alert saying the opposite. Live at every width including 1440px, and older than the increment that
    // documented it. (WCAG 4.1.3 Status Messages; exceptions-log #13 §3.)
    const save = reactive<{
        inFlight: number;
        error: string | null;
        wrote: boolean;
        fieldErrors: Record<Uid, Record<string, string[]>>;
        pending: boolean;
        unsaved: Record<Uid, 'field' | 'section'>;
        /** M172 (`R-d85d51d2`): one per failure, so the panel can re-announce a refusal identical to the last. */
        failures: number;
        /** M176 (`R-5554c526`): per question, the editor row of each rule its last save SENT — `validations.N` → row. */
        ruleRows: Record<Uid, number[]>;
    }>({ inFlight: 0, error: null, wrote: false, fieldErrors: {}, pending: false, unsaved: {}, failures: 0, ruleRows: {} });

    // M170 (`R-bfa3eb93`) — every edit the server has not confirmed, kept for this tab so a refresh puts it back. A
    // read-only builder (an archived form has no draft) edits nothing, so it keeps nothing. See `edit-journal.ts`.
    // M172: keyed by the FORM, so the edits of a page reloaded into a newer draft come back (see `edit-journal.ts`).
    const journal = props.draft === null ? null : editJournal(props.form.id, undefined, undefined, props.draft.id);

    // Per-BURST bookkeeping, deliberately plain closure variables rather than reactive state: nothing renders
    // from them, and a reactive flag flipping mid-burst would make the indicator flicker between two verdicts
    // on a single drain.
    let burstAttempted = false;
    let burstFailed = false;

    let queue: Promise<unknown> = Promise.resolve();

    function enqueue<T>(task: () => Promise<T>): Promise<T> {
        // A burst is the run of work from the queue going non-empty to draining. `queue.then(task, task)`
        // serializes, so tasks in one burst are strictly ordered ─ which makes the burst the smallest unit a
        // verdict can honestly cover. "Concurrent" here means "queued", never "overlapping".
        if (save.inFlight === 0) {
            burstAttempted = false;
            burstFailed = false;
        }
        save.inFlight++;

        const run = queue.then(task, task).finally(() => {
            save.inFlight--;
            if (save.inFlight > 0) return;

            // ⚠️ A BURST THAT WROTE NOTHING REACHES NO VERDICT. `commitFieldEdit` returns early when the
            // snapshots are equal and `commitReorder` when the order did not move ─ both still enqueue. Letting
            // those clear an error would mean dragging a field back where it started erased a real failure.
            // (`builderClient.test.ts` already pins that a no-op edit records no PATCH.)
            if (!burstAttempted) return;

            save.wrote = true;

            // Cleared only on POSITIVE evidence: everything this burst attempted, landed. This replaces the two
            // `saveError` clears that used to sit on the success path of persistField and persistSection, which
            // let a LATER success in the same burst erase an EARLIER row's failure.
            // ⚠️ M170 (`R-fdc743ab`) — AND NOTHING FROM AN EARLIER BURST IS STILL UNSAVED. The rule above stopped one
            // burst erasing its own failure and left the NEXT burst free to: a save of question A failed on the
            // network, a save of question B landed, and the toolbar said "All changes saved" over A's lost edit.
            if (!burstFailed && Object.keys(save.unsaved).length === 0) save.error = null;
        });

        queue = run.catch(() => undefined);
        return run;
    }

    /**
     * The builder's explicit save verdict.
     *
     * ⚠️ ONE SOURCE OF TRUTH. `saveError` below is a COMPUTED mirror of `save.error`, and this expression
     * tests `save.error` and `conflict` before it can reach 'saved' ─ so `saveState === 'saved'` implies the
     * alert is absent BY CONSTRUCTION, rather than by two writers agreeing to stay in step. A 409 counts as
     * 'failed' for the same reason: the server does not hold what is on screen, whatever the dialog says.
     */
    const saveState = computed<SaveState>(() => {
        // M170 (`R-bfa3eb93`): a change waiting out the debounce is not saved either — "All changes saved" there was
        // the sentence that let an author refresh away an edit the server never received.
        if (save.inFlight > 0 || save.pending) return 'saving';
        // A field still holding a refusal is a change the server does not have, whatever saved since (M128). One whose save
        // failed with no refusal to mark it — the network, an ended session — reads failed through `save.error`, which the
        // burst verdict above keeps while anything is unsaved (M170, `R-fdc743ab`); a second test of `save.unsaved` here
        // was measured redundant by mutation and removed.
        if (save.error !== null || conflict.value !== null || Object.keys(save.fieldErrors).length > 0) return 'failed';

        return save.wrote ? 'saved' : 'idle';
    });

    /** M170 — whether any edit failed to save in a way only sending it again can fix: what the alert's Retry offers. */
    const hasUnsaved = computed(() => superseded.value === null && Object.keys(save.unsaved).length > 0);

    // Read-only by design: the only writers are `guard()`, `reportFailure()` and the burst verdict above. The
    // narrowing from Ref to ComputedRef is itself the guarantee that nothing else can ever set it.
    const saveError = computed(() => save.error);

    /**
     * Per-field refusals, keyed by field uid (M128, `R-d001de0c`): the server's `{ errors }` map from the last
     * refused PATCH of that field, which `ConfigPanel` marks on the controls. ⚠️ KEYED BY UID AND CLEARED PER
     * FIELD, never at the burst verdict: `select()` flushes and then switches, so a refusal can land after
     * another question is selected, and a later success on THAT question must not erase this one's marks —
     * its refused value is still on screen and nothing has sent it again.
     */
    const saveFieldErrors = computed(() => save.fieldErrors);
    const saveRuleRows = computed(() => save.ruleRows);

    // ⚠️ M170 — A REQUEST IN FLIGHT, NOT `saveState === 'saving'`. The buttons this disables (Save to library, the
    // toolbar's) must stay usable while an edit only waits out its debounce: each sends that edit first.
    const saving = computed(() => save.inFlight > 0);
    const canUndo = computed(() => undoStack.value.length > 0);
    const canRedo = computed(() => redoStack.value.length > 0);

    /** The canvas model: the implicit ungrouped bucket first, then sections in order, each with its fields. */
    const groups = computed<CanvasGroup[]>(() => {
        const bySeq = (a: LocalField, b: LocalField) => a.sequence - b.sequence;
        const ungrouped = fields.value.filter((f) => f.form_section_id === null).slice().sort(bySeq);
        const ordered = sections.value.slice().sort((a, b) => a.sequence - b.sequence);
        return [
            { section: null, fields: ungrouped },
            ...ordered.map((section) => ({
                section,
                fields: fields.value.filter((f) => f.form_section_id === section.id).slice().sort(bySeq),
            })),
        ];
    });

    const selectedField = computed<LocalField | null>(() =>
        selection.value?.kind === 'field' ? findField(selection.value.uid) ?? null : null,
    );
    const selectedSection = computed<LocalSection | null>(() =>
        selection.value?.kind === 'section' ? findSection(selection.value.uid) ?? null : null,
    );

    // ── Lookups ───────────────────────────────────────────────────────────────
    function findField(uid: Uid): LocalField | undefined {
        return fields.value.find((f) => f.uid === uid);
    }
    function findSection(uid: Uid): LocalSection | undefined {
        return sections.value.find((s) => s.uid === uid);
    }

    /**
     * M240 — a section put back by a history step (an undone delete, a redone add or copy) is a NEW server row under the
     * same uid, while every entry recorded before holds its OLD id: an order snapshot names each question's section by id,
     * and so does a deleted question's restore. Without this, undoing a Move after such a step put its questions into a
     * section that no longer exists, and the server dropped them to the top level. `retiredSectionIds` remembers the id a
     * section had when it went; the step that brings it back records old id ⇒ new id.
     */
    const sectionAlias = new Map<string, string>();
    const retiredSectionIds = new Map<Uid, string>();

    function liveSectionId(id: string | null): string | null {
        let current = id;
        for (let hops = 0; current !== null && sectionAlias.has(current) && hops < 100; hops++) current = sectionAlias.get(current) ?? null;

        return current;
    }

    function noteSectionBack(uid: Uid, id: string): void {
        const old = retiredSectionIds.get(uid);
        if (old !== undefined && old !== id) sectionAlias.set(old, id);
        retiredSectionIds.delete(uid);
    }
    function nextSequence(): number {
        return fields.value.reduce((max, f) => Math.max(max, f.sequence), 0) + 1;
    }

    // ── Error-guarded request wrapper ───────────────────────────────────────────
    async function guard<T>(fn: () => Promise<BuilderResult<T>>, owner?: { uid: Uid }): Promise<BuilderResult<T> | null> {
        // Set BEFORE the await: this is what separates "the burst tried and everything landed" from "the burst
        // was a no-op", and a request that throws immediately must still count as an attempt.
        burstAttempted = true;

        // M172: a page known to be stale sends nothing more — each write would be refused again, and the journal already
        // holds every edit for the reload the dialog offers.
        if (superseded.value !== null) {
            burstFailed = true;
            return null;
        }

        try {
            return await fn();
        } catch (error) {
            if (error instanceof DraftSupersededError) {
                noteSuperseded(error);
                return null;
            }
            burstFailed = true;
            save.failures++;
            save.error =
                error instanceof BuilderRequestError ? error.message : 'Something went wrong saving your change.';
            // Only a field's own PATCH names an owner. Its marks describe THIS refusal: one without a map (a
            // network failure, a `FormException`) leaves none standing from an earlier one.
            if (owner !== undefined) {
                const map = error instanceof BuilderRequestError ? error.errors : {};
                if (Object.keys(map).length > 0) save.fieldErrors[owner.uid] = map;
                else delete save.fieldErrors[owner.uid];
            }
            return null;
        }
    }

    // ── Server helpers (low-level; NOT enqueued — always called inside an enqueued action) ──────
    // M177 (`D140`): `restore` says a history step is putting an existing question back — the server refuses an author ADDING a
    // retired type (Yes/No, Duration), and the undo of a delete re-creates one through this same route.
    async function createFieldServer(typeValue: string, sectionId: string | null, restore = false): Promise<ServerField | null> {
        const result = await guard(() =>
            client.post<ServerField>(`${base}/fields`, { field_type: typeValue, section_id: sectionId, ...(restore ? { restore: true } : {}) }),
        );
        return result && !result.conflict ? result.data : null;
    }

    /**
     * M176 (`R-c4802b60`) — note a payload as sent, and answer what was sent BEFORE it since the last confirmed save. Bounded:
     * a row whose saves have failed for an hour is not one whose oldest attempt is what the server holds.
     */
    function noteSent(uid: Uid, sent: Record<string, unknown>): Record<string, unknown>[] {
        const earlier = sentSinceHeld.get(uid) ?? [];
        sentSinceHeld.set(uid, [...earlier, sent].slice(-10));
        return earlier;
    }

    function isEarlierSend(earlier: Record<string, unknown>[], current: Record<string, unknown>): boolean {
        return earlier.some((other) => samePayload(current, other));
    }

    /** True once the server holds the field as it is on screen — false on a refusal, a failure or a 409 (M155). */
    async function persistField(uid: Uid, resent = false): Promise<boolean> {
        const field = findField(uid);
        if (!field) return false;
        ownCarried.delete(uid);
        const sentSnapshot = fieldSnapshot(field); // M242: what the row held when sent, for a carried own text to replace
        const sent = fieldPayload(field);
        const earlier = noteSent(uid, sent);
        // M176 (`R-5554c526`): which editor row each sent rule is, so a refusal of `validations.N` names the row on screen.
        save.ruleRows[uid] = field.validations.flatMap((rule, row) => (isUnfinishedRule(rule) ? [] : [row]));
        // M188 (`R-3894369d`): a Put back's save names the history entry it restores — on the request only, never in `sent`,
        // which every comparison below reads.
        const putBackOf = putBacks.get(uid);
        const body = putBackOf === undefined ? sent : { ...sent, put_back_of: putBackOf };
        const result = await guard(() => client.patch<ServerField & { carried?: CarriedReply }>(`${base}/fields/${field.id}`, body), { uid });
        if (!result) return false;
        // M170 — a 409 whose question already holds exactly this edit is not a conflict. It is how the put-back after a
        // refresh meets the save sent as the page went, when that save landed after the server rendered the reload: the
        // token moved, the content did not. Take the token and say saved; a dialog asking "mine or theirs" between two
        // identical sides would be noise. ⚠️ Compared with what THIS REQUEST SENT, never with the field as it is now:
        // measured in a real browser, the author had typed the next setting while the request was out, so "now" never
        // matched, a conflict was raised over nothing, and the next save went at a token already spent.
        if (result.conflict && samePayload(fieldPayload(result.current as unknown as LocalField), sent)) {
            field.version = result.current.version;
            sentSinceHeld.delete(uid);
            delete save.fieldErrors[uid];
            return true;
        }
        // M176 (`R-c4802b60`) — the server holds an EARLIER save of this page, whose reply never came back, and the author has
        // typed on since. That is this page's own write, not someone else's: take its token and send the newer edit, once.
        if (result.conflict && !resent && isEarlierSend(earlier, fieldPayload(result.current as unknown as LocalField))) {
            field.version = result.current.version;
            return persistField(uid, true);
        }
        if (result.conflict) {
            raiseConflict({ kind: 'field', uid, mine: clone(field), theirs: result.current }, field.id);
            return false;
        }
        field.version = result.data.version;
        sentSinceHeld.delete(uid);
        delete save.fieldErrors[uid]; // the server holds this field now: its marks are answered
        adoptKeptKey(uid, field, String(sent.key), result.data.key);
        takeCarried(uid, sentSnapshot, result.data.carried);
        return true;
    }

    /**
     * M172 (`R-733eff09`, `D132`) — the server keeps a free key (`{key}_2` …) when the one sent is another row's; a clash is
     * never refused. The screen takes the kept key unless the author has typed on since, the panel says so, and every rule
     * of another question that compared with the row's previous key now names the kept one (the key half of `R-9ea69e29`).
     */
    function adoptKeptKey(uid: Uid, row: LocalField | LocalSection, sentKey: string, keptKey: string): void {
        if (keptKey !== sentKey) {
            keyNotices.value[uid] = { wanted: sentKey, kept: keptKey };
            if (row.key === sentKey) row.key = keptKey;
        } else {
            delete keyNotices.value[uid];
        }
        const previous = (baselines.get(uid) as { key?: string } | undefined)?.key;
        if ('validations' in row && previous !== undefined && previous !== keptKey) {
            repointRules(uid, previous, keptKey);
        }
    }

    /**
     * M242 (`R-ade0b598`) — a rename's reply carries every row whose TEXT named the old key, rewritten by the server: a
     * condition, a formula, a piped label, a custom rule, the "Other, please specify" pair (M177's `repointOtherPair()`,
     * which re-saved the partner from here, is gone: the server's carry covers both halves, and that re-save would now
     * meet a token the carry moved). Each row is taken in place, token and all, so the author's next save of it is not a
     * conflict. A row the author has typed into since its last save keeps every setting they changed and takes the rest.
     * The saved row's own carried text is kept for the commit that sent it (`ownCarried`).
     */
    function takeCarried(uid: Uid, sentSnapshot: FieldSnapshot | SectionSnapshot, carried: CarriedReply | undefined): void {
        if (carried === undefined) {
            delete carryNotices.value[uid];
            return;
        }
        let others = { fields: 0, sections: 0 };
        for (const row of carried.fields) {
            const local = fields.value.find((f) => f.id === row.id);
            if (!local) continue;
            if (local.uid === uid) {
                ownCarried.set(uid, takeOwnText(local, sentSnapshot, fieldSnapshot({ ...clone(row), uid } as LocalField)));
                continue;
            }
            takeCarriedRow(local, row, 'field');
            others = { ...others, fields: others.fields + 1 };
        }
        for (const row of carried.sections) {
            const local = sections.value.find((s) => s.id === row.id);
            if (!local) continue;
            if (local.uid === uid) {
                ownCarried.set(uid, takeOwnText(local, sentSnapshot, sectionSnapshot({ ...clone(row), uid } as LocalSection)));
                continue;
            }
            takeCarriedRow(local, row, 'section');
            others = { ...others, sections: others.sections + 1 };
        }
        carryNotices.value[uid] = { from: carried.from, to: carried.to, ...others, unread: carried.unread, confirmation: carried.confirmation };
        if (carried.confirmation === 'carried') confirmationCarried.value++;
    }

    /** M242 — one OTHER row a rename rewrote: taken whole, or setting by setting where the author has typed since. */
    function takeCarriedRow(local: LocalField | LocalSection, row: ServerField | ServerSection, kind: 'field' | 'section'): void {
        const snap = (r: LocalField | LocalSection) => (kind === 'field' ? fieldSnapshot(r as LocalField) : sectionSnapshot(r as LocalSection));
        const base = baselines.get(local.uid);
        const mine = snap(local) as unknown as Record<string, unknown>;
        if (base === undefined || snapshotsEqual(mine, base)) {
            Object.assign(local, { ...clone(row), uid: local.uid });
            baselines.set(local.uid, snap(local));
            return;
        }
        const server = snap({ ...clone(row), uid: local.uid } as LocalField | LocalSection) as unknown as Record<string, unknown>;
        const held = base as unknown as Record<string, unknown>;
        for (const setting of Object.keys(server)) {
            if (snapshotsEqual(mine[setting], held[setting])) (local as unknown as Record<string, unknown>)[setting] = clone(server[setting]);
        }
        local.version = row.version;
        baselines.set(local.uid, server as unknown as FieldSnapshot | SectionSnapshot);
        remember(local.uid, kind); // its kept edit is now based on the token the carry gave it
    }

    /** M242 — the saved row's own carried text, taken where the author has not typed since it was sent; returns what the server holds. */
    function takeOwnText<S extends FieldSnapshot | SectionSnapshot>(local: LocalField | LocalSection, sentSnapshot: S, server: S): S {
        const sentValues = sentSnapshot as unknown as Record<string, unknown>;
        const serverValues = server as unknown as Record<string, unknown>;
        const now = (('validations' in local ? fieldSnapshot(local as LocalField) : sectionSnapshot(local as LocalSection)) as unknown) as Record<string, unknown>;
        for (const setting of Object.keys(serverValues)) {
            if (snapshotsEqual(now[setting], sentValues[setting])) (local as unknown as Record<string, unknown>)[setting] = clone(serverValues[setting]);
        }
        return server;
    }

    /** M242 — the history line of an edit whose rename carried into other rows: "Edit Age and 3 that named its key". */
    function carriedLabel(label: string, uid: Uid): string {
        const notice = carryNotices.value[uid];
        const count = notice ? notice.fields + notice.sections : 0;
        return count === 0 ? label : `${label} and ${count} that named its key`;
    }

    /**
     * M172 (the key half of `R-9ea69e29`) — a question's key moved on the server: every OTHER question's rule comparing with
     * it names the new key, on screen and in its baseline. The server stores those rules by id, so it already agrees; what
     * was stale is the key the next save of those questions would send, which then resolved to no question at all.
     */
    function repointRules(uid: Uid, oldKey: string, newKey: string): void {
        for (const other of fields.value) {
            if (other.uid === uid) continue;
            const base = baselines.get(other.uid) as FieldSnapshot | undefined;
            for (const rules of [other.validations, base?.validations ?? []]) {
                rules.forEach((rule) => {
                    if (rule.related_field_key === oldKey) rule.related_field_key = newKey;
                });
            }
        }
    }

    async function deleteFieldServer(uid: Uid): Promise<boolean> {
        const field = findField(uid);
        if (!field) return false;
        const result = await guard(() => client.delete(`${base}/fields/${field.id}`));
        if (!result) return false;
        removeFieldLocal(uid);
        delete save.fieldErrors[uid]; // a deleted question has nothing left to mark
        return true;
    }

    /** Recreate a previously-deleted (or redo-of-add) field under the SAME uid — new server id, restored content. */
    async function restoreFieldServer(
        uid: Uid,
        typeValue: string,
        sectionId: string | null,
        snap: FieldSnapshot,
        sequence: number,
    ): Promise<void> {
        const liveSection = liveSectionId(sectionId); // M240: the section may have been put back under a new id since
        const created = await createFieldServer(typeValue, liveSection, true);
        if (!created) return;
        const local: LocalField = { ...created, uid };
        applyFieldSnapshot(local, snap);
        local.sequence = sequence;
        local.form_section_id = liveSection;
        fields.value.push(local);
        await persistField(uid);
        await persistOrder();
        baselines.set(uid, fieldSnapshot(local));
        selection.value = { kind: 'field', uid };
    }

    /** True once the server holds the section as it is on screen — false on a refusal, a failure or a 409 (M155). */
    async function persistSection(uid: Uid, resent = false): Promise<boolean> {
        const section = findSection(uid);
        if (!section) return false;
        ownCarried.delete(uid);
        const sentSnapshot = sectionSnapshot(section); // M242: as `persistField()`
        const sent = sectionPayload(section);
        const earlier = noteSent(uid, sent);
        // M281 (`R-ed3b1699`): as `persistField()` — a Put back's save names the history entry it restores, on the request
        // only, never in `sent`.
        const putBackOf = sectionPutBacks.get(uid);
        const body = putBackOf === undefined ? sent : { ...sent, put_back_of: putBackOf };
        const result = await guard(() => client.patch<ServerSection & { carried?: CarriedReply }>(`${base}/sections/${section.id}`, body));
        if (!result) return false;
        if (result.conflict && samePayload(sectionPayload(result.current as unknown as LocalSection), sent)) {
            section.version = result.current.version; // M170: as `persistField()` — the same edit, landed twice
            sentSinceHeld.delete(uid);
            return true;
        }
        if (result.conflict && !resent && isEarlierSend(earlier, sectionPayload(result.current as unknown as LocalSection))) {
            section.version = result.current.version; // M176: as `persistField()` — this page's own landed write
            return persistSection(uid, true);
        }
        if (result.conflict) {
            raiseConflict({ kind: 'section', uid, mine: clone(section), theirs: result.current }, section.id);
            return false;
        }
        section.version = result.data.version;
        sentSinceHeld.delete(uid);
        adoptKeptKey(uid, section, String(sent.key), result.data.key); // M172: as `persistField()`
        takeCarried(uid, sentSnapshot, result.data.carried); // M242: a section's key is named too (`count(${roster})`)
        return true;
    }

    /**
     * `fieldUids` — M240: questions of this section deleted WITH it, in the same request (the undo of a section copy). Every
     * other question of the section is ungrouped, as before.
     */
    async function deleteSectionServer(uid: Uid, fieldUids: Uid[] = []): Promise<boolean> {
        const section = findSection(uid);
        if (!section) return false;
        const going = fieldUids
            .map((fieldUid) => findField(fieldUid))
            .filter((field): field is LocalField => field !== undefined && field.form_section_id === section.id);
        const body = going.length === 0 ? undefined : { field_ids: going.map((field) => field.id) };
        const result = await guard(() => client.delete(`${base}/sections/${section.id}`, body));
        if (!result) return false;
        for (const field of going) {
            dropRulesComparingWith(field.key); // the server's foreign key took them, as for a deleted question
            removeFieldLocal(field.uid);
            delete save.fieldErrors[field.uid];
        }
        // The FK is ON DELETE SET NULL — its fields become ungrouped (mirror that locally).
        fields.value.forEach((f) => {
            if (f.form_section_id === section.id) f.form_section_id = null;
        });
        sections.value = sections.value.filter((s) => s.uid !== uid);
        if (selection.value?.kind === 'section' && selection.value.uid === uid) selection.value = null;
        retiredSectionIds.set(uid, section.id); // M240: so the step that puts it back can say which id it replaces
        forget(uid, 'section', section.id); // M170: a deleted section has no edit left to put back or retry
        return true;
    }

    async function restoreSectionServer(
        uid: Uid,
        snap: SectionSnapshot,
        sequence: number,
        ownedFieldUids: Uid[],
    ): Promise<void> {
        const result = await guard(() => client.post<ServerSection>(`${base}/sections`));
        if (!result || result.conflict) return;
        const local: LocalSection = { ...result.data, uid };
        applySectionSnapshot(local, snap);
        local.sequence = sequence;
        noteSectionBack(uid, local.id);
        sections.value.push(local);
        await persistSection(uid);
        // Re-adopt the fields the section owned before it was deleted.
        ownedFieldUids.forEach((fieldUid) => {
            const field = findField(fieldUid);
            if (field) field.form_section_id = local.id;
        });
        await persistOrder();
        baselines.set(uid, sectionSnapshot(local));
        selection.value = { kind: 'section', uid };
    }

    async function persistOrder(): Promise<void> {
        await guard(() =>
            client.post(`${base}/reorder`, {
                sections: sections.value.map((s) => ({ id: s.id, sequence: s.sequence })),
                fields: fields.value.map((f) => ({
                    id: f.id,
                    form_section_id: f.form_section_id,
                    sequence: f.sequence,
                    section_sequence: f.section_sequence,
                })),
            }),
        );
    }

    // ── History ─────────────────────────────────────────────────────────────────
    function pushHistory(label: string, undo: () => Promise<void>, redo: () => Promise<void>): void {
        undoStack.value.push({ label, undo, redo });
        redoStack.value = [];
    }

    /**
     * M271 (`R-7b52d58b`, `D241`) — what the next Undo and the next Redo would reverse: the label of the entry on top of
     * each stack. The toolbar puts it in each button's hover title and gives it to each as its description. Null when there
     * is nothing to reverse. Every entry has carried a label since D4a; until this, nothing read one. (`M242` had added the
     * same `undoLabel` for a key rename's label, "Edit Age and 3 that named its key"; the two were one at the merge point.)
     */
    const undoLabel = computed(() => undoStack.value[undoStack.value.length - 1]?.label ?? null);
    const redoLabel = computed(() => redoStack.value[redoStack.value.length - 1]?.label ?? null);

    /**
     * M271 — what the last press reversed, for the toolbar's polite status ("Undone: Edit Age"). Set only by a step that
     * took: one that failed is already reported by its own alert (`reportFailure()`), and saying "Undone" beside it would be
     * false. `seq` is new on every press, so the page can replace the node it reads: a live region speaks a CHANGE, and
     * undoing two "Edit Age" entries in turn writes the same words twice.
     */
    const historyNotice = ref<{ text: string; seq: number } | null>(null);
    let historyNoticeSeq = 0;
    function announceHistory(verb: 'Undone' | 'Redone', label: string): void {
        historyNotice.value = { text: `${verb}: ${label}`, seq: ++historyNoticeSeq };
    }

    function undo(): Promise<void> {
        return enqueue(async () => {
            const entry = undoStack.value.pop();
            if (!entry) return;
            const outcome = await runHistory(entry.undo);
            if (outcome !== 'dropped') (outcome === 'done' ? redoStack : undoStack).value.push(entry);
            if (outcome === 'done') announceHistory('Undone', entry.label);
        });
    }

    function redo(): Promise<void> {
        return enqueue(async () => {
            const entry = redoStack.value.pop();
            if (!entry) return;
            const outcome = await runHistory(entry.redo);
            if (outcome !== 'dropped') (outcome === 'done' ? undoStack : redoStack).value.push(entry);
            if (outcome === 'done') announceHistory('Redone', entry.label);
        });
    }

    // ── Public actions (each enqueued) ──────────────────────────────────────────
    /**
     * `index` — M176 (`R-5354b4b9`): the place in the section the author asked for ("Add a question here" at a page's end in
     * Preview). The server appends a new question after every other one in the draft, so the store places it and saves the
     * order once, only when that moved anything. Part of the add: one undo entry, and redo restores the order it held.
     */
    function addField(typeValue: string, sectionId: string | null = null, index?: number): Promise<void> {
        return enqueue(async () => {
            const created = await createFieldServer(typeValue, sectionId);
            if (!created) return;
            const local = toLocalField(created);
            fields.value.push(local);
            if (index !== undefined) {
                // The ARRANGEMENT, not the numbers: `placeField()` renumbers every sequence from 0, which is no move.
                const arrangement = () => JSON.stringify(groups.value.map((group) => group.fields.map((f) => f.uid)));
                const before = arrangement();
                placeField(local.uid, sectionId, index);
                if (arrangement() !== before) await persistOrder();
            }
            // M125 — the palette added "Text"/"Number", so the question says that rather than "Short text". Saved
            // before the baseline and the snapshot are taken, so the add stays ONE undo entry and redo replays it.
            const seeded = variantLabelOf(props.palette, typeValue);
            if (seeded !== null && local.label !== seeded) {
                local.label = seeded;
                await persistField(local.uid);
            }
            baselines.set(local.uid, fieldSnapshot(local));
            selection.value = { kind: 'field', uid: local.uid };

            const uid = local.uid;
            const snap = fieldSnapshot(local);
            const seq = local.sequence;
            pushHistory(
                `Add ${local.label}`,
                async () => {
                    await deleteFieldServer(uid);
                },
                async () => {
                    await restoreFieldServer(uid, typeValue, sectionId, snap, seq);
                },
            );
        });
    }

    function deleteField(uid: Uid): Promise<void> {
        return enqueue(async () => {
            const field = findField(uid);
            if (!field) return;
            const snap = fieldSnapshot(field);
            const type = field.field_type;
            const sectionId = field.form_section_id;
            const seq = field.sequence;
            if (!(await deleteFieldServer(uid))) return;
            // M172 (the delete half of `R-9ea69e29`): every other question's rule comparing with this one went with it on the
            // server (its foreign key cascades). The screen drops them too — kept, the next save of those questions sent each
            // back comparing with nothing — and the undo entry names them and brings them back.
            let cleared = dropRulesComparingWith(snap.key);
            pushHistory(
                cleared.length === 0 ? `Delete ${snap.label}` : `Delete ${snap.label} and ${ruleCount(cleared)} that compared with it`,
                async () => {
                    await restoreFieldServer(uid, type, sectionId, snap, seq);
                    await restoreRules(cleared);
                },
                async () => {
                    if (await deleteFieldServer(uid)) cleared = dropRulesComparingWith(snap.key);
                },
            );
        });
    }

    type ClearedRules = { uid: Uid; rules: LocalField['validations'] }[];

    /** M172 — take every other question's rule naming `key` off the screen and out of its baseline; the server has. */
    function dropRulesComparingWith(key: string): ClearedRules {
        const cleared: ClearedRules = [];
        for (const other of fields.value) {
            const dropped = other.validations.filter((rule) => rule.related_field_key === key);
            if (dropped.length === 0) continue;
            cleared.push({ uid: other.uid, rules: clone(dropped) });
            other.validations = other.validations.filter((rule) => rule.related_field_key !== key);
            const base = baselines.get(other.uid) as FieldSnapshot | undefined;
            if (base) base.validations = base.validations.filter((rule) => rule.related_field_key !== key);
        }

        return cleared;
    }

    /** M172 — an undone delete puts the rules it took back, and saves each question that held one. */
    async function restoreRules(cleared: ClearedRules): Promise<void> {
        for (const { uid, rules } of cleared) {
            const other = findField(uid);
            if (!other) continue;
            other.validations = [...other.validations, ...clone(rules)];
            if (await persistField(uid)) baselines.set(uid, fieldSnapshot(other));
        }
    }

    function ruleCount(cleared: ClearedRules): string {
        const count = cleared.reduce((sum, entry) => sum + entry.rules.length, 0);

        return count === 1 ? '1 rule' : `${count} rules`;
    }

    /**
     * M172 (`R-a44638b6`, `D133`) — how many responses, in any version, hold an answer to this question: the number the
     * delete dialog states. Zero without asking when the form was never published, since no response can hold one. A
     * READ — no burst bookkeeping, so it never moves the save verdict. Null when it could not be read: the dialog then
     * says answers may exist, rather than the delete going through unexplained.
     */
    async function answersFor(uid: Uid): Promise<number | null> {
        const field = findField(uid);
        if (!field) return 0;
        if (!props.share.is_published && (props.draft?.version_number ?? 1) <= 1) return 0;
        try {
            const result = await client.get<{ responses: number }>(`${base}/fields/${field.id}/answers`);

            return result.conflict ? null : result.data.responses;
        } catch {
            return null;
        }
    }

    // ── A question's history (M188, `R-3894369d`, `D167`, `D168`) ─────────────────────────
    /** The history entry the next save of a question restores — sent once, with that save ({@link putBack}). */
    const putBacks = new Map<Uid, string>();

    /**
     * One page of a question's history, newest first (`?before` for the next). A READ — no burst bookkeeping, so it never
     * moves the save verdict — and null when it could not be read: the History tab says so.
     */
    async function historyFor(uid: Uid, before: string | null = null): Promise<FieldHistoryPage | null> {
        const field = findField(uid);
        if (!field) return null;
        try {
            const query = before === null ? '' : `?before=${encodeURIComponent(before)}`;
            const result = await client.get<FieldHistoryPage>(`${base}/fields/${field.id}/history${query}`);

            return result.conflict ? null : result.data;
        } catch {
            return null;
        }
    }

    /**
     * Put an earlier change back (`D167`): every setting the entry changed returns to its value before it, saved as an
     * ORDINARY edit — one PATCH and one "Edit …" undo entry, through the same commit the settings pane uses, so a 409 and a
     * refusal behave as they do there. True once the server holds it.
     *
     * ⛔ THE COMMIT READS THE QUESTION INSIDE ITS QUEUED TASK (`commitFieldEdit`), so an edit still debouncing would be
     * swept into this one's entry, and this one into nothing. `whenIdle()` flushes it and drains the queue FIRST — the
     * pending edit is its own entry — and only then are the earlier values set.
     */
    async function putBack(uid: Uid, changes: readonly FieldHistoryChange[], entryId: string): Promise<boolean> {
        await whenIdle();
        const field = findField(uid);
        if (!field || conflict.value) return false;
        for (const change of changes) applyHistoryValue(field, change.setting, change.before);
        putBacks.set(uid, entryId);
        touch(uid, 'field');
        await whenIdle();
        putBacks.delete(uid);

        return !conflict.value && save.fieldErrors[uid] === undefined;
    }

    // ── A section's history (M281, `R-ed3b1699`) ─────────────────────────────────────────
    /** The history entry the next save of a section restores — sent once, with that save ({@link putBackSection}). */
    const sectionPutBacks = new Map<Uid, string>();

    /** {@link historyFor} for a section: one page of its history, newest first, or null when it could not be read. */
    async function sectionHistoryFor(uid: Uid, before: string | null = null): Promise<SectionHistoryPage | null> {
        const section = findSection(uid);
        if (!section) return null;
        try {
            const query = before === null ? '' : `?before=${encodeURIComponent(before)}`;
            const result = await client.get<SectionHistoryPage>(`${base}/sections/${section.id}/history${query}`);

            return result.conflict ? null : result.data;
        } catch {
            return null;
        }
    }

    /**
     * {@link putBack} for a section: every setting the entry changed returns to its value before it, saved as an ORDINARY
     * edit through {@link commitSectionEdit} — one PATCH and one "Edit section …" undo entry — so a 409 and a refusal behave
     * as they do from the settings pane. True once the server holds it.
     */
    async function putBackSection(uid: Uid, changes: readonly FieldHistoryChange[], entryId: string): Promise<boolean> {
        await whenIdle();
        const section = findSection(uid);
        if (!section || conflict.value) return false;
        for (const change of changes) (section as unknown as Record<string, unknown>)[change.setting] = clone(change.before);
        sectionPutBacks.set(uid, entryId);
        touch(uid, 'section');
        await whenIdle();
        sectionPutBacks.delete(uid);

        // A section's PATCH names no owner (`guard`), so a refusal is never in `fieldErrors`: `settled` records it in `unsaved`.
        return !conflict.value && save.unsaved[uid] === undefined;
    }

    // ── "Other, please specify" (M177, `R-71509975`) ────────────────────────────────
    /**
     * One call makes the `other` choice and the Please specify question; the store places the question right after the
     * choice question and saves the order — the add-here shape (M176), so the pair is ONE undo entry. The choice question
     * is adopted from the reply: its config moved, so its token did. `childUid` keeps the question's identity on screen
     * across an undo and a redo, as every restored row's does.
     */
    async function addOtherSpecifyServer(uid: Uid, childUid?: Uid): Promise<Uid | null> {
        const field = findField(uid);
        if (!field) return null;
        const result = await guard(() => client.post<{ parent: ServerField; child: ServerField }>(`${base}/fields/${field.id}/other-specify`));
        if (!result || result.conflict) return null;
        adoptField(field, result.data.parent);
        const child: LocalField = { ...clone(result.data.child), uid: childUid ?? nextUid() };
        fields.value.push(child);
        baselines.set(child.uid, fieldSnapshot(child));
        const group = groups.value.find((g) => (g.section?.id ?? null) === field.form_section_id);
        placeField(child.uid, field.form_section_id, (group?.fields.findIndex((f) => f.uid === uid) ?? -1) + 1);
        await persistOrder();

        return child.uid;
    }

    async function removeOtherSpecifyServer(uid: Uid): Promise<boolean> {
        const field = findField(uid);
        if (!field) return false;
        const childKey = field.config.other_specify_key;
        const result = await guard(() => client.delete<{ parent: ServerField }>(`${base}/fields/${field.id}/other-specify`));
        if (!result || result.conflict) return false;
        adoptField(field, result.data.parent);
        const child = fields.value.find((f) => f.key === childKey);
        if (child) removeFieldLocal(child.uid);

        return true;
    }

    function addOtherSpecify(uid: Uid): Promise<void> {
        flushCommit(); // the reply replaces the choice question: an edit a keystroke ago must land first
        return enqueue(async () => {
            const childUid = await addOtherSpecifyServer(uid);
            if (childUid === null) return;
            pushHistory(
                'Add Other, please specify',
                async () => {
                    await removeOtherSpecifyServer(uid);
                },
                async () => {
                    await addOtherSpecifyServer(uid, childUid);
                },
            );
        });
    }

    function removeOtherSpecify(uid: Uid): Promise<void> {
        flushCommit();
        return enqueue(async () => {
            const field = findField(uid);
            if (!field) return;
            const childUid = fields.value.find((f) => f.key === field.config.other_specify_key)?.uid;
            if (!(await removeOtherSpecifyServer(uid))) return;
            pushHistory(
                'Remove Other, please specify',
                async () => {
                    await addOtherSpecifyServer(uid, childUid);
                },
                async () => {
                    await removeOtherSpecifyServer(uid);
                },
            );
        });
    }

    // ── Copies (M240, `builder-copy-section`, `D224`, `D225`) ─────────────────────────────────────
    // One server engine for three ways in — a question's Duplicate, Duplicate on ticked questions, Duplicate section. The
    // server gives the copies their keys (counting up), re-points every link between the copied rows, PLACES them and
    // answers with the whole order, which is applied as it stands: saving it back would log "Moved" for questions nobody
    // moved. Each copy is ONE request and ONE undo entry, and its undo is one request too.

    /** Adopt a copy's reply: the section and every copy (under the uids a redo reuses, else new ones), then the order. */
    async function copyServer(request: () => Promise<BuilderResult<CopyReply>>, reuse?: CopyMade): Promise<CopyMade | null> {
        const result = await guard(request);
        if (!result || result.conflict) return null;
        const reply = result.data;
        let sectionUid: Uid | null = null;
        if (reply.section !== null) {
            sectionUid = reuse?.sectionUid ?? nextUid();
            noteSectionBack(sectionUid, reply.section.id);
            const local: LocalSection = { ...clone(reply.section), uid: sectionUid };
            sections.value.push(local);
            baselines.set(sectionUid, sectionSnapshot(local));
        }
        const copyUids = reply.copies.map(({ field }, i) => {
            const local: LocalField = { ...clone(field), uid: reuse?.copyUids[i] ?? nextUid() };
            fields.value.push(local);
            baselines.set(local.uid, fieldSnapshot(local));

            return local.uid;
        });
        applyServerOrder(reply.order);

        return { sectionUid, copyUids };
    }

    /** Copy questions where they stand. A redo whose source is gone can never apply, so it is dropped, not retried. */
    async function copyFieldsServer(sourceUids: Uid[], reuse?: CopyMade): Promise<CopyMade | null> {
        const sources = sourceUids.map((uid) => findField(uid));
        if (sources.some((source) => source === undefined)) {
            if (reuse !== undefined) throw new StaleHistoryStep(COPY_SOURCE_GONE);
            return null;
        }

        return copyServer(
            () => client.post<CopyReply>(`${base}/fields/duplicate`, { field_ids: sources.map((source) => (source as LocalField).id) }),
            reuse,
        );
    }

    async function copySectionServer(sourceUid: Uid, reuse?: CopyMade): Promise<CopyMade | null> {
        const section = findSection(sourceUid);
        if (section === undefined) {
            if (reuse !== undefined) throw new StaleHistoryStep(COPY_SOURCE_GONE);
            return null;
        }

        return copyServer(() => client.post<CopyReply>(`${base}/sections/${section.id}/duplicate`), reuse);
    }

    /**
     * Undo a copy in ONE request — the section with the copies named, or the copies alone — so a 140-question copy cannot
     * stop halfway. A copy no longer on screen is skipped, which makes a retry safe; a failure keeps the entry for one.
     */
    async function removeCopiesServer(made: CopyMade): Promise<void> {
        if (made.sectionUid !== null) {
            if (findSection(made.sectionUid) === undefined) return;
            if (!(await deleteSectionServer(made.sectionUid, made.copyUids))) {
                throw new HistoryStepFailed(`${COPY_UNDO_FAILED} ${save.error ?? ''}`.trim());
            }

            return;
        }
        const live = made.copyUids.map((uid) => findField(uid)).filter((field): field is LocalField => field !== undefined);
        if (live.length === 0) return;
        const result = await guard(() => client.post(`${base}/fields/delete-many`, { field_ids: live.map((field) => field.id) }));
        if (result === null) throw new HistoryStepFailed(`${COPY_UNDO_FAILED} ${save.error ?? ''}`.trim());
        for (const field of live) {
            dropRulesComparingWith(field.key);
            removeFieldLocal(field.uid);
            delete save.fieldErrors[field.uid];
        }
    }

    /** One copy as one undo entry: undo removes what it made, redo makes it again under the same uids. */
    function pushCopyHistory(label: string, made: CopyMade, again: (reuse: CopyMade) => Promise<CopyMade | null>): void {
        let current = made;
        pushHistory(
            label,
            async () => {
                await removeCopiesServer(current);
            },
            async () => {
                const remade = await again(current);
                if (remade === null) throw new HistoryStepFailed(`${COPY_REDO_FAILED} ${save.error ?? ''}`.trim());
                current = remade;
            },
        );
    }

    /**
     * A question's Duplicate: the copy lands right below it, its key counting up, and is selected. The copy is made from the
     * question AS STORED, so an edit still waiting out its debounce is sent first (it used not to be, and was missing).
     */
    function duplicateField(uid: Uid): Promise<void> {
        flushCommit();
        return enqueue(async () => {
            const field = findField(uid);
            if (!field) return;
            const made = await copyFieldsServer([uid]);
            if (made === null) return;
            selection.value = { kind: 'field', uid: made.copyUids[0] };
            pushCopyHistory(`Duplicate ${field.label}`, made, (reuse) => copyFieldsServer([uid], reuse));
        });
    }

    /**
     * Duplicate on ticked questions (`D224`): each copy right after the last ticked question of its section, in the order on
     * screen, every link between the ticked questions pointing at the copies. The ticks move to the copies — the next step
     * is usually to move or edit them — and the selection stays.
     */
    function duplicateFields(uids: Uid[]): Promise<void> {
        flushCommit();
        return enqueue(async () => {
            const wanted = new Set(uids);
            const sourceUids = flattenedFields().filter((field) => wanted.has(field.uid)).map((field) => field.uid);
            if (sourceUids.length === 0) return;
            const label =
                sourceUids.length === 1 ? `Duplicate ${findField(sourceUids[0])?.label ?? 'a question'}` : `Duplicate ${sourceUids.length} questions`;
            const made = await copyFieldsServer(sourceUids);
            if (made === null) return;
            checked.value = new Set(made.copyUids);
            checkAnchor = null;
            pushCopyHistory(label, made, (reuse) => copyFieldsServer(sourceUids, reuse));
        });
    }

    /** Duplicate section (`D224`): the copy lands right after its source, with every question in it, and is selected. */
    function duplicateSection(uid: Uid): Promise<void> {
        flushCommit();
        return enqueue(async () => {
            const section = findSection(uid);
            if (!section) return;
            const made = await copySectionServer(uid);
            if (made === null || made.sectionUid === null) return;
            selection.value = { kind: 'section', uid: made.sectionUid };
            pushCopyHistory(`Duplicate section “${section.label}”`, made, (reuse) => copySectionServer(uid, reuse));
        });
    }

    // ── Question library (Increment G9b) ────────────────────────────────────────
    /** Insert a library question into the current draft — server materializes it; merge exactly like duplicate. */
    function insertFromLibrary(itemId: string, sectionId: string | null = null): Promise<void> {
        return enqueue(async () => {
            const result = await guard(() =>
                client.post<ServerField>(`${base}/fields/from-library`, {
                    library_item_id: itemId,
                    section_id: sectionId,
                }),
            );
            if (!result || result.conflict) return;
            const local = toLocalField(result.data);
            fields.value.push(local);
            baselines.set(local.uid, fieldSnapshot(local));
            selection.value = { kind: 'field', uid: local.uid };

            // Reflect the server-side usage bump locally so the picker's "popular" order stays honest.
            const item = library.value.find((i) => i.id === itemId);
            if (item) item.usage_count += 1;

            const newUid = local.uid;
            const snap = fieldSnapshot(local);
            const seq = local.sequence;
            const secId = local.form_section_id;
            const type = local.field_type;
            pushHistory(
                `Add ${local.label}`,
                async () => {
                    await deleteFieldServer(newUid);
                },
                async () => {
                    await restoreFieldServer(newUid, type, secId, snap, seq);
                },
            );
        });
    }

    /** Save the given field to the tenant's library (one-click: no name prompt; server names it from the label). */
    function saveFieldToLibrary(uid: Uid): Promise<void> {
        // M170 (`R-4d50e3c8`): the server copies the question AS STORED, so an edit still waiting out its debounce is
        // queued ahead of the copy rather than after it.
        flushCommit();
        return enqueue(async () => {
            const field = findField(uid);
            if (!field) return;
            const result = await guard(() =>
                client.post<LibraryItem>(`${base}/fields/${field.id}/save-to-library`, {}),
            );
            if (!result || result.conflict) return;
            // Prepend the new item (dedupe by id in case of a double-submit); surface the transient confirmation.
            library.value = [result.data, ...library.value.filter((i) => i.id !== result.data.id)];
            librarySaved.value = result.data.name;
        });
    }

    /** Refetch the picker list (cross-session freshness; the builder's fetch sidecar's only GET). */
    function refreshLibrary(): Promise<void> {
        return enqueue(async () => {
            const result = await guard(() => client.get<LibraryItem[]>(`${base}/library-items`));
            if (!result || result.conflict) return;
            library.value = result.data;
        });
    }

    function addSection(): Promise<void> {
        return enqueue(async () => {
            const result = await guard(() => client.post<ServerSection>(`${base}/sections`));
            if (!result || result.conflict) return;
            const local = toLocalSection(result.data);
            sections.value.push(local);
            baselines.set(local.uid, sectionSnapshot(local));
            selection.value = { kind: 'section', uid: local.uid };

            const uid = local.uid;
            const snap = sectionSnapshot(local);
            const seq = local.sequence;
            pushHistory(
                'Add section',
                async () => {
                    await deleteSectionServer(uid);
                },
                async () => {
                    await restoreSectionServer(uid, snap, seq, []);
                },
            );
        });
    }

    function deleteSection(uid: Uid): Promise<void> {
        return enqueue(async () => {
            const section = findSection(uid);
            if (!section) return;
            const snap = sectionSnapshot(section);
            const seq = section.sequence;
            const owned = fields.value.filter((f) => f.form_section_id === section.id).map((f) => f.uid);
            if (!(await deleteSectionServer(uid))) return;
            pushHistory(
                `Delete section “${snap.label}”`,
                async () => {
                    await restoreSectionServer(uid, snap, seq, owned);
                },
                async () => {
                    await deleteSectionServer(uid);
                },
            );
        });
    }

    // ── Reorder primitives (D4b) — LOCAL, synchronous moves used by pointer drag + keyboard grab-mode.
    // A reorder "session" wraps a run of these in beginReorder()…commitReorder() so the whole drag/grab
    // is ONE persist + ONE undo entry; cancelReorder() restores the pre-session order (Escape).

    /** Group ids in visual order: the implicit ungrouped bucket (null) first, then sections by sequence. */
    function orderedGroupIds(): (string | null)[] {
        return [null, ...orderedSections().map((s) => s.id)];
    }

    /** Every field in visual order across all groups (ungrouped first, then each section's fields). */
    function flattenedFields(): LocalField[] {
        return groups.value.flatMap((g) => g.fields);
    }

    function orderedSections(): LocalSection[] {
        return sections.value.slice().sort((a, b) => a.sequence - b.sequence);
    }

    /**
     * M151 (`R-250b57eb`) — an XLSForm import also numbers each question within its section (`section_sequence`), and
     * the runtime, Print blank and the export order a section by that number before `sequence`. The import assigns both in
     * one pass, so they agree until the builder moves something; a move therefore clears them all, leaving `sequence` —
     * which every reader falls back to — the one order. Clearing only the moved field would compare it on a different scale
     * from its neighbours.
     */
    function forgetSectionPlaces(): void {
        for (const f of fields.value) f.section_sequence = null;
    }

    /** Move a field into `group` at visual `index` within that group, reflowing all sequences (local). */
    function placeField(uid: Uid, group: string | null, index: number): void {
        const field = findField(uid);
        if (!field) return;
        field.form_section_id = group;

        const order = orderedGroupIds();
        const buckets = new Map<string | null, LocalField[]>();
        order.forEach((g) => buckets.set(g, []));

        for (const f of fields.value.slice().sort((a, b) => a.sequence - b.sequence)) {
            if (f.uid === uid) continue;
            (buckets.get(f.form_section_id) ?? buckets.get(null))?.push(f);
        }

        const bucket = buckets.get(group) ?? buckets.get(null);
        if (bucket) {
            bucket.splice(Math.max(0, Math.min(index, bucket.length)), 0, field);
        }

        let seq = 0;
        for (const g of order) for (const f of buckets.get(g) ?? []) f.sequence = seq++;
        forgetSectionPlaces();
    }

    /**
     * One step up/down through every PLACE a field can sit, crossing section boundaries (local).
     *
     * M139 (`R-c0857303`): the places are each group's slots in visual order — n+1 for a group holding n other fields,
     * so an empty section is one slot — and a step moves to the next one. Stepping past the NEIGHBOURING field, as
     * this did before, could never enter a section with no fields, nor move a form's only field at all, while the
     * pointer could drop into either (WCAG 2.5.7: the keyboard must reach what the drag reaches).
     */
    function stepFieldAcross(uid: Uid, direction: -1 | 1): boolean {
        const field = findField(uid);
        if (!field) return false;

        const slots: Array<{ group: string | null; index: number }> = [];
        let current = -1;
        for (const g of orderedGroupIds()) {
            const members = groups.value.find((group) => (group.section?.id ?? null) === g)?.fields ?? [];
            const others = members.filter((f) => f.uid !== uid);
            if (g === field.form_section_id) {
                current = slots.length + members.findIndex((f) => f.uid === uid);
            }
            for (let index = 0; index <= others.length; index++) slots.push({ group: g, index });
        }

        const next = slots[current + direction];
        if (current < 0 || next === undefined) return false;

        placeField(uid, next.group, next.index);
        return true;
    }

    /** Move a section to visual `index` among the sections, reflowing section sequences (local). */
    function placeSection(uid: Uid, index: number): void {
        const section = findSection(uid);
        if (!section) return;
        const rest = orderedSections().filter((s) => s.uid !== uid);
        rest.splice(Math.max(0, Math.min(index, rest.length)), 0, section);
        rest.forEach((s, idx) => (s.sequence = idx));
    }

    function stepSection(uid: Uid, direction: -1 | 1): boolean {
        const ordered = orderedSections();
        const i = ordered.findIndex((s) => s.uid === uid);
        const j = i + direction;
        if (i < 0 || j < 0 || j >= ordered.length) return false;
        [ordered[i].sequence, ordered[j].sequence] = [ordered[j].sequence, ordered[i].sequence];
        return true;
    }

    let reorderBefore: OrderSnapshot | null = null;

    function beginReorder(): void {
        reorderBefore = snapshotOrder();
    }

    function cancelReorder(): void {
        if (reorderBefore) {
            applyOrder(reorderBefore);
            reorderBefore = null;
        }
    }

    function commitReorder(label: string): Promise<void> {
        return enqueue(async () => {
            if (!reorderBefore) return;
            const before = reorderBefore;
            reorderBefore = null;
            const after = snapshotOrder();
            if (JSON.stringify(before) === JSON.stringify(after)) return; // no net change → no history/persist
            await persistOrder();
            pushHistory(label, () => applyOrderAndPersist(before), () => applyOrderAndPersist(after));
        });
    }

    // ── Several questions at once (M177, `R-4a6f004f`, `D146`) ─────────────────────────────────────
    // The ticks are their own set beside `selection`: the settings pane, the add target, Logic and Preview all read the
    // ONE selected row, and a tick must change none of them.
    const checked = ref<Set<Uid>>(new Set());
    let checkAnchor: Uid | null = null;

    /** Tick or untick a question — and with `extend` (shift held), every question between it and the last one ticked. */
    function setChecked(uid: Uid, value: boolean, extend = false): void {
        const order = flattenedFields().map((field) => field.uid);
        let targets = [uid];
        if (extend && checkAnchor !== null && order.includes(checkAnchor) && order.includes(uid)) {
            const [from, to] = [order.indexOf(checkAnchor), order.indexOf(uid)].sort((a, b) => a - b);
            targets = order.slice(from, to + 1);
        }
        const next = new Set(checked.value);
        targets.forEach((target) => (value ? next.add(target) : next.delete(target)));
        checked.value = next;
        checkAnchor = uid;
    }

    function clearChecked(): void {
        checked.value = new Set();
        checkAnchor = null;
    }

    /**
     * Move every given question to the end of a section (or the top level), in the order they stood — ONE order write
     * and ONE undo entry, the shape of a drag (`placeField()` for each, then the whole order saved once). The ticks clear.
     */
    function moveFieldsToSection(uids: Uid[], sectionId: string | null): Promise<void> {
        flushCommit();
        return enqueue(async () => {
            const wanted = new Set(uids);
            const ordered = flattenedFields().filter((field) => wanted.has(field.uid)).map((field) => field.uid);
            clearChecked();
            if (ordered.length === 0) return;
            const before = snapshotOrder();
            for (const uid of ordered) {
                const target = groups.value.find((group) => (group.section?.id ?? null) === sectionId);
                placeField(uid, sectionId, target ? target.fields.filter((field) => field.uid !== uid).length : 0);
            }
            const after = snapshotOrder();
            if (JSON.stringify(before) === JSON.stringify(after)) return;
            await persistOrder();
            pushHistory(
                ordered.length === 1 ? 'Move a question' : `Move ${ordered.length} questions`,
                () => applyOrderAndPersist(before),
                () => applyOrderAndPersist(after),
            );
        });
    }

    /** Reparent a field to another section (or ungrouped) — a structural move, so it goes via reorder. */
    function moveFieldToSection(uid: Uid, sectionId: string | null): Promise<void> {
        return enqueue(async () => {
            const field = findField(uid);
            if (!field || field.form_section_id === sectionId) return;
            const before = snapshotOrder();
            field.form_section_id = sectionId;
            field.sequence = nextSequence();
            forgetSectionPlaces();
            const after = snapshotOrder();
            await persistOrder();
            pushHistory('Move field to section', () => applyOrderAndPersist(before), () => applyOrderAndPersist(after));
        });
    }

    // ── Config-panel edits: immediate local change + debounced commit (one history entry per burst) ──
    let commitTimer: ReturnType<typeof setTimeout> | null = null;
    let pendingCommit: { uid: Uid; kind: 'field' | 'section' } | null = null;

    /** Called on every config-panel input: the local model already changed (v-model), schedule a persist. */
    function touch(uid: Uid, kind: 'field' | 'section'): void {
        if (pendingCommit && (pendingCommit.uid !== uid || pendingCommit.kind !== kind)) flushCommit();
        pendingCommit = { uid, kind };
        save.pending = true;
        // M170 (`R-bfa3eb93`): written NOW, not when the debounce runs out — a refresh inside the wait is the case.
        remember(uid, kind);
        if (commitTimer) clearTimeout(commitTimer);
        commitTimer = setTimeout(flushCommit, 600);
    }

    function flushCommit(): void {
        if (commitTimer) {
            clearTimeout(commitTimer);
            commitTimer = null;
        }
        const target = pendingCommit;
        pendingCommit = null;
        save.pending = false;
        if (!target) return;
        if (target.kind === 'field') void commitFieldEdit(target.uid);
        else void commitSectionEdit(target.uid);
    }

    /**
     * A label edited in place (M150, `R-34edf1f5`): set once and saved now — one PATCH, one undo entry — through the same
     * commit the settings pane's debounced edits use, so the baseline, a 409 and a refusal behave exactly as they do there.
     * A blank or unchanged label is not an edit, and the server refuses a blank one anyway (`required`).
     */
    function renameField(uid: Uid, label: string): void {
        const field = findField(uid);
        const next = label.trim();
        if (!field || next === '' || next === field.label) return;
        field.label = next;
        touch(uid, 'field');
        flushCommit();
    }

    /**
     * A section's title edited in place (M221, `R-18d9f001`): {@link renameField}'s path for a section — set once and saved
     * now through {@link commitSectionEdit}, so it is one PATCH and one undo entry, and a 409 or a refusal behaves as it does
     * from the settings pane. A blank or unchanged title is not an edit; the server refuses a blank one anyway (`required`).
     */
    function renameSection(uid: Uid, label: string): void {
        const section = findSection(uid);
        const next = label.trim();
        if (!section || next === '' || next === section.label) return;
        section.label = next;
        touch(uid, 'section');
        flushCommit();
    }

    /**
     * Config keys of one question set as ONE edit (M185, `R-7418e6bd`) — the settings pane's grid lists and the Preview's
     * grid editing write through here, so both make the same PATCH and the same "Edit <label>" undo entry. The pane's edits
     * ride the debounce (a burst of keystrokes is one entry); the Preview's are each a finished edit and are saved `now`,
     * as {@link renameField} saves an in-place label.
     */
    function setFieldConfig(uid: Uid, patch: Record<string, unknown>, options: { now?: boolean } = {}): void {
        const field = findField(uid);
        if (!field) return;
        field.config = { ...field.config, ...patch };
        touch(uid, 'field');
        if (options.now === true) flushCommit();
    }

    function commitFieldEdit(uid: Uid): Promise<void> {
        return enqueue(async () => {
            const field = findField(uid);
            if (!field) return;
            const before = baselines.get(uid) as FieldSnapshot | undefined;
            let after = fieldSnapshot(field);
            if (before && snapshotsEqual(before, after)) {
                settled(uid, 'field', field.id, true); // M170: typed back to what the server holds — nothing is owed
                return;
            }
            journal?.markSent('field', field.id, after as unknown as Record<string, unknown>);
            const held = await persistField(uid);
            if (conflict.value) return;
            if (held && keyNotices.value[uid]?.wanted === after.key) after.key = keyNotices.value[uid].kept; // M172: the kept key is what the server holds
            const own = held ? ownCarried.get(uid) : undefined;
            if (own) after = clone(own as FieldSnapshot); // M242: the rename rewrote this row's own text, and that is what the server holds
            ownCarried.delete(uid);
            settled(uid, 'field', field.id, held, snapshotsEqual(fieldSnapshot(field), after));
            // M155 (`R-0aa94dce`): the baseline and the undo entry move only once the server holds the edit. A refused
            // one stays on screen, marked, and its baseline stays where the server is — so its next commit sends it
            // again, even unchanged, and undo never replays a step the server never took.
            if (!held) return;
            baselines.set(uid, clone(after));
            if (!before) return;
            pushHistory(
                carriedLabel(`Edit ${after.label || 'field'}`, uid), // M242: says when the rename carried into other rows
                async () => {
                    const current = sameTypeField(uid, before, 'undo');
                    if (!current) return;
                    await replayField(current, before, after);
                },
                async () => {
                    const current = sameTypeField(uid, after, 'redo');
                    if (!current) return;
                    await replayField(current, after, before);
                },
            );
        });
    }

    function commitSectionEdit(uid: Uid): Promise<void> {
        return enqueue(async () => {
            const section = findSection(uid);
            if (!section) return;
            const before = baselines.get(uid) as SectionSnapshot | undefined;
            let after = sectionSnapshot(section);
            if (before && snapshotsEqual(before, after)) {
                settled(uid, 'section', section.id, true);
                return;
            }
            journal?.markSent('section', section.id, after as unknown as Record<string, unknown>);
            const held = await persistSection(uid);
            if (conflict.value) return;
            if (held && keyNotices.value[uid]?.wanted === after.key) after.key = keyNotices.value[uid].kept; // M172: as for a field
            const own = held ? ownCarried.get(uid) : undefined;
            if (own) after = clone(own as SectionSnapshot); // M242: as for a field
            ownCarried.delete(uid);
            settled(uid, 'section', section.id, held, snapshotsEqual(sectionSnapshot(section), after));
            if (!held) return; // M155: as `commitFieldEdit()` — only an edit the server holds moves the baseline
            baselines.set(uid, clone(after));
            if (!before) return;
            pushHistory(
                carriedLabel(`Edit section “${after.label}”`, uid),
                async () => {
                    const current = findSection(uid);
                    if (!current) return;
                    await replaySection(current, before, after);
                },
                async () => {
                    const current = findSection(uid);
                    if (!current) return;
                    await replaySection(current, after, before);
                },
            );
        });
    }

    /**
     * One undo or redo step of an edit (M155, `R-0aa94dce`): show `to`, save it, and move the baseline only once the
     * server holds it. A refusal puts the screen back on `from` — what the server still holds — and throws, so the
     * entry stays on its stack for a retry, as `restoreSnapshot()` does for a type change. A 409 is the conflict
     * dialog's, as it always was.
     */
    async function replayField(current: LocalField, to: FieldSnapshot, from: FieldSnapshot): Promise<void> {
        applyFieldSnapshot(current, to);
        if (!(await persistField(current.uid)) && conflict.value === null) {
            applyFieldSnapshot(current, from);
            delete save.fieldErrors[current.uid]; // the screen is back on what the server holds: nothing on it is refused
            throw new HistoryStepFailed(save.error ?? HISTORY_STEP_FAILED);
        }
        // M242: an undone or redone rename that rewrote the row's own text leaves the server holding that text, not `to`.
        const own = ownCarried.get(current.uid) as FieldSnapshot | undefined;
        ownCarried.delete(current.uid);
        baselines.set(current.uid, clone(own ?? to));
    }

    async function replaySection(current: LocalSection, to: SectionSnapshot, from: SectionSnapshot): Promise<void> {
        applySectionSnapshot(current, to);
        if (!(await persistSection(current.uid)) && conflict.value === null) {
            applySectionSnapshot(current, from);
            throw new HistoryStepFailed(save.error ?? HISTORY_STEP_FAILED);
        }
        const own = ownCarried.get(current.uid) as SectionSnapshot | undefined; // M242: as `replayField()`
        ownCarried.delete(current.uid);
        baselines.set(current.uid, clone(own ?? to));
    }

    // ── Conflict resolution (409) — never silently discard either side ──────────
    /**
     * M176 (`R-164579e8`) — a conflict opens the dialog (again, if one was deferred), and its row's journal entry is marked,
     * so a reload raises it again instead of dropping the author's edit for a token that moved to someone else's write.
     */
    function raiseConflict(state: ConflictState, id: string): void {
        conflict.value = state;
        conflictDeferred.value = false;
        journal?.markConflicted(state.kind, id);
    }

    /** The dialog was closed without a choice: nothing is chosen, nothing is forgotten. */
    function deferConflict(): void {
        if (conflict.value !== null) conflictDeferred.value = true;
    }

    /** The builder's notice: open the deferred dialog again. */
    function reviewConflict(): void {
        conflictDeferred.value = false;
    }

    function resolveConflict(choice: 'mine' | 'theirs'): Promise<void> {
        return enqueue(async () => {
            const state = conflict.value;
            conflict.value = null;
            conflictDeferred.value = false;
            if (!state) return;

            if (state.kind === 'field') {
                const field = findField(state.uid);
                if (!field) return;
                if (choice === 'theirs' || refuseMineAcrossTypes(state)) {
                    Object.assign(field, { ...(state.theirs as ServerField), uid: state.uid });
                } else {
                    // Keep my in-flight values; adopt THEIR version token so the overwrite is accepted.
                    Object.assign(field, { ...(state.mine as LocalField), version: (state.theirs as ServerField).version });
                    // M155: a refused "Keep mine" leaves the baseline where the server is, so its next commit sends it again.
                    if (!(await persistField(state.uid))) return;
                }
                baselines.set(state.uid, fieldSnapshot(field));
                forget(state.uid, 'field', field.id); // M170: resolved either way, so nothing is left to put back
            } else {
                const section = findSection(state.uid);
                if (!section) return;
                if (choice === 'theirs') {
                    Object.assign(section, { ...(state.theirs as ServerSection), uid: state.uid });
                } else {
                    Object.assign(section, {
                        ...(state.mine as LocalSection),
                        version: (state.theirs as ServerSection).version,
                    });
                    if (!(await persistSection(state.uid))) return; // M155: as the field arm above
                }
                baselines.set(state.uid, sectionSnapshot(section));
                forget(state.uid, 'section', section.id);
            }
        });
    }

    // ── Selection (flush any pending edit before switching target) ───────────────
    function select(next: Selection): void {
        flushCommit();
        selection.value = next;
    }

    /** Resolve once every queued write has settled (used before a full-page publish/leave). */
    function whenIdle(): Promise<unknown> {
        flushCommit();
        return queue;
    }

    // ── M170: an edit is never lost to a refresh, a closed tab or a failed request ─────────────────────────────
    // (`R-bfa3eb93`, `R-fdc743ab`, `R-76474e31`.) Three pieces, each covering what the others cannot:
    //   - the JOURNAL (`edit-journal.ts`) keeps every unconfirmed edit for the tab, and the store puts it back on load —
    //     the only one that makes a plain refresh keep the edit EVERY time, because a reload can be served before any
    //     save sent as the page went has landed;
    //   - `flushForLeave()` sends a waiting edit at once as the page goes — the only one that helps a CLOSED tab;
    //   - `save.unsaved` keeps a failed edit reported, and `retryUnsaved()` sends it again.

    /**
     * Keep the row's current content as the edit the server has not confirmed yet. `confirmed` — a save of this row just
     * landed and the row was edited again meanwhile: the kept edit is now based on the token that save returned, and
     * nothing is on its way. `held` — M276: the save landed and the row is exactly what it sent, so the kept content IS
     * what the server holds at that token ({@see JournalEntry.held}).
     */
    function remember(uid: Uid, kind: 'field' | 'section', confirmed = false, held = false): void {
        if (journal === null) return;
        const row = kind === 'field' ? findField(uid) : findSection(uid);
        if (!row) return;
        const snapshot = kind === 'field' ? fieldSnapshot(row as LocalField) : sectionSnapshot(row as LocalSection);
        // M172: the key the SERVER holds (the baseline), never one typed into this very edit — it is how the put-back finds
        // the row again in a newer draft, where every id is new and every key is kept.
        const key = (baselines.get(uid) as { key?: string } | undefined)?.key ?? row.key;
        journal.put({
            kind,
            id: row.id,
            key,
            base: row.version,
            snapshot: snapshot as unknown as Record<string, unknown>,
            ...(confirmed ? { sent: [] } : {}),
            ...(held ? { held: true } : {}),
        });
    }

    /**
     * What one commit's outcome means for the row. `held` — the server has the edit; `current` — nothing was typed into
     * the row since the edit was sent, so the kept copy describes exactly what the server now holds and can go. A
     * failure that left no refusal to mark (network, an ended session, a 500) is recorded as unsaved, so no later burst
     * can report it saved; a refused one is already marked through `fieldErrors`.
     */
    function settled(uid: Uid, kind: 'field' | 'section', id: string, held: boolean, current = true): void {
        if (held) {
            delete save.unsaved[uid];
            // M276 (`R-9511b200`): kept as HELD, never dropped. A reload served beside this save can have read the row before
            // it committed, and this record is then the only thing that knows what the server holds.
            remember(uid, kind, true, current);
            return;
        }
        if (!(uid in save.fieldErrors)) save.unsaved[uid] = kind;
    }

    function forget(uid: Uid, kind: 'field' | 'section', id: string): void {
        delete save.unsaved[uid];
        sentSinceHeld.delete(uid);
        journal?.drop(kind, id);
    }

    /**
     * The page is going (`beforeunload`, `pagehide`, the tab hidden, an in-app visit away): send a waiting edit now
     * rather than when the debounce runs out. The client marks the request `keepalive`, so it outlives the page.
     */
    function flushForLeave(): void {
        flushCommit();
    }

    /** Send every edit whose save failed again — the alert's Retry, a reconnect, or the tab coming back. */
    function retryUnsaved(): Promise<unknown> {
        flushCommit();
        for (const [uid, kind] of Object.entries(save.unsaved)) {
            if (kind === 'field') void commitFieldEdit(uid);
            else void commitSectionEdit(uid);
        }

        return queue;
    }

    /**
     * On load: put back every kept edit the server does not hold, and save it. An entry is dropped instead when the
     * server already holds its content (the save sent as the page went landed first), or when the row was written
     * since the edit was made by anyone but this tab — the token moved to something this tab never sent — because a
     * put-back would write over that.
     *
     * ⛔ M276 (`R-9511b200`) — A ROW OLDER THAN THE ENTRY'S TOKEN IS A STALE READ, NEVER SOMEONE ELSE'S WRITE. Measured under
     * a server that answers requests side by side (the testing box balances two `php-cgi` processes): the reload's GET
     * read the row before the save the old page sent as it went had committed. The page then held the older content at
     * the older token, so the entry's token differed and its content matched nothing it had sent, and the edit was
     * dropped as another person's — the screen showed the old value, the next setting was saved on top of it, and the
     * stale save met a 409 and the "changed elsewhere" dialog over the tab's own edits. Tokens are revisions now, so the
     * order is known: a HELD entry's content goes back on screen at its token with nothing sent (the server has it), and
     * an unsent edit goes back and is sent at the newer token, with what this tab already sent counted as its own.
     */
    function restoreJournal(): void {
        if (journal === null) return;
        for (const entry of journal.read()) {
            const byId = entry.kind === 'field' ? fields.value.find((f) => f.id === entry.id) : sections.value.find((s) => s.id === entry.id);
            // M172 (`R-81756e95`): an edit made on a page whose draft a publish moved past names an id the new draft does not
            // have. Its row is found again by the key the server held for it — a publish keeps every key.
            const byKey =
                byId === undefined && entry.key !== undefined
                    ? entry.kind === 'field'
                        ? fields.value.find((f) => f.key === entry.key)
                        : sections.value.find((s) => s.key === entry.key)
                    : undefined;
            const row = byId ?? byKey;
            if (!row) {
                journal.drop(entry.kind, entry.id);
                continue;
            }
            const payload = (content: Record<string, unknown>) =>
                entry.kind === 'field' ? fieldPayload({ ...row, ...content } as LocalField) : sectionPayload({ ...row, ...content } as LocalSection);
            const onServer = payload({});
            const stale = byKey === undefined && isOlderToken(row.version, entry.base);
            if (entry.held === true) {
                // M276: nothing of it is owed. It only answers a page that read the row before this tab's save committed.
                journal.drop(entry.kind, entry.id);
                if (!stale) continue;
                if (entry.kind === 'field') applyFieldSnapshot(row as LocalField, entry.snapshot as unknown as FieldSnapshot);
                else applySectionSnapshot(row as LocalSection, entry.snapshot as unknown as SectionSnapshot);
                row.version = entry.base;
                baselines.set(row.uid, entry.kind === 'field' ? fieldSnapshot(row as LocalField) : sectionSnapshot(row as LocalSection));
                continue;
            }
            if (byKey !== undefined) {
                // A NEW draft's row: its token says nothing about this edit, which was made against the old draft and never
                // reached the server — so it is put back unless the row already holds it (the author's edit is kept, as
                // "Keep mine" keeps it). Re-kept under the new id at once, so a second reload still finds it.
                journal.drop(entry.kind, entry.id);
                if (samePayload(payload(entry.snapshot), onServer)) continue;
            } else {
                const ours = stale || row.version === entry.base || (entry.sent ?? []).some((sent) => samePayload(payload(sent), onServer));
                // M176 (`R-164579e8`): a choice the author left open before this reload. The token moved to someone else's
                // write — which would drop the entry below — but the author was promised the edit is not lost: the edit goes
                // back on screen and the dialog opens again. One dialog at a time; another such entry waits in the journal.
                if (entry.conflicted === true && !ours && !samePayload(payload(entry.snapshot), onServer)) {
                    if (conflict.value !== null) continue;
                    const { uid: _uid, ...server } = clone(row) as LocalField & LocalSection;
                    if (entry.kind === 'field') applyFieldSnapshot(row as LocalField, entry.snapshot as unknown as FieldSnapshot);
                    else applySectionSnapshot(row as LocalSection, entry.snapshot as unknown as SectionSnapshot);
                    raiseConflict({ kind: entry.kind, uid: row.uid, mine: clone(row), theirs: server } as ConflictState, row.id);
                    continue;
                }
                if (!ours || samePayload(payload(entry.snapshot), onServer)) {
                    journal.drop(entry.kind, entry.id);
                    continue;
                }
            }
            if (byKey === undefined) {
                // M276: a stale read is sent at the newest token this tab knows. And whatever the token, a 409 showing
                // something this tab already sent is its own landed write (M176's rule): the page that sent it is gone,
                // its save racing this one, so only the journal still knows it was ours.
                if (stale) row.version = entry.base;
                sentSinceHeld.set(row.uid, (entry.sent ?? []).map((sent) => payload(sent)));
            }
            if (entry.kind === 'field') {
                applyFieldSnapshot(row as LocalField, entry.snapshot as unknown as FieldSnapshot);
                if (byKey !== undefined) remember(row.uid, 'field');
                void commitFieldEdit(row.uid);
            } else {
                applySectionSnapshot(row as LocalSection, entry.snapshot as unknown as SectionSnapshot);
                if (byKey !== undefined) remember(row.uid, 'section');
                void commitSectionEdit(row.uid);
            }
        }
    }

    // ── Changing a question's type (Increment M123, `B5b`) ─────────────────────────────────────────
    // ⛔ EVERY REQUEST HERE RUNS IN THE QUEUE, AFTER A FLUSH, AND READS THE ROW'S TOKEN INSIDE ITS TASK.
    // Written when `updateField()` checked its token before taking the row lock and the token was second-precision:
    // a PATCH racing the convert could then write the old type's rules back over it with no 409. Since M196 the token
    // is checked under the lock, and since M276 it is a revision every content write moves, so the server refuses
    // that PATCH now. Serializing stays: it is what lets the convert read the token it is about to spend.
    //
    // ⛔ A CONVERSION'S 409 NEVER REACHES THE CONFLICT DIALOG. Its three triggers (a stale token, a stale plan, a
    // missing fingerprint) share one body and one remedy — read the plans again — and "Keep mine" would PATCH the
    // old type's content onto the converted row. The server's row is adopted and the caller re-reads.

    /** A failure the author must see, booked the way `guard()` books a failed write. */
    function reportFailure(message: string): void {
        burstAttempted = true;
        burstFailed = true;
        save.failures++;
        save.error = message;
    }

    /** M172 — the page's draft was superseded: one dialog, no further writes, the toolbar never "saved". */
    function noteSuperseded(error: DraftSupersededError): void {
        superseded.value = { draft: error.draft };
        reportFailure(error.message);
    }

    function blockedReason(): string | null {
        if (conflict.value !== null) return CONVERT_BLOCKED_BY_CONFLICT;
        if (save.error !== null) return CONVERT_BLOCKED_BY_FAILED_SAVE;
        return null;
    }

    function typeLabel(value: string): string {
        return props.palette.flatMap((g) => g.types).find((t) => t.value === value)?.label ?? value;
    }

    /** Replace the row with the server's IN PLACE — so the uid, the selection and every history entry survive. */
    function adoptField(field: LocalField, row: ServerField): void {
        Object.assign(field, { ...clone(row), uid: field.uid });
        baselines.set(field.uid, fieldSnapshot(field));
    }

    /** A READ: no burst bookkeeping, so it can never move the save verdict. */
    async function requestPlans(field: LocalField): Promise<ConversionPlan[] | string> {
        try {
            const result = await client.get<{ plans: ConversionPlan[] }>(`${base}/fields/${field.id}/conversions`);
            // The GET carries no token and never 409s; the narrowing makes that a fact rather than a hope.
            return result.conflict ? result.message : result.data.plans;
        } catch (error) {
            if (error instanceof DraftSupersededError) {
                noteSuperseded(error);
                return error.message;
            }
            return error instanceof BuilderRequestError ? error.message : PLANS_UNAVAILABLE;
        }
    }

    /** Every type this question may become, as the server plans each conversion right now. */
    function loadConversionPlans(uid: Uid): Promise<PlansOutcome> {
        flushCommit(); // the plans must describe what is on screen, not a keystroke ago
        return enqueue(async (): Promise<PlansOutcome> => {
            const field = findField(uid);
            if (!field) return { status: 'failed', message: QUESTION_GONE };
            const blocked = blockedReason();
            if (blocked !== null) return { status: 'failed', message: blocked };
            const plans = await requestPlans(field);
            if (typeof plans === 'string') return { status: 'failed', message: plans };
            // Every plan names the type the SERVER holds; a mismatch means it moved somewhere this page never saw.
            if (plans.some((p) => p.from !== field.field_type)) return { status: 'failed', message: TYPE_MOVED_ELSEWHERE };
            return { status: 'loaded', from: field.field_type, plans };
        });
    }

    /** Apply one plan the author confirmed. Always sends the plan's fingerprint, so the server refuses a plan that moved. */
    function convertField(uid: Uid, plan: ConversionPlan): Promise<ConvertOutcome> {
        flushCommit();
        return enqueue(async (): Promise<ConvertOutcome> => {
            const field = findField(uid);
            if (!field) return { status: 'failed', message: QUESTION_GONE };
            const blocked = blockedReason();
            if (blocked !== null) return { status: 'failed', message: blocked };
            if (field.field_type !== plan.from) return { status: 'stale' };
            const before = fieldSnapshot(field); // equals the baseline: the flush landed first
            let result: BuilderResult<ServerField>;
            try {
                result = await client.post<ServerField>(`${base}/fields/${field.id}/convert`, {
                    to: plan.to,
                    version: field.version,
                    fingerprint: plan.fingerprint,
                });
            } catch (error) {
                if (error instanceof DraftSupersededError) {
                    noteSuperseded(error);
                    return { status: 'failed', message: error.message };
                }
                // A refused conversion is not a failed save: nothing changed on either side, so the verdict stays.
                return { status: 'failed', message: error instanceof BuilderRequestError ? error.message : CONVERT_FAILED };
            }
            if (result.conflict) {
                adoptField(field, result.current);
                return { status: 'stale' };
            }
            burstAttempted = true; // a write landed, so this burst may now reach "saved"
            adoptField(field, result.data);
            pushConversion(uid, plan, before);
            return { status: 'converted' };
        });
    }

    /**
     * The conversion's ONE history entry. Undo converts back, then restores the pre-conversion content only when
     * the round trip did not already restore it — that PATCH re-sends every rule, and a rule's imported translations
     * and AND/OR grouping cannot survive it (`R-86a0426d`). Undo and redo apply a freshly read plan WITHOUT the
     * census: the author is reversing their own change, not making a new one.
     */
    function pushConversion(uid: Uid, plan: ConversionPlan, before: FieldSnapshot): void {
        const { from, to } = plan;
        let forward = plan; // the plan that produced the current state; every redo replaces it
        let restorePending = false; // the type is back but the pre-conversion content has not landed yet
        pushHistory(
            `Change ${before.label || 'field'} to ${typeLabel(to)}`,
            async () => {
                const live = findField(uid);
                if (!live) return; // deleted since — as the Edit entries do
                if (live.field_type === to) {
                    const reverse = await convertInHistory(live, from, UNDO_FAILED);
                    restorePending = !roundTripIsExact(forward, reverse);
                } else if (live.field_type !== from) {
                    throw new StaleHistoryStep(UNDO_TYPE_MOVED); // neither side of this entry: drop it
                } // `=== from`: an earlier attempt already converted back, so a retry only owes the restore
                if (restorePending) {
                    // A PATCH cannot change a type, so it runs only once the type is back.
                    await restoreSnapshot(live, before, UNDO_FAILED);
                    restorePending = false;
                }
                baselines.set(uid, fieldSnapshot(live));
            },
            async () => {
                const live = findField(uid);
                if (!live || live.field_type === to) return; // already there: idempotent
                if (live.field_type !== from) throw new StaleHistoryStep(REDO_TYPE_MOVED);
                forward = await convertInHistory(live, to, REDO_FAILED);
                restorePending = false;
            },
        );
    }

    /** A history step's conversion: a fresh plan, then the POST. Throws so `runHistory()` can keep or drop the entry. */
    async function convertInHistory(live: LocalField, target: string, failure: string): Promise<ConversionPlan> {
        const plans = await requestPlans(live);
        if (typeof plans === 'string') throw new HistoryStepFailed(`${failure} ${plans}`);
        const plan = plans.find((p) => p.to === target);
        if (plan === undefined || plan.from !== live.field_type) {
            throw new StaleHistoryStep(`${failure} ${TYPE_MOVED_ELSEWHERE}`);
        }
        const result = await guard(() =>
            client.post<ServerField>(`${base}/fields/${live.id}/convert`, {
                to: target,
                version: live.version,
                fingerprint: plan.fingerprint,
                // M177 (`D145`): reversing a conversion may reach a retired type (Single choice back to Yes/No), which an
                // author may not pick — so the step says it is restoring.
                restore: true,
            }),
        );
        if (result === null) throw new HistoryStepFailed(`${failure} ${save.error ?? ''}`.trim());
        if (result.conflict) {
            adoptField(live, result.current);
            throw new StaleHistoryStep(`${failure} ${CHANGED_ELSEWHERE}`);
        }
        adoptField(live, result.data);
        return plan;
    }

    async function restoreSnapshot(live: LocalField, snap: FieldSnapshot, failure: string): Promise<void> {
        const onServer = fieldSnapshot(live);
        applyFieldSnapshot(live, snap);
        const result = await guard(() => client.patch<ServerField>(`${base}/fields/${live.id}`, fieldPayload(live)));
        if (result === null) {
            applyFieldSnapshot(live, onServer); // the screen shows what the server holds; a retry PATCHes again
            throw new HistoryStepFailed(`${failure} ${save.error ?? ''}`.trim());
        }
        if (result.conflict) {
            adoptField(live, result.current);
            throw new StaleHistoryStep(`${failure} ${CHANGED_ELSEWHERE}`);
        }
        live.version = result.data.version;
    }

    /**
     * Run one undo or redo step. Three outcomes, because a step can fail in two different ways: one that may
     * work next time (kept on its stack for a retry) and one that never can — the type moved elsewhere — which
     * is dropped rather than retried forever. Every entry older than this increment never throws, so it is
     * always `done` and moves to the other stack exactly as before.
     */
    async function runHistory(step: () => Promise<void>): Promise<'done' | 'retry' | 'dropped'> {
        try {
            await step();
            return 'done';
        } catch (error) {
            reportFailure(error instanceof Error && error.message !== '' ? error.message : HISTORY_STEP_FAILED);
            return error instanceof StaleHistoryStep ? 'dropped' : 'retry';
        }
    }

    /**
     * The row an Edit entry may apply its snapshot to. A row whose type has moved since is refused for good: the
     * snapshot carries `field_type`, the PATCH cannot send it, so applying it would flip the type on screen only.
     */
    function sameTypeField(uid: Uid, snap: FieldSnapshot, step: 'undo' | 'redo'): LocalField | undefined {
        const live = findField(uid);
        if (live !== undefined && live.field_type !== snap.field_type) {
            throw new StaleHistoryStep(step === 'undo' ? EDIT_UNDO_TYPE_MOVED : EDIT_REDO_TYPE_MOVED);
        }
        return live;
    }

    /** "Keep mine" re-sends content written for the type the author saw; when theirs is another type, theirs is kept. */
    function refuseMineAcrossTypes(state: ConflictState): boolean {
        const across = (state.mine as LocalField).field_type !== (state.theirs as ServerField).field_type;
        if (across) reportFailure(MINE_ACROSS_TYPES);
        return across;
    }

    // ── Order snapshot helpers ───────────────────────────────────────────────────
    function snapshotOrder(): OrderSnapshot {
        return {
            fields: fields.value.map((f) => ({ uid: f.uid, sequence: f.sequence, section: f.form_section_id })),
            sections: sections.value.map((s) => ({ uid: s.uid, sequence: s.sequence })),
        };
    }
    function applyOrder(order: OrderSnapshot): void {
        order.fields.forEach((row) => {
            const field = findField(row.uid);
            if (field) {
                field.sequence = row.sequence;
                field.form_section_id = liveSectionId(row.section); // M240: a section put back since has a new id
            }
        });
        order.sections.forEach((row) => {
            const section = findSection(row.uid);
            if (section) section.sequence = row.sequence;
        });
    }
    async function applyOrderAndPersist(order: OrderSnapshot): Promise<void> {
        applyOrder(order);
        await persistOrder();
    }

    /** M240 — the order the server placed a copy in, applied to every row it names. Positions only; no baseline moves. */
    function applyServerOrder(order: ServerOrder): void {
        const sectionById = new Map(sections.value.map((section) => [section.id, section]));
        order.sections.forEach((row) => {
            const section = sectionById.get(row.id);
            if (section) section.sequence = row.sequence;
        });
        const fieldById = new Map(fields.value.map((field) => [field.id, field]));
        order.fields.forEach((row) => {
            const field = fieldById.get(row.id);
            if (field) {
                field.sequence = row.sequence;
                field.form_section_id = row.form_section_id;
                field.section_sequence = row.section_sequence;
            }
        });
    }

    // ── Local mutation helpers ───────────────────────────────────────────────────
    function removeFieldLocal(uid: Uid): void {
        const gone = findField(uid);
        if (gone) forget(uid, 'field', gone.id); // M170: a deleted question has no edit left to put back or retry
        fields.value = fields.value.filter((f) => f.uid !== uid);
        baselines.delete(uid);
        if (selection.value?.kind === 'field' && selection.value.uid === uid) selection.value = null;
        // M240: a deleted question is no longer one of the ticked ones ("N selected" counted it until now).
        if (checked.value.has(uid)) {
            const next = new Set(checked.value);
            next.delete(uid);
            checked.value = next;
        }
    }

    // M170 — last, so every `let` the commit path reads (the queue, the debounce) is initialised before it runs.
    restoreJournal();

    return {
        // state
        fields: fields as Ref<LocalField[]>,
        sections: sections as Ref<LocalSection[]>,
        groups,
        selection,
        selectedField,
        selectedSection,
        saving,
        saveState,
        saveError,
        saveFieldErrors,
        saveRuleRows,
        hasUnsaved,
        conflict,
        conflictDeferred: computed(() => conflictDeferred.value),
        // M172: the form was published since this page loaded (read-only; the page offers the reload)
        superseded: computed(() => superseded.value),
        // M172 (`R-733eff09`): a key the server kept instead of the one typed, per row; and one per failure (`R-d85d51d2`)
        keyNotices: computed(() => keyNotices.value),
        // M291 (`R-0109d166`): the key the server holds for a row — a save that leaves it as it is keeps it (`freeKey()`)
        savedKey: (uid: Uid): string | undefined => baselines.get(uid)?.key,
        // M242 (`R-ade0b598`): what a rename carried into the rest of the draft, per row; and a bump when it rewrote the
        // thank-you message, for the page to reload the settings it holds (`D227`)
        carryNotices: computed(() => carryNotices.value),
        confirmationCarried: computed(() => confirmationCarried.value),
        saveFailures: computed(() => save.failures),
        canUndo,
        canRedo,
        palette: props.palette,
        enums: props.enums,
        // M129: the note's Content tab uploads images against the form, and the panel takes no page props.
        formId: props.form.id,
        // M133: the forms a choice question may take its choices from — the Options tab reads it, and takes no page props.
        linkableSources: props.linkable_sources ?? [],
        // M186: the built-in Philippine places this server holds — the Levels tab's preset reads it.
        psgc: props.psgc ?? null,
        library,
        librarySaved,
        // actions
        addField,
        deleteField,
        answersFor,
        historyFor,
        putBack,
        sectionHistoryFor,
        putBackSection,
        // "Other, please specify" (M177)
        addOtherSpecify,
        removeOtherSpecify,
        duplicateField,
        // copies with every link inside re-pointed (M240)
        duplicateFields,
        duplicateSection,
        insertFromLibrary,
        saveFieldToLibrary,
        refreshLibrary,
        addSection,
        deleteSection,
        moveFieldToSection,
        // several questions at once (M177)
        checkedFields: checked,
        setChecked,
        clearChecked,
        moveFieldsToSection,
        // changing a question's type (M123)
        loadConversionPlans,
        convertField,
        // reorder session (drag / keyboard grab)
        flattenedFields,
        orderedSections,
        placeField,
        stepFieldAcross,
        placeSection,
        stepSection,
        beginReorder,
        cancelReorder,
        commitReorder,
        touch,
        renameField,
        renameSection,
        setFieldConfig,
        select,
        undo,
        redo,
        // M271 (`R-7b52d58b`): what the next Undo / Redo would reverse, and what the last press did (read-only)
        undoLabel,
        redoLabel,
        historyNotice: computed(() => historyNotice.value),
        resolveConflict,
        deferConflict,
        reviewConflict,
        whenIdle,
        flushForLeave,
        retryUnsaved,
    };
}

// ── Pure mappers / snapshots (module scope) ─────────────────────────────────────
function toLocalField(field: ServerField): LocalField {
    return { ...clone(field), uid: nextUid() };
}
function toLocalSection(section: ServerSection): LocalSection {
    return { ...clone(section), uid: nextUid() };
}

function fieldSnapshot(field: LocalField): FieldSnapshot {
    const { uid: _uid, id: _id, version: _v, sequence: _s, section_sequence: _ss, form_section_id: _f, ...rest } = field;
    return clone(rest);
}
function applyFieldSnapshot(field: LocalField, snap: FieldSnapshot): void {
    Object.assign(field, clone(snap));
}
/**
 * M188 — one setting of a history entry set on the question, in the names the server records: a column, a `config.<key>`
 * (an empty value REMOVES the key, which `setFieldConfig` cannot), or `validations`.
 */
function applyHistoryValue(field: LocalField, setting: string, value: unknown): void {
    if (setting.startsWith('config.')) {
        const config = { ...field.config };
        const key = setting.slice('config.'.length);
        if (value === null || value === undefined) delete config[key];
        else config[key] = clone(value);
        field.config = config;

        return;
    }
    if (setting === 'validations') {
        field.validations = clone(Array.isArray(value) ? value : []) as LocalField['validations'];

        return;
    }
    (field as unknown as Record<string, unknown>)[setting] = clone(value);
}
function sectionSnapshot(section: LocalSection): SectionSnapshot {
    const { uid: _uid, id: _id, version: _v, sequence: _s, ...rest } = section;
    return clone(rest);
}
function applySectionSnapshot(section: LocalSection, snap: SectionSnapshot): void {
    Object.assign(section, clone(snap));
}

function snapshotsEqual(a: unknown, b: unknown): boolean {
    return JSON.stringify(a) === JSON.stringify(b);
}

/**
 * M170 — whether two saves would write the same row: their payloads, the version token aside. Compared as the PAYLOAD
 * rather than the snapshot because that is all the server ever stores of a save, so a key the page sends and the store
 * never does cannot make two identical edits look different.
 *
 * ⚠️ AND AS THE SERVER WOULD STORE THEM, measured in a real browser: "Allow negative numbers" writes its minimum with no
 * `logic_group` key, which `fieldPayload()` then leaves out ("keep what is stored"), while the server sends the same rule
 * back with `logic_group: null` — so once that toggle was used, no comparison of the question ever matched again. An
 * absent group reads as null, and an index type the server clears when indexing is off reads as cleared.
 */
function samePayload(a: Record<string, unknown>, b: Record<string, unknown>): boolean {
    return JSON.stringify(canonical(asStored(a))) === JSON.stringify(canonical(asStored(b)));
}

function asStored(payload: Record<string, unknown>): Record<string, unknown> {
    const { version: _version, ...rest } = payload;
    if (Array.isArray(rest.validations)) {
        rest.validations = (rest.validations as Record<string, unknown>[]).map((rule) => ({
            ...rule,
            logic_group: rule.logic_group ?? null,
            logic_operator: rule.logic_operator ?? null,
        }));
    }
    if ('is_queryable' in rest && !rest.is_queryable) rest.indexed_data_type = null;

    return rest;
}

/**
 * M170 (`R-7ebfb08e`) — a rule with neither a check nor an expression is a row still being written: switching a rule to
 * Expression makes one, and the server refuses it ("Empty. Choose what it checks, or remove it."). Sent, it refused the
 * WHOLE question — every Basics and Advanced edit with it — until the row was finished. It stays on screen and is sent
 * once it is a rule. M176 (`R-5554c526`): a check chosen and then set back to the empty choice (`''`) is no check either.
 */
function isUnfinishedRule(rule: { rule_type: string | null; expression: string | null }): boolean {
    return (rule.rule_type ?? '') === '' && (rule.expression ?? '').trim() === '';
}

function fieldPayload(field: LocalField): Record<string, unknown> {
    return {
        key: field.key,
        label: field.label,
        hint: field.hint,
        placeholder: field.placeholder,
        is_required: field.is_required,
        relevant_expression: field.relevant_expression,
        appearance: field.appearance,
        config: field.config,
        default_value: field.default_value,
        default_value_is_expression: field.default_value_is_expression,
        is_pii: field.is_pii,
        is_sensitive: field.is_sensitive,
        is_queryable: field.is_queryable,
        indexed_data_type: field.indexed_data_type,
        version: field.version,
        validations: field.validations.filter((v) => !isUnfinishedRule(v)).map((v) => ({
            rule_type: v.rule_type,
            operator: v.operator,
            rule_value: v.rule_value,
            expression: v.expression,
            error_message: v.error_message,
            related_field_key: v.related_field_key,
            // M131: the group keys only when the row carries them — absent tells the server to keep what it stores.
            ...(v.logic_group === undefined ? {} : { logic_group: v.logic_group, logic_operator: v.logic_operator ?? null }),
        })),
    };
}

function sectionPayload(section: LocalSection): Record<string, unknown> {
    return {
        key: section.key,
        label: section.label,
        description: section.description,
        is_repeatable: section.is_repeatable,
        min_instances: section.min_instances,
        max_instances: section.max_instances,
        repeat_layout: section.repeat_layout ?? null,
        // M247 (`D231`): a wide page, or null for the reading width.
        page_width: section.page_width === 'wide' ? 'wide' : null,
        // M249 (`D233`): sent as typed; the server trims it and stores a blank as none.
        chapter: section.chapter ?? null,
        progress_label: section.progress_label ?? null,
        relevant_expression: section.relevant_expression,
        version: section.version,
    };
}

export type BuilderStore = ReturnType<typeof useBuilderStore>;

// ── Changing a question's type: the wire shapes and the store's own rules (Increment M123) ───────────────────
// Declared down here, not in `types.ts`, so the store needs no new import above the lines the ledger cites.

/** A rule row as a plan names it — by sequence and content, never by id (`ConversionPlan::publicRow()`). */
export interface ConversionRule {
    sequence: number;
    rule_type: string | null;
    operator: string | null;
    rule_value: string | null;
    expression: string | null;
    error_message: string | null;
}

export interface ConversionDroppedRule extends ConversionRule {
    reason: string;
    /** The server's own sentence for why the rule cannot survive the conversion. */
    reason_message: string;
}

export interface ConversionAddedRule {
    sequence: number;
    rule_type: string;
    rule_value: string;
    error_message: string;
}

/** `column` is one of `is_required`, `default_value`, `default_value_is_expression`, `is_queryable`, `indexed_data_type`. */
export interface ConversionChange {
    column: string;
    from: string | boolean | null;
    to: string | boolean | null;
}

export interface ConversionWarningItem {
    code: string;
    message: string;
}

/** `site` is one of `relevance`, `section_relevance`, `formula`, `constraint`, `rule`, `grid_rule` (M246), `template`. */
export interface ConversionCensusEntry {
    code: string;
    site: string;
    /** The OWNER of the reference: a field key, a section key, or `confirmation_message`. */
    key: string;
    message: string;
}

/** One conversion as `GET …/fields/{field}/conversions` plans it, with the census of what it re-means elsewhere. */
export interface ConversionPlan {
    from: string;
    to: string;
    lossless: boolean;
    requires_confirmation: boolean;
    fingerprint: string;
    config_dropped: string[];
    changes: ConversionChange[];
    kept: ConversionRule[];
    dropped: ConversionDroppedRule[];
    added: ConversionAddedRule[];
    warnings: ConversionWarningItem[];
    census: ConversionCensusEntry[];
}

export type PlansOutcome = { status: 'loaded'; from: string; plans: ConversionPlan[] } | { status: 'failed'; message: string };

export type ConvertOutcome = { status: 'converted' } | { status: 'stale' } | { status: 'failed'; message: string };

/** A history step that can never apply again — the type moved elsewhere — so its entry is dropped. */
class StaleHistoryStep extends Error {}

/** A history step that failed this time, so its entry stays on its stack for a retry. */
class HistoryStepFailed extends Error {}

/**
 * Whether converting back lands on exactly the pre-conversion content, so the lossy restoring PATCH must NOT run.
 *
 * ⚠️ "THE FORWARD PLAN WAS LOSSLESS" IS NOT ENOUGH, and that was the first rule written. A lossless forward plan
 * still fails to round-trip when the reverse re-adds a shipped check the author had deleted (an email field with no
 * pattern → short text is lossless; the way back adds the pattern), when the reverse drops an author-written rule
 * that happens to equal the source type's shipped one, or when the reverse resets columns the forward never touched.
 * Exact means: nothing lost forward, and the way back removes precisely the rows the forward added — matched by
 * CONTENT, because any intervening PATCH re-sequences rows.
 */
export function roundTripIsExact(forward: ConversionPlan, reverse: ConversionPlan): boolean {
    if (!forward.lossless) return false;
    if (reverse.added.length > 0 || reverse.changes.length > 0 || reverse.config_dropped.length > 0) return false;
    const pool = [...reverse.dropped];
    for (const added of forward.added) {
        const i = pool.findIndex(
            (d) =>
                d.rule_type === added.rule_type &&
                d.rule_value === added.rule_value &&
                d.error_message === added.error_message &&
                d.operator === null &&
                d.expression === null,
        );
        if (i < 0) return false;
        pool.splice(i, 1);
    }
    return pool.length === 0;
}

const QUESTION_GONE = 'This question no longer exists.';
const CONVERT_BLOCKED_BY_CONFLICT = 'First choose which version of the question to keep, then change its type.';
const CONVERT_BLOCKED_BY_FAILED_SAVE =
    'Your last change hasn’t saved, so the type can’t be changed yet. Close this and fix the problem shown at the top of the settings panel.';
const TYPE_MOVED_ELSEWHERE = 'This question’s type was changed somewhere else. Reload the page to see it.';
const PLANS_UNAVAILABLE = 'Couldn’t load the types this question can change to.';
const CONVERT_FAILED = 'Something went wrong changing the type. Try again.';
const CHANGED_ELSEWHERE = 'The question was changed somewhere else.';
const UNDO_FAILED = 'Couldn’t undo the type change.';
const REDO_FAILED = 'Couldn’t redo the type change.';
const UNDO_TYPE_MOVED = 'The type change can’t be undone: this question’s type was changed somewhere else.';
const REDO_TYPE_MOVED = 'The type change can’t be redone: this question’s type was changed somewhere else.';
const EDIT_UNDO_TYPE_MOVED = 'That edit can’t be undone: this question’s type has changed since it was made.';
const EDIT_REDO_TYPE_MOVED = 'That edit can’t be redone: this question’s type has changed since it was made.';
const MINE_ACROSS_TYPES =
    'This question was changed to another type somewhere else, so your edit couldn’t be kept. The other version is shown.';
const HISTORY_STEP_FAILED = 'That step couldn’t be completed.';
const COPY_UNDO_FAILED = 'Couldn’t undo the copy.';
const COPY_REDO_FAILED = 'Couldn’t redo the copy.';
const COPY_SOURCE_GONE = 'The copy can’t be redone: what it copied was deleted.';

/** The label a new field of a palette variant group arrives with (M125), or null for a type the palette lists by itself. */
function variantLabelOf(palette: BuilderPageProps['palette'], typeValue: string): string | null {
    for (const group of palette) {
        const type = group.types.find((candidate) => candidate.value === typeValue);
        if (type !== undefined) return type.variant?.label ?? null;
    }

    return null;
}
