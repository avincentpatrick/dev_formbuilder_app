import { mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import TestResultModal from './TestResultModal.vue';
import type { FlashTestResult } from '@/types/inertia';

/**
 * The test-send result modal's reasons (M264, `R-42d2d9e8`).
 *
 * `ConnectorTester` now hands a grant whose token is about to be refused to the refresh job instead of sending,
 * and answers with a bare `[access_renewing]` or `[access_renewal_stalled]` marker. A marker the modal does not
 * know falls back to the code itself, so without its words the tenant would read "access_renewing".
 */

function failed(error: string, status: number | null = null): FlashTestResult {
    return { delivered: false, response_status: status, response_time_ms: status === null ? null : 210, response_body_excerpt: null, error };
}

function render(result: FlashTestResult): VueWrapper {
    // `teleport: true` or MdsModal's panel renders outside the wrapper and is invisible to find().
    return mount(TestResultModal, { props: { open: true, result }, global: { stubs: { teleport: true } } });
}

describe('test result — a send held back while access is renewed', () => {
    it('says access is being renewed and to send again, with no raw code and no empty detail box', () => {
        const wrapper = render(failed('[access_renewing]'));

        expect(wrapper.find('.test-result__lead').text()).toBe('We’re renewing access to this account. Send the test again shortly.');
        expect(wrapper.text()).not.toContain('access_renewing');
        expect(wrapper.find('.test-result__body').exists()).toBe(false);
    });

    it('says a renewal that did not take, and offers reconnecting', () => {
        const wrapper = render(failed('[access_renewal_stalled]', 200));

        expect(wrapper.find('.test-result__lead').text()).toBe(
            'We couldn’t renew access to this account yet. Try again in a few minutes, or reconnect it if this keeps happening.',
        );
        // The provider did answer before the hand-off, so its status stays visible.
        expect(wrapper.find('.test-result__meta').text()).toContain('HTTP 200');
    });
});
