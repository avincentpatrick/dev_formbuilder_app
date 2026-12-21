import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { ScanPage } from '@/components/ocr/scan-review';

/**
 * Increment I9a — the submission detail page's action gate.
 *
 * ONE THING IS UNDER TEST HERE AND IT IS A CLASS OF BUG, NOT A STATUS. `SubmissionReviewService` refuses any
 * transition whose source status it does not NAME (a positive `$from` list); this page used to offer Archive
 * for anything it did not EXCLUDE (`s !== 'archived' && s !== 'draft'`). The two agreed only by coincidence,
 * and every new `SubmissionStatus` broke the coincidence in the same direction: a button the server refuses.
 *
 * `screened_out` is the case that made it matter rather than merely untidy — `archived` consumes a
 * `max_responses` slot and `screened_out` deliberately does not, so the transition the old gate offered would
 * have retroactively overfilled a paid cap. The sweep below asserts the client's offered set EQUALS the
 * server's accepted set, so a future status has to be added to both on purpose.
 */

vi.mock('@inertiajs/vue3', () => ({
    // J2d — the trail is a SERVER prop now, so no ability mock decides it. `usePage` stays because other
    // parts of this page read it.
    usePage: () => ({ props: { auth: { can: { manageForms: true } } } }),
    Head: { name: 'Head', render: () => null },
    Link: { name: 'Link', template: '<a><slot /></a>' },
    router: { visit: vi.fn(), patch: vi.fn() },
    useForm: () => ({ reason: '', remarks: '', processing: false, errors: {}, patch: vi.fn(), reset: vi.fn() }),
}));

// ⚠️ `#breadcrumbs` RENDERS TOO, AND IT DID NOT UNTIL J2c — which is why this page's navigation could be
// replaced wholesale without a single case in this file noticing. The old `← Back to submissions` link sat
// OUTSIDE `PageHeader` entirely; the trail that replaced it lives in the slot, and a mock that drops the
// slot silently drops the thing under test.
vi.mock('@/components/shell/PageHeader.vue', () => ({
    default: {
        name: 'PageHeader',
        template: '<header><slot name="breadcrumbs" /><slot name="actions" /></header>',
    },
}));

// Imported AFTER the mocks so the component resolves them.
const Show = (await import('./Show.vue')).default;

/** Every value `SubmissionStatus` can hold, kept in the enum's own order. */
const ALL_STATUSES = [
    'draft',
    'submitted',
    'screened_out',
    'under_review',
    'approved',
    'returned',
    'archived',
] as const;

/**
 * `SubmissionReviewService::archive()`'s `$from` list, HAND-TRANSCRIBED — and the limitation is stated rather
 * than glossed, because it bounds what this file can prove. There is no generated TypeScript mirror of
 * `SubmissionStatus` in this repo, so a client test cannot read the server's list; both constants here are
 * literals a person maintains. Someone changing the Vue gate could edit them in the same commit and silence
 * the failure.
 *
 * What makes the pair still worth having is that the PHP half does NOT have that weakness:
 * `ScreenedOutTest`'s "archives exactly the four statuses that consumed a slot" sweep drives the real service
 * over `SubmissionStatus::cases()`, so the server's accepted set is pinned against the enum itself. This file
 * pins the client against a transcription of that set. Two locks, one of them soft — not one lock across both.
 */
const SERVER_ARCHIVABLE = ['submitted', 'under_review', 'approved', 'returned'];

/**
 * `SubmissionAnswerEditService::EDITABLE`, hand-transcribed under the same caveat as `SERVER_ARCHIVABLE`
 * above — and with the same compensating lock on the PHP side: `SubmissionAnswerEditTest`'s "accepts exactly
 * the four finalized non-terminal states" drives the real constant against `SubmissionStatus::cases()`, so
 * the server's set is pinned to the enum itself and this file pins the client to a transcription of it.
 *
 * It happens to equal `SERVER_ARCHIVABLE` today. They are written out separately anyway, because they answer
 * different questions — "may this be retired" and "may this be corrected" — and collapsing them into one
 * constant would make a future divergence look like a typo.
 */
const SERVER_EDITABLE = ['submitted', 'under_review', 'approved', 'returned'];

function mountAt(status: string, canReview = true, canUpdate = true, scanPages: ScanPage[] = []) {
    return mount(Show, {
        props: {
            submission: {
                id: 's1',
                form_id: 'f1',
                form_title: 'Survey',
                version_number: 1,
                status,
                status_label: status,
                source: 'guest',
                source_label: 'Guest',
                respondent: 'Anonymous',
                locale: null,
                submitted_at: null,
                finalized_at: null,
                review: { validator: null, validated_at: null, returned_reason: null, remarks: null },
            },
            blocks: [],
            can: { review: canReview, update: canUpdate },
            pdf: null,
            scan_pages: scanPages,
            crumbs: [
                { label: 'Forms', href: '/forms' },
                { label: 'Survey', href: '/forms/f1' },
                { label: 'Responses', href: '/forms/f1/submissions' },
                { label: 'Response' },
            ],
        },
        global: {
            stubs: {
                MdsBadge: true,
                MdsCard: { template: '<div><slot name="header" /><slot /></div>' },
                MdsFormField: { template: '<div><slot /></div>' },
                MdsModal: { template: '<div><slot /></div>' },
                MdsTextarea: true,
            },
        },
    });
}

/**
 * The action-bar TRANSITION button labels, in DOM order.
 *
 * `:not(a *)` excludes the "Edit answers" affordance (I9c), which is an `MdsButton` wrapped in an Inertia
 * `<Link>` — a real `<button>` inside an `<a>`. It is navigation, not a transition, and `offeredLinks()`
 * below is what reads it.
 */
function offeredActions(status: string, canReview = true, canUpdate = true): string[] {
    return mountAt(status, canReview, canUpdate)
        .findAll('header button')
        .filter((b) => b.element.closest('a') === null)
        .map((b) => b.text().trim());
}

/** The action-bar LINK labels currently offered, in DOM order — an `<a>` wrapping a button (I9c). */
function offeredLinks(status: string, canReview = true, canUpdate = true): string[] {
    return mountAt(status, canReview, canUpdate)
        .findAll('header a')
        .map((a) => a.text().trim());
}

describe('Show.vue — the archive gate (I9a)', () => {
    it('offers Archive for exactly the statuses the server will accept', () => {
        const offered = ALL_STATUSES.filter((s) => offeredActions(s).includes('Archive'));

        expect([...offered]).toEqual(SERVER_ARCHIVABLE);
    });

    it('never offers Archive on a screened-out submission', () => {
        // Stated on its own as well as inside the sweep, because this is the case with a consequence: the
        // transition would convert a non-capacity-consuming row into a consuming one.
        expect(offeredActions('screened_out')).not.toContain('Archive');
    });

    it('still offers the ordinary review actions, so the gate is not simply off', () => {
        // The anti-vacuity half. A component that rendered no buttons at all would satisfy both cases above.
        expect(offeredActions('submitted')).toEqual(['Mark under review', 'Return', 'Approve', 'Archive']);
        expect(offeredActions('under_review')).toEqual(['Return', 'Approve', 'Archive']);
    });

    it('offers nothing at all to a viewer who can neither review nor update', () => {
        expect(mountAt('submitted', false, false).findAll('header button')).toHaveLength(0);
    });
});

/**
 * Increment I9c — the "Edit answers" gate. Same class of bug as the archive gate above, plus one more: it
 * hangs off a DIFFERENT permission. `can.update` is `submissions.edit.any/.own`, which a Reviewer does not
 * hold — folding it into `can.review` would hand every Reviewer the power to rewrite the answers they are
 * meant to be judging.
 */
describe('Show.vue — the edit-answers gate (I9c)', () => {
    it('offers Edit answers for exactly the statuses the server will accept', () => {
        const offered = ALL_STATUSES.filter((s) => offeredLinks(s).includes('Edit answers'));

        expect([...offered]).toEqual(SERVER_EDITABLE);
    });

    it('never offers Edit answers on a screened-out or archived submission', () => {
        // The two the service refuses by name, each for its own reason: a screened-out row has no answers to
        // correct and consumes no capacity slot; an archived one is deliberately terminal.
        expect(offeredLinks('screened_out')).not.toContain('Edit answers');
        expect(offeredLinks('archived')).not.toContain('Edit answers');
    });

    it('never offers Edit answers on a draft — that is the resume page, not this one', () => {
        expect(offeredLinks('draft')).not.toContain('Edit answers');
    });

    it('withholds it from a user who may review but not update', () => {
        // The separation this increment turns on, asserted from the client side.
        expect(offeredLinks('submitted', true, false)).not.toContain('Edit answers');
        expect(offeredActions('submitted')).toContain('Approve');
    });

    it('offers it to a user who may update but not review', () => {
        // The anti-vacuity half, and the real Form Editor case: they hold `submissions.edit.own` and no
        // review key at all, so this link must not be gated on the review permission by accident.
        expect(offeredLinks('submitted', false, true)).toContain('Edit answers');
        // ...and no TRANSITION buttons, which is the half that proves the two gates are independent.
        expect(offeredActions('submitted', false, true)).toEqual([]);
    });
});

describe('the way back (Increment J2c; server-resolved in J2d)', () => {
    it('renders the server’s trail verbatim and synthesises nothing', () => {
        /*
         * ⚠️ THE DEAD END THIS PAGE USED TO BE. Its only navigation was `← Back to submissions`, pointing at
         * the global inbox — so a reviewer who arrived from one form could not return to it.
         *
         * ⚠️ AND THIS ASSERTION CHANGED SHAPE IN J2d, DELIBERATELY. It used to spell the four expected
         * crumbs out, which pinned a trail the CLIENT built. The trail now comes from `CrumbTrail`, and the
         * only thing worth asserting here is that the page passes it through untouched — because the two
         * defects J2d fixed (a hub crumb that 403s for a respondent, and one that 404s for a soft-deleted
         * form) are decidable only on the server, and `CrumbTrailGateTest` is where they are pinned.
         *
         * A pass-through assertion is what would catch this page reintroducing a locally-built crumb.
         */
        const wrapper = mountAt('submitted');
        const items = [
            { label: 'Forms', href: '/forms' },
            { label: 'Survey', href: '/forms/f1' },
            { label: 'Responses', href: '/forms/f1/submissions' },
            { label: 'Response' },
        ];

        expect(wrapper.findComponent({ name: 'Breadcrumb' }).props('items')).toEqual(items);

        wrapper.unmount();
    });

    it('renders an href-less middle crumb as text, so a refused destination is not a link', () => {
        /*
         * The server's refusal reaching the DOM. `CrumbTrail` omits the `href` key on a crumb the reader
         * cannot open; `MdsBreadcrumb` renders that as a span. Without this case, a page that quietly
         * defaulted a missing href back to `/forms/${form_id}` would still pass the pass-through assertion
         * above, because the prop it received would be unchanged.
         */
        const wrapper = mount(Show, {
            props: {
                submission: {
                    id: 's1',
                    form_id: 'f1',
                    form_title: '—',
                    version_number: 1,
                    status: 'submitted',
                    status_label: 'submitted',
                    source: 'guest',
                    source_label: 'Guest',
                    respondent: 'Anonymous',
                    locale: null,
                    submitted_at: null,
                    finalized_at: null,
                    review: { validator: null, validated_at: null, returned_reason: null, remarks: null },
                },
                blocks: [],
                can: { review: true, update: true },
                pdf: null,
                scan_pages: [],
                crumbs: [
                    { label: 'Forms', href: '/forms' },
                    { label: '—' },
                    { label: 'Responses' },
                    { label: 'Response' },
                ],
            },
            global: {
                stubs: {
                    MdsBadge: true,
                    MdsCard: { template: '<div><slot name="header" /><slot /></div>' },
                    MdsFormField: { template: '<div><slot /></div>' },
                    MdsModal: { template: '<div><slot /></div>' },
                    MdsTextarea: true,
                },
            },
        });

        const trail = wrapper.findComponent({ name: 'Breadcrumb' });

        // Exactly one link in the trail: the root. The two middle crumbs are text, and the tail always is.
        expect(trail.findAll('a')).toHaveLength(1);
        expect(trail.text()).toContain('—');

        wrapper.unmount();
    });
});

/**
 * M153 (`R-1e00f872`) — the user's words on staging: "i did not see the 2 photos when i click the submitted
 * response". A response saved from a scan shows the pages it was read from; every other response shows nothing
 * new. The server decides which pages and in what order (`OcrScanResponsePagesTest`); this file pins that the
 * page renders what it is given, under the heading the announcement names.
 */
describe('the scanned pages (M153)', () => {
    const pages: ScanPage[] = [
        { number: 1, url: '/attachments/a2', mime: 'image/png', servable: true },
        { number: 2, url: '/attachments/a1', mime: 'image/jpeg', servable: true },
    ];

    it('shows a scanned response its pages, in the order given, each from its served address', () => {
        const wrapper = mountAt('submitted', true, true, pages);
        const frames = wrapper.findAll('[role="region"]');

        expect(wrapper.find('h2#scan-pages-title').text()).toBe('Scanned pages');
        expect(frames.map((f) => f.attributes('aria-label'))).toEqual(['Page 1 of the scan', 'Page 2 of the scan']);
        expect(frames.map((f) => f.find('img').attributes('src'))).toEqual(['/attachments/a2', '/attachments/a1']);
        expect(wrapper.find('.detail__body').classes()).toContain('detail__body--scan');

        wrapper.unmount();
    });

    it('shows nothing new on a response that was not a scan', () => {
        const wrapper = mountAt('submitted');

        expect(wrapper.find('#scan-pages-title').exists()).toBe(false);
        expect(wrapper.find('[role="region"]').exists()).toBe(false);
        expect(wrapper.find('.detail__body').classes()).not.toContain('detail__body--scan');

        wrapper.unmount();
    });
});

describe('submissions/Show — an answer to a question the form no longer asks (M172, R-a44638b6)', () => {
    it('keeps the answer and marks it with the version that removed the question, and marks nothing else', () => {
        const wrapper = mountAt('submitted');
        // The read model's rows for one block: a retired question's answer, kept, and a question still asked.
        void wrapper.setProps({
            blocks: [
                {
                    id: null,
                    label: null,
                    fields: [
                        { key: 'color', label: 'Color', value: 'Red', removed_in: 2 },
                        { key: 'full_name', label: 'Full name', value: 'Ada', removed_in: null },
                    ],
                },
            ],
        });

        return wrapper.vm.$nextTick().then(() => {
            const marks = wrapper.findAll('[data-removed-in]');
            expect(marks).toHaveLength(1);
            expect(marks[0].text()).toBe('Removed from the form in version 2');
            expect(wrapper.text()).toContain('Red');
        });
    });
});

describe('a respondent\'s own change (M248, D232)', () => {
    it('says when the respondent changed their answers, and says nothing when they never did', () => {
        const never = mountAt('submitted');
        expect(never.find('[data-respondent-amended]').exists()).toBe(false);
        never.unmount();

        const changed = mount(Show, {
            props: {
                ...(mountAt('submitted').props() as Record<string, unknown>),
                submission: {
                    ...((mountAt('submitted').props() as { submission: Record<string, unknown> }).submission),
                    respondent_amended_at: '2026-11-21T03:04:05Z',
                },
            },
            global: {
                stubs: {
                    MdsBadge: true,
                    MdsCard: { template: '<div><slot name="header" /><slot /></div>' },
                    MdsFormField: { template: '<div><slot /></div>' },
                    MdsModal: { template: '<div><slot /></div>' },
                    MdsTextarea: true,
                },
            },
        });

        expect(changed.find('[data-respondent-amended]').text()).toContain('Changed by the respondent');
    });
});

describe('submissions/Show — a photo, a video and a file answer (M299, R-ceb7c76e)', () => {
    it('shows a picture, a video’s first frame and a link, and a name alone for a file not yet served', async () => {
        const wrapper = mountAt('submitted');
        await wrapper.setProps({
            blocks: [
                {
                    id: null,
                    label: null,
                    fields: [
                        { key: 'photo', label: 'Photo', value: 'door.jpg', removed_in: null, files: [{ name: 'door.jpg', url: '/attachments/a1', kind: 'image' }] },
                        { key: 'clip', label: 'Clip', value: 'walk.mp4', removed_in: null, files: [{ name: 'walk.mp4', url: '/attachments/a2', kind: 'video' }] },
                        {
                            key: 'papers',
                            label: 'Papers',
                            value: 'id.pdf; scan.pdf',
                            removed_in: null,
                            files: [
                                { name: 'id.pdf', url: '/attachments/a3', kind: 'file' },
                                { name: 'scan.pdf', url: null, kind: 'file' },
                            ],
                        },
                    ],
                },
            ],
        });

        const picture = wrapper.get('[data-answer-file="image"] img');
        expect(picture.attributes('src')).toBe('/attachments/a1');
        expect(picture.attributes('alt')).toBe('door.jpg');

        const video = wrapper.get('[data-answer-file="video"] video');
        expect(video.attributes('src')).toBe('/attachments/a2');
        expect(video.attributes('preload')).toBe('metadata');
        expect(video.attributes('controls')).toBeDefined();

        const link = wrapper.get('[data-answer-file="file"] a');
        expect(link.attributes('href')).toBe('/attachments/a3');
        expect(link.text()).toBe('id.pdf');

        const pending = wrapper.findAll('[data-answer-file="file"]')[1];
        expect(pending.find('a').exists()).toBe(false);
        expect(pending.text()).toBe('scan.pdf');
    });

    it('keeps the text for an answer with no files', async () => {
        const wrapper = mountAt('submitted');
        await wrapper.setProps({ blocks: [{ id: null, label: null, fields: [{ key: 'photo', label: 'Photo', value: '', removed_in: null, files: null }] }] });

        expect(wrapper.find('[data-answer-file]').exists()).toBe(false);
        expect(wrapper.text()).toContain('—');
    });
});

