<template>
  <AuthLayout title="Vérification" :subtitle="subtitle" heading-id="two-factor-title">
    <form class="auth-form" novalidate @submit.prevent="submit">
      <div class="mb-3">
        <label class="form-label" for="two-factor-code">Code à 6 chiffres</label>
        <input
          id="two-factor-code"
          v-model="code"
          class="form-control form-control-lg two-factor-code"
          type="text"
          inputmode="numeric"
          pattern="[0-9]{6}"
          maxlength="6"
          autocomplete="one-time-code"
          required
          autofocus
          :disabled="loading"
        >
      </div>

      <div v-if="error" class="alert alert-danger py-2" role="alert">{{ error }}</div>
      <div v-if="info" class="alert alert-info py-2" role="status">{{ info }}</div>

      <button type="submit" class="btn btn-primary btn-lg w-100" :disabled="loading || code.length !== 6">
        <span v-if="loading" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
        Vérifier
      </button>
    </form>

    <div class="two-factor-actions">
      <button type="button" class="btn btn-link" :disabled="resendIn > 0 || loading" @click="resend">
        <span v-if="resendIn > 0">Renvoyer dans {{ resendIn }} s</span>
        <span v-else>Renvoyer le code</span>
      </button>
      <button type="button" class="btn btn-link text-muted" @click="cancel">Utiliser un autre compte</button>
    </div>
  </AuthLayout>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AuthLayout from '../components/AuthLayout.vue';
import { useAuthStore } from '../stores/auth.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const ui = useUiStore();
const router = useRouter();
const route = useRoute();
const code = ref('');
const loading = ref(false);
const error = ref('');
const info = ref('');
const resendIn = ref(60);
let timer = null;

const subtitle = computed(() => auth.emailHint
  ? `Un code a été envoyé à ${auth.emailHint}`
  : 'Un code a été envoyé par e-mail');

onMounted(async () => {
  if (!auth.twoFactorPending) {
    await auth.refresh();
  }
  if (!auth.twoFactorPending) {
    await router.replace({ name: 'login' });
    return;
  }
  startTimer();
});

onBeforeUnmount(() => {
  if (timer) window.clearInterval(timer);
});

function startTimer() {
  resendIn.value = 60;
  if (timer) window.clearInterval(timer);
  timer = window.setInterval(() => {
    if (resendIn.value > 0) resendIn.value -= 1;
    if (resendIn.value <= 0 && timer) {
      window.clearInterval(timer);
      timer = null;
    }
  }, 1000);
}

function redirectTarget() {
  const raw = typeof route.query.redirect === 'string' ? route.query.redirect : '';
  return raw.startsWith('/') && !raw.startsWith('//') ? raw : '/';
}

async function submit() {
  if (code.value.length !== 6) return;
  error.value = '';
  info.value = '';
  loading.value = true;
  try {
    await auth.verify(code.value);
    ui.toast('Connexion vérifiée.');
    await router.push(redirectTarget());
  } catch (exception) {
    error.value = exception?.message || 'Code invalide.';
    code.value = '';
  } finally {
    loading.value = false;
  }
}

async function resend() {
  error.value = '';
  try {
    const data = await auth.resend();
    info.value = 'Un nouveau code a été envoyé.';
    resendIn.value = Number(data.retry_after ?? 60);
    startTimer();
  } catch (exception) {
    error.value = exception?.message || 'Le code n’a pas pu être renvoyé.';
  }
}

async function cancel() {
  await auth.logout();
  await router.push({ name: 'login' });
}
</script>
