<template>
  <Modal
    v-if="modal"
    :title="modal.title"
    :variant="modal.variant"
    :width="modal.type === 'input' ? '520px' : '460px'"
    :closable="modal.closable"
    @close="close(null)"
  >
    <div v-if="modal.type === 'wait'" class="text-center py-4">
      <div class="spinner-border text-primary" role="status" aria-hidden="true" />
      <p class="mt-3 mb-0 text-muted">{{ modal.message }}</p>
    </div>

    <div v-else-if="modal.type === 'input'" class="wm-modal__message">
      <p v-if="modal.message" class="mb-3">{{ modal.message }}</p>
      <label class="form-label" for="wm-modal-input">{{ modal.inputLabel }}</label>
      <input
        id="wm-modal-input"
        ref="input"
        v-model="inputValue"
        class="form-control"
        type="text"
        autocomplete="off"
        @keydown.enter.prevent="close(inputValue.trim() === '' ? null : inputValue.trim())"
      >
    </div>

    <div v-else class="wm-modal__message">
      <div :class="['wm-modal__icon', `text-${modal.variant}`]">
        <i :class="iconClass" aria-hidden="true" />
      </div>
      <p>{{ modal.message }}</p>
    </div>

    <template #footer>
      <template v-if="modal.type === 'wait'">
        <span class="text-muted small">Ne fermez pas cette fenêtre.</span>
      </template>
      <template v-else-if="modal.type === 'question'">
        <button type="button" class="btn btn-outline-secondary" @click="close(false)">
          {{ modal.cancelLabel }}
        </button>
        <button type="button" class="btn btn-danger ms-2" @click="close(true)">
          {{ modal.confirmLabel }}
        </button>
      </template>
      <template v-else-if="modal.type === 'input'">
        <button type="button" class="btn btn-outline-secondary" @click="close(null)">
          {{ modal.cancelLabel }}
        </button>
        <button type="button" class="btn btn-primary ms-2" :disabled="inputValue.trim() === ''" @click="close(inputValue.trim())">
          {{ modal.confirmLabel }}
        </button>
      </template>
      <template v-else>
        <button type="button" class="btn btn-primary" @click="close(true)">
          {{ modal.confirmLabel }}
        </button>
      </template>
    </template>
  </Modal>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { storeToRefs } from 'pinia';
import Modal from './Modal.vue';
import { useUiStore } from '../stores/ui.js';

const ui = useUiStore();
const { modal } = storeToRefs(ui);
const input = ref(null);
const inputValue = ref('');

const iconClass = computed(() => {
  switch (modal.value?.type) {
    case 'question':
      return 'bi bi-question-circle';
    case 'input':
      return 'bi bi-pencil-square';
    default:
      return modal.value?.variant === 'success'
        ? 'bi bi-check-circle'
        : modal.value?.variant === 'danger'
          ? 'bi bi-exclamation-octagon'
          : modal.value?.variant === 'warning'
            ? 'bi bi-exclamation-triangle'
            : 'bi bi-info-circle';
  }
});

watch(modal, async (value) => {
  if (!value) return;
  inputValue.value = value.inputValue ?? '';
  if (value.type === 'input') {
    await nextTick();
    input.value?.focus();
    input.value?.select();
  }
});

function close(value) {
  ui.close(value);
}
</script>
