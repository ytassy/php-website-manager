<template>
  <div class="backups-page">
    <header class="page-heading">
      <div>
        <p class="page-eyebrow">Sauvegardes</p>
        <h1 class="page-title">Archives du site</h1>
        <p class="page-subtitle">Sauvegardes locales des groupes configurés.</p>
      </div>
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
              <i :class="sourceIcon(source.type)" aria-hidden="true" />
              {{ source.label }} <span class="text-muted">({{ sourceTypeLabel(source.type) }})</span>
            </li>
          </ul>
          <div class="backup-group__footer">
            <span class="text-muted small">
              Rétention : {{ group.retention_days }} j
              <span v-if="group.s3?.enabled"> · S3 {{ group.s3.disk }}</span>
            </span>
            <button type="button" class="btn btn-sm btn-primary" :disabled="store.loading || isGroupRunning(group.id)" @click="startGroup(group)">
              <span v-if="starting === group.id" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
              <i v-else class="bi bi-play-fill" aria-hidden="true" />
              Lancer
            </button>
          </div>
        </div>
      </article>
    </section>

    <section v-if="store.services.s3.length > 0 || Object.keys(store.services.notifications).length > 0" class="card backup-services">
      <div class="card-header">
        <h2 class="h5 mb-0">Services</h2>
      </div>
      <div class="card-body backup-services__body">
        <div class="backup-service">
          <h3 class="h6"><i class="bi bi-cloud" aria-hidden="true" /> Stockage S3</h3>
          <p v-if="store.services.s3.length === 0" class="text-muted small mb-0">Aucun disque S3 configuré.</p>
          <div v-for="disk in store.services.s3" :key="disk.id" class="backup-service__row">
            <div>
              <strong>{{ disk.id }}</strong>
              <span class="text-muted small d-block">{{ disk.bucket }} · {{ disk.endpoint }}</span>
            </div>
            <span class="badge" :class="disk.configured ? 'text-bg-success' : 'text-bg-secondary'">{{ disk.configured ? 'configuré' : 'incomplet' }}</span>
            <div class="d-flex gap-1">
              <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="testingS3 === disk.id" @click="testS3(disk)">
                <span v-if="testingS3 === disk.id" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                Tester
              </button>
              <button type="button" class="btn btn-sm btn-outline-secondary" @click="listS3(disk)">Archives</button>
            </div>
            <div
              v-if="store.s3Archives[disk.id]"
              class="backup-s3-list"
              role="region"
              tabindex="0"
              :aria-label="`Archives S3 du disque ${disk.id}`"
            >
              <p v-if="store.s3Archives[disk.id].length === 0" class="text-muted small mb-0">Aucune archive S3.</p>
              <ul v-else class="mb-0">
                <li v-for="item in store.s3Archives[disk.id]" :key="item.key">
                  <code>{{ item.key }}</code> · {{ formatSize(item.size) }}
                </li>
              </ul>
            </div>
          </div>
        </div>
        <div class="backup-service">
          <h3 class="h6"><i class="bi bi-bell" aria-hidden="true" /> Notifications</h3>
          <div v-for="(channel, name) in store.services.notifications" :key="name" class="backup-service__row">
            <div>
              <strong>{{ channelLabel(name) }}</strong>
              <span class="text-muted small d-block">{{ channel.configured ? 'configuré' : 'non configuré' }}</span>
            </div>
            <span class="badge" :class="channel.enabled && channel.configured ? 'text-bg-success' : 'text-bg-secondary'">{{ channel.enabled ? 'activé' : 'désactivé' }}</span>
            <div class="d-flex gap-1">
              <button
                type="button"
                class="btn btn-sm btn-outline-secondary"
                title="Envoyer une notification de test"
                :disabled="!channel.configured || isChannelTesting(name)"
                @click="testNotification(name)"
              >
                <span v-if="testingChannel === testingKey(name)" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                Tester
              </button>
              <button
                type="button"
                class="btn btn-sm btn-outline-secondary"
                title="Tester le canal d’erreur (bot et chat dédiés si configurés)"
                :disabled="!channel.configured || isChannelTesting(name)"
                @click="testNotification(name, true)"
              >
                <span v-if="testingChannel === testingKey(name, true)" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                Test échec
              </button>
            </div>
          </div>
        </div>
      </div>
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
        <p class="text-muted small mb-2">Phase : {{ phaseLabel(store.currentJob.phase) }}</p>
        <p v-if="progressDetails(store.currentJob.progress)" class="text-muted small mb-2">
          {{ progressDetails(store.currentJob.progress) }}
        </p>
        <ul v-if="store.currentJob.phases?.length" class="backup-phases" aria-label="Phases de la sauvegarde">
          <li v-for="phase in store.currentJob.phases" :key="phase.id" class="backup-phase">
            <span class="badge backup-phase__status" :class="phaseStatusClass(phase.status)">{{ phaseStatusLabel(phase.status) }}</span>
            <span class="backup-phase__label">{{ phase.label }}</span>
            <span class="backup-phase__percent">{{ phasePercent(phase) }} %</span>
          </li>
        </ul>
        <div v-if="store.currentJob.error" class="alert alert-danger py-2">{{ store.currentJob.error }}</div>
        <div v-if="store.currentJob.warnings?.length" class="alert alert-warning py-2">
          <strong>Avertissements :</strong>
          <ul class="mb-0">
            <li v-for="(warning, index) in store.currentJob.warnings" :key="index">{{ warning }}</li>
          </ul>
        </div>

        <div v-if="canRelaunch(store.currentJob)" class="backup-pending">
          <p class="mb-2">{{ relaunchMessage(store.currentJob) }}</p>
          <a v-if="store.currentJob.run_url" :href="store.currentJob.run_url" class="btn btn-sm btn-primary" target="_blank" rel="noopener">
            {{ store.currentJob.status === 'pending' ? 'Exécuter la tâche' : 'Relancer la tâche' }}
          </a>
          <div v-if="store.currentJob.cli" class="backup-cli"><code>{{ store.currentJob.cli }}</code></div>
        </div>

        <div v-if="store.currentJob.archive" class="backup-result">
          <i class="bi bi-check-circle text-success" aria-hidden="true" />
          Archive : <strong>{{ store.currentJob.archive.archive }}</strong>
          <span class="text-muted">({{ formatSize(store.currentJob.archive.size) }}, {{ store.currentJob.archive.sha256?.slice(0, 12) }}…)</span>
        </div>
        <div v-if="store.currentJob.s3" class="backup-result">
          <i :class="store.currentJob.s3.ok ? 'bi bi-cloud-check text-success' : 'bi bi-cloud-slash text-warning'" aria-hidden="true" />
          S3 : {{ store.currentJob.s3.ok ? 'envoyé' : 'échec' }} — {{ store.currentJob.s3.disk }}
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
        <div class="d-flex align-items-center gap-2">
          <span class="text-muted small">{{ store.jobs.length }} tâche(s)</span>
          <button
            type="button"
            class="btn btn-sm btn-outline-danger"
            :disabled="purging"
            title="Supprime toutes les tâches terminées (succès, échec, annulation, interruption) ; les tâches en cours et en attente sont conservées."
            @click="purgeJobs"
          >
            <span v-if="purging" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
            Purger
          </button>
        </div>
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
              <td class="text-end">
                <button
                  v-if="canCancel(job)"
                  type="button"
                  class="btn btn-sm btn-outline-danger me-1"
                  :disabled="cancelling === job.id || job.cancel_requested"
                  @click="cancelJob(job)"
                >
                  <span v-if="cancelling === job.id" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
                  {{ job.cancel_requested ? 'Annulation…' : 'Annuler' }}
                </button>
                <a v-if="canRelaunch(job)" class="btn btn-sm btn-outline-primary me-1" :href="job.run_url" target="_blank" rel="noopener">
                  Relancer
                </a>
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="showJob(job)">Détails</button>
              </td>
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
const testingS3 = ref(null);
const testingChannel = ref(null);
const cancelling = ref(null);
const purging = ref(false);
let pollTimer = null;

onMounted(async () => {
  await store.load();
  // Au rechargement, reprendre la tâche active (sinon la plus récente) avec
  // son journal et son suivi automatique.
  const target = store.jobs.find((job) => isRunning(job)) ?? store.jobs[0];
  if (target) await showJob(target);
});
onBeforeUnmount(stopPolling);

async function testS3(disk) {
  testingS3.value = disk.id;
  try {
    const result = await store.testS3(disk.id);
    if (result.ok) ui.toast(result.message || 'Connexion S3 OK.');
    else ui.error(result.message || 'Connexion S3 impossible.');
  } catch (error) {
    ui.error(error?.message || 'Test S3 impossible.');
  } finally {
    testingS3.value = null;
  }
}

async function listS3(disk) {
  try {
    await store.listS3(disk.id, '');
  } catch (error) {
    ui.error(error?.message || 'Liste S3 impossible.');
  }
}

function testingKey(name, failure = false) {
  return failure ? `${name}:error` : name;
}

function isChannelTesting(name) {
  return testingChannel.value === testingKey(name) || testingChannel.value === testingKey(name, true);
}

async function testNotification(name, failure = false) {
  testingChannel.value = testingKey(name, failure);
  try {
    const result = await store.testNotification(name, failure);
    if (result.ok) ui.toast(failure ? 'Notification d’échec de test envoyée.' : 'Notification de test envoyée.');
    else ui.error(result.error || 'Notification impossible.');
  } catch (error) {
    ui.error(error?.message || 'Test de notification impossible.');
  } finally {
    testingChannel.value = null;
  }
}

function sourceTypeLabel(type) {
  return { dir: 'fichiers', database: 'base', imap: 'IMAP', google_drive: 'Drive', google_search_console: 'Search Console' }[type] || type;
}

function sourceIcon(type) {
  return { dir: 'bi bi-folder2', database: 'bi bi-database', imap: 'bi bi-envelope', google_drive: 'bi bi-google', google_search_console: 'bi bi-graph-up' }[type] || 'bi bi-box';
}

function channelLabel(name) {
  return { telegram: 'Telegram', discord: 'Discord', slack: 'Slack' }[name] || name;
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

async function cancelJob(job) {
  const confirmed = await ui.confirm(
    `Annuler la tâche ${shortId(job.id)} (${job.group}) ?`,
    { title: 'Annuler la tâche', confirmLabel: 'Annuler la tâche', variant: 'danger' },
  );
  if (!confirmed) return;
  cancelling.value = job.id;
  try {
    const updated = await store.cancel(job.id);
    ui.toast(updated.status === 'cancelled' ? 'Tâche annulée.' : 'Annulation demandée.');
    if (store.currentJob?.id === job.id) await showJob(updated);
  } catch (error) {
    ui.error(error?.message || 'L’annulation de la tâche a échoué.');
  } finally {
    cancelling.value = null;
  }
}

async function purgeJobs() {
  const confirmed = await ui.confirm(
    'Purger toutes les tâches terminées (succès, échec, annulation, interruption) ? Les tâches en cours et en attente ne sont pas supprimées.',
    { title: 'Purger l’historique des tâches', confirmLabel: 'Purger', variant: 'danger' },
  );
  if (!confirmed) return;
  purging.value = true;
  try {
    const result = await store.purgeJobs();
    const count = Number(result?.purged ?? 0);
    ui.toast(count > 0 ? `${count} tâche(s) purgée(s).` : 'Aucune tâche terminée à purger.');
    if (!store.currentJob) stopPolling();
  } catch (error) {
    ui.error(error?.message || 'La purge des tâches a échoué.');
  } finally {
    purging.value = false;
  }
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

function canRelaunch(job) {
  return Boolean(job?.run_url) && ['pending', 'interrupted', 'failed'].includes(job?.status);
}

function canCancel(job) {
  return ['pending', 'running'].includes(job?.status);
}

function relaunchMessage(job) {
  if (job?.status === 'pending') return 'La tâche est en attente d’exécution.';
  if (job?.status === 'failed') return 'La tâche a échoué. La relance reconstruit l’archive depuis le début.';
  return 'La tâche a été interrompue. La relance reprend son dernier point de contrôle.';
}

function isGroupRunning(groupId) {
  return store.jobs.some((job) => job.group === groupId && ['pending', 'running'].includes(job.status));
}

function phaseLabel(phase) {
  return {
    queued: 'En attente',
    preflight: 'Préparation',
    plan: 'Analyse des sources',
    collect: 'Collecte',
    verify: 'Vérification stricte',
    seal: 'Préparation de l’archive',
    encrypt: 'Chiffrement',
    hash: 'Calcul de l’empreinte',
    publish: 'Publication',
    build: 'En attente de reprise',
    finalize: 'Finalisation',
    upload: 'Envoi S3',
    done: 'Terminé',
    failed: 'Échec',
    cancelled: 'Annulée',
  }[phase] || phase || '—';
}

function phasePercent(phase) {
  return Math.round((Number(phase?.progress) || 0) * 100);
}

function phaseStatusLabel(status) {
  return { pending: 'En attente', running: 'En cours', done: 'Terminé', failed: 'Échec', cancelled: 'Annulé' }[status] || status;
}

function phaseStatusClass(status) {
  return { pending: 'text-bg-secondary', running: 'text-bg-primary', done: 'text-bg-success', failed: 'text-bg-danger', cancelled: 'text-bg-secondary' }[status] || 'text-bg-secondary';
}

function progressDetails(progress) {
  if (!progress || typeof progress !== 'object') return '';
  const parts = [];
  const filesDone = Number(progress.items_done);
  const filesTotal = Number(progress.items_total);
  if (Number.isFinite(filesDone) && filesDone > 0) {
    const total = Number.isFinite(filesTotal) && filesTotal > 0 ? ` / ${formatCount(filesTotal)}` : '';
    parts.push(`${formatCount(filesDone)}${total} fichier(s)`);
  }
  const bytesDone = Number(progress.bytes_done);
  const bytesTotal = Number(progress.bytes_total);
  if (Number.isFinite(bytesDone) && bytesDone > 0) {
    const total = Number.isFinite(bytesTotal) && bytesTotal > 0 ? ` / ${formatSize(bytesTotal)}` : '';
    parts.push(`${formatSize(bytesDone)}${total}`);
  }
  return parts.join(' · ');
}

function formatCount(value) {
  return new Intl.NumberFormat('fr-FR').format(Number(value) || 0);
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
