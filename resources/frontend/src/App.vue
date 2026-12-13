<template>
  <ModalHost />
  <Toasts />
  <RouterView v-if="isAuthLayout" />
  <AppShell v-else>
    <RouterView />
  </AppShell>
</template>

<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import ModalHost from './components/ModalHost.vue';
import Toasts from './components/Toasts.vue';
import AppShell from './components/AppShell.vue';

const route = useRoute();
const isAuthLayout = computed(() => route.meta.layout === 'auth');
</script>
