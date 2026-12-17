<template>
  <AuthLayout title="Connexion" heading-id="login-title">
    <form class="auth-form" novalidate @submit.prevent="submit">
      <div class="mb-3">
        <label class="form-label" for="login-username">Identifiant ou adresse e-mail</label>
        <input
          id="login-username"
          v-model="username"
          class="form-control form-control-lg"
          type="text"
          autocomplete="username"
          required
          autofocus
          :disabled="loading"
        >
      </div>
      <div class="mb-3">
        <label class="form-label" for="login-password">Mot de passe</label>
        <input
          id="login-password"
          v-model="password"
          class="form-control form-control-lg"
          type="password"
          autocomplete="current-password"
          required
          :disabled="loading"
        >
      </div>

      <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>

      <button type="submit" class="btn btn-primary btn-lg w-100" :disabled="loading">
        <span v-if="loading" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
        Se connecter
      </button>
    </form>

    <p class="auth-hint">
      La double authentification, si elle est activée, vous sera demandée par e-mail
      ou via Telegram selon votre compte. En cas d'oubli, contactez un administrateur.
    </p>
  </AuthLayout>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AuthLayout from '../components/AuthLayout.vue';
import { useAuthStore } from '../stores/auth.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const ui = useUiStore();
const router = useRouter();
const route = useRoute();
const username = ref('');
const password = ref('');
const loading = ref(false);
const error = ref('');

onMounted(async () => {
  await auth.refresh();
  if (auth.authenticated) {
    await router.replace({ name: 'dashboard' });
  } else if (auth.twoFactorPending) {
    await router.replace({ name: 'two-factor' });
  }
});

function redirectTarget() {
  const raw = typeof route.query.redirect === 'string' ? route.query.redirect : '';
  return raw.startsWith('/') && !raw.startsWith('//') ? raw : '/';
}

async function submit() {
  error.value = '';
  if (username.value.trim() === '' || password.value === '') {
    error.value = 'Renseignez votre identifiant et votre mot de passe.';
    return;
  }
  loading.value = true;
  try {
    const data = await auth.login(username.value.trim(), password.value);
    if (data.two_factor_required) {
      await router.push({ name: 'two-factor', query: { redirect: redirectTarget() } });
      return;
    }
    ui.toast('Connexion réussie.');
    await router.push(redirectTarget());
  } catch (exception) {
    error.value = exception?.message || 'Connexion impossible.';
  } finally {
    loading.value = false;
  }
}
</script>
