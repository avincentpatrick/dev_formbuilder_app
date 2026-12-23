/**
 * M170 — every builder setting reaches the server, and a refresh straight after a change keeps it (`R-bfa3eb93`,
 * `R-fdc743ab`, `R-76474e31`, `R-7ebfb08e`, `R-4d50e3c8`).
 *
 * The user's report (2026-10-14): "For a Whole Number question, the settings on the Basic, Validation and Advanced
 * tabs don't save. Please check every field type and every setting on every tab. For each one, confirm that changing
 * it starts a save, that the server keeps the value, and that it's still there after a plain page refresh without
 * clicking anything else first."
 *
 * ── WHAT THIS FILE PROVES, AND WHAT IT LEAVES TO THE OTHER TWO ────────────────────────────────────────────────────
 * Here: the REAL `ConfigPanel` over the REAL store, so a control that changed the screen without starting a save, or a
 * save that left the value out of its body, fails by name. `BuilderSettingsRoundTripTest.php` proves the server keeps
 * every setting of every type and sends it back on the builder page; `tests/e2e/builder-settings-refresh.spec.ts`
 * proves a real browser refresh, straight after the change, keeps it.
 *
 * Basics, Validation and Advanced are one set of controls for every type, so they are driven on a Whole Number — the
 * reported case — through the DOM. Each type's own tab is driven by its editor's event, the way `ConfigPanel.test.ts`
 * drives the note's content editor, because each editor's own inputs are its own suite's subject.
 *
 * `useEntitlements` is mocked as in `ConfigPanel.test.ts`: it calls Inertia's `usePage()`, which throws outside an app.
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import ConfigPanel from './ConfigPanel.vue';
import { ENUMS, PALETTE, fetchMock, jsonResponse, pageProps, requestLog, serverField } from './builder-store-fixtures';
import { isOlderToken } from './edit-journal';
import { useBuilderStore, type BuilderStore } from './useBuilderStore';
import type { BuilderEnums, PaletteGroup, ServerField } from './types';

vi.mock('@/composables/useEntitlements', () => ({
    useEntitlements: () => ({ feature: () => true }),
}));

/** The fixture's enums, with the two rules a number takes — the shared fixture has none for the `number` shape. */
const NUMBER_ENUMS: BuilderEnums = {
    ...ENUMS,
    validation_rule_types: [
        ...ENUMS.validation_rule_types,
        { value: 'min_value', label: 'Minimum value', shapes: ['number'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, governs_requiredness: false, related_comparison: null },
        { value: 'max_value', label: 'Maximum value', shapes: ['number'], takes_operator: false, takes_related_field: false, operator_may_be_empty: false, governs_relevance: false, governs_requiredness: false, related_comparison: null },
    ],
};

/** One type per config editor, so every own-tab editor the panel can mount is mounted here. */
const EDITOR_PALETTE: PaletteGroup[] = [
    ...PALETTE,
    {
        category: 'choice',
        label: 'Choice',
        icon: 'list',
        types: [
            { value: 'single_select', label: 'Single choice', advanced: false, has_options: true, config_editor: 'choices', value_shape: 'choice', operand_kind: 'value' },
            { value: 'cascading_select', label: 'Cascading select', advanced: true, has_options: false, config_editor: 'cascading', value_shape: 'hierarchy', operand_kind: 'value' },
            { value: 'matrix', label: 'Matrix (grid)', advanced: true, has_options: false, config_editor: 'matrix', value_shape: 'no_answer', operand_kind: 'none' },
            { value: 'likert_matrix', label: 'Likert matrix', advanced: true, has_options: false, config_editor: 'likert_matrix', value_shape: 'scale', operand_kind: 'value' },
            { value: 'geopoint', label: 'GPS point', advanced: true, has_options: false, config_editor: 'geo', value_shape: 'geo', operand_kind: 'none' },
            { value: 'file_upload', label: 'File upload', advanced: false, has_options: false, config_editor: 'media', value_shape: 'attachment', operand_kind: 'none' },
        ],
    },
];

const WHOLE_NUMBER = serverField({ id: 'f1', field_type: 'integer', key: 'household_size', label: 'Household size' });

let mock: ReturnType<typeof vi.fn>;
let version = 1;

/** The server keeps whatever it is sent and answers with the next token — the store reads only `version`. */
function serverKeepsEverything(): void {
    mock.mockImplementation((_url: string, init?: RequestInit) => {
        const body = typeof init?.body === 'string' ? (JSON.parse(init.body) as Record<string, unknown>) : {};
        version += 1;

        return Promise.resolve(jsonResponse(200, { ...body, id: 'f1', version: `v${version}` }));
    });
}

function patches(): Record<string, unknown>[] {
    return requestLog(mock)
        .filter((request) => request.method === 'PATCH')
        .map((request) => request.body as Record<string, unknown>);
}

function makeStore(field: ServerField = WHOLE_NUMBER, palette: PaletteGroup[] = EDITOR_PALETTE): BuilderStore {
    return useBuilderStore(pageProps({ fields: [field], palette, enums: NUMBER_ENUMS }));
}

async function mountOn(store: BuilderStore): Promise<VueWrapper> {
    store.select({ kind: 'field', uid: store.fields.value[0].uid });
    const wrapper = mount(ConfigPanel, { props: { store }, attachTo: document.body });
    await flushPromises();

    return wrapper;
}

async function openTab(wrapper: VueWrapper, label: string): Promise<void> {
    const tab = wrapper.findAll('[role="tab"]').find((candidate) => candidate.text() === label);
    expect(tab, `the ${label} tab`).toBeDefined();
    await tab!.trigger('click');
}

/** The input a visible `<label>` names — the way a person, and Playwright's `getByLabel`, finds it. */
function labelled(wrapper: VueWrapper, text: string) {
    const label = wrapper.findAll('label').find((candidate) => candidate.text().trim() === text);
    expect(label, `a label reading "${text}"`).toBeDefined();

    return wrapper.find(`#${label!.attributes('for')}`);
}

/** The debounce runs out, and whatever it queued settles. */
async function debounceElapses(store: BuilderStore): Promise<void> {
    await vi.advanceTimersByTimeAsync(600);
    await store.whenIdle();
    await flushPromises();
}

beforeEach(() => {
    vi.useFakeTimers();
    sessionStorage.clear();
    version = 1;
    mock = fetchMock();
    serverKeepsEverything();
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('a Whole Number — every control on Basics, Validation and Advanced starts a save that carries its value', () => {
    const cases: { tab: string; name: string; change: (wrapper: VueWrapper) => Promise<unknown>; sent: (body: Record<string, unknown>) => unknown; expected: unknown }[] = [
        { tab: 'Basics', name: 'Label', change: (w) => labelled(w, 'Label').setValue('People here'), sent: (b) => b.label, expected: 'People here' },
        { tab: 'Basics', name: 'Help text', change: (w) => labelled(w, 'Help text').setValue('Everyone who sleeps here.'), sent: (b) => b.hint, expected: 'Everyone who sleeps here.' },
        { tab: 'Basics', name: 'Placeholder', change: (w) => labelled(w, 'Placeholder').setValue('e.g. 4'), sent: (b) => b.placeholder, expected: 'e.g. 4' },
        {
            tab: 'Basics',
            name: 'Requiredness',
            change: (w) => w.findAll('input[type="radio"]').find((radio) => radio.element.getAttribute('value') === 'required')!.setValue(true),
            sent: (b) => b.is_required,
            expected: 'required',
        },
        {
            // M176 (`R-61d43278`): "Allow negative numbers" left Basics; the rule it wrote is chosen on this tab by name.
            tab: 'Validation',
            name: 'No negative numbers',
            change: async (w) => {
                await w.findAll('button').find((button) => button.text() === 'Add rule')!.trigger('click');
                await w.find('[aria-label="Rule 1 check"]').setValue('no_negative_numbers');
            },
            sent: (b) => (b.validations as { rule_type: string; rule_value: string }[]).map((row) => `${row.rule_type} ${row.rule_value}`),
            expected: ['min_value 0'],
        },
        {
            tab: 'Validation',
            name: 'a rule and its value',
            change: async (w) => {
                await w.findAll('button').find((button) => button.text() === 'Add rule')!.trigger('click');
                await w.find('[aria-label="Rule 1 check"]').setValue('max_value');
                await w.find('[aria-label="Rule 1 value"]').setValue('20');
            },
            sent: (b) => (b.validations as { rule_type: string; rule_value: string }[]).map((row) => `${row.rule_type} ${row.rule_value}`),
            expected: ['max_value 20'],
        },
        {
            tab: 'Validation',
            name: "a rule's error message",
            change: async (w) => {
                await w.findAll('button').find((button) => button.text() === 'Add rule')!.trigger('click');
                await w.find('[aria-label="Rule 1 error message"]').setValue('Too many.');
            },
            sent: (b) => (b.validations as { error_message: string }[])[0]?.error_message,
            expected: 'Too many.',
        },
        {
            tab: 'Advanced',
            name: 'Field key',
            change: (w) => labelled(w, 'Field key').setValue('people_here'),
            sent: (b) => b.key,
            expected: 'people_here',
        },
        {
            tab: 'Advanced',
            name: 'Show this question only when…',
            change: async (w) => w.findComponent({ name: 'ConditionEditor' }).vm.$emit('update:expression', '${age} > 17'),
            sent: (b) => b.relevant_expression,
            expected: '${age} > 17',
        },
        { tab: 'Advanced', name: 'Default value', change: (w) => labelled(w, 'Default value').setValue('4'), sent: (b) => b.default_value, expected: '4' },
        {
            tab: 'Advanced',
            name: 'Contains personal data (PII)',
            change: (w) => w.findAll('.config__checks input[type="checkbox"]')[0].setValue(true),
            sent: (b) => b.is_pii,
            expected: true,
        },
        {
            tab: 'Advanced',
            name: 'Sensitive',
            change: (w) => w.findAll('.config__checks input[type="checkbox"]')[1].setValue(true),
            sent: (b) => b.is_sensitive,
            expected: true,
        },
        {
            tab: 'Advanced',
            name: 'Indexed for reporting, with its type',
            change: async (w) => {
                await w.findAll('.config__checks input[type="checkbox"]')[2].setValue(true);
                await labelled(w, 'Indexed data type').setValue('number');
            },
            sent: (b) => [b.is_queryable, b.indexed_data_type],
            expected: [true, 'number'],
        },
    ];

    it.each(cases)('$tab → $name', async ({ tab, change, sent, expected }) => {
        const store = makeStore();
        const wrapper = await mountOn(store);
        await openTab(wrapper, tab);

        await change(wrapper);
        await debounceElapses(store);

        const sentBodies = patches();
        expect(sentBodies.length, 'a save was started').toBeGreaterThan(0);
        expect(sent(sentBodies[sentBodies.length - 1])).toEqual(expected);
        expect(store.saveState.value).toBe('saved');
    });
});

describe("every type's own tab starts a save that carries what its editor changed", () => {
    const cases: { type: string; tab: string; editor: string; event: string; value: unknown; key: string }[] = [
        { type: 'single_select', tab: 'Options', editor: 'ChoicesEditor', event: 'update:options', value: [{ value: 'a', label: 'Alpha' }], key: 'options' },
        { type: 'cascading_select', tab: 'Levels', editor: 'CascadingEditor', event: 'update:levels', value: [{ key: 'region', label: 'Region' }], key: 'levels' },
        { type: 'matrix', tab: 'Grid', editor: 'MatrixEditor', event: 'update:rows', value: [{ value: 'r1', label: 'Morning' }], key: 'rows' },
        { type: 'likert_matrix', tab: 'Grid', editor: 'LikertMatrixEditor', event: 'update:columns', value: [{ value: '1', label: 'Agree' }], key: 'columns' },
        { type: 'geopoint', tab: 'Map', editor: 'GeoEditor', event: 'update:accuracyThreshold', value: 15, key: 'accuracy_threshold' },
        { type: 'file_upload', tab: 'Media', editor: 'MediaEditor', event: 'update:maxCount', value: 3, key: 'max_count' },
        { type: 'hidden', tab: 'Prefill', editor: 'PrefillEditor', event: 'update:urlParam', value: 'ref', key: 'url_param' },
        { type: 'note', tab: 'Content', editor: 'ContentBlocksEditor', event: 'update:blocks', value: [{ type: 'divider' }], key: 'content' },
    ];

    it.each(cases)('$type → $tab', async ({ type, tab, editor, event, value, key }) => {
        const store = makeStore(serverField({ id: 'f1', field_type: type, key: `a_${type}`, label: type }));
        const wrapper = await mountOn(store);
        await openTab(wrapper, tab);

        wrapper.findComponent({ name: editor }).vm.$emit(event, value);
        await debounceElapses(store);

        const sentBodies = patches();
        expect(sentBodies.length, 'a save was started').toBeGreaterThan(0);
        expect((sentBodies[sentBodies.length - 1].config as Record<string, unknown>)[key]).toEqual(value);
    });

    it('a Calculated question → its formula', async () => {
        const store = makeStore(serverField({ id: 'f1', field_type: 'calculated', key: 'total', label: 'Total' }));
        const wrapper = await mountOn(store);

        await labelled(wrapper, 'Calculation formula').setValue('${a} * 2');
        await debounceElapses(store);

        expect((patches().at(-1)?.config as Record<string, unknown>).calculated_formula).toBe('${a} * 2');
    });
});

describe('a refresh straight after a change keeps it (R-bfa3eb93)', () => {
    it('says "Saving…", never "All changes saved", while a change waits for its save', async () => {
        const store = makeStore();
        const wrapper = await mountOn(store);

        await labelled(wrapper, 'Label').setValue('People here');

        expect(store.saveState.value).toBe('saving');
        await debounceElapses(store);
        expect(store.saveState.value).toBe('saved');
    });

    it('sends a waiting change at once when the page is left, and asks the browser to keep the request alive', async () => {
        const store = makeStore();
        const wrapper = await mountOn(store);
        await labelled(wrapper, 'Label').setValue('People here');

        store.flushForLeave();
        await Promise.resolve();
        await Promise.resolve();

        const sent = mock.mock.calls.map((call) => call[1] as RequestInit);
        expect(sent).toHaveLength(1);
        expect(sent[0].keepalive).toBe(true);
        expect(JSON.parse(sent[0].body as string).label).toBe('People here');
    });

    it('puts an edit the server never got back on the reloaded page, and saves it', async () => {
        const before = makeStore();
        const wrapper = await mountOn(before);
        await labelled(wrapper, 'Label').setValue('People here');
        wrapper.unmount(); // the page goes before the debounce runs out — nothing was sent

        expect(mock).not.toHaveBeenCalled();

        // The reload: the server still holds the old question, at the token the edit was made against.
        const after = makeStore();
        expect(after.fields.value[0].label).toBe('People here');
        await after.whenIdle();
        await flushPromises();

        expect(patches().map((body) => body.label)).toEqual(['People here']);
        expect(after.saveState.value).toBe('saved');

        // And once the server holds it, a second reload has nothing to put back.
        const again = makeStore(serverField({ ...WHOLE_NUMBER, label: 'People here', version: `v${version}` }));
        await again.whenIdle();
        expect(patches()).toHaveLength(1);
    });

    it('puts back an edit made while an earlier save of the same question was still on its way', async () => {
        // Measured in a real browser before this case existed: Placeholder typed while the previous setting's save was in
        // flight, then a refresh. That save landed AFTER the page went, so the reload saw the question's token move and
        // threw the newer edit away as "changed elsewhere" — the move was this tab's own.
        const before = makeStore();
        const wrapper = await mountOn(before);
        mock.mockImplementationOnce(() => new Promise<Response>(() => undefined)); // on its way when the page goes

        await labelled(wrapper, 'Label').setValue('People here');
        await vi.advanceTimersByTimeAsync(600);
        await labelled(wrapper, 'Placeholder').setValue('e.g. 4');
        wrapper.unmount();

        // The reload: the first save landed after all, at a token the second edit was not made against.
        const after = makeStore(serverField({ ...WHOLE_NUMBER, label: 'People here', version: 'v7' }));
        expect(after.fields.value[0].placeholder).toBe('e.g. 4');
        await after.whenIdle();
        await flushPromises();

        const last = patches().at(-1)!;
        expect(last).toMatchObject({ label: 'People here', placeholder: 'e.g. 4', version: 'v7' });
        expect(after.saveState.value).toBe('saved');
    });

    it('puts back an edit whose save the server refused because the page went while an earlier save was on its way', async () => {
        // Measured with a timed probe in a real browser: as a page goes, an in-flight `keepalive` request FAILS on the page's
        // side yet still reaches the server. The queue then sent the next edit at the old token, the server refused it
        // (409), and only the earlier write landed — not the last one this tab sent.
        const first = makeStore();
        first.fields.value[0].hint = 'Help one.';
        first.touch(first.fields.value[0].uid, 'field');
        mock.mockImplementationOnce(() => new Promise<Response>(() => undefined));
        first.flushForLeave(); // sent as the page goes; it lands after the next page was served
        await flushPromises();

        let fail: (reason: unknown) => void = () => {};
        mock.mockImplementationOnce(() => new Promise<Response>((_resolve, reject) => (fail = reject)));
        const second = makeStore(); // served before the help text landed: it is put back and sent again
        expect(second.fields.value[0].hint).toBe('Help one.');
        await flushPromises();
        second.fields.value[0].placeholder = 'e.g. 4';
        second.touch(second.fields.value[0].uid, 'field');
        mock.mockImplementationOnce(() =>
            Promise.resolve(jsonResponse(409, { current: { ...WHOLE_NUMBER, hint: 'Help one.', version: 'v8' }, message: 'Changed elsewhere.' })),
        );
        // M176 (`R-c4802b60`): that 409's row is this page's own put-back, so the page sends the newer edit once more at
        // `v8` — and, the page going, that request fails too. What the third page proves is unchanged: an edit no write
        // landed is put back.
        mock.mockImplementationOnce(() => Promise.reject(new TypeError('Failed to fetch')));
        second.flushForLeave();
        fail(new TypeError('Failed to fetch')); // the page is going
        await flushPromises();

        // The third page: the help text landed (the first page's write), the placeholder did not.
        const third = makeStore(serverField({ ...WHOLE_NUMBER, hint: 'Help one.', version: 'v8' }));
        expect(third.fields.value[0].placeholder).toBe('e.g. 4');
        await third.whenIdle();
        await flushPromises();
        expect(patches().at(-1)).toMatchObject({ hint: 'Help one.', placeholder: 'e.g. 4', version: 'v8' });
    });

    it('drops a kept edit when the question moved on the server since, rather than writing over it', async () => {
        const before = makeStore();
        const wrapper = await mountOn(before);
        await labelled(wrapper, 'Label').setValue('People here');
        wrapper.unmount();

        const after = makeStore(serverField({ ...WHOLE_NUMBER, label: 'Renamed elsewhere', version: 'v7' }));
        await after.whenIdle();

        expect(after.fields.value[0].label).toBe('Renamed elsewhere');
        expect(patches()).toEqual([]);
    });

    it('takes a 409 whose question already holds this very edit as saved, with no conflict to resolve', async () => {
        const store = makeStore();
        const wrapper = await mountOn(store);
        mock.mockImplementationOnce(() =>
            Promise.resolve(jsonResponse(409, { current: { ...WHOLE_NUMBER, label: 'People here', version: 'v9' }, message: 'Changed elsewhere.' })),
        );

        await labelled(wrapper, 'Label').setValue('People here');
        await debounceElapses(store);

        expect(store.conflict.value).toBeNull();
        expect(store.fields.value[0].version).toBe('v9');
        expect(store.saveState.value).toBe('saved');
    });
});

describe('a 409 over an edit the server already holds is judged on what was SENT, as the server stores it', () => {
    it('is saved, not a conflict, though the author typed the next setting while the request was out', async () => {
        // Measured in a real browser: the 409 was compared with the field as it was NOW — the next setting already in it —
        // so it never matched, a conflict was raised over nothing, and the next save went at a spent token.
        const store = makeStore();
        let answer: (value: Response) => void = () => {};
        mock.mockImplementationOnce(() => new Promise<Response>((resolve) => (answer = resolve)));
        const [field] = store.fields.value;

        field.label = 'People here';
        store.touch(field.uid, 'field');
        await vi.advanceTimersByTimeAsync(600);
        field.placeholder = 'e.g. 4'; // typed while the label's save is out
        store.touch(field.uid, 'field');
        answer(jsonResponse(409, { current: { ...WHOLE_NUMBER, label: 'People here', version: 'v9' }, message: 'Changed elsewhere.' }));
        await debounceElapses(store);

        expect(store.conflict.value).toBeNull();
        expect(patches().at(-1)).toMatchObject({ label: 'People here', placeholder: 'e.g. 4', version: 'v9' });
        expect(store.saveState.value).toBe('saved');
    });

    it('takes a minimum written with no group key as the same rule the server sends back with an empty group', async () => {
        const store = makeStore();
        const [field] = store.fields.value;
        // The row the Basics "Allow negative numbers" box wrote until M176 (and code that knows nothing of groups still
        // writes): no `logic_group`, so `fieldPayload()` leaves the key out.
        field.validations = [{ rule_type: 'min_value', operator: null, rule_value: '0', expression: null, error_message: null, related_field_key: null, sequence: 0 }];
        store.touch(field.uid, 'field');
        mock.mockImplementationOnce(() =>
            Promise.resolve(
                jsonResponse(409, {
                    current: { ...WHOLE_NUMBER, version: 'v9', validations: [{ rule_type: 'min_value', operator: null, rule_value: '0', expression: null, error_message: null, related_field_key: null, logic_group: null, logic_operator: null, sequence: 0 }] },
                    message: 'Changed elsewhere.',
                }),
            ),
        );
        await debounceElapses(store);

        expect(store.conflict.value).toBeNull();
        expect(store.fields.value[0].version).toBe('v9');
        expect(store.saveState.value).toBe('saved');
    });
});

describe('a save that failed is never reported as saved (R-fdc743ab, R-76474e31)', () => {
    it('still reads "Not saved" after a later save of another question lands', async () => {
        const store = useBuilderStore(
            pageProps({
                fields: [WHOLE_NUMBER, serverField({ id: 'f2', key: 'age', label: 'Age', sequence: 2 })],
                palette: EDITOR_PALETTE,
                enums: NUMBER_ENUMS,
            }),
        );
        mock.mockImplementationOnce(() => Promise.reject(new TypeError('Failed to fetch')));

        const [first, second] = store.fields.value;
        first.label = 'People here';
        store.touch(first.uid, 'field');
        await debounceElapses(store);
        second.label = 'Age in years';
        store.touch(second.uid, 'field');
        await debounceElapses(store);

        expect(patches().map((body) => body.label)).toEqual(['People here', 'Age in years']);
        expect(store.saveState.value).toBe('failed');
        expect(store.saveError.value).not.toBeNull();
    });

    it('says in plain words that the session ended, and Retry sends the edit again after signing back in', async () => {
        const store = makeStore();
        mock.mockImplementationOnce(() => Promise.resolve({ status: 419, ok: false, json: () => Promise.reject(new SyntaxError('html')) } as unknown as Response));

        const [field] = store.fields.value;
        field.label = 'People here';
        store.touch(field.uid, 'field');
        await debounceElapses(store);

        expect(store.saveState.value).toBe('failed');
        expect(store.saveError.value).toMatch(/signed out/i);
        expect(store.saveError.value).not.toMatch(/419/);

        await store.retryUnsaved();
        await flushPromises();

        expect(patches().map((body) => body.label)).toEqual(['People here', 'People here']);
        expect(store.saveState.value).toBe('saved');
        expect(store.saveError.value).toBeNull();
    });
});

describe('an Expression rule never blocks the other settings (R-7ebfb08e)', () => {
    it('shows the expression box at once, and a save leaves out a rule with neither a check nor an expression', async () => {
        const store = makeStore();
        const wrapper = await mountOn(store);
        await openTab(wrapper, 'Validation');
        await wrapper.findAll('button').find((button) => button.text() === 'Add rule')!.trigger('click');

        await wrapper.find('[aria-label="Rule 1 type"]').setValue('expression');
        expect(wrapper.find('[aria-label="Rule 1 expression"]').exists()).toBe(true);

        // Another setting on the same question, while the expression is still empty.
        await openTab(wrapper, 'Basics');
        await labelled(wrapper, 'Help text').setValue('Everyone who sleeps here.');
        await debounceElapses(store);

        const last = patches().at(-1)!;
        expect(last.hint).toBe('Everyone who sleeps here.');
        expect(last.validations).toEqual([]);
        expect(store.saveState.value).toBe('saved');
    });
});

describe('"Save to library" copies the question with its latest edit (R-4d50e3c8)', () => {
    it('sends the waiting edit before asking the server to copy the question', async () => {
        const store = makeStore();
        const wrapper = await mountOn(store);
        await labelled(wrapper, 'Label').setValue('People here');

        await openTab(wrapper, 'Advanced');
        await wrapper.findAll('button').find((button) => button.text() === 'Save to library')!.trigger('click');
        await store.whenIdle();
        await flushPromises();

        const order = requestLog(mock).map((request) => `${request.method} ${request.url.split('/').slice(-1)[0]}`);
        expect(order).toEqual(['PATCH f1', 'POST save-to-library']);
    });
});

describe('a reload the server read before this tab\'s own save committed (M276, R-9511b200)', () => {
    /*
     * Measured under a server answering four requests side by side, as the testing box's Apache does: the reload's GET
     * read the question BEFORE the save the old page sent as it went had committed. The new page held the older content
     * at the older token, took it for someone else's write, and dropped the edit — and the next save met "This item
     * changed elsewhere" over the tab's own edit. Tokens are revisions since M276, so these cases use digits: a token
     * that is not one (the 'v7' of every case above, a page from before the deploy) keeps the behaviour those cases prove.
     */
    let revision = 5;

    /** The server keeps whatever it is sent and answers with the next revision. */
    function serverCountsRevisions(): void {
        mock.mockImplementation((_url: string, init?: RequestInit) => {
            const body = typeof init?.body === 'string' ? (JSON.parse(init.body) as Record<string, unknown>) : {};
            revision += 1;

            return Promise.resolve(jsonResponse(200, { ...WHOLE_NUMBER, ...body, id: 'f1', version: String(revision) }));
        });
    }

    const at = (version: string, overrides: Partial<ServerField> = {}) => serverField({ ...WHOLE_NUMBER, ...overrides, version });

    beforeEach(() => {
        revision = 5;
        serverCountsRevisions();
    });

    it('orders two revisions as numbers, and says nothing of a token that is not one', () => {
        expect(isOlderToken('5', '6')).toBe(true);
        expect(isOlderToken('9', '10')).toBe(true); // not as text, where "9" sorts after "10"
        expect(isOlderToken('6', '6')).toBe(false);
        expect(isOlderToken('7', '6')).toBe(false);
        expect(isOlderToken('v5', '6')).toBe(false);
        expect(isOlderToken('2026-12-11T00:00:00.000000+00:00', '6')).toBe(false);
        expect(isOlderToken(null, '6')).toBe(false);
    });

    it('shows what this tab\'s save confirmed when the reload read the question before that save committed, and sends nothing', async () => {
        const first = makeStore(at('5'));
        first.fields.value[0].label = 'People here';
        first.touch(first.fields.value[0].uid, 'field');
        await debounceElapses(first); // landed: the server holds "People here" at 6
        expect(first.fields.value[0].version).toBe('6');

        const second = makeStore(at('5')); // the GET read the row before that save committed
        expect(second.fields.value[0].label).toBe('People here');
        expect(second.fields.value[0].version).toBe('6');
        await second.whenIdle();
        await flushPromises();

        expect(patches()).toHaveLength(1);
        expect(second.saveState.value).toBe('idle'); // nothing is owed: the page says what an untouched builder says
    });

    it('forgets what a save confirmed once a reload reads the question at that revision or later', async () => {
        const first = makeStore(at('5'));
        first.fields.value[0].label = 'People here';
        first.touch(first.fields.value[0].uid, 'field');
        await debounceElapses(first);

        const second = makeStore(at('7', { label: 'Renamed elsewhere' })); // somebody else's write, after ours
        expect(second.fields.value[0].label).toBe('Renamed elsewhere');
        await second.whenIdle();
        expect(patches()).toHaveLength(1);

        const third = makeStore(at('5')); // nothing is kept to put back any more
        expect(third.fields.value[0].label).toBe('Household size');
    });

    it('puts an unsent edit back over a stale read, sends it at the newer revision, and takes its own landed save as saved', async () => {
        const first = makeStore(at('5'));
        const [field] = first.fields.value;
        field.label = 'People here';
        first.touch(field.uid, 'field');
        await debounceElapses(first); // the server holds the label at 6

        field.placeholder = 'e.g. 4';
        first.touch(field.uid, 'field');
        mock.mockImplementationOnce(() => new Promise<Response>(() => undefined)); // sent as the page goes; lands later, at 7
        first.flushForLeave();
        await flushPromises();

        // The reload's GET read the question before even the label's save committed.
        mock.mockImplementationOnce(() =>
            Promise.resolve(jsonResponse(409, { current: { ...WHOLE_NUMBER, label: 'People here', placeholder: 'e.g. 4', version: '7' }, message: 'Changed elsewhere.' })),
        );
        const second = makeStore(at('5'));
        expect(second.fields.value[0]).toMatchObject({ label: 'People here', placeholder: 'e.g. 4' });
        await second.whenIdle();
        await flushPromises();

        expect(patches().at(-1)).toMatchObject({ label: 'People here', placeholder: 'e.g. 4', version: '6' });
        expect(second.conflict.value).toBeNull();
        expect(second.fields.value[0].version).toBe('7');
        expect(second.saveState.value).toBe('saved');
    });

    it('takes a 409 showing what the page before sent as that page\'s own write, and sends the put-back again', async () => {
        const first = makeStore(at('5'));
        const [field] = first.fields.value;
        field.placeholder = 'e.g. 3';
        first.touch(field.uid, 'field');
        mock.mockImplementationOnce(() => new Promise<Response>(() => undefined)); // on its way when the page goes
        await vi.advanceTimersByTimeAsync(600);
        field.placeholder = 'e.g. 4'; // typed while it was out; the queue never got to send it
        first.touch(field.uid, 'field');
        first.flushForLeave();
        await flushPromises();

        // The reload read the row before "e.g. 3" committed; then it landed, so the put-back of "e.g. 4" meets a 409
        // showing "e.g. 3" — something the page before sent, and nobody else's.
        mock.mockImplementationOnce(() =>
            Promise.resolve(jsonResponse(409, { current: { ...WHOLE_NUMBER, placeholder: 'e.g. 3', version: '6' }, message: 'Changed elsewhere.' })),
        );
        const second = makeStore(at('5'));
        expect(second.fields.value[0].placeholder).toBe('e.g. 4');
        await second.whenIdle();
        await flushPromises();

        expect(second.conflict.value).toBeNull();
        expect(patches().at(-1)).toMatchObject({ placeholder: 'e.g. 4', version: '6' });
        expect(second.saveState.value).toBe('saved');
    });
});
