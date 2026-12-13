<template>
  <Modal title="Permissions" width="540px" @close="$emit('close')">
    <form id="chmod-form" novalidate @submit.prevent="submit">
      <p class="text-muted small">
        Élément : <strong>{{ entry.name }}</strong><br>
        Permissions actuelles : <code>{{ currentMode }}</code> ({{ entry.mode_text }})
      </p>
      <label class="form-label" for="chmod-mode">Mode octal</label>
      <input
        id="chmod-mode"
        v-model="mode"
        class="form-control font-monospace"
        type="text"
        inputmode="numeric"
        maxlength="4"
        pattern="[0-7]{3,4}"
        required
        autofocus
      >
      <div class="form-text">Exemple : 0644 pour un fichier, 0755 pour un dossier. Les bits setuid/setgid ne sont pas autorisés.</div>
      <div class="d-flex flex-wrap gap-2 mt-3">
        <button v-for="preset in presets" :key="preset" type="button" class="btn btn-sm btn-outline-secondary" @click="mode = preset">
          {{ preset }}
        </button>
      </div>
      <div v-if="entry.type === 'dir'" class="form-check mt-3">
        <input id="chmod-recursive" v-model="recursive" class="form-check-input" type="checkbox">
        <label class="form-check-label" for="chmod-recursive">Appliquer aux sous-éléments</label>
      </div>
      <div v-if="error" class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error }}</div>
    </form>
    <template #footer>
      <button type="button" class="btn btn-outline-secondary" @click="$emit('close')">Annuler</button>
      <button type="submit" class="btn btn-primary" form="chmod-form" :disabled="saving || !valid">
        <span v-if="saving" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
        Appliquer
      </button>
    </template>
  </Modal>
</template>

<script setup>
import { computed, ref } from 'vue';
import Modal from './Modal.vue';

const props = defineProps({
  entry: { type: Object, required: true },
  saving: { type: Boolean, default: false },
  error: { type: String, default: '' },
});
const emit = defineEmits(['close', 'submit']);
const presets = ['0644', '0664', '0600', '0755', '0775', '0700'];
const initial = (props.entry.mode ?? 0).toString(8).padStart(4, '0');
const mode = ref(initial);
const recursive = ref(false);
const valid = computed(() => /^[0-7]{3,4}$/.test(mode.value));
const currentMode = computed(() => initial);

function submit() {
  if (!valid.value || props.saving) return;
  emit('submit', { mode: mode.value, recursive: recursive.value });
}
</script>
