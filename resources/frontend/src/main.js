import { createApp, h } from 'vue';
import { createPinia } from 'pinia';
import { createRouter, createWebHistory } from 'vue-router';
import 'bootstrap/dist/css/bootstrap.min.css';
import 'bootstrap-icons/font/bootstrap-icons.css';
import './styles/app.scss';

import App from './App.vue';
import { boot } from './lib/boot.js';
import { setErrorHandler, setUnauthorizedHandler } from './lib/api.js';
import { useAuthStore } from './stores/auth.js';
import { useUiStore } from './stores/ui.js';
import LoginPage from './pages/LoginPage.vue';
import TwoFactorPage from './pages/TwoFactorPage.vue';
import DashboardPage from './pages/DashboardPage.vue';
import FilesPage from './pages/FilesPage.vue';
import BackupsPage from './pages/BackupsPage.vue';
import RestorePage from './pages/RestorePage.vue';
import SystemPage from './pages/SystemPage.vue';
import AccountPage from './pages/AccountPage.vue';
import UsersPage from './pages/UsersPage.vue';
import NotFoundPage from './pages/NotFoundPage.vue';

const routes = [
  {
    path: '/login',
    name: 'login',
    component: LoginPage,
    meta: { public: true, layout: 'auth' },
  },
  {
    path: '/login/2fa',
    name: 'two-factor',
    component: TwoFactorPage,
    meta: { public: true, layout: 'auth' },
  },
  {
    path: '/',
    name: 'dashboard',
    component: DashboardPage,
    meta: { requiresAuth: true },
  },
  {
    path: '/backups',
    name: 'backups',
    component: BackupsPage,
    meta: { requiresAuth: true },
  },
  {
    path: '/restore',
    name: 'restore',
    component: RestorePage,
    meta: { requiresAuth: true },
  },
  {
    path: '/files',
    name: 'files',
    component: FilesPage,
    meta: { requiresAuth: true },
  },
  {
    path: '/account',
    name: 'account',
    component: AccountPage,
    meta: { requiresAuth: true },
  },
  {
    path: '/system',
    name: 'system',
    component: SystemPage,
    meta: { requiresAuth: true },
  },
  {
    path: '/settings/users',
    name: 'users',
    component: UsersPage,
    meta: { requiresAuth: true },
  },
  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: NotFoundPage,
    meta: { requiresAuth: true },
  },
];

const pinia = createPinia();
const router = createRouter({
  history: createWebHistory(boot.router_base || '/'),
  routes,
});

router.beforeEach((to) => {
  const auth = useAuthStore(pinia);
  if (auth.twoFactorPending && !['two-factor', 'login'].includes(String(to.name))) {
    return { name: 'two-factor', query: to.query };
  }
  if (!auth.authenticated && to.meta.requiresAuth === true) {
    return { name: 'login', query: { redirect: to.fullPath } };
  }
  if (auth.authenticated && to.meta.layout === 'auth') {
    return { name: 'dashboard' };
  }
  if (auth.authenticated && auth.mustChangePassword && !['account', 'login', 'two-factor'].includes(String(to.name))) {
    return { name: 'account' };
  }
  return true;
});

setUnauthorizedHandler(() => {
  const auth = useAuthStore(pinia);
  auth.reset();
  if (router.currentRoute.value.name !== 'login') {
    router.push({ name: 'login' });
  }
});

setErrorHandler((error) => {
  const ui = useUiStore(pinia);
  ui.error(error.message || 'Une erreur est survenue.');
});

const app = createApp({
  render: () => h(App),
});
app.use(pinia);
app.use(router);
app.provide('boot', boot);

router.isReady().then(() => {
  app.mount('#app');
});
