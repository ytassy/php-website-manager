<template>
  <Modal title="Propriétés" width="540px" @close="$emit('close')">
    <div v-if="loading" class="file-props__loading">
      <div class="spinner-border text-primary" role="status" aria-hidden="true" />
      <p class="mb-0">
        {{ entry.type === 'dir' ? 'Calcul de la taille du dossier…' : 'Lecture des informations…' }}
      </p>
    </div>

    <div v-else-if="error" class="alert alert-danger py-2 mb-0" role="alert">{{ error }}</div>

    <template v-else-if="data">
      <div class="file-props__head">
        <i :class="isDir ? 'bi bi-folder2-open text-warning' : 'bi bi-file-earmark text-primary'" aria-hidden="true" />
        <div>
          <strong>{{ data.name }}</strong>
          <span class="file-props__type">{{ typeLabel }}</span>
        </div>
      </div>

      <dl class="file-props">
        <div class="file-props__row">
          <dt>Type</dt>
          <dd>{{ typeLabel }}</dd>
        </div>
        <div v-if="isDir" class="file-props__row">
          <dt>Contenu</dt>
          <dd>{{ plural(data.files_count, 'fichier', 'fichiers') }} · {{ plural(data.directories_count, 'sous-dossier', 'sous-dossiers') }}</dd>
        </div>
        <div class="file-props__row">
          <dt>{{ isDir ? 'Taille totale' : 'Taille' }}</dt>
          <dd>
            <template v-if="isDir">
              {{ formatSize(data.total_bytes) }}
              <span class="file-props__extra">({{ formatCount(data.total_bytes) }} octets)</span>
            </template>
            <template v-else>
              {{ formatSize(data.size) }}
              <span class="file-props__extra">({{ formatCount(data.size) }} octets)</span>
            </template>
          </dd>
        </div>
        <div class="file-props__row">
          <dt>Emplacement</dt>
          <dd>
            <code v-if="data.path">{{ data.path }}</code>
            <span v-else class="text-muted">Racine de la zone</span>
          </dd>
        </div>
        <div class="file-props__row">
          <dt>Modifié le</dt>
          <dd>{{ formatDate(data.mtime) }}</dd>
        </div>
        <div class="file-props__row">
          <dt>Permissions</dt>
          <dd>
            {{ describePermissions(data.mode, isDir) }}
            <code class="file-props__mode">{{ data.mode_text }} · {{ octal }}</code>
          </dd>
        </div>
        <div v-if="!isDir && data.mime" class="file-props__row">
          <dt>Type de contenu</dt>
          <dd>{{ data.mime }}</dd>
        </div>
        <div class="file-props__row">
          <dt>Accès</dt>
          <dd>{{ data.read_only ? 'Lecture seule' : 'Lecture et écriture' }}</dd>
        </div>
      </dl>
    </template>

    <template #footer>
      <button type="button" class="btn btn-outline-secondary" @click="$emit('close')">Fermer</button>
    </template>
  </Modal>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import Modal from './Modal.vue';
import { useFilesStore } from '../stores/files.js';
import { describePermissions, formatCount, formatDate, formatSize } from '../lib/files.js';

const props = defineProps({
  root: { type: String, required: true },
  entry: { type: Object, required: true },
});
defineEmits(['close']);

const files = useFilesStore();
const loading = ref(true);
const error = ref('');
const data = ref(null);
const isDir = computed(() => data.value?.type === 'dir');
const typeLabel = computed(() => {
  if (!data.value) return '';
  if (data.value.type === 'dir') return 'Dossier';
  const extension = typeof data.value.extension === 'string' ? data.value.extension : '';
  return extension !== '' ? `Fichier ${extension.toUpperCase()}` : 'Fichier';
});
const octal = computed(() => {
  if (!data.value) return '';
  return Number(data.value.mode ?? 0).toString(8).padStart(4, '0');
});

function plural(count, singular, pluralForm) {
  return `${formatCount(count)} ${Number(count) > 1 ? pluralForm : singular}`;
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    data.value = await files.properties(props.root, props.entry.path);
  } catch (failure) {
    error.value = failure?.message || 'Les propriétés n’ont pas pu être lues.';
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>
