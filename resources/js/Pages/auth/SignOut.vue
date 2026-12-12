<script setup lang="ts">
/**
 * The log-out page a browser can open (M277, `R-57dc6d64`, `D242` A) — where iConnect Analytics' "Log out" links,
 * now that it lives on its own host and cannot POST here with a Collection CSRF token.
 *
 * ⚠️ OPENING IT SIGNS NOBODY OUT. The GET only asks; the button sends Fortify's ordinary `POST /logout`, which ends
 * the session and clears the shared sign-in pass, so Analytics reads the person as signed out too.
 *
 * `useForm().post()`, not `<Link method="post" as="button">` and never a native form: the visit carries the CSRF
 * header a native submission lacks (the M10 lockout `VerifyEmail.vue` records), and it keeps `MdsButton`.
 * AuthLayout, not the app shell, for the reason `TwoFactorRequired.vue` gives: this page is reachable by a member
 * held at the email or two-factor gate, for whom the shell's links would all bounce.
 */
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { MdsButton } from '@meridian/design-system';
import AuthLayout from '@/Layouts/AuthLayout.vue';

const page = usePage();
const email = computed(() => page.props.auth.user?.email ?? null);

const signOutForm = useForm({});

function signOut(): void {
  signOutForm.post('/logout');
}
</script>

<template>
  <AuthLayout title="Log out">
    <p class="auth-note">
      <template v-if="email">You are signed in as <strong>{{ email }}</strong>. </template>
      Logging out signs you out of iConnect Collection and iConnect Analytics in this browser.
    </p>

    <form class="auth-form" @submit.prevent="signOut">
      <MdsButton type="submit" :loading="signOutForm.processing">Log out</MdsButton>
    </form>

    <nav class="auth-links">
      <Link href="/dashboard">Cancel</Link>
    </nav>
  </AuthLayout>
</template>
