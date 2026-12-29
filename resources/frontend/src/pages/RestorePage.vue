<template>
  <div class="restore-page">
    <header class="page-heading">
      <div>
        <p class="page-eyebrow">Restauration</p>
        <h1 class="page-title">Restaurer une archive</h1>
        <p class="page-subtitle">Fichiers et bases de données, par étapes et sans timeout HTTP.</p>
      </div>
    </header>

    <div v-if="store.error" class="alert alert-warning">{{ store.error }}</div>
    <div v-if="startError" class="alert alert-danger">
      {{ startError }}
      <RouterLink v-if="startError.includes('SAFETY')" :to="{ name: 'backups' }" class="alert-link ms-1">Créer une sauvegarde de sécurité</RouterLink>
    </div>

    <section class="card restore-chooser">
      <div class="card-header"><h2 class="h5 mb-0">1. Choisir l’archive</h2></div>
      <div class="card-body">
        <div v-if="store.archives.length === 0" class="text-muted">Aucune archive locale.</div>
        <div v-else class="table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead><tr><th></th><th>Archive</th><th>Taille</th><th>Date</th><th>Chiffrée</th></tr></thead>
            <tbody>
              <tr v-for="archive in store.archives" :key="archive.name">
                <td><input v-model="selectedArchive" class="form-check-input" type="radio" name="restore-archive" :value="archive.name" @change="inspectSelected"></td>
                <td class="restore-archive-name">{{ archive.name }}</td>
                <td>{{ formatSize(archive.size) }}</td>
                <td>{{ formatDate(archive.mtime) }}</td>
                <td>{{ archive.encrypted ? 'AES-256' : 'non' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>

    <section v-if="inspection" class="card restore-inspect">
      <div class="card-header"><h2 class="h5 mb-0">2. Inspecter</h2></div>
      <div class="card-body">
        <p class="mb-2">
          Groupe : <strong>{{ inspection.manifest?.group?.label || inspection.manifest?.group?.id }}</strong>
          <span v-if="inspection.complete === false" class="badge text-bg-warning ms-2">archive partielle</span>
        </p>
        <ul class="restore-sources">
          <li v-for="(source, index) in inspection.sources" :key="source.id || source.archive_path || index">
            <i :class="sourceIcon(source.type)" aria-hidden="true" />
            <strong>{{ source.label || source.archive_path || 'Source' }}</strong>
            <span class="text-muted">({{ sourceType(source.type) }})</span>
            <span v-if="source.type === 'database'" class="text-muted">— {{ source.tables }} table(s), {{ source.rows }} ligne(s)</span>
            <span v-if="source.type === 'dir'" class="text-muted">— dossier <code>{{ source.path || 'inconnu' }}</code></span>
            <span v-if="source.blocked_reason" class="badge text-bg-danger">restauration bloquée</span>
          </li>
        </ul>
        <div v-if="inspection.complete === false" class="alert alert-warning py-2 mb-0">
          Cette archive est partielle. La restauration doit être confirmée explicitement.
          Le mode miroir de base est refusé sur une archive partielle.
        </div>
      </div>
    </section>

    <section v-if="inspection" class="card restore-config">
      <div class="card-header"><h2 class="h5 mb-0">3. Configurer</h2></div>
      <div class="card-body">
        <div class="restore-config__grid">
          <div class="card">
            <div class="card-body">
              <h3 class="h6">Base de données</h3>
              <p v-if="!databaseSources.length" class="text-muted small mb-0">Aucune source base dans cette archive.</p>
              <p v-if="databaseSources.length" class="text-muted small mb-2">
                Le mode <strong>miroir</strong> est sélectionné par défaut : la base cible est vidée
                (tables et vues supprimées) avant la restauration. Une sauvegarde de sécurité récente
                est exigée si le groupe la requiert.
              </p>
              <div v-for="source in databaseSources" :key="source.id" class="restore-source-option">
                <label class="form-check">
                  <input
                    v-model="databaseSelections[source.id].selected"
                    class="form-check-input"
                    type="checkbox"
                    :disabled="Boolean(source.blocked_reason)"
                  >
                  <span class="form-check-label">
                    <strong>{{ source.label }}</strong>
                    <span class="text-muted small">— {{ source.tables }} table(s), {{ source.rows }} ligne(s)</span>
                  </span>
                </label>
                <div v-if="source.blocked_reason" class="alert alert-danger py-2 mb-0 small mt-2">
                  {{ source.blocked_reason }}
                </div>
                <template v-else-if="databaseSelections[source.id].selected">
                  <select
                    v-model="databaseSelections[source.id].mode"
                    class="form-select form-select-sm mt-2 mb-2"
                    @change="resetDatabaseConfirmations(source.id)"
                  >
                    <option value="mirror">Miroir (par défaut) — vider la base avant de restaurer</option>
                    <option value="overwrite">Écrasement — conserver les tables absentes de l’archive</option>
                  </select>
                  <p v-if="databaseSelections[source.id].mode === 'mirror'" class="text-muted small mb-2">
                    Base cible : <code>{{ source.configured_database || 'déclarée dans le groupe' }}</code>.
                    Toutes ses tables et vues seront supprimées avant de recréer celles de l’archive.
                  </p>
                  <p v-else class="text-muted small mb-2">
                    Base cible : <code>{{ source.configured_database || 'déclarée dans le groupe' }}</code>.
                    Les tables présentes dans l’archive sont remplacées ; les autres tables sont conservées.
                  </p>
                  <div
                    v-if="databaseSelections[source.id].mode === 'mirror'"
                    class="alert alert-warning small py-2 mt-2 mb-0"
                  >
                    Toutes les tables et vues de la base cible seront supprimées, y compris celles
                    absentes de l’archive. Une sauvegarde de sécurité récente est exigée si le groupe
                    la requiert.
                    <label class="form-check mt-2 mb-0">
                      <input v-model="databaseSelections[source.id].confirmMirror" class="form-check-input" type="checkbox">
                      <span class="form-check-label">Je confirme le vidage de la base</span>
                    </label>
                  </div>
                </template>
              </div>
            </div>
          </div>
          <div class="card">
            <div class="card-body">
              <h3 class="h6">Fichiers</h3>
              <p v-if="!filesSources.length" class="text-muted small mb-0">Aucune source fichiers dans cette archive.</p>
              <p v-if="filesSources.length" class="text-muted small mb-2">
                Le mode <strong>miroir</strong> est sélectionné par défaut : les fichiers et dossiers
                absents de l’archive sont supprimés. Des fichiers laissés en place peuvent constituer
                des points d’entrée pour des failles de sécurité dans certaines applications.
              </p>
              <div v-for="source in filesSources" :key="source.id" class="restore-source-option">
                <label class="form-check">
                  <input
                    v-model="fileSelections[source.id].selected"
                    class="form-check-input"
                    type="checkbox"
                    :disabled="Boolean(source.blocked_reason)"
                  >
                  <span class="form-check-label">
                    <strong>{{ source.label }}</strong>
                    <span class="text-muted small">— <code>{{ source.path || 'chemin inconnu' }}</code></span>
                  </span>
                </label>
                <div v-if="source.blocked_reason" class="alert alert-danger py-2 mb-0 small mt-2">
                  {{ source.blocked_reason }} La restauration est bloquée.
                </div>
                <template v-else-if="fileSelections[source.id].selected">
                  <select
                    v-model="fileSelections[source.id].mode"
                    class="form-select form-select-sm mt-2 mb-2"
                    @change="resetFileConfirmations(source.id)"
                  >
                    <option value="mirror">Miroir (par défaut) — supprimer ce qui n’est pas dans l’archive</option>
                    <option value="overwrite">Écraser les fichiers existants</option>
                    <option value="alternate">Dossier alternatif (inspection)</option>
                  </select>
                  <p v-if="fileSelections[source.id].mode === 'alternate'" class="text-muted small mb-2">
                    Extraction dans le dossier de restauration, sans écrire dans le site.
                  </p>
                  <template v-else>
                    <p class="text-muted small mb-2">
                      Dossier cible : <code>{{ source.configured_path }}</code>
                      <span v-if="source.path && source.path !== source.configured_path">
                        (sauvegardé depuis <code>{{ source.path }}</code>)
                      </span>
                    </p>
                    <label class="form-check">
                      <input v-model="fileSelections[source.id].confirmTarget" class="form-check-input" type="checkbox">
                      <span class="form-check-label">Je confirme restaurer dans ce dossier</span>
                    </label>
                  </template>
                  <div
                    v-if="fileSelections[source.id].mode === 'mirror'"
                    class="alert alert-warning small py-2 mt-2 mb-0"
                  >
                    Tout fichier ou dossier de la racine cible absent de l’archive sera supprimé, y compris
                    les chemins exclus de la sauvegarde. Des fichiers laissés en place peuvent constituer
                    des points d’entrée pour des failles de sécurité dans certaines applications. Une sauvegarde de
                    sécurité récente est exigée si le groupe la requiert.
                    <label class="form-check mt-2 mb-0">
                      <input v-model="fileSelections[source.id].confirmMirror" class="form-check-input" type="checkbox">
                      <span class="form-check-label">Je confirme la suppression des éléments absents de l’archive</span>
                    </label>
                  </div>
                </template>
              </div>
            </div>
          </div>
        </div>
        <div class="form-check mt-3">
          <input id="restore-partial" v-model="allowPartial" class="form-check-input" type="checkbox" :disabled="inspection.complete !== false">
          <label class="form-check-label" for="restore-partial">Confirmer la restauration d’une archive partielle</label>
        </div>
        <div class="d-flex justify-content-end mt-3">
          <button type="button" class="btn btn-primary" :disabled="!canStart || running" @click="startRestore">
            <span v-if="running" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
            Lancer la restauration
          </button>
        </div>
      </div>
    </section>

    <section v-if="store.current" class="card restore-current">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-0">Session {{ store.current.id.slice(0, 8) }}</h2>
        <span class="badge" :class="phaseClass(store.current.phase)">{{ phaseLabel(store.current.phase) }}</span>
      </div>
      <div class="card-body">
        <div class="backup-progress">
          <div class="progress" role="progressbar" :aria-valuenow="progressPercent" aria-valuemin="0" aria-valuemax="100">
            <div class="progress-bar" :class="{ 'progress-bar-animated progress-bar-striped': isRunning(store.current) }" :style="{ width: progressPercent + '%' }" />
          </div>
          <span>{{ progressPercent }} %</span>
        </div>
        <p class="text-muted small">
          Phase : {{ phaseLabel(store.current.phase) }} · fichiers {{ store.current.progress?.files_done || 0 }}/{{ store.current.progress?.files_total || 0 }}
          · tables {{ store.current.progress?.tables_done || 0 }}/{{ store.current.progress?.tables_total || 0 }}
          · lignes {{ store.current.progress?.rows_done || 0 }}/{{ store.current.progress?.rows_total || 0 }}
          <span v-if="store.current.removed"> · supprimés {{ store.current.removed }}</span>
        </p>
        <ul v-if="store.current.tasks?.length" class="restore-tasks" aria-label="Tâches de restauration">
          <li v-for="task in store.current.tasks" :key="task.id" class="restore-task">
            <span class="badge restore-task__status" :class="taskClass(task.status)">{{ taskStatus(task.status) }}</span>
            <span class="restore-task__label">{{ task.label }}</span>
            <span v-if="task.detail" class="restore-task__detail">{{ task.detail }}</span>
            <span class="restore-task__percent">{{ taskPercent(task) }} %</span>
          </li>
        </ul>
        <div v-if="store.current.error" class="alert alert-danger py-2">{{ store.current.error }}</div>
        <div class="d-flex gap-2">
          <button v-if="isRunning(store.current)" type="button" class="btn btn-sm btn-primary" :disabled="running" @click="runSession(store.current)">Continuer</button>
          <button v-if="isRunning(store.current)" type="button" class="btn btn-sm btn-outline-danger" @click="cancelSession(store.current)">Annuler</button>
        </div>
      </div>
    </section>

    <section v-if="store.sessions.length" class="card">
      <div class="card-header"><h2 class="h5 mb-0">Sessions récentes</h2></div>
      <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
          <thead><tr><th>Date</th><th>Groupe</th><th>Archive</th><th>Phase</th><th></th></tr></thead>
          <tbody>
            <tr v-for="session in store.sessions" :key="session.id">
              <td>{{ formatDate(session.created_at) }}</td>
              <td>{{ session.group }}</td>
              <td>{{ session.archive?.name }}</td>
              <td><span class="badge" :class="phaseClass(session.phase)">{{ phaseLabel(session.phase) }}</span></td>
              <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" @click="store.current = session">Détails</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRestoresStore } from '../stores/restores.js';
import { useUiStore } from '../stores/ui.js';
import { formatDate, formatSize } from '../lib/files.js';

const store = useRestoresStore();
const ui = useUiStore();
const selectedArchive = ref('');
const inspection = ref(null);
const fileSelections = ref({});
const databaseSelections = ref({});
const allowPartial = ref(false);
const running = ref(false);
const startError = ref('');

const filesSources = computed(() => (inspection.value?.sources ?? []).filter((source) => source.type === 'dir'));
const databaseSources = computed(() => (inspection.value?.sources ?? []).filter((source) => source.type === 'database'));
const selectedFileSources = computed(() => filesSources.value.filter((source) => fileSelections.value[source.id]?.selected));
const selectedDatabaseSources = computed(() => databaseSources.value.filter((source) => databaseSelections.value[source.id]?.selected));
const canStart = computed(() => {
  if (!selectedFileSources.value.length && !selectedDatabaseSources.value.length) return false;
  if (inspection.value?.complete === false
    && selectedDatabaseSources.value.some((source) => databaseSelections.value[source.id]?.mode === 'mirror')) return false;
  for (const source of selectedFileSources.value) {
    const selection = fileSelections.value[source.id];
    if (!selection || source.blocked_reason) return false;
    if (selection.mode !== 'alternate') {
      if (!selection.confirmTarget) return false;
      if (selection.mode === 'mirror' && !selection.confirmMirror) return false;
    }
  }
  for (const source of selectedDatabaseSources.value) {
    if (source.blocked_reason) return false;
    const selection = databaseSelections.value[source.id];
    if (!selection) return false;
    if (selection.mode === 'mirror' && !selection.confirmMirror) return false;
  }
  return true;
});
const progressPercent = computed(() => {
  const session = store.current;
  if (!session) return 0;
  if (session.phase === 'done') return 100;
  const percent = Number(session.progress?.percent);
  return Number.isFinite(percent) ? Math.min(99, Math.max(0, Math.round(percent))) : 0;
});

onMounted(load);
async function load() {
  await store.load();
  if (store.archives[0]) {
    selectedArchive.value = store.archives[0].name;
    await inspectSelected();
  }
}

async function inspectSelected() {
  if (!selectedArchive.value) return;
  startError.value = '';
  try {
    const inspected = await store.inspect(selectedArchive.value);
    initializeSelections(inspected.sources ?? []);
    inspection.value = inspected;
  } catch (error) {
    startError.value = error?.message || 'Archive illisible.';
  }
}

function initializeSelections(sources) {
  const files = {};
  const databases = {};
  for (const source of sources) {
    if (source.type === 'dir') {
      files[source.id] = {
        selected: !source.blocked_reason,
        mode: 'mirror',
        confirmTarget: false,
        confirmMirror: false,
      };
    } else if (source.type === 'database') {
      databases[source.id] = {
        selected: !source.blocked_reason,
        mode: 'mirror',
        confirmMirror: false,
      };
    }
  }
  fileSelections.value = files;
  databaseSelections.value = databases;
}

function resetFileConfirmations(sourceId) {
  const selection = fileSelections.value[sourceId];
  if (!selection) return;
  selection.confirmTarget = false;
  selection.confirmMirror = false;
}

function resetDatabaseConfirmations(sourceId) {
  const selection = databaseSelections.value[sourceId];
  if (!selection) return;
  selection.confirmMirror = false;
}

async function startRestore() {
  startError.value = '';
  running.value = true;
  try {
    const scope = {};
    if (selectedFileSources.value.length) {
      scope.files = {
        sources: selectedFileSources.value.map((source) => ({
          source_id: source.id,
          mode: fileSelections.value[source.id].mode,
        })),
      };
    }
    if (selectedDatabaseSources.value.length) {
      scope.database = {
        sources: selectedDatabaseSources.value.map((source) => ({
          source_id: source.id,
          mode: databaseSelections.value[source.id].mode,
        })),
      };
    }
    const targetRequired = selectedFileSources.value.some((source) => fileSelections.value[source.id].mode !== 'alternate');
    const mirrorRequired = selectedFileSources.value.some((source) => fileSelections.value[source.id].mode === 'mirror');
    const databaseMirrorRequired = selectedDatabaseSources.value.some((source) => databaseSelections.value[source.id].mode === 'mirror');
    const session = await store.start({
      group: inspection.value.manifest.group.id,
      archive: selectedArchive.value,
      scope,
      allow_partial: allowPartial.value,
      confirm_target: targetRequired,
      confirm_mirror: mirrorRequired,
      confirm_database_mirror: databaseMirrorRequired,
    });
    await runSession(session);
  } catch (error) {
    startError.value = error?.message || 'La restauration n’a pas pu démarrer.';
  } finally {
    running.value = false;
  }
}

async function runSession(session) {
  if (!session?.id) return;
  running.value = true;
  try {
    let current = session;
    while (current && ['prepared', 'decrypt', 'files', 'database'].includes(current.phase)) {
      current = await store.step(current.id);
      if (current.phase === 'failed') break;
      await new Promise((resolve) => window.setTimeout(resolve, 150));
    }
    await store.load();
    if (current?.phase === 'done') ui.toast('Restauration terminée.');
    if (current?.phase === 'failed') ui.error(current.error || 'Restauration échouée.');
  } catch (error) {
    ui.error(error?.message || 'La restauration a échoué.');
  } finally {
    running.value = false;
  }
}

async function cancelSession(session) {
  try { await store.cancel(session.id); await store.load(); ui.toast('Session annulée.'); }
  catch (error) { ui.error(error?.message || 'Annulation impossible.'); }
}

function isRunning(session) {
  return ['prepared', 'decrypt', 'files', 'database'].includes(session.phase);
}

function phaseLabel(phase) {
  return { prepared: 'Préparée', decrypt: 'Déchiffrement', files: 'Fichiers', database: 'Base', done: 'Terminée', failed: 'Échec', cancelled: 'Annulée' }[phase] || phase;
}

function phaseClass(phase) {
  return { prepared: 'text-bg-secondary', decrypt: 'text-bg-primary', files: 'text-bg-primary', database: 'text-bg-primary', done: 'text-bg-success', failed: 'text-bg-danger', cancelled: 'text-bg-secondary' }[phase] || 'text-bg-secondary';
}

function taskPercent(task) {
  return Math.round((Number(task?.progress) || 0) * 100);
}

function taskStatus(status) {
  return { pending: 'En attente', running: 'En cours', done: 'Terminé', failed: 'Échec', cancelled: 'Annulé' }[status] || status;
}

function taskClass(status) {
  return { pending: 'text-bg-secondary', running: 'text-bg-primary', done: 'text-bg-success', failed: 'text-bg-danger', cancelled: 'text-bg-secondary' }[status] || 'text-bg-secondary';
}

function sourceType(type) {
  return { dir: 'fichiers', database: 'base' }[type] || type;
}

function sourceIcon(type) {
  return type === 'database' ? 'bi bi-database' : 'bi bi-folder2';
}
</script>
