import { shallowMount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { MdsAlert, MdsEmptyState } from '@meridian/design-system';

/**
 * `/settings/sso` — which cards the page shows, by plan and by what the workspace holds (M293, `R-387dd26e`).
 *
 * The Pest suite proves the server keeps the page and its signpost reachable for a workspace holding only an
 * email domain (`SsoSettingsCardTest`), and `cards.test.ts` mounts the domains card itself. Neither renders the
 * PAGE, whose own `v-if` decides whether the card appears at all. A downgraded workspace with a domain and no
 * connection must still see the card, because removing the domain is the one thing left for it to do there.
 *
 * `shallowMount` deliberately: every card is stubbed, so this asserts which cards the page mounts and nothing
 * about the cards themselves.
 */
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    router: { patch: vi.fn(), delete: vi.fn() },
}));

const Sso = (await import('./Sso.vue')).default;

function props(overrides: Record<string, unknown> = {}) {
    return {
        data: null,
        sp: {
            entity_id: 'http://acme.meridian.test/sso/saml/metadata',
            acs_url: 'http://acme.meridian.test/sso/saml/acs',
            metadata_url: 'http://acme.meridian.test/sso/saml/metadata',
            login_url: 'http://acme.meridian.test/sso/saml/login',
        },
        can: { configure: false, manage: true },
        entitled: false,
        roles: [],
        nameIdFormats: [],
        attributeKeys: [],
        failures: [],
        domains: [],
        ...overrides,
    };
}

const domain = {
    domain: 'acme.test',
    status: 'verified',
    verification: null,
    verified_at: '2026-12-20T09:00:00+00:00',
    last_checked_at: '2026-12-20T09:00:00+00:00',
    failure_reason: null,
    failure_hint: null,
};

describe('Settings/Sso — which cards the page mounts', () => {
    it('shows the domains card, and the plan notice, to a downgraded workspace holding only a domain', () => {
        const wrapper = shallowMount(Sso, { props: props({ domains: [domain] }) });

        expect(wrapper.findComponent({ name: 'SsoDomainsCard' }).exists()).toBe(true);
        expect(wrapper.findComponent(MdsAlert).exists()).toBe(true);
        // The connection cards are the paid surface, and there is no connection to show.
        expect(wrapper.findComponent({ name: 'SpDetailsCard' }).exists()).toBe(false);
        expect(wrapper.findComponent({ name: 'IdpMetadataCard' }).exists()).toBe(false);
        expect(wrapper.findComponent(MdsEmptyState).exists()).toBe(false);
    });

    it('shows only the plan message to a workspace that is neither entitled nor holding anything', () => {
        const wrapper = shallowMount(Sso, { props: props() });

        expect(wrapper.findComponent({ name: 'SsoDomainsCard' }).exists()).toBe(false);
        expect(wrapper.findComponent(MdsEmptyState).exists()).toBe(true);
    });

    it('shows the domains card beside the connection cards to an entitled workspace with nothing set up', () => {
        const wrapper = shallowMount(Sso, { props: props({ entitled: true, can: { configure: true, manage: true } }) });

        expect(wrapper.findComponent({ name: 'SsoDomainsCard' }).exists()).toBe(true);
        expect(wrapper.findComponent({ name: 'SpDetailsCard' }).exists()).toBe(true);
        expect(wrapper.findComponent(MdsAlert).exists()).toBe(false);
    });
});
