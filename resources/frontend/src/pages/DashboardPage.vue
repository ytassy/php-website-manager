<template>
  <div class="page">
    <header class="page__header">
      <div>
        <p class="page__eyebrow">Tableau de bord</p>
        <h1>Bonjour {{ auth.displayName || auth.user?.id }}</h1>
        <p class="page__subtitle">Votre espace de gestion est prêt.</p>
      </div>
      <RouterLink :to="{ name: 'account' }" class="btn btn-outline-primary">
        <i class="bi bi-person-gear" aria-hidden="true" /> Mon compte
      </RouterLink>
    </header>

    <div class="row g-3">
      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <div class="dashboard-card__head">
              <span class="dashboard-card__icon"><i class="bi bi-folder2-open" aria-hidden="true" /></span>
              <RouterLink :to="{ name: 'files' }" class="btn btn-sm btn-outline-primary">Ouvrir</RouterLink>
            </div>
            <h2 class="h5 mt-3">Gestionnaire de fichiers</h2>
            <p class="text-muted mb-0">
              Navigation, arborescence, aperçu, édition, upload, opérations de
              fichiers, permissions et favoris.
            </p>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <div class="dashboard-card__head">
              <span class="dashboard-card__icon"><i class="bi bi-shield-check" aria-hidden="true" /></span>
              <div class="d-flex gap-2">
                <RouterLink :to="{ name: 'backups' }" class="btn btn-sm btn-outline-primary">Ouvrir</RouterLink>
                <RouterLink :to="{ name: 'restore' }" class="btn btn-sm btn-outline-secondary">Restaurer</RouterLink>
              </div>
            </div>
            <h2 class="h5 mt-3">Sauvegardes locales</h2>
            <p class="text-muted mb-0">
              Groupes, archives ZIP AES-256, manifeste, historique des tâches,
              upload S3 et notifications.
            </p>
          </div>
        </section>
      </div>

      <div class="col-12">
        <section class="card dashboard-security">
          <div class="card-body">
            <div class="dashboard-card__head">
              <span class="dashboard-card__icon"><i class="bi bi-shield-lock" aria-hidden="true" /></span>
              <span class="badge text-bg-warning">À faire à l’installation</span>
            </div>
            <h2 class="h5 mt-3">Recommandations de sécurité</h2>
            <ol class="dashboard-security__list mb-0">
              <li>
                <strong>Installez PHP Website Manager dans un sous-dossier non devinable</strong>
                du domaine, plutôt qu’à la racine. Les robots testent massivement la racine
                et les chemins connus. Ce sous-dossier ne remplace jamais l’authentification.
              </li>
              <li>
                <strong>Protégez au minimum <code>index.php</code> et <code>api.php</code> par HTTP Basic</strong>
                ou par une liste d’IP. Si votre cron le permet, protégez aussi
                <code>runjobs.php</code>. Les exemples Apache sont commentés dans
                <code>public/.htaccess</code> ; le fichier <code>.htpasswd</code> doit rester hors de <code>public/</code>.
              </li>
            </ol>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <h2 class="h6">Votre compte</h2>
            <dl class="row mb-0 mt-3">
              <dt class="col-4 text-muted fw-normal">Identifiant</dt>
              <dd class="col-8">{{ auth.user?.id }}</dd>
              <dt class="col-4 text-muted fw-normal">E-mail</dt>
              <dd class="col-8">{{ auth.user?.email }}</dd>
              <dt class="col-4 text-muted fw-normal">Double authentification</dt>
              <dd class="col-8">
                <span :class="auth.isTwoFactorEnabled ? 'text-success' : 'text-muted'">
                  {{ auth.isTwoFactorEnabled ? 'Activée' : 'Désactivée' }}
                </span>
              </dd>
            </dl>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center">
              <h2 class="h6 mb-0">Système</h2>
              <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="loadingInfo" @click="loadInfo">
                <i class="bi bi-arrow-clockwise" aria-hidden="true" /> Actualiser
              </button>
            </div>
            <div v-if="info" class="mt-3">
              <p class="mb-1 small"><span class="text-muted">PHP :</span> {{ info.php }}</p>
              <p class="mb-1 small"><span class="text-muted">Base d’URL :</span> {{ info.base_path || '/' }}</p>
              <p class="mb-1 small"><span class="text-muted">Dossier de données accessible :</span>
                <span :class="info.data_dir_writable ? 'text-success' : 'text-danger'">{{ info.data_dir_writable ? 'oui' : 'non' }}</span>
              </p>
              <p v-if="!info.ok" class="text-danger small mb-0">
                <i class="bi bi-exclamation-triangle" aria-hidden="true" /> Certains contrôles nécessitent votre attention.
              </p>
            </div>
            <p v-else class="text-muted small mb-0 mt-3">Chargement du diagnostic…</p>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { useAuthStore } from '../stores/auth.js';
import { useUsersStore } from '../stores/users.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const users = useUsersStore();
const ui = useUiStore();
const info = ref(null);
const loadingInfo = ref(false);

async function loadInfo() {
  loadingInfo.value = true;
  try {
    info.value = await users.loadInfo();
  } catch (error) {
    ui.error(error.message || 'Le diagnostic n’a pas pu être chargé.');
  } finally {
    loadingInfo.value = false;
  }
}

onMounted(loadInfo);
</script>
