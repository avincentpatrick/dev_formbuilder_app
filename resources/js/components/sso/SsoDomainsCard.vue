<script setup lang="ts">
/**
 * The workspace's email domains for single sign-on (M293, `R-387dd26e` — ADR-0016 §D34).
 *
 * Single sign-on brings in a NEW person only when their address is at a domain this workspace has proven it
 * controls; members already here sign in either way. Until M293 an operator ran `sso:domains` on the box to prove
 * one. Here an Owner or Admin adds the domain, publishes the TXT record it shows, and checks it.
 *
 * The `/domains` card is the model, less what does not apply: nothing is served from an email domain, so there is
 * no activation, no primary and no hourly sweep — which is why the TXT record shows only while a domain waits, and
 * why no sentence here promises "we will keep checking".
 *
 * Gating mirrors the page: `canConfigure` (Owner/Admin AND the plan) adds and checks, because both widen who single
 * sign-on may admit; `canManage` (Owner/Admin alone) keeps Remove after a downgrade.
 */
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { MdsBadge, MdsButton, MdsCard, MdsFormField, MdsIcon, MdsModal, MdsTextInput } from '@meridian/design-system';
import DnsRecordBlock from '@/components/domains/DnsRecordBlock.vue';
import { absoluteTime, relativeTime } from '@/components/notifications/relative-time';
import type { SsoDomainRow } from './types';

defineProps<{
    domains: SsoDomainRow[];
    /** Owner/Admin AND the plan — adding and checking a domain. */
    canConfigure: boolean;
    /** Owner/Admin alone — removing one, which a downgraded workspace can always do. */
    canManage: boolean;
}>();

const form = useForm({ domain: '' });
/** The domain whose check is in flight, so only its button shows a spinner. */
const busyDomain = ref<string | null>(null);
const removeTarget = ref<SsoDomainRow | null>(null);

/** The router constrains `{domain}` to `[A-Za-z0-9.-]+`; encoded anyway, so the URL's safety lives where it is built. */
function domainUrl(domain: string, suffix = ''): string {
    return `/settings/sso/domains/${encodeURIComponent(domain)}${suffix}`;
}

function add(): void {
    form.post('/settings/sso/domains', {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function check(row: SsoDomainRow): void {
    busyDomain.value = row.domain;
    router.post(domainUrl(row.domain, '/verify'), {}, {
        preserveScroll: true,
        onFinish: () => (busyDomain.value = null),
    });
}

function confirmRemove(): void {
    const target = removeTarget.value;
    if (target === null) return;

    router.delete(domainUrl(target.domain), {
        preserveScroll: true,
        onFinish: () => (removeTarget.value = null),
    });
}
</script>

<template>
    <MdsCard class="settings-card">
        <template #header>
            <div class="settings-card__head">
                <MdsIcon name="mail" size="sm" aria-hidden="true" />
                <h2 class="settings-card__title">Email domains</h2>
            </div>
        </template>

        <p class="settings-card__intro">
            Single sign-on lets a new person join only when their email address is at a domain this workspace has
            proven it controls. Members already here sign in as normal either way.
        </p>

        <p v-if="domains.length === 0" class="sso-domains__none" data-sso-domains-empty>
            No email domains yet, so single sign-on cannot bring in anyone new.
        </p>

        <ul v-else role="list" class="sso-domains">
            <li v-for="row in domains" :key="row.domain" class="sso-domains__row" :data-sso-domain="row.domain">
                <div class="sso-domains__head">
                    <span class="sso-domains__name">{{ row.domain }}</span>
                    <MdsBadge
                        :variant="row.status === 'verified' ? 'success' : 'warning'"
                        :label="row.status === 'verified' ? 'Verified' : 'Waiting for DNS'"
                        dot
                    />
                </div>

                <p v-if="row.status === 'verified' && row.verified_at" class="sso-domains__meta">
                    Verified <time :datetime="row.verified_at" :title="absoluteTime(row.verified_at)">{{ relativeTime(row.verified_at) }}</time>.
                    New people with an address here can join through single sign-on.
                </p>

                <template v-else-if="row.status === 'pending'">
                    <p class="sso-domains__hint">
                        {{ row.failure_hint ?? 'Publish this record at your DNS provider, then check it.' }}
                    </p>
                    <DnsRecordBlock v-if="row.verification" :name="row.verification.name" :value="row.verification.value" />
                    <p v-if="row.last_checked_at" class="sso-domains__meta">
                        Last checked
                        <time :datetime="row.last_checked_at" :title="absoluteTime(row.last_checked_at)">{{ relativeTime(row.last_checked_at) }}</time>.
                    </p>
                </template>

                <div v-if="canManage" class="sso-domains__actions">
                    <MdsButton
                        v-if="canConfigure && row.status === 'pending'"
                        variant="secondary"
                        size="sm"
                        icon-left="activity"
                        :loading="busyDomain === row.domain"
                        @click="check(row)"
                    >
                        Check DNS
                    </MdsButton>
                    <MdsButton
                        variant="tertiary"
                        size="sm"
                        icon-left="trash"
                        :aria-label="`Remove ${row.domain}`"
                        :disabled="busyDomain === row.domain"
                        @click="removeTarget = row"
                    >
                        Remove
                    </MdsButton>
                </div>
            </li>
        </ul>

        <form v-if="canConfigure" class="sso-domains__form" data-sso-domains-form @submit.prevent="add">
            <MdsFormField
                label="Add an email domain"
                help="The part of your email addresses after the @, such as example.org."
                :error="form.errors.domain"
                v-slot="{ id, describedby, invalid }"
            >
                <MdsTextInput
                    :id="id"
                    v-model="form.domain"
                    name="domain"
                    autocomplete="off"
                    spellcheck="false"
                    placeholder="example.org"
                    :describedby="describedby"
                    :invalid="invalid"
                />
            </MdsFormField>
            <div class="sso-domains__form-actions">
                <MdsButton type="submit" variant="secondary" icon-left="plus" :loading="form.processing">Add domain</MdsButton>
            </div>
        </form>

        <MdsModal :open="removeTarget !== null" title="Remove this email domain?" @close="removeTarget = null">
            <p v-if="removeTarget?.status === 'verified'" class="sso-domains__confirm">
                New people with an address at <strong>{{ removeTarget?.domain }}</strong> will no longer be able to join
                through single sign-on. Members already here are unaffected. Adding it back needs a new TXT record.
            </p>
            <p v-else class="sso-domains__confirm">
                <strong>{{ removeTarget?.domain }}</strong> is not verified yet, so nothing else changes. Its TXT record
                will no longer be needed.
            </p>
            <template #actions>
                <MdsButton variant="tertiary" @click="removeTarget = null">Cancel</MdsButton>
                <MdsButton variant="destructive" icon-left="trash" @click="confirmRemove">Remove</MdsButton>
            </template>
        </MdsModal>
    </MdsCard>
</template>

<style scoped>
/* Re-declared, not inherited — scoped CSS reaches a child SFC's root node only (the ModulesCard note). */
.settings-card__head {
    display: flex;
    align-items: center;
    gap: var(--mds-space-2);
    color: var(--mds-color-text-secondary);
}

.settings-card__title {
    margin: 0;
    font-family: var(--mds-font-family-display);
    font-size: var(--mds-type-heading-3-font-size);
    line-height: var(--mds-type-heading-3-line-height);
    font-weight: var(--mds-type-heading-3-font-weight);
    color: var(--mds-color-text-heading);
}

.settings-card__intro {
    margin: 0 0 var(--mds-space-4);
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
}

.sso-domains__none {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
}

.sso-domains {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
}

.sso-domains__row {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-2);
    min-width: 0;
}

.sso-domains__row + .sso-domains__row {
    margin-block-start: var(--mds-space-3);
    padding-block-start: var(--mds-space-3);
    border-block-start: 1px solid var(--mds-color-border-default);
}

.sso-domains__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--mds-space-2);
}

.sso-domains__name {
    min-width: 0;
    font-weight: var(--mds-font-weight-semibold);
    color: var(--mds-color-text-heading);
    overflow-wrap: anywhere;
}

.sso-domains__hint,
.sso-domains__meta,
.sso-domains__confirm {
    margin: 0;
    font-size: var(--mds-type-body-sm-font-size);
    line-height: var(--mds-type-body-sm-line-height);
    color: var(--mds-color-text-secondary);
}

.sso-domains__confirm {
    color: var(--mds-color-text-body);
}

.sso-domains__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--mds-space-2);
}

.sso-domains__form {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-3);
    margin-block-start: var(--mds-space-4);
    padding-block-start: var(--mds-space-4);
    border-block-start: 1px solid var(--mds-color-border-default);
}

.sso-domains__form-actions {
    display: flex;
    justify-content: flex-end;
}
</style>
