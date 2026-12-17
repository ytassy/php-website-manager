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
          </li>
        </ul>
        <div v-if="inspection.complete === false" class="alert alert-warning py-2 mb-0">Cette archive est partielle. La restauration doit être confirmée explicitement.</div>
      </div>
    </section>

    <section v-if="inspection" class="card restore-config">
      <div class="card-header"><h2 class="h5 mb-0">3. Configurer</h2></div>
      <div class="card-body">
        <div class="restore-config__grid">
          <div class="card">
            <div class="card-body">
              <h3 class="h6">Base de données</h3>
              <label v-if="databaseSources.length" class="form-check">
                <input v-model="includeDatabase" class="form-check-input" type="checkbox">
                <span class="form-check-label">Restaurer la base</span>
              </label>
              <select v-if="includeDatabase" v-model="databaseSource" class="form-select form-select-sm">
                <option v-for="source in databaseSources" :key="source.id" :value="source.id">{{ source.label }}</option>
              </select>
              <p v-if="!databaseSources.length" class="text-muted small mb-0">Aucune source base dans cette archive.</p>
              <p v-else class="text-muted small mt-2 mb-0">La cible est la base déclarée dans le groupe ; aucune substitution de nom.</p>
            </div>
          </div>
          <div class="card">
            <div class="card-body">
              <h3 class="h6">Fichiers</h3>
              <label v-if="filesSources.length" class="form-check">
                <input v-model="includeFiles" class="form-check-input" type="checkbox">
                <span class="form-check-label">Restaurer les fichiers</span>
              </label>
              <select v-if="includeFiles" v-model="filesSource" class="form-select form-select-sm mb-2">
                <option v-for="source in filesSources" :key="source.id" :value="source.id">{{ source.label }}</option>
              </select>
              <select v-if="includeFiles" v-model="fileMode" class="form-select form-select-sm mb-2">
                <option value="overwrite">Écraser les fichiers existants</option>
                <option value="mirror">Miroir (supprimer ce qui n’est pas dans l’archive)</option>
                <option value="alternate">Dossier alternatif (inspection)</option>
              </select>
              <select v-if="includeFiles && (fileMode === 'overwrite' || fileMode === 'mirror')" v-model="targetRoot" class="form-select form-select-sm">
                <option value="" disabled>Choisir la racine cible</option>
                <option v-for="root in store.roots" :key="root.id" :value="root.id">{{ root.label }} — {{ root.path }}</option>
              </select>
              <p v-if="includeFiles && (fileMode === 'overwrite' || fileMode === 'mirror')" class="text-muted small mt-1 mb-0">
                Choisissez explicitement la racine cible. En mode miroir, elle doit être exactement le
                dossier source configuré.
              </p>
              <div v-if="includeFiles && fileMode === 'mirror'" class="alert alert-warning small py-2 mt-2 mb-0">
                Tout fichier ou dossier de la racine cible absent de l’archive sera supprimé, y compris
                les chemins exclus de la sauvegarde. Une sauvegarde de sécurité récente reste exigée.
                <label class="form-check mt-2 mb-0">
                  <input v-model="confirmMirror" class="form-check-input" type="checkbox">
                  <span class="form-check-label">Je confirme la suppression des éléments absents de l’archive</span>
                </label>
              </div>
              <p v-if="!filesSources.length" class="text-muted small mb-0">Aucune source fichiers dans cette archive.</p>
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
          <div class="progress"><div class="progress-bar" :style="{ width: progressPercent + '%' }" /></div>
          <span>{{ progressPercent }} %</span>
        </div>
        <p class="text-muted small">
          Phase : {{ store.current.phase }} · fichiers {{ store.current.progress?.files_done || 0 }}/{{ store.current.progress?.files_total || 0 }}
          · tables {{ store.current.progress?.tables_done || 0 }} · lignes {{ store.current.progress?.rows_done || 0 }}
          <span v-if="store.current.removed"> · supprimés {{ store.current.removed }}</span>
        </p>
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
const includeFiles = ref(false);
const includeDatabase = ref(false);
const filesSource = ref('');
const databaseSource = ref('');
const targetRoot = ref('');
const fileMode = ref('overwrite');
const confirmMirror = ref(false);
const allowPartial = ref(false);
const running = ref(false);
const startError = ref('');

const filesSources = computed(() => (inspection.value?.sources ?? []).filter((source) => source.type === 'dir'));
const databaseSources = computed(() => (inspection.value?.sources ?? []).filter((source) => source.type === 'database'));
const canStart = computed(() => (includeFiles.value || includeDatabase.value)
  && (!includeFiles.value || fileMode.value === 'alternate' || targetRoot.value !== '')
  && (!includeFiles.value || fileMode.value !== 'mirror' || confirmMirror.value));
const progressPercent = computed(() => {
  const session = store.current;
  if (!session) return 0;
  if (session.phase === 'done') return 100;
  const total = (session.progress?.files_total || 0) + (session.progress?.tables_done || 1);
  const done = (session.progress?.files_done || 0) + (session.progress?.tables_done || 0);
  return total > 0 ? Math.min(99, Math.round((done / total) * 100)) : 10;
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
    inspection.value = await store.inspect(selectedArchive.value);
    includeFiles.value = filesSources.value.length > 0;
    includeDatabase.value = databaseSources.value.length > 0;
    filesSource.value = filesSources.value[0]?.id ?? '';
    databaseSource.value = databaseSources.value[0]?.id ?? '';
    targetRoot.value = '';
    confirmMirror.value = false;
  } catch (error) {
    startError.value = error?.message || 'Archive illisible.';
  }
}

async function startRestore() {
  startError.value = '';
  running.value = true;
  try {
    const scope = {};
    if (includeFiles.value) scope.files = { source_id: filesSource.value, target_root: targetRoot.value, mode: fileMode.value };
    if (includeDatabase.value) scope.database = { source_id: databaseSource.value };
    const session = await store.start({
      group: inspection.value.manifest.group.id,
      archive: selectedArchive.value,
      scope,
      allow_partial: allowPartial.value,
      confirm_mirror: fileMode.value === 'mirror' && confirmMirror.value,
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
    while (current && ['prepared', 'files', 'database'].includes(current.phase)) {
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
  return ['prepared', 'files', 'database'].includes(session.phase);
}

function phaseLabel(phase) {
  return { prepared: 'Préparée', files: 'Fichiers', database: 'Base', done: 'Terminée', failed: 'Échec', cancelled: 'Annulée' }[phase] || phase;
}

function phaseClass(phase) {
  return { prepared: 'text-bg-secondary', files: 'text-bg-primary', database: 'text-bg-primary', done: 'text-bg-success', failed: 'text-bg-danger', cancelled: 'text-bg-secondary' }[phase] || 'text-bg-secondary';
}

function sourceType(type) {
  return { dir: 'fichiers', database: 'base' }[type] || type;
}

function sourceIcon(type) {
  return type === 'database' ? 'bi bi-database' : 'bi bi-folder2';
}
</script>
