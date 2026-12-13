<template>
  <div class="auth-layout">
    <main class="auth-card" :aria-labelledby="headingId">
      <img :src="assetUrl('brand/logo.webp')" alt="PHP Website Manager" class="auth-card__logo" width="340">
      <h1 :id="headingId" class="auth-card__title">{{ title }}</h1>
      <p class="auth-card__subtitle">{{ subtitle }}</p>
      <slot />
    </main>
    <footer class="auth-footer">{{ appName }} {{ version }}</footer>
  </div>
</template>

<script setup>
import { boot, assetUrl } from '../lib/boot.js';

defineProps({
  title: { type: String, required: true },
  subtitle: { type: String, default: 'Gestionnaire de fichiers et de sauvegardes' },
  headingId: { type: String, default: 'auth-heading' },
});
const appName = boot.app_name || 'PHP Website Manager';
const version = boot.version || '';
</script>
