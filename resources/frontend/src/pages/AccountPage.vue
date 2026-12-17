<template>
  <div class="page">
    <header class="page__header">
      <div>
        <p class="page__eyebrow">Compte</p>
        <h1>Mon compte</h1>
        <p class="page__subtitle">Profil, mot de passe et double authentification.</p>
      </div>
    </header>

    <div class="row g-3">
      <div class="col-lg-6">
        <section class="card">
          <div class="card-body">
            <h2 class="h6 mb-3">Profil</h2>
            <form novalidate @submit.prevent="saveProfile">
              <div class="mb-3">
                <label class="form-label" for="profile-name">Nom affiché</label>
                <input id="profile-name" v-model="profileName" class="form-control" type="text" maxlength="80" required>
              </div>
              <div class="mb-3">
                <label class="form-label" for="profile-email">Adresse e-mail</label>
                <input id="profile-email" v-model="profileEmail" class="form-control" type="email" maxlength="254" required>
              </div>
              <div class="text-muted small mb-3">Identifiant : <code>{{ auth.user?.id }}</code></div>
              <button type="submit" class="btn btn-primary" :disabled="savingProfile">Enregistrer</button>
            </form>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card">
          <div class="card-body">
            <h2 class="h6 mb-3">Mot de passe</h2>
            <form novalidate @submit.prevent="savePassword">
              <div class="mb-3">
                <label class="form-label" for="password-current">Mot de passe actuel</label>
                <input id="password-current" v-model="currentPassword" class="form-control" type="password" autocomplete="current-password" required>
              </div>
              <div class="mb-3">
                <label class="form-label" for="password-new">Nouveau mot de passe</label>
                <input id="password-new" v-model="newPassword" class="form-control" type="password" autocomplete="new-password" minlength="12" required>
                <div class="form-text">12 caractères minimum. Évitez les mots de passe courants.</div>
              </div>
              <div class="mb-3">
                <label class="form-label" for="password-confirm">Confirmer le nouveau mot de passe</label>
                <input id="password-confirm" v-model="confirmPassword" class="form-control" type="password" autocomplete="new-password" required>
              </div>
              <button type="submit" class="btn btn-primary" :disabled="savingPassword">Changer le mot de passe</button>
            </form>
          </div>
        </section>
      </div>

      <div class="col-12">
        <section class="card">
          <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
              <div>
                <h2 class="h6 mb-1">Double authentification</h2>
                <p class="text-muted small mb-0">
                  Choisissez la méthode utilisée à chaque connexion : code par e-mail,
                  code dans Telegram ou validation par numéro dans Telegram.
                </p>
              </div>
              <span :class="['badge', auth.isTwoFactorEnabled ? 'text-bg-success' : 'text-bg-secondary']">
                {{ auth.isTwoFactorEnabled ? 'Activée' : 'Désactivée' }}
              </span>
            </div>

            <div v-if="mfaLoading" class="d-flex align-items-center gap-2 text-muted small mt-3" role="status">
              <span class="spinner-border spinner-border-sm" aria-hidden="true" />
              Chargement des réglages…
            </div>

            <div v-else class="row g-3 mt-1">
              <div class="col-lg-7">
                <fieldset>
                  <legend class="form-label h6 mb-2">Méthode</legend>
                  <div class="vstack gap-2">
                    <div v-for="method in methodOptions" :key="method.id" class="form-check mfa-method">
                      <input
                        :id="`mfa-method-${method.id}`"
                        v-model="mfaMethod"
                        class="form-check-input"
                        type="radio"
                        :value="method.id"
                        :disabled="!method.available || savingMfa"
                      >
                      <label class="form-check-label" :for="`mfa-method-${method.id}`">
                        <span class="fw-semibold">{{ method.label }}</span>
                        <span v-if="!method.available" class="badge text-bg-light ms-2">Indisponible</span>
                        <span class="d-block small text-muted">{{ method.description }}</span>
                      </label>
                    </div>
                  </div>
                </fieldset>
              </div>
              <div class="col-lg-5">
                <div class="form-check form-switch mb-3">
                  <input id="mfa-enabled" v-model="mfaEnabled" class="form-check-input" type="checkbox" :disabled="savingMfa">
                  <label class="form-check-label" for="mfa-enabled">Activer la double authentification</label>
                </div>
                <label class="form-label" for="mfa-password">Mot de passe actuel</label>
                <input
                  id="mfa-password"
                  ref="mfaPasswordField"
                  v-model="mfaPassword"
                  class="form-control"
                  type="password"
                  autocomplete="current-password"
                >
                <div class="form-text">
                  Obligatoire pour enregistrer la méthode et pour les actions Telegram
                  (association, test, dissociation).
                </div>
                <button type="button" class="btn btn-primary mt-3" :disabled="savingMfa || mfaPassword === ''" @click="saveMfa">
                  <span v-if="savingMfa" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
                  Enregistrer
                </button>
              </div>
            </div>

            <hr class="my-4">

            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
              <div>
                <h3 class="h6 mb-1"><i class="bi bi-telegram me-1" aria-hidden="true" />Telegram</h3>
                <p v-if="!telegram.configured" class="text-muted small mb-0">
                  La double authentification Telegram n’est pas configurée sur cette instance.
                  Un administrateur doit renseigner <code>security.two_factor.telegram</code>.
                </p>
                <p v-else-if="telegram.linked" class="text-muted small mb-0">
                  Chat associé
                  <template v-if="telegram.username"> (@{{ telegram.username }})</template>
                  <template v-else-if="telegram.link_hint"> ({{ telegram.link_hint }})</template>.
                </p>
                <p v-else class="text-muted small mb-0">
                  Associez votre compte Telegram pour recevoir les codes ou valider les connexions par numéro.
                </p>
                <p
                  v-if="telegram.configured && mfaPassword === ''"
                  id="telegram-password-hint"
                  class="text-muted small mb-0 mt-2"
                >
                  <i class="bi bi-lock-fill me-1" aria-hidden="true" />
                  Saisissez d’abord votre mot de passe actuel (champ « Mot de passe actuel »
                  au-dessus) pour activer les boutons Telegram.
                  <button type="button" class="btn btn-link btn-sm p-0 align-baseline" @click="focusMfaPassword">
                    Saisir le mot de passe
                  </button>
                </p>
              </div>
              <div v-if="telegram.configured" class="d-flex flex-wrap gap-2">
                <button
                  v-if="!telegram.linked"
                  type="button"
                  class="btn btn-outline-primary"
                  :disabled="telegramBusy || mfaPassword === ''"
                  :title="telegramActionHint"
                  :aria-describedby="telegramActionHintId"
                  @click="startLink"
                >
                  <i class="bi bi-link-45deg me-1" aria-hidden="true" />Associer mon Telegram
                </button>
                <template v-else>
                  <button
                    type="button"
                    class="btn btn-outline-secondary"
                    :disabled="telegramBusy || mfaPassword === ''"
                    :title="telegramActionHint"
                    :aria-describedby="telegramActionHintId"
                    @click="testTelegram"
                  >
                    <i class="bi bi-send me-1" aria-hidden="true" />Envoyer un test
                  </button>
                  <button
                    type="button"
                    class="btn btn-outline-danger"
                    :disabled="telegramBusy || mfaPassword === ''"
                    :title="telegramActionHint"
                    :aria-describedby="telegramActionHintId"
                    @click="unlinkTelegram"
                  >
                    Dissocier
                  </button>
                </template>
              </div>
            </div>

            <div v-if="linkData" class="alert alert-info mt-3 mb-0" role="status">
              <p class="mb-2">
                Ouvrez ce lien depuis votre téléphone, puis appuyez sur <strong>Démarrer</strong> :
              </p>
              <p v-if="linkData.url" class="mb-2 text-break">
                <a :href="linkData.url" target="_blank" rel="noopener noreferrer">{{ linkData.url }}</a>
              </p>
              <p v-else class="mb-2">
                Envoyez <code>/start {{ linkData.code }}</code> à votre bot Telegram.
              </p>
              <p class="mb-2 small">Code d’appairage : <code>{{ linkData.code }}</code></p>
              <div class="d-flex align-items-center gap-2 small text-muted">
                <span class="spinner-border spinner-border-sm" aria-hidden="true" />
                <span>En attente de l’association… La page vérifie automatiquement.</span>
              </div>
            </div>

            <div v-if="telegramError" class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ telegramError }}</div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useAuthStore } from '../stores/auth.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const ui = useUiStore();
const profileName = ref('');
const profileEmail = ref('');
const currentPassword = ref('');
const newPassword = ref('');
const confirmPassword = ref('');
const savingProfile = ref(false);
const savingPassword = ref(false);

const mfaLoading = ref(true);
const savingMfa = ref(false);
const telegramBusy = ref(false);
const telegramError = ref('');
const mfaPassword = ref('');
const mfaPasswordField = ref(null);
const mfaEnabled = ref(false);
const mfaMethod = ref('email');
const linkData = ref(null);
let linkTimer = null;

const methodLabels = {
  email: {
    label: 'Code par e-mail',
    description: 'Un code à 6 chiffres est envoyé à votre adresse e-mail.',
  },
  telegram_code: {
    label: 'Code par Telegram',
    description: 'Un code à 6 chiffres est envoyé dans votre conversation Telegram.',
  },
  telegram_number: {
    label: 'Validation par numéro Telegram',
    description: 'Un numéro s’affiche ici ; vous appuyez sur le même numéro dans Telegram.',
  },
};

const telegram = computed(() => auth.mfa?.telegram ?? {
  configured: false,
  linked: false,
  username: null,
  link_hint: null,
});

const telegramActionHint = computed(() => {
  if (telegramBusy.value) {
    return 'Opération Telegram en cours…';
  }
  return mfaPassword.value === ''
    ? 'Mot de passe actuel requis pour activer cette action.'
    : undefined;
});

const telegramActionHintId = computed(
  () => (mfaPassword.value === '' ? 'telegram-password-hint' : undefined),
);

function focusMfaPassword() {
  const field = mfaPasswordField.value;
  if (!field) return;
  field.focus();
  field.scrollIntoView({ block: 'center', behavior: 'smooth' });
}

const methodOptions = computed(() => {
  const availability = new Map(
    (auth.mfa?.methods ?? []).map((method) => [method.id, method.available === true]),
  );
  return Object.entries(methodLabels).map(([id, meta]) => ({
    id,
    label: meta.label,
    description: meta.description,
    available: id === 'email' ? true : availability.get(id) === true,
  }));
});

onMounted(async () => {
  profileName.value = auth.user?.display_name ?? '';
  profileEmail.value = auth.user?.email ?? '';
  await loadMfa();
});

onBeforeUnmount(() => {
  stopLinkPolling();
});

async function loadMfa() {
  mfaLoading.value = true;
  try {
    const data = await auth.loadMfa();
    mfaEnabled.value = data?.two_factor === true;
    mfaMethod.value = data?.method ?? 'email';
  } catch (error) {
    telegramError.value = error.message || 'Les réglages de double authentification n’ont pas pu être chargés.';
  } finally {
    mfaLoading.value = false;
  }
}

async function saveProfile() {
  savingProfile.value = true;
  try {
    await auth.updateProfile(profileName.value.trim(), profileEmail.value.trim());
    ui.toast('Profil mis à jour.');
  } catch (error) {
    ui.error(error.message || 'Le profil n’a pas pu être mis à jour.');
  } finally {
    savingProfile.value = false;
  }
}

async function savePassword() {
  if (newPassword.value !== confirmPassword.value) {
    ui.warning('Les deux nouveaux mots de passe ne correspondent pas.');
    return;
  }
  savingPassword.value = true;
  try {
    await auth.changePassword(currentPassword.value, newPassword.value);
    currentPassword.value = '';
    newPassword.value = '';
    confirmPassword.value = '';
    ui.toast('Mot de passe mis à jour.');
  } catch (error) {
    ui.error(error.message || 'Le mot de passe n’a pas pu être modifié.');
  } finally {
    savingPassword.value = false;
  }
}

async function saveMfa() {
  savingMfa.value = true;
  telegramError.value = '';
  try {
    const data = await auth.setMfaSettings(mfaEnabled.value, mfaMethod.value, mfaPassword.value);
    mfaEnabled.value = data?.two_factor === true;
    mfaMethod.value = data?.method ?? mfaMethod.value;
    mfaPassword.value = '';
    ui.toast('Double authentification mise à jour.');
  } catch (error) {
    telegramError.value = error.message || 'La double authentification n’a pas pu être modifiée.';
  } finally {
    savingMfa.value = false;
  }
}

async function startLink() {
  if (mfaPassword.value === '') return;
  telegramBusy.value = true;
  telegramError.value = '';
  try {
    const data = await auth.startTelegramLink(mfaPassword.value);
    linkData.value = data;
    startLinkPolling();
  } catch (error) {
    telegramError.value = error.message || 'Le lien d’appairage n’a pas pu être créé.';
  } finally {
    telegramBusy.value = false;
  }
}

function startLinkPolling() {
  stopLinkPolling();
  linkTimer = window.setInterval(checkLink, 2000);
}

function stopLinkPolling() {
  if (linkTimer) {
    window.clearInterval(linkTimer);
    linkTimer = null;
  }
}

async function checkLink() {
  if (isLinkExpired()) {
    stopLinkPolling();
    linkData.value = null;
    telegramError.value = 'Le code d’appairage a expiré. Relancez « Associer mon Telegram ».';
    return;
  }
  try {
    const data = await auth.telegramLinkStatus();
    const linked = data?.linked === true || data?.mfa?.telegram?.linked === true;
    if (!linked) return;
    stopLinkPolling();
    linkData.value = null;
    mfaPassword.value = '';
    const method = data?.mfa?.method ?? auth.mfa?.method;
    mfaMethod.value = method && method !== 'email' ? method : 'telegram_number';
    ui.toast('Compte Telegram associé. Choisissez la validation par numéro puis Enregistrer.');
  } catch {
    // Une erreur réseau ponctuelle ne doit pas interrompre l'attente.
  }
}

function isLinkExpired() {
  const expiresAt = linkData.value?.expires_at;
  return typeof expiresAt === 'number' && Date.now() / 1000 > expiresAt;
}

async function testTelegram() {
  if (mfaPassword.value === '') return;
  telegramBusy.value = true;
  telegramError.value = '';
  try {
    await auth.testTelegram(mfaPassword.value);
    ui.toast('Message de test envoyé dans Telegram.');
  } catch (error) {
    telegramError.value = error.message || 'Le message de test n’a pas pu être envoyé.';
  } finally {
    telegramBusy.value = false;
  }
}

async function unlinkTelegram() {
  if (mfaPassword.value === '') return;
  const confirmed = await ui.confirm(
    'Dissocier ce compte de Telegram ? Les méthodes Telegram seront remplacées par le code par e-mail.',
    { title: 'Dissocier Telegram', confirmLabel: 'Dissocier', variant: 'warning' },
  );
  if (!confirmed) return;
  telegramBusy.value = true;
  telegramError.value = '';
  try {
    const data = await auth.unlinkTelegram(mfaPassword.value);
    mfaMethod.value = data?.method ?? 'email';
    mfaEnabled.value = data?.two_factor === true;
    mfaPassword.value = '';
    stopLinkPolling();
    linkData.value = null;
    ui.toast('Compte Telegram dissocié.');
  } catch (error) {
    telegramError.value = error.message || 'Le compte Telegram n’a pas pu être dissocié.';
  } finally {
    telegramBusy.value = false;
  }
}
</script>
