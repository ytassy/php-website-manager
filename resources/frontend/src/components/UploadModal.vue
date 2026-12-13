<template>
  <Modal title="Téléversement" width="820px" :closable="!running" @close="close">
    <div class="upload-summary">
      <div>
        <strong>{{ entries.length }} fichier{{ entries.length > 1 ? 's' : '' }}</strong>
        <span class="text-muted small ms-2">{{ formatSize(totalSize) }}</span>
      </div>
      <div class="form-check mb-0">
        <input id="upload-overwrite" v-model="overwrite" class="form-check-input" type="checkbox" :disabled="running">
        <label class="form-check-label small" for="upload-overwrite">Remplacer les fichiers existants</label>
      </div>
    </div>

    <div class="upload-overall">
      <div class="progress" role="progressbar" :aria-valuenow="overall" aria-valuemin="0" aria-valuemax="100">
        <div class="progress-bar progress-bar-striped" :class="{ 'progress-bar-animated': running }" :style="{ width: overall + '%' }" />
      </div>
      <span>{{ overall }} %</span>
    </div>

    <div class="upload-list">
      <div v-for="entry in entries" :key="entry.id" class="upload-row">
        <i class="bi bi-file-earmark-arrow-up upload-row__icon" aria-hidden="true" />
        <div class="upload-row__main">
          <div class="upload-row__name" :title="entry.relativePath">{{ entry.name }}</div>
          <div class="upload-row__path" v-if="entry.directory">{{ entry.directory }}</div>
          <div class="upload-row__progress">
            <div class="progress">
              <div class="progress-bar" :class="progressClass(entry)" :style="{ width: entry.progress + '%' }" />
            </div>
          </div>
          <div v-if="entry.error" class="upload-row__error" role="alert">{{ entry.error }}</div>
        </div>
        <div class="upload-row__meta">
          <span>{{ formatSize(entry.file.size) }}</span>
          <span :class="statusClass(entry)">{{ statusLabel(entry) }}</span>
          <button v-if="entry.status === 'error' && !running" type="button" class="btn btn-sm btn-outline-secondary" @click="retry(entry)">Réessayer</button>
        </div>
      </div>
    </div>

    <p class="text-muted small mt-3 mb-0">
      La taille maximale dépend de la configuration PHP de l’hébergement.
    </p>

    <template #footer>
      <button v-if="running" type="button" class="btn btn-outline-danger" @click="cancel">Annuler</button>
      <button type="button" class="btn btn-primary" :disabled="running" @click="close">Fermer</button>
    </template>
  </Modal>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import Modal from './Modal.vue';
import { boot } from '../lib/boot.js';
import { getCsrf } from '../lib/api.js';
import { formatSize } from '../lib/files.js';

const props = defineProps({
  items: { type: Array, required: true },
  root: { type: String, required: true },
  path: { type: String, default: '' },
});
const emit = defineEmits(['close', 'done']);

const overwrite = ref(false);
const running = ref(false);
const cancelled = ref(false);
const activeXhr = ref(null);
const entries = reactive(props.items.map((item, index) => {
  const relativePath = normalize(item.relativePath || item.file.name);
  const parts = relativePath.split('/');
  const name = parts.pop() || item.file.name;
  const directory = parts.join('/');
  return {
    id: index,
    file: item.file,
    name,
    relativePath,
    directory,
    targetDir: join(props.path, directory),
    progress: 0,
    status: 'waiting',
    error: '',
  };
}));
const totalSize = computed(() => entries.reduce((sum, entry) => sum + entry.file.size, 0));
const overall = computed(() => entries.length === 0 ? 0 : Math.round(entries.reduce((sum, entry) => sum + entry.progress, 0) / entries.length));
let doneEmitted = false;

onMounted(start);
onBeforeUnmount(() => activeXhr.value?.abort());

async function start() {
  if (running.value) return;
  running.value = true;
  cancelled.value = false;
  doneEmitted = false;
  try {
    await ensureDirectories();
    for (const entry of entries) {
      if (cancelled.value) break;
      if (entry.status !== 'waiting') continue;
      await uploadOne(entry);
    }
  } finally {
    running.value = false;
    if (!doneEmitted) {
      doneEmitted = true;
      emit('done');
    }
  }
}

async function ensureDirectories() {
  const directories = [...new Set(entries.map((entry) => entry.targetDir).filter(Boolean))];
  const done = new Set();
  for (const directory of directories) {
    const parts = directory.split('/').filter(Boolean);
    let parent = '';
    for (const part of parts) {
      const key = parent === '' ? part : `${parent}/${part}`;
      if (done.has(key)) {
        parent = key;
        continue;
      }
      try {
        await apiCreate(parent, part);
      } catch (error) {
        if (error?.code !== 'CONFLICT') throw error;
      }
      done.add(key);
      parent = key;
    }
  }
}

async function apiCreate(parent, name) {
  const response = await fetch(boot.api_url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-Token': getCsrf(),
    },
    body: JSON.stringify({ action: 'files.create', root: props.root, path: parent, name, type: 'dir' }),
  });
  const payload = await response.json().catch(() => null);
  if (!response.ok || !payload?.ok) {
    const error = new Error(payload?.error?.message || 'Création du dossier impossible.');
    error.code = payload?.error?.code || 'INTERNAL';
    throw error;
  }
  return payload.data;
}

function uploadOne(entry) {
  return new Promise((resolve) => {
    entry.status = 'uploading';
    entry.progress = 0;
    entry.error = '';
    const xhr = new XMLHttpRequest();
    activeXhr.value = xhr;
    xhr.open('POST', boot.api_url, true);
    xhr.withCredentials = true;
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-CSRF-Token', getCsrf());
    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable) {
        entry.progress = Math.min(99, Math.round((event.loaded / event.total) * 100));
      }
    };
    xhr.onload = () => {
      activeXhr.value = null;
      let payload = null;
      try { payload = JSON.parse(xhr.responseText); } catch { payload = null; }
      if (xhr.status >= 200 && xhr.status < 300 && payload?.ok) {
        entry.progress = 100;
        entry.status = 'done';
      } else {
        entry.status = 'error';
        entry.progress = 0;
        entry.error = payload?.error?.message || `Échec du téléversement (HTTP ${xhr.status}).`;
      }
      resolve();
    };
    xhr.onerror = () => {
      activeXhr.value = null;
      entry.status = 'error';
      entry.progress = 0;
      entry.error = 'Connexion interrompue pendant le téléversement.';
      resolve();
    };
    xhr.onabort = () => {
      activeXhr.value = null;
      entry.status = 'waiting';
      entry.progress = 0;
      entry.error = 'Téléversement annulé.';
      resolve();
    };
    const form = new FormData();
    form.append('action', 'files.upload');
    form.append('root', props.root);
    form.append('path', entry.targetDir);
    form.append('overwrite', overwrite.value ? '1' : '0');
    form.append('file', entry.file, entry.name);
    xhr.send(form);
  });
}

function retry(entry) {
  entry.status = 'waiting';
  entry.error = '';
  entry.progress = 0;
  start();
}

function cancel() {
  cancelled.value = true;
  activeXhr.value?.abort();
  running.value = false;
}

function close() {
  if (running.value) return;
  emit('close');
}

function normalize(value) {
  return String(value).replaceAll('\\', '/').replace(/^\/+/, '').replace(/\/+/g, '/');
}

function join(base, child) {
  return [normalize(base || ''), normalize(child || '')].filter(Boolean).join('/');
}

function statusLabel(entry) {
  return { waiting: 'En attente', uploading: 'En cours', done: 'Terminé', error: 'Échec' }[entry.status] || entry.status;
}

function statusClass(entry) {
  return { waiting: 'text-muted', uploading: 'text-primary', done: 'text-success', error: 'text-danger' }[entry.status] || 'text-muted';
}

function progressClass(entry) {
  return { done: 'bg-success', error: 'bg-danger', uploading: 'progress-bar-animated' }[entry.status] || '';
}
</script>
