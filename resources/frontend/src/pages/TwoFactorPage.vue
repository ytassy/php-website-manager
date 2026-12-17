<template>
  <AuthLayout title="Vérification" :subtitle="subtitle" heading-id="two-factor-title">
    <div v-if="isNumberMatching" class="two-factor-number" role="status" aria-live="polite">
      <div class="two-factor-number__icon" aria-hidden="true">
        <i class="bi bi-telegram" />
      </div>
      <p class="mb-1 fw-semibold">Confirmez la connexion dans Telegram</p>
      <p class="text-muted small mb-3">
        Une demande a été envoyée. Dans Telegram, appuyez sur le bouton qui affiche
        exactement ce numéro :
      </p>
      <div class="two-factor-number__value" aria-label="Numéro de vérification">
        {{ auth.twoFactorNumber || '—' }}
      </div>
      <p class="text-muted small mt-2 mb-3">
        Ne communiquez jamais ce numéro et ne validez pas une connexion que vous
        n’avez pas déclenchée. Cette page se met à jour automatiquement.
      </p>
      <div v-if="!error" class="d-flex align-items-center justify-content-center gap-2 text-muted small">
        <span class="spinner-border spinner-border-sm" aria-hidden="true" />
        <span>En attente de la validation…</span>
      </div>
      <div v-if="error" class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error }}</div>
      <div v-if="info" class="alert alert-info py-2 mt-3 mb-0" role="status">{{ info }}</div>
    </div>

    <form v-else class="auth-form" novalidate @submit.prevent="submit">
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
      <button type="button" class="btn btn-link" :disabled="resendIn > 0 || loading || pollBusy" @click="resend">
        <span v-if="resendIn > 0">Renvoyer dans {{ resendIn }} s</span>
        <span v-else>{{ isNumberMatching ? 'Renvoyer la demande' : 'Renvoyer le code' }}</span>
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
const pollBusy = ref(false);
const error = ref('');
const info = ref('');
const resendIn = ref(60);
let timer = null;
let pollTimer = null;
let stopped = false;

const isNumberMatching = computed(() => auth.twoFactorMethod === 'telegram_number');

const subtitle = computed(() => {
  if (isNumberMatching.value) {
    return auth.twoFactorHint || 'Validation Telegram par numéro';
  }
  if (auth.twoFactorMethod === 'telegram_code') {
    return auth.twoFactorHint
      ? `Un code a été envoyé dans Telegram (${auth.twoFactorHint})`
      : 'Un code a été envoyé dans Telegram';
  }
  return auth.emailHint
    ? `Un code a été envoyé à ${auth.emailHint}`
    : 'Un code a été envoyé par e-mail';
});

onMounted(async () => {
  if (!auth.twoFactorPending) {
    await auth.refresh();
  }
  if (!auth.twoFactorPending) {
    await router.replace({ name: 'login' });
    return;
  }
  startTimer();
  if (isNumberMatching.value) {
    schedulePoll(800);
  }
});

onBeforeUnmount(() => {
  stopped = true;
  if (timer) window.clearInterval(timer);
  if (pollTimer) window.clearTimeout(pollTimer);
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

function schedulePoll(delay = 2000) {
  if (stopped) return;
  if (pollTimer) window.clearTimeout(pollTimer);
  pollTimer = window.setTimeout(poll, delay);
}

async function poll() {
  if (!isNumberMatching.value || pollBusy.value || stopped) return;
  pollBusy.value = true;
  try {
    const data = await auth.status();
    if (data.authenticated === true) {
      stopped = true;
      ui.toast('Connexion validée.');
      await router.push(redirectTarget());
      return;
    }
    if (data.refused === true) {
      stopped = true;
      error.value = data.message || 'Connexion refusée depuis Telegram.';
      return;
    }
    if (data.expired === true) {
      stopped = true;
      error.value = data.message || 'La demande a expiré. Reconnectez-vous.';
      return;
    }
    error.value = '';
  } catch (exception) {
    error.value = exception?.message || 'La vérification est momentanément indisponible.';
  } finally {
    pollBusy.value = false;
  }
  if (!stopped) schedulePoll(error.value ? 4000 : 2000);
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
  info.value = '';
  try {
    const data = await auth.resend();
    info.value = isNumberMatching.value
      ? 'Une nouvelle demande avec un nouveau numéro a été envoyée dans Telegram.'
      : 'Un nouveau code a été envoyé.';
    resendIn.value = Number(data.retry_after ?? 60);
    startTimer();
    if (isNumberMatching.value) schedulePoll(2000);
  } catch (exception) {
    error.value = exception?.message || 'L’envoi n’a pas pu être renouvelé.';
  }
}

async function cancel() {
  stopped = true;
  await auth.logout();
  await router.push({ name: 'login' });
}
</script>
