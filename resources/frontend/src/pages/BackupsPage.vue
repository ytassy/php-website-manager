<template>
  <div class="backups-page">
    <header class="page-heading">
      <div>
        <p class="page-eyebrow">Sauvegardes</p>
        <h1 class="page-title">Archives du site</h1>
        <p class="page-subtitle">Sauvegardes locales des groupes configurés.</p>
      </div>
      <button type="button" class="btn btn-outline-secondary" :disabled="store.loading" @click="refreshAll">
        <i class="bi bi-arrow-clockwise" aria-hidden="true" /> Actualiser
      </button>
    </header>

    <div v-if="store.error" class="alert alert-warning" role="alert">{{ store.error }}</div>

    <div v-if="store.groups.length === 0 && !store.loading" class="card">
      <div class="card-body">
        <h2 class="h5">Aucun groupe configuré</h2>
        <p class="text-muted mb-0">Déclarez des groupes dans <code>backups.groups</code> de la configuration.</p>
      </div>
    </div>

    <section v-else class="backup-groups">
      <article v-for="group in store.groups" :key="group.id" class="backup-group card">
        <div class="card-body">
          <div class="backup-group__head">
            <span class="backup-group__icon"><i class="bi bi-cloud-arrow-up" aria-hidden="true" /></span>
            <div class="backup-group__title">
              <h2 class="h5 mb-0">{{ group.label }}</h2>
              <span class="text-muted small">{{ group.id }}</span>
            </div>
            <span v-if="group.encrypted" class="badge text-bg-success"><i class="bi bi-shield-lock me-1" aria-hidden="true" />AES-256</span>
            <span v-else class="badge text-bg-secondary">non chiffré</span>
          </div>
          <ul class="backup-sources">
            <li v-for="source in group.sources" :key="source.id">
              <i :class="source.type === 'database' ? 'bi bi-database' : 'bi bi-folder2'" aria-hidden="true" />
              {{ source.label }} <span class="text-muted">({{ source.type === 'database' ? 'base' : 'fichiers' }})</span>
            </li>
          </ul>
          <div class="backup-group__footer">
            <span class="text-muted small">Rétention locale : {{ group.retention_days }} jour{{ group.retention_days > 1 ? 's' : '' }}</span>
            <button type="button" class="btn btn-sm btn-primary" :disabled="store.loading || isGroupRunning(group.id)" @click="startGroup(group)">
              <span v-if="starting === group.id" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
              <i v-else class="bi bi-play-fill" aria-hidden="true" />
              Lancer
            </button>
          </div>
        </div>
      </article>
    </section>

    <section v-if="store.currentJob" class="card backup-current">
      <div class="card-header backup-current__header">
        <div>
          <h2 class="h5 mb-0">Tâche {{ shortId(store.currentJob.id) }}</h2>
          <span class="text-muted small">{{ store.currentJob.group }} · {{ formatDate(store.currentJob.created_at) }}</span>
        </div>
        <span class="badge" :class="statusClass(store.currentJob.status)">{{ statusLabel(store.currentJob.status) }}</span>
      </div>
      <div class="card-body">
        <div class="backup-progress">
          <div class="progress" role="progressbar" :aria-valuenow="store.currentJob.progress?.percent ?? 0" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar" :class="{ 'progress-bar-animated progress-bar-striped': isRunning(store.currentJob) }" :style="{ width: (store.currentJob.progress?.percent ?? 0) + '%' }" />
          </div>
          <span>{{ store.currentJob.progress?.percent ?? 0 }} %</span>
        </div>
        <p class="text-muted small mb-2">Phase : {{ store.currentJob.phase || '—' }}</p>
        <div v-if="store.currentJob.error" class="alert alert-danger py-2">{{ store.currentJob.error }}</div>

        <div v-if="store.currentJob.status === 'pending'" class="backup-pending">
          <p class="mb-2">La tâche est en attente d’exécution.</p>
          <a v-if="store.currentJob.run_url" :href="store.currentJob.run_url" class="btn btn-sm btn-primary" target="_blank" rel="noopener">Exécuter la tâche</a>
          <div v-if="store.currentJob.cli" class="backup-cli"><code>{{ store.currentJob.cli }}</code></div>
        </div>

        <div v-if="store.currentJob.archive" class="backup-result">
          <i class="bi bi-check-circle text-success" aria-hidden="true" />
          Archive : <strong>{{ store.currentJob.archive.archive }}</strong>
          <span class="text-muted">({{ formatSize(store.currentJob.archive.size) }}, {{ store.currentJob.archive.sha256?.slice(0, 12) }}…)</span>
        </div>

        <details v-if="store.currentJob.logs?.length" class="backup-logs">
          <summary>Journal ({{ store.currentJob.logs.length }} lignes)</summary>
          <ol>
            <li v-for="(line, index) in store.currentJob.logs" :key="index">
              <span class="text-muted">{{ formatDate(line.ts) }}</span>
              <span :class="'text-' + logLevel(line.level)">{{ line.message }}</span>
            </li>
          </ol>
        </details>
      </div>
    </section>

    <section class="card backup-history">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">Historique des tâches</h2>
        <span class="text-muted small">{{ store.jobs.length }} tâche(s)</span>
      </div>
      <div v-if="store.jobs.length === 0" class="card-body text-muted">Aucune tâche exécutée.</div>
      <div v-else class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead>
            <tr><th>Date</th><th>Groupe</th><th>Déclencheur</th><th>Statut</th><th>Archive</th><th></th></tr>
          </thead>
          <tbody>
            <tr v-for="job in store.jobs" :key="job.id">
              <td>{{ formatDate(job.created_at) }}</td>
              <td>{{ job.group }}</td>
              <td>{{ job.trigger }}</td>
              <td><span class="badge" :class="statusClass(job.status)">{{ statusLabel(job.status) }}</span></td>
              <td>{{ job.archive?.archive || '—' }}</td>
              <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" @click="showJob(job)">Détails</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="card backup-archives">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">Archives locales</h2>
        <span class="text-muted small">{{ store.archives.length }} archive(s)</span>
      </div>
      <div v-if="store.archives.length === 0" class="card-body text-muted">Aucune archive locale.</div>
      <div v-else class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>Archive</th><th>Groupe</th><th>Taille</th><th>Date</th><th>Chiffrement</th><th></th></tr></thead>
          <tbody>
            <tr v-for="archive in store.archives" :key="archive.name">
              <td class="backup-archive-name">{{ archive.name }}</td>
              <td>{{ archive.group || '—' }}</td>
              <td>{{ formatSize(archive.size) }}</td>
              <td>{{ formatDate(archive.mtime) }}</td>
              <td><span v-if="archive.encrypted" class="badge text-bg-success">AES-256</span><span v-else class="text-muted">non</span></td>
              <td class="text-end">
                <a class="btn btn-sm btn-outline-primary" :href="downloadUrl(archive.name)" download>
                  <i class="bi bi-download" aria-hidden="true" /> Télécharger
                </a>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useBackupsStore } from '../stores/backups.js';
import { useUiStore } from '../stores/ui.js';
import { boot } from '../lib/boot.js';
import { formatDate, formatSize } from '../lib/files.js';

const store = useBackupsStore();
const ui = useUiStore();
const starting = ref(null);
let pollTimer = null;

onMounted(async () => {
  await store.load();
  if (store.jobs[0]) store.currentJob = store.jobs[0];
});
onBeforeUnmount(stopPolling);

async function refreshAll() {
  await store.refresh();
  if (store.currentJob) await store.refreshJob(store.currentJob.id).catch(() => {});
}

async function startGroup(group) {
  starting.value = group.id;
  try {
    const job = await store.start(group.id);
    store.currentJob = job;
    if (isRunning(job)) schedulePolling();
    else ui.toast('Sauvegarde terminée.');
  } catch (error) {
    ui.error(error?.message || 'Le lancement de la sauvegarde a échoué.');
  } finally {
    starting.value = null;
  }
}

async function showJob(job) {
  store.currentJob = await store.refreshJob(job.id).catch(() => job);
  if (isRunning(store.currentJob)) schedulePolling();
}

function schedulePolling() {
  stopPolling();
  pollTimer = window.setInterval(async () => {
    if (!store.currentJob) return stopPolling();
    try {
      const job = await store.refreshJob(store.currentJob.id);
      if (!isRunning(job)) {
        stopPolling();
        await store.load();
      }
    } catch {
      stopPolling();
    }
  }, 2000);
}

function stopPolling() {
  if (pollTimer !== null) window.clearInterval(pollTimer);
  pollTimer = null;
}

function isRunning(job) {
  return job && ['pending', 'running'].includes(job.status);
}

function isGroupRunning(groupId) {
  return store.jobs.some((job) => job.group === groupId && ['pending', 'running'].includes(job.status));
}

function statusLabel(status) {
  return { pending: 'En attente', running: 'En cours', succeeded: 'Réussi', partial: 'Partiel', failed: 'Échec', interrupted: 'Interrompu', cancelled: 'Annulé' }[status] || status;
}

function statusClass(status) {
  return { pending: 'text-bg-secondary', running: 'text-bg-primary', succeeded: 'text-bg-success', partial: 'text-bg-warning', failed: 'text-bg-danger', interrupted: 'text-bg-warning', cancelled: 'text-bg-secondary' }[status] || 'text-bg-secondary';
}

function logLevel(level) {
  return { error: 'danger', warning: 'warning', info: 'muted', debug: 'muted' }[level] || 'muted';
}

function shortId(id) {
  return String(id ?? '').slice(0, 8);
}

function downloadUrl(name) {
  const url = new URL(boot.api_url, window.location.href);
  url.searchParams.set('action', 'backups.archive.download');
  url.searchParams.set('archive', name);
  return url.toString();
}
</script>
