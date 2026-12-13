<template>
  <Modal :title="title" width="480px" :closable="!saving" @close="$emit('close')">
    <form id="password-prompt-form" novalidate @submit.prevent="submit">
      <p class="text-muted small mb-3">{{ message }}</p>
      <label class="form-label" for="zip-password">Mot de passe</label>
      <div class="input-group">
        <input
          id="zip-password"
          ref="passwordInput"
          v-model="password"
          class="form-control"
          :type="showPassword ? 'text' : 'password'"
          autocomplete="new-password"
          minlength="1"
          maxlength="1024"
          required
        >
        <button type="button" class="btn btn-outline-secondary" :aria-label="showPassword ? 'Masquer' : 'Afficher'" @click="showPassword = !showPassword">
          <i :class="showPassword ? 'bi bi-eye-slash' : 'bi bi-eye'" aria-hidden="true" />
        </button>
      </div>
      <template v-if="confirm">
        <label class="form-label mt-3" for="zip-password-confirm">Confirmer le mot de passe</label>
        <input id="zip-password-confirm" v-model="confirmation" class="form-control" :type="showPassword ? 'text' : 'password'" autocomplete="new-password" required>
        <div v-if="confirmation !== '' && confirmation !== password" class="form-text text-danger">Les mots de passe ne correspondent pas.</div>
      </template>
      <p class="form-text">Le mot de passe n’est jamais enregistré. Chiffrement ZIP AES-256.</p>
      <div v-if="error" class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error }}</div>
    </form>
    <template #footer>
      <button type="button" class="btn btn-outline-secondary" :disabled="saving" @click="$emit('close')">Annuler</button>
      <button type="submit" class="btn btn-primary" form="password-prompt-form" :disabled="saving || !valid">
        <span v-if="saving" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
        {{ confirmLabel }}
      </button>
    </template>
  </Modal>
</template>

<script setup>
import { computed, nextTick, onMounted, ref } from 'vue';
import Modal from './Modal.vue';

const props = defineProps({
  title: { type: String, default: 'Mot de passe de l’archive' },
  message: { type: String, default: '' },
  confirmLabel: { type: String, default: 'Valider' },
  confirm: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  error: { type: String, default: '' },
});
const emit = defineEmits(['close', 'submit']);
const password = ref('');
const confirmation = ref('');
const showPassword = ref(false);
const passwordInput = ref(null);
const valid = computed(() => password.value.length > 0 && (!props.confirm || password.value === confirmation.value));

onMounted(async () => {
  await nextTick();
  passwordInput.value?.focus();
});

function submit() {
  if (!valid.value || props.saving) return;
  emit('submit', password.value);
}
</script>
