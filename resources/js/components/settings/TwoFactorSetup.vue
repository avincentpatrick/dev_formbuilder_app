<script setup lang="ts">
/**
 * Styled two-factor-authentication enrolment (PRD Feature #14). Drives Fortify's own global 2FA
 * endpoints — this owns only the presentation. Three states, from the `enabled`/`confirmed` props the
 * host page passes (read from the user each load):
 *   - off              → "Enable" (POST /user/two-factor-authentication)
 *   - enabled, unconfirmed → show the QR, the TYPED KEY and the recovery codes (fetched from Fortify's JSON
 *                            endpoints), then confirm with a TOTP code
 *                            (POST /user/confirmed-two-factor-authentication)
 *   - confirmed        → on; regenerate recovery codes / turn off
 * Fortify's `confirmPassword` feature interposes a password-confirmation step on every one of those
 * endpoints, and how it does so is load-bearing here — see `needsPasswordConfirmation` below.
 *
 * ⚠️ THE THREE SETUP READS ARE JSON SIDECARS, AND A STALE PASSWORD CONFIRMATION DOES NOT REDIRECT THEM.
 * Laravel's RequirePassword forks on `expectsJson()`: a navigation gets a 302 to the ConfirmPassword page,
 * but a `fetch` sent with `Accept: application/json` gets a bare **423 with a JSON body**. The first
 * draft of this file read `res.json()` unconditionally, so that 423 landed as `qrSvg = undefined` and a
 * non-array `recoveryCodes` — **a blank QR under working-looking copy, with no error and no way forward.**
 * On `Pages/admin/TwoFactorSetup.vue` that is a lockout: `superadmin.mfa` allows no other console route.
 * So there are two guards, and both are wanted:
 *   - `needsPasswordConfirmation` (server-computed, {@see \App\Support\Auth\PasswordConfirmation}) is the
 *     fast path — the panel renders instead of the fetch ever being made.
 *   - the `res.status` check is the correctness guarantee — the window can lapse between render and click.
 */
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { MdsAlert, MdsButton, MdsFormField, MdsTextInput } from '@meridian/design-system';

const props = withDefaults(
    defineProps<{
        enabled: boolean;
        confirmed: boolean;
        needsPasswordConfirmation: boolean;
        /**
         * How many recovery codes are left, counted SERVER-SIDE (M107, `R-0f8b73f9`).
         *
         * ⚠️ IT IS A PROP RATHER THAN A FETCH, AND THAT IS THE WHOLE DESIGN. This panel only pulls
         * `/user/two-factor-recovery-codes` while enrolment is UNFINISHED; for a confirmed user it never
         * calls it, so the count is not otherwise in hand. Fetching it on mount would mean asking a route
         * behind `password.confirm` on every visit to Settings — a 423 for anyone whose confirmation has
         * lapsed, which this component answers by raising the whole confirm-password panel. A passive
         * warning must not be able to do that, so the server counts and sends a NUMBER. The codes
         * themselves never move.
         *
         * `null` means "not supplied" and renders nothing — the honest value for the enrolment
         * interstitial, which is only ever reached by somebody who has not finished enrolling.
         */
        recoveryCodesRemaining?: number | null;
    }>(),
    { recoveryCodesRemaining: null },
);

/**
 * The threshold at which the banner appears.
 *
 * Three of eight. Fortify issues eight and replaces each as it is spent, so this fires once someone is
 * five codes down — late enough that it is not noise on a fresh enrolment, early enough that there is
 * still a working code in hand to sign in WITH while they regenerate. A warning that arrives at zero is
 * a warning nobody can act on: at that point the only remedy left is the admin reset `D37` added, which
 * is precisely the outcome this is meant to make rarer.
 */
const LOW_RECOVERY_CODE_THRESHOLD = 3;

const recoveryCodesLow = computed(
    () =>
        props.confirmed &&
        props.recoveryCodesRemaining !== null &&
        props.recoveryCodesRemaining <= LOW_RECOVERY_CODE_THRESHOLD,
);

const qrSvg = ref<string>('');
const recoveryCodes = ref<string[]>([]);
const secretKey = ref<string>('');
const loading = ref(false);
const staleConfirmation = ref(false);

/** The key as a person types it: groups of four, which is how every authenticator app shows one. */
const groupedSecretKey = computed(() => (secretKey.value.match(/.{1,4}/gu) ?? []).join(' '));

const confirmForm = useForm({ code: '' });
const busy = ref(false);

/** Render the confirm-password panel rather than the setup panel, from either guard. */
const mustConfirmPassword = computed(() => props.needsPasswordConfirmation || staleConfirmation.value);

async function loadSetup(): Promise<void> {
    loading.value = true;
    try {
        // ⚠️ THE KEY IS READ ONLY WHILE ENROLMENT IS UNFINISHED, AND THAT IS A CONDITION, NOT A TIDINESS
        // PREFERENCE: `regenerate()` below reuses this function in the CONFIRMED state, where the panel has
        // no use for the secret and should not be holding the plaintext of it.
        const wantsSecretKey = !props.confirmed;

        const [qrRes, rcRes, secretRes] = await Promise.all([
            fetch('/user/two-factor-qr-code', { headers: { Accept: 'application/json' } }),
            fetch('/user/two-factor-recovery-codes', { headers: { Accept: 'application/json' } }),
            wantsSecretKey
                ? fetch('/user/two-factor-secret-key', { headers: { Accept: 'application/json' } })
                : Promise.resolve(null),
        ]);

        // 423 is RequirePassword refusing a JSON request. Anything else non-OK is a real failure, but the
        // remedy a respondent can act on is the same panel, so both raise it rather than rendering blanks.
        // The third read sits behind the same middleware as the first two, so it can be the one refused.
        if (!qrRes.ok || !rcRes.ok || (secretRes !== null && !secretRes.ok)) {
            staleConfirmation.value = true;

            return;
        }

        qrSvg.value = ((await qrRes.json()) as { svg: string }).svg;
        recoveryCodes.value = (await rcRes.json()) as string[];

        if (secretRes !== null) {
            secretKey.value = ((await secretRes.json()) as { secretKey: string }).secretKey;
        }
    } finally {
        loading.value = false;
    }
}

// Whenever we're enabled-but-unconfirmed (on mount or right after enabling), pull the QR + codes — unless
// the server already told us the fetch would be refused, in which case we never make it.
watch(
    () => props.enabled && !props.confirmed && !mustConfirmPassword.value,
    (needSetup) => {
        if (needSetup) void loadSetup();
    },
    { immediate: true },
);

function enable(): void {
    busy.value = true;
    router.post('/user/two-factor-authentication', {}, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = false;
        },
    });
}

function confirm(): void {
    // ⛔ THE BAG IS SET ON THE EXCEPTION, IN VENDOR, SO NO `validateWithBag` GREP OF `app/` FINDS IT (M78).
    // `Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication` throws
    // `ValidationException::withMessages([...])->errorBag('confirmTwoFactorAuthentication')`, which reaches
    // `page.props.errors` as a bag map exactly like the two `/settings` forms. Without this option
    // `confirmForm.errors.code` is always undefined and a wrong six-digit code renders nothing.
    // ⚠️ THIS COMPONENT IS MOUNTED ON THREE PAGES AND TWO OF THEM ARE LOCKOUT GATES —
    // `Pages/admin/TwoFactorSetup.vue` (super-admin MFA, no other console route is reachable) and
    // `Pages/auth/TwoFactorRequired.vue` (tenant enforcement, where the only other affordance is sign out).
    // On those two, a silent failure leaves no way to tell a mistyped code from a broken page.
    // ⚠️ Only THIS call needs a bag: enable/disable/regenerate carry no validator at all.
    confirmForm.post('/user/confirmed-two-factor-authentication', {
        errorBag: 'confirmTwoFactorAuthentication',
        preserveScroll: true,
        onSuccess: () => confirmForm.reset('code'),
    });
}

function disable(): void {
    busy.value = true;
    router.delete('/user/two-factor-authentication', {
        preserveScroll: true,
        onFinish: () => {
            busy.value = false;
        },
    });
}

function regenerate(): void {
    busy.value = true;
    router.post('/user/two-factor-recovery-codes', {}, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = false;
        },
        onSuccess: () => void loadSetup(),
    });
}
</script>

<template>
    <div class="tfa">
        <!-- Off -->
        <template v-if="!enabled">
            <p class="tfa__prose">
                Add a second step at sign-in using an authenticator app (Google Authenticator, 1Password,
                Authy). You'll enter a rotating code in addition to your password.
            </p>
            <MdsButton variant="primary" :loading="busy" @click="enable">
                Enable two-factor authentication
            </MdsButton>
        </template>

        <!-- Enabled, awaiting confirmation, but the password confirmation has lapsed -->
        <template v-else-if="!confirmed && mustConfirmPassword">
            <p class="tfa__prose">
                For your security, confirm your password before we show your QR code and recovery codes.
                You'll come straight back here.
            </p>
            <Link href="/user/confirm-password" class="tfa__confirm-link">
                <MdsButton variant="primary" type="button">Confirm your password</MdsButton>
            </Link>
        </template>

        <!-- Enabled, awaiting confirmation -->
        <template v-else-if="!confirmed">
            <p class="tfa__prose">
                Scan this QR code with your authenticator app — or type the key beside it, if the app is on
                this device — then enter the 6-digit code it shows to finish. Save your recovery codes
                somewhere safe: they let you sign in if you lose your device.
            </p>

            <div class="tfa__setup">
                <div class="tfa__scan">
                    <div class="tfa__qr" v-html="qrSvg" />
                    <div v-if="secretKey" class="tfa__key">
                        <p class="tfa__key-label">Can’t scan it? Type this key instead</p>
                        <code
                            class="tfa__key-value"
                            data-testid="tfa-secret-key"
                            :data-key="secretKey"
                        >{{ groupedSecretKey }}</code>
                        <p class="tfa__key-hint">Spaces are for reading — leave them out, or keep them.</p>
                    </div>
                </div>
                <div class="tfa__codes" aria-label="Recovery codes">
                    <p class="tfa__codes-label">Recovery codes</p>
                    <ul class="tfa__codes-list" role="list">
                        <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                    </ul>
                </div>
            </div>

            <form class="tfa__confirm" @submit.prevent="confirm">
                <MdsFormField
                    label="Confirmation code"
                    required
                    :error="confirmForm.errors.code"
                    v-slot="{ id, describedby, invalid }"
                >
                    <MdsTextInput
                        :id="id"
                        v-model="confirmForm.code"
                        name="code"
                        autocomplete="one-time-code"
                        :describedby="describedby"
                        :invalid="invalid"
                        placeholder="123456"
                    />
                </MdsFormField>
                <div class="tfa__actions">
                    <MdsButton variant="primary" type="submit" :loading="confirmForm.processing">
                        Confirm
                    </MdsButton>
                    <MdsButton variant="tertiary" type="button" @click="disable">Cancel</MdsButton>
                </div>
            </form>
        </template>

        <!-- Confirmed -->
        <template v-else>
            <p class="tfa__on">Two-factor authentication is on.</p>
            <p class="tfa__prose">
                You'll be asked for a code from your authenticator app when you sign in.
            </p>
            <!-- M107 (`R-0f8b73f9`) — the low-recovery-code warning.
                 `MdsAlert` rather than a styled paragraph, so it carries the role and the tone from the
                 shared design system rather than re-deciding either here. NOT `assertive`: this is a
                 standing condition the person can act on whenever they like, not an error that just
                 happened, and an assertive live region interrupts a screen reader mid-sentence to say so.
                 The regenerate button it points at is already the next thing in the DOM. -->
            <MdsAlert
                v-if="recoveryCodesLow"
                tone="warning"
                data-testid="tfa-recovery-low"
                :title="
                    recoveryCodesRemaining === 0
                        ? 'You have no recovery codes left'
                        : `You have ${recoveryCodesRemaining} recovery code${recoveryCodesRemaining === 1 ? '' : 's'} left`
                "
            >
                Recovery codes are how you sign in if you lose your device. Regenerate them below to get a
                fresh set — the old ones stop working straight away.
            </MdsAlert>
            <div class="tfa__actions">
                <MdsButton variant="secondary" :loading="busy" @click="regenerate">
                    Regenerate recovery codes
                </MdsButton>
                <MdsButton variant="tertiary" :loading="busy" @click="disable">Turn off</MdsButton>
            </div>
            <div v-if="recoveryCodes.length" class="tfa__codes" aria-label="Recovery codes">
                <p class="tfa__codes-label">New recovery codes</p>
                <ul class="tfa__codes-list" role="list">
                    <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                </ul>
            </div>
        </template>
    </div>
</template>

<style scoped>
.tfa {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-4);
}

.tfa__prose {
    margin: 0;
    max-width: 60ch;
    font-size: var(--mds-type-body-md-font-size);
    line-height: var(--mds-type-body-md-line-height);
    color: var(--mds-color-text-secondary);
}

.tfa__on {
    margin: 0;
    font-weight: var(--mds-font-weight-semibold);
    color: var(--mds-color-status-success-fg);
}

.tfa__setup {
    display: flex;
    flex-wrap: wrap;
    gap: var(--mds-space-6);
}

.tfa__scan {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-3);
}

.tfa__key {
    max-width: 22ch;
}

.tfa__key-label {
    margin: 0 0 var(--mds-space-2);
    font-size: var(--mds-type-label-font-size);
    font-weight: var(--mds-font-weight-semibold);
    color: var(--mds-color-text-body);
}

.tfa__key-value {
    display: block;
    padding: var(--mds-space-2) var(--mds-space-3);
    background-color: var(--mds-color-bg-sunken);
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
    font-family: var(--mds-font-family-mono);
    font-size: var(--mds-type-body-sm-font-size);
    letter-spacing: 0.06em;
    /* Typed or copied by hand, so it must be selectable as one run and must never be clipped. */
    overflow-wrap: anywhere;
    user-select: all;
}

.tfa__key-hint {
    margin: var(--mds-space-1) 0 0;
    font-size: var(--mds-type-body-sm-font-size);
    color: var(--mds-color-text-secondary);
}

.tfa__qr {
    padding: var(--mds-space-3);
    /* QR must stay on true white in BOTH themes so scanners read the black modules — a surface token
       would flip to the dark ground and break scanning. This fixed white is a deliberate exception. */
    background-color: #ffffff;
    border: 1px solid var(--mds-color-border-default);
    border-radius: var(--mds-radius-md);
}
.tfa__qr :deep(svg) {
    display: block;
    width: 160px;
    height: 160px;
}

.tfa__codes-label {
    margin: 0 0 var(--mds-space-2);
    font-size: var(--mds-type-label-font-size);
    font-weight: var(--mds-font-weight-semibold);
    color: var(--mds-color-text-body);
}

.tfa__codes-list {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--mds-space-1) var(--mds-space-4);
    margin: 0;
    padding: 0;
    list-style: none;
    font-family: var(--mds-font-family-mono);
    font-size: var(--mds-type-code-font-size);
    color: var(--mds-color-text-body);
}

.tfa__confirm {
    display: flex;
    flex-direction: column;
    gap: var(--mds-space-4);
    max-width: 320px;
}

.tfa__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--mds-space-2);
}

/* The Link wraps a button, so it must not add its own underline or inherit the anchor colour. */
.tfa__confirm-link {
    align-self: flex-start;
    text-decoration: none;
}
</style>
