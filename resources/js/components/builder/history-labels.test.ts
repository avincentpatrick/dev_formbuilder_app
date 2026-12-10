/**
 * M271 (`R-7b52d58b`, `D241`) — Undo and Redo say what they will undo or redo, and what they just did.
 *
 * Every history entry has carried a label since D4a ("Edit Age", "Delete Age and 1 rule that compared with it"), and until
 * this nothing read one: the toolbar's buttons said "Undo" and "Redo" and no more. The store now names the entry on top of
 * each stack — the toolbar's hover title and each button's description — and says what the last press reversed, for the
 * toolbar's polite status. The page is proved in a browser (`tests/e2e/builder-undo-redo.spec.ts`); this is the store.
 */
import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fetchMock, jsonResponse, pageProps, serverField } from './builder-store-fixtures';
import { useBuilderStore, type BuilderStore } from './useBuilderStore';
import type { ServerField } from './types';

const AGE = serverField({ id: 'f-age', key: 'age', label: 'Age', form_section_id: null, sequence: 1 });
const NAME = serverField({ id: 'f-name', key: 'name', label: 'Name', form_section_id: null, sequence: 2 });

let mock: ReturnType<typeof vi.fn>;
let version = 1;

/** Each PATCH is answered with the question it named, at a new token — the store adopts only the token and the key. */
function answerEveryPatch(): void {
    mock.mockImplementation((url: string) => {
        const row: ServerField = url.endsWith('/f-name') ? NAME : AGE;

        return Promise.resolve(jsonResponse(200, { ...row, version: `v${++version}` }));
    });
}

/** One finished edit of a question's hint: one PATCH, one "Edit <label>" entry. */
async function editHint(store: BuilderStore, key: string, hint: string): Promise<void> {
    const field = store.fields.value.find((row) => row.key === key)!;
    field.hint = hint;
    store.touch(field.uid, 'field');
    await store.whenIdle();
    await flushPromises();
}

async function press(step: Promise<void>): Promise<void> {
    await step;
    await flushPromises();
}

beforeEach(() => {
    sessionStorage.clear();
    version = 1;
    mock = fetchMock();
});

afterEach(() => {
    vi.unstubAllGlobals();
    sessionStorage.clear();
});

describe('what Undo and Redo would reverse', () => {
    it('is nothing before the first edit', () => {
        const store = useBuilderStore(pageProps({ fields: [AGE, NAME], sections: [] }));

        expect(store.undoLabel.value).toBeNull();
        expect(store.redoLabel.value).toBeNull();
        expect(store.historyNotice.value).toBeNull();
    });

    it('is the entry on top of each stack, through edits, an undo and a redo', async () => {
        answerEveryPatch();
        const store = useBuilderStore(pageProps({ fields: [AGE, NAME], sections: [] }));

        await editHint(store, 'age', 'In whole years');
        expect(store.undoLabel.value).toBe('Edit Age');

        // The NEWEST entry, not the oldest: a press reverses the last edit.
        await editHint(store, 'name', 'As on the ID');
        expect(store.undoLabel.value).toBe('Edit Name');
        expect(store.redoLabel.value).toBeNull();

        await press(store.undo());
        expect(store.undoLabel.value).toBe('Edit Age');
        expect(store.redoLabel.value).toBe('Edit Name');

        await press(store.redo());
        expect(store.undoLabel.value).toBe('Edit Name');
        expect(store.redoLabel.value).toBeNull();
    });
});

describe('what the last press did', () => {
    it('says Undone or Redone with the label, and is a new notice on every press, the same words included', async () => {
        answerEveryPatch();
        const store = useBuilderStore(pageProps({ fields: [AGE, NAME], sections: [] }));

        // Two entries with one label: the case a live region stays silent on if the page writes the same text twice.
        await editHint(store, 'age', 'In whole years');
        await editHint(store, 'age', 'In whole years, rounded down');

        await press(store.undo());
        const first = store.historyNotice.value;
        expect(first?.text).toBe('Undone: Edit Age');

        await press(store.undo());
        const second = store.historyNotice.value;
        expect(second?.text).toBe('Undone: Edit Age');
        expect(second?.seq).not.toBe(first?.seq);

        await press(store.redo());
        expect(store.historyNotice.value?.text).toBe('Redone: Edit Age');
        expect(store.historyNotice.value?.seq).not.toBe(second?.seq);
    });

    it('says nothing for a step that did not take — its failure has its own alert, and the entry waits for a retry', async () => {
        answerEveryPatch();
        const store = useBuilderStore(pageProps({ fields: [AGE, NAME], sections: [] }));
        await editHint(store, 'age', 'In whole years');

        mock.mockImplementation(() => Promise.resolve(jsonResponse(500, { message: 'Server Error' })));
        await press(store.undo());

        expect(store.historyNotice.value).toBeNull();
        expect(store.saveError.value).not.toBeNull();
        expect(store.undoLabel.value).toBe('Edit Age'); // kept on its stack, so the next press tries it again
        expect(store.redoLabel.value).toBeNull();
    });
});
