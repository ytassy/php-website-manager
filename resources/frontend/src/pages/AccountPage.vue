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
                  Un code à 6 chiffres sera envoyé à {{ auth.user?.email }} lors de chaque connexion.
                </p>
              </div>
              <span :class="['badge', auth.isTwoFactorEnabled ? 'text-bg-success' : 'text-bg-secondary']">
                {{ auth.isTwoFactorEnabled ? 'Activée' : 'Désactivée' }}
              </span>
            </div>

            <form class="row gy-2 gx-3 align-items-end mt-1" novalidate @submit.prevent="toggleTwoFactor">
              <div class="col-md-6">
                <label class="form-label" for="two-factor-password">Mot de passe actuel</label>
                <input id="two-factor-password" v-model="twoFactorPassword" class="form-control" type="password" autocomplete="current-password" required>
              </div>
              <div class="col-md-6">
                <button type="submit" :class="['btn', auth.isTwoFactorEnabled ? 'btn-outline-danger' : 'btn-outline-primary']" :disabled="savingTwoFactor">
                  {{ auth.isTwoFactorEnabled ? 'Désactiver la double authentification' : 'Activer la double authentification' }}
                </button>
              </div>
            </form>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { useAuthStore } from '../stores/auth.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const ui = useUiStore();
const profileName = ref('');
const profileEmail = ref('');
const currentPassword = ref('');
const newPassword = ref('');
const confirmPassword = ref('');
const twoFactorPassword = ref('');
const savingProfile = ref(false);
const savingPassword = ref(false);
const savingTwoFactor = ref(false);

onMounted(() => {
  profileName.value = auth.user?.display_name ?? '';
  profileEmail.value = auth.user?.email ?? '';
});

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

async function toggleTwoFactor() {
  const enabled = !auth.isTwoFactorEnabled;
  const confirmed = await ui.confirm(
    enabled
      ? 'Activer la double authentification par e-mail ?'
      : 'Désactiver la double authentification ?',
    { title: 'Double authentification', confirmLabel: enabled ? 'Activer' : 'Désactiver', variant: enabled ? 'info' : 'warning' },
  );
  if (!confirmed) return;
  savingTwoFactor.value = true;
  try {
    await auth.setTwoFactor(enabled, twoFactorPassword.value);
    twoFactorPassword.value = '';
    ui.toast(enabled ? 'Double authentification activée.' : 'Double authentification désactivée.');
  } catch (error) {
    ui.error(error.message || 'La double authentification n’a pas pu être modifiée.');
  } finally {
    savingTwoFactor.value = false;
  }
}
</script>
