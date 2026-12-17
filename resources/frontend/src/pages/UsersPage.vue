<template>
  <div class="page">
    <header class="page__header">
      <div>
        <p class="page__eyebrow">Administration</p>
        <h1>Utilisateurs</h1>
        <p class="page__subtitle">Tous les comptes disposent des mêmes droits.</p>
      </div>
      <button type="button" class="btn btn-primary" @click="openCreate">
        <i class="bi bi-person-plus" aria-hidden="true" /> Nouvel utilisateur
      </button>
    </header>

    <section class="card">
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead>
            <tr>
              <th scope="col">Identifiant</th>
              <th scope="col">Nom</th>
              <th scope="col">E-mail</th>
              <th scope="col">2FA</th>
              <th scope="col">État</th>
              <th scope="col" class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="user in users.users" :key="user.id">
              <td>
                <code>{{ user.id }}</code>
                <span v-if="user.id === auth.user?.id" class="badge text-bg-light ms-1">vous</span>
              </td>
              <td>{{ user.display_name }}</td>
              <td>{{ user.email }}</td>
              <td>
                <span :class="['badge', user.two_factor ? 'text-bg-success' : 'text-bg-secondary']">
                  {{ user.two_factor ? 'Activée' : 'Désactivée' }}
                </span>
                <span v-if="user.two_factor" class="d-block small text-muted mt-1">{{ mfaLabel(user.mfa_method) }}</span>
              </td>
              <td>
                <span :class="['badge', user.active ? 'text-bg-success' : 'text-bg-secondary']">
                  {{ user.active ? 'Actif' : 'Désactivé' }}
                </span>
                <span v-if="user.must_change_password" class="badge text-bg-warning ms-1">mot de passe à changer</span>
              </td>
              <td class="text-end">
                <div class="btn-group btn-group-sm" role="group" :aria-label="`Actions pour ${user.id}`">
                  <button type="button" class="btn btn-outline-secondary" @click="toggleTwoFactor(user)">
                    {{ user.two_factor ? 'Sans 2FA' : 'Avec 2FA' }}
                  </button>
                  <button type="button" class="btn btn-outline-secondary" :disabled="user.id === auth.user?.id" @click="toggleActive(user)">
                    {{ user.active ? 'Désactiver' : 'Activer' }}
                  </button>
                  <button type="button" class="btn btn-outline-primary" @click="resetPassword(user)">Réinitialiser</button>
                </div>
              </td>
            </tr>
            <tr v-if="users.users.length === 0">
              <td colspan="6" class="text-center text-muted py-4">Aucun compte.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <Modal
      v-if="createOpen"
      title="Nouvel utilisateur"
      variant="info"
      width="560px"
      @close="createOpen = false"
    >
      <form id="user-create-form" novalidate @submit.prevent="createUser">
        <div class="mb-3">
          <label class="form-label" for="user-id">Identifiant</label>
          <input id="user-id" v-model="form.id" class="form-control" type="text" pattern="[a-z0-9._-]{2,40}" required>
          <div class="form-text">2 à 40 caractères : minuscules, chiffres, points, tirets ou tirets bas.</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="user-name">Nom affiché</label>
          <input id="user-name" v-model="form.display_name" class="form-control" type="text" maxlength="80" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="user-email">Adresse e-mail</label>
          <input id="user-email" v-model="form.email" class="form-control" type="email" maxlength="254" required>
        </div>
        <div class="form-check">
          <input id="user-two-factor" v-model="form.two_factor" class="form-check-input" type="checkbox">
          <label class="form-check-label" for="user-two-factor">Activer la double authentification</label>
        </div>
        <p class="text-muted small mt-3 mb-0">Un mot de passe temporaire sera généré et affiché une seule fois.</p>
      </form>
      <template #footer>
        <button type="button" class="btn btn-outline-secondary" @click="createOpen = false">Annuler</button>
        <button type="submit" class="btn btn-primary ms-2" form="user-create-form" :disabled="creating">
          <span v-if="creating" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
          Créer
        </button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import Modal from '../components/Modal.vue';
import { useAuthStore } from '../stores/auth.js';
import { useUiStore } from '../stores/ui.js';
import { useUsersStore } from '../stores/users.js';

const auth = useAuthStore();
const ui = useUiStore();
const users = useUsersStore();
const router = useRouter();
const createOpen = ref(false);
const creating = ref(false);
const form = reactive({ id: '', display_name: '', email: '', two_factor: false });

onMounted(async () => {
  try {
    await users.load();
  } catch (error) {
    ui.error(error.message || 'Les comptes n’ont pas pu être chargés.');
  }
});

function openCreate() {
  Object.assign(form, { id: '', display_name: '', email: '', two_factor: false });
  createOpen.value = true;
}

function mfaLabel(method) {
  return {
    email: 'Code e-mail',
    telegram_code: 'Code Telegram',
    telegram_number: 'Validation numéro',
  }[method] ?? 'Code e-mail';
}

async function createUser() {
  creating.value = true;
  try {
    const data = await users.create({
      id: form.id.trim(),
      display_name: form.display_name.trim(),
      email: form.email.trim(),
      two_factor: form.two_factor,
    });
    createOpen.value = false;
    await ui.alert(
      `Compte « ${data.user.id} » créé.\n\nMot de passe temporaire : ${data.temporary_password}\n\nCommuniquez-le par un canal sûr ; il ne sera plus affiché.`,
      { title: 'Compte créé', variant: 'success' },
    );
  } catch (error) {
    ui.error(error.message || 'Le compte n’a pas pu être créé.');
  } finally {
    creating.value = false;
  }
}

async function toggleTwoFactor(user) {
  const enabled = !user.two_factor;
  const confirmed = await ui.confirm(
    `${enabled ? 'Activer' : 'Désactiver'} la double authentification pour ${user.id} ?`,
    { title: 'Double authentification', confirmLabel: enabled ? 'Activer' : 'Désactiver', variant: enabled ? 'info' : 'warning' },
  );
  if (!confirmed) return;
  try {
    await users.update(user.id, { two_factor: enabled });
    if (user.id === auth.user?.id) await auth.refresh();
    ui.toast('Double authentification mise à jour.');
  } catch (error) {
    ui.error(error.message || 'La modification a échoué.');
  }
}

async function toggleActive(user) {
  const active = !user.active;
  const confirmed = await ui.confirm(
    `${active ? 'Activer' : 'Désactiver'} le compte ${user.id} ?`,
    { title: 'État du compte', confirmLabel: active ? 'Activer' : 'Désactiver', variant: active ? 'info' : 'warning' },
  );
  if (!confirmed) return;
  try {
    await users.update(user.id, { active });
    if (user.id === auth.user?.id) await auth.refresh();
    ui.toast('État du compte mis à jour.');
  } catch (error) {
    ui.error(error.message || 'La modification a échoué.');
  }
}

async function resetPassword(user) {
  const confirmed = await ui.confirm(
    `Réinitialiser le mot de passe de ${user.id} ? Toutes ses sessions seront invalidées.`,
    { title: 'Réinitialiser le mot de passe', confirmLabel: 'Réinitialiser', variant: 'warning' },
  );
  if (!confirmed) return;
  try {
    const data = await users.resetPassword(user.id);
    if (user.id === auth.user?.id) {
      auth.applyUser(data.user);
      await router.push({ name: 'account' });
    }
    await ui.alert(
      `Nouveau mot de passe temporaire pour ${user.id} :\n\n${data.temporary_password}\n\nIl devra être changé à la prochaine connexion.`,
      { title: 'Mot de passe réinitialisé', variant: 'success' },
    );
  } catch (error) {
    ui.error(error.message || 'La réinitialisation a échoué.');
  }
}
</script>
