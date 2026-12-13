<template>
  <div class="app-shell">
    <a class="skip-link" href="#main-content">Aller au contenu</a>
    <header class="app-header">
      <div class="app-header__brand">
        <img :src="assetUrl('icon-192.png')" alt="" width="30" height="30" class="app-header__icon">
        <span class="app-header__name">{{ appName }}</span>
      </div>

      <nav class="app-nav" aria-label="Navigation principale">
        <RouterLink class="app-nav__link" :to="{ name: 'dashboard' }">
          <i class="bi bi-speedometer2" aria-hidden="true" /> <span>Accueil</span>
        </RouterLink>
        <RouterLink class="app-nav__link" :to="{ name: 'files' }">
          <i class="bi bi-folder2-open" aria-hidden="true" /> <span>Fichiers</span>
        </RouterLink>
        <RouterLink class="app-nav__link" :to="{ name: 'backups' }">
          <i class="bi bi-cloud-arrow-up" aria-hidden="true" /> <span>Sauvegardes</span>
        </RouterLink>
        <RouterLink class="app-nav__link" :to="{ name: 'restore' }">
          <i class="bi bi-arrow-counterclockwise" aria-hidden="true" /> <span>Restauration</span>
        </RouterLink>
        <RouterLink class="app-nav__link" :to="{ name: 'system' }">
          <i class="bi bi-journal-text" aria-hidden="true" /> <span>Système</span>
        </RouterLink>
        <RouterLink class="app-nav__link" :to="{ name: 'users' }">
          <i class="bi bi-people" aria-hidden="true" /> <span>Utilisateurs</span>
        </RouterLink>
        <RouterLink class="app-nav__link" :to="{ name: 'account' }">
          <i class="bi bi-person-gear" aria-hidden="true" /> <span>Mon compte</span>
        </RouterLink>
      </nav>

      <div class="app-header__user" ref="userMenu">
        <button
          type="button"
          class="app-header__user-button"
          :aria-expanded="menuOpen"
          aria-haspopup="menu"
          @click="menuOpen = !menuOpen"
        >
          <span class="app-avatar" aria-hidden="true">{{ initials }}</span>
          <span class="app-header__user-name">{{ auth.displayName }}</span>
          <i class="bi bi-chevron-down" aria-hidden="true" />
        </button>
        <div v-if="menuOpen" class="app-user-menu" role="menu">
          <RouterLink class="app-user-menu__item" :to="{ name: 'account' }" role="menuitem" @click="menuOpen = false">
            <i class="bi bi-person" aria-hidden="true" /> Mon compte
          </RouterLink>
          <button type="button" class="app-user-menu__item app-user-menu__item--danger" role="menuitem" @click="logout">
            <i class="bi bi-box-arrow-right" aria-hidden="true" /> Déconnexion
          </button>
        </div>
      </div>
    </header>

    <div v-if="auth.mustChangePassword" class="app-banner" role="alert">
      <i class="bi bi-key" aria-hidden="true" />
      <span>Votre mot de passe a été réinitialisé. Changez-le depuis Mon compte.</span>
      <RouterLink :to="{ name: 'account' }" class="app-banner__link">Changer maintenant</RouterLink>
    </div>

    <main id="main-content" :class="['app-main', { 'app-main--full': route.name === 'files' }]">
      <slot />
    </main>

    <footer class="app-footer">
      <span>{{ appName }} {{ version }}</span>
      <a
        class="app-footer__link"
        href="https://github.com/ytassy/php-website-manager"
        target="_blank"
        rel="noopener noreferrer"
      >
        <i class="bi bi-github" aria-hidden="true" /> Voir le code sur GitHub
      </a>
    </footer>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { boot, assetUrl } from '../lib/boot.js';
import { useAuthStore } from '../stores/auth.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const ui = useUiStore();
const router = useRouter();
const route = useRoute();
const appName = boot.app_name || 'PHP Website Manager';
const version = boot.version || '';
const menuOpen = ref(false);
const userMenu = ref(null);

const initials = computed(() => {
  const name = (auth.displayName || auth.user?.id || '?').trim();
  const parts = name.split(/\s+/).filter(Boolean);
  if (parts.length === 0) return '?';
  return (parts[0][0] + (parts[1]?.[0] ?? '')).toUpperCase();
});

function onDocumentClick(event) {
  if (menuOpen.value && userMenu.value && !userMenu.value.contains(event.target)) {
    menuOpen.value = false;
  }
}

async function logout() {
  menuOpen.value = false;
  const confirmed = await ui.confirm('Voulez-vous vous déconnecter ?', {
    title: 'Déconnexion',
    confirmLabel: 'Se déconnecter',
    variant: 'warning',
  });
  if (!confirmed) return;
  await auth.logout();
  await router.push({ name: 'login' });
}

onMounted(() => document.addEventListener('click', onDocumentClick));
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick));
</script>
