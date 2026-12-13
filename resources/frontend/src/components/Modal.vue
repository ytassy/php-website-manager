<template>
  <Teleport to="body">
    <div :class="['wm-modal-backdrop', { 'wm-modal-backdrop--full': fullScreen }]" @click.self="onBackdrop">
      <section
        :class="['wm-modal', 'card', `wm-modal--${variant}`, { 'wm-modal--full': fullScreen }]"
        :style="{ width: fullScreen ? undefined : width, maxWidth: 'calc(100vw - 2rem)' }"
        role="dialog"
        aria-modal="true"
        :aria-label="title"
        tabindex="-1"
        ref="dialog"
      >
        <header class="wm-modal__header">
          <h2 class="wm-modal__title">{{ title }}</h2>
          <button v-if="closable" type="button" class="wm-modal__close" aria-label="Fermer" @click="$emit('close')">
            <i class="bi bi-x-lg" aria-hidden="true" />
          </button>
        </header>
        <div class="wm-modal__body">
          <slot />
        </div>
        <footer v-if="$slots.footer" class="wm-modal__footer">
          <slot name="footer" />
        </footer>
      </section>
    </div>
  </Teleport>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
  title: { type: String, default: '' },
  variant: { type: String, default: 'info' },
  width: { type: String, default: '460px' },
  closable: { type: Boolean, default: true },
  fullScreen: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);
const dialog = ref(null);
let previousFocus = null;

function focusableElements() {
  if (!dialog.value) return [];
  return [...dialog.value.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])')]
    .filter((element) => element.getClientRects().length > 0);
}

function onKeydown(event) {
  if (event.key === 'Escape' && props.closable) {
    event.preventDefault();
    emit('close');
    return;
  }
  if (event.key !== 'Tab') return;
  const focusable = focusableElements();
  if (focusable.length === 0) return;
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault();
    first.focus();
  }
}

function onBackdrop() {
  if (props.closable) emit('close');
}

onMounted(() => {
  previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  window.addEventListener('keydown', onKeydown);
  nextTick(() => {
    const focusable = dialog.value?.querySelector('input, button, [href], [tabindex]:not([tabindex="-1"])');
    focusable?.focus();
    if (!focusable) dialog.value?.focus();
  });
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown);
  previousFocus?.focus();
});
</script>
