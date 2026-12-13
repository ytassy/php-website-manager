<template>
  <div class="wm-toasts" aria-live="polite" aria-atomic="false">
    <div
      v-for="toast in toasts"
      :key="toast.id"
      :class="['wm-toast', `wm-toast--${toast.variant}`]"
      role="status"
    >
      <i :class="toast.variant === 'danger' ? 'bi bi-exclamation-octagon' : 'bi bi-check-circle'" aria-hidden="true" />
      <span>{{ toast.message }}</span>
      <button type="button" class="wm-toast__close" aria-label="Fermer" @click="ui.dismissToast(toast.id)">
        <i class="bi bi-x" aria-hidden="true" />
      </button>
    </div>
  </div>
</template>

<script setup>
import { storeToRefs } from 'pinia';
import { useUiStore } from '../stores/ui.js';

const ui = useUiStore();
const { toasts } = storeToRefs(ui);
</script>
