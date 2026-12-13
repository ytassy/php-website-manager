<template>
  <Modal :title="entry.name" width="calc(100vw - 2rem)" full-screen @close="$emit('close')">
    <div v-if="loading" class="text-center py-5">
      <div class="spinner-border text-primary" role="status" aria-hidden="true" />
      <p class="text-muted mt-3 mb-0">Chargement de l’aperçu…</p>
    </div>

    <div v-else-if="error" class="alert alert-warning mb-0" role="alert">{{ error }}</div>

    <template v-else>
      <div v-if="isImage" class="file-preview__image-wrap">
        <img :src="imageUrl" :alt="entry.name" class="file-preview__image">
      </div>
      <div v-else-if="isText && content !== null" class="file-preview__code-wrap">
        <pre class="file-preview__code"><code>{{ content }}</code></pre>
      </div>
      <div v-else class="file-preview__empty">
        <i class="bi bi-file-earmark-binary text-secondary" aria-hidden="true" />
        <p v-if="binary">Ce fichier est binaire : l’aperçu texte n’est pas disponible.</p>
        <p v-else>Aucun aperçu n’est disponible pour ce type de fichier.</p>
      </div>
    </template>

    <template #footer>
      <div class="file-preview__meta">
        <span v-if="entry.size !== null">{{ formatSize(entry.size) }}</span>
        <span v-if="entry.mtime">{{ formatDate(entry.mtime) }}</span>
      </div>
      <button type="button" class="btn btn-outline-secondary" @click="$emit('close')">Fermer</button>
      <button type="button" class="btn btn-primary" @click="download">
        <i class="bi bi-download" aria-hidden="true" /> Télécharger
      </button>
    </template>
  </Modal>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import Modal from './Modal.vue';
import { useFilesStore } from '../stores/files.js';
import { fileUrl, formatDate, formatSize, isImage as isImageFile, isText as isTextFile } from '../lib/files.js';

const props = defineProps({
  root: { type: String, required: true },
  entry: { type: Object, required: true },
});
defineEmits(['close']);

const files = useFilesStore();
const loading = ref(true);
const error = ref('');
const content = ref(null);
const binary = ref(false);

const isImage = computed(() => isImageFile(props.entry));
const isText = computed(() => isTextFile(props.entry));
const imageUrl = computed(() => fileUrl(props.root, props.entry.path, true));

onMounted(load);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    if (isImage.value) {
      return;
    }
    if (!isText.value) {
      binary.value = false;
      return;
    }
    const data = await files.read(props.root, props.entry.path);
    binary.value = data.binary === true;
    content.value = typeof data.content === 'string' ? data.content : null;
    if (binary.value) {
      error.value = 'Ce fichier est binaire ou encodé dans un format non UTF-8.';
    }
  } catch (exception) {
    error.value = exception?.message || 'L’aperçu n’a pas pu être chargé.';
  } finally {
    loading.value = false;
  }
}

function download() {
  window.location.href = fileUrl(props.root, props.entry.path, false);
}
</script>
