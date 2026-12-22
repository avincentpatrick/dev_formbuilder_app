/**
 * M266 (`R-b510ae07`) — the "Save and finish later" settings section: what it shows, what it writes, and how it
 * takes back an optimistic tick the server refused.
 *
 * `FormSaveResumeSettingsTest` pins the route, both gates and the stored column. What no PHP test can see is
 * this side of the seam: the URL is a template literal here, and the revert runs only on the Inertia callbacks
 * this file passes. M266 measured, in a browser, which callback each refusal reaches:
 * - a refused VALUE comes back as validation errors → `onError`;
 * - a 403 (editing rights lost while the settings were open) is an HTTP error → `onHttpException`, NEVER
 *   `onError`. Before M266 the box stayed changed behind Inertia's error dialog;
 * - a PLAN refusal reaches neither: the route redirects back with an error toast, and the section leaves the
 *   settings because the page's entitlements no longer carry the feature.
 */

import { mount } from '@vue/test-utils';
import { describe as group, beforeEach, expect, it, vi } from 'vitest';

import SaveResumePanel from './SaveResumePanel.vue';

interface Patch {
    url: string;
    payload: Record<string, unknown>;
    opts: {
        onError?: () => void;
        onHttpException?: (response: unknown) => unknown;
        preserveScroll?: boolean;
        preserveState?: boolean;
    };
}

const patches: Patch[] = [];

vi.mock('@inertiajs/vue3', () => ({
    router: {
        patch: (url: string, payload: Record<string, unknown>, opts: Patch['opts']) =>
            patches.push({ url, payload, opts }),
    },
}));

function mountPanel(enabled = false, open = true) {
    return mount(SaveResumePanel, { props: { open, formId: 'form-1', enabled } });
}

function box(wrapper: ReturnType<typeof mountPanel>): HTMLInputElement {
    return wrapper.get('input[type="checkbox"]').element as HTMLInputElement;
}

beforeEach(() => {
    patches.length = 0;
});

group('SaveResumePanel — seeding', () => {
    it('shows what the form holds, in both directions', () => {
        const off = mountPanel(false);
        expect(box(off).checked).toBe(false);
        off.unmount();

        const on = mountPanel(true);
        expect(box(on).checked).toBe(true);
        on.unmount();
    });

    it('re-seeds on reopen, so a stale optimistic tick cannot outlive the dialog', async () => {
        // The modal keeps a visited section mounted, so without the `open` watch a value the server never
        // stored would still be on screen the next time the settings open.
        const wrapper = mountPanel(false, false);

        await wrapper.setProps({ open: true });
        await wrapper.get('input[type="checkbox"]').setValue(true);
        expect(box(wrapper).checked).toBe(true);

        await wrapper.setProps({ open: false });
        await wrapper.setProps({ open: true });
        expect(box(wrapper).checked).toBe(false);

        wrapper.unmount();
    });
});

group('SaveResumePanel — the write', () => {
    it("patches the form's own save-resume route with the column the request validates", async () => {
        const wrapper = mountPanel(false);

        await wrapper.get('input[type="checkbox"]').setValue(true);

        expect(patches).toHaveLength(1);
        expect(patches[0].url).toBe('/forms/form-1/save-resume');
        expect(patches[0].payload).toEqual({ save_and_resume: true });
        expect(patches[0].opts.preserveScroll).toBe(true);
        expect(patches[0].opts.preserveState).toBe(true);

        wrapper.unmount();
    });

    it('sends false when the box is cleared', async () => {
        // A panel that always sends `true` passes the case above and fails this one.
        const wrapper = mountPanel(true);

        await wrapper.get('input[type="checkbox"]').setValue(false);

        expect(patches[0].payload).toEqual({ save_and_resume: false });

        wrapper.unmount();
    });
});

group('SaveResumePanel — a refused write', () => {
    it('puts the box back when the value is refused', async () => {
        const wrapper = mountPanel(false);

        await wrapper.get('input[type="checkbox"]').setValue(true);
        patches[0].opts.onError?.();
        await wrapper.vm.$nextTick();

        expect(box(wrapper).checked).toBe(false);

        wrapper.unmount();
    });

    it('puts the box back after a 403, and still lets Inertia say why', async () => {
        // ⛔ The case M266 exists for: a 403 never reaches `onError`. Returning `false` from this callback would
        // suppress Inertia's error dialog, leaving the person with a box that flicked back and no reason.
        const wrapper = mountPanel(true);

        await wrapper.get('input[type="checkbox"]').setValue(false);
        expect(box(wrapper).checked).toBe(false);

        expect(patches[0].opts.onHttpException, 'no 403 handler: the box would stay cleared').toBeTypeOf('function');
        const returned = patches[0].opts.onHttpException?.({ status: 403 });
        await wrapper.vm.$nextTick();

        expect(box(wrapper).checked).toBe(true);
        expect(returned).toBeUndefined();

        wrapper.unmount();
    });
});
