import { defineStore } from 'pinia';
import { api } from '../lib/api.js';

export const useUpdatesStore = defineStore('updates', {
  state: () => ({
    status: null,
    loading: false,
    preparing: false,
    error: '',
  }),
  getters: {
    currentVersion: (state) => state.status?.current ?? '',
    latestVersion: (state) => state.status?.latest ?? '',
    updateAvailable: (state) => state.status?.available === true,
    leftovers: (state) => (Array.isArray(state.status?.leftovers) ? state.status.leftovers : []),
  },
  actions: {
    async load(force = false) {
      this.loading = true;
      this.error = '';
      try {
        this.status = await api('updates.check', { force }, { silent: true, timeout: 20000 });
        return this.status;
      } catch (error) {
        this.error = error?.message || 'Le contrôle des mises à jour a échoué.';
        return null;
      } finally {
        this.loading = false;
      }
    },
    async prepare() {
      this.preparing = true;
      try {
        const result = await api('updates.prepare', {}, { silent: true, timeout: 60000 });
        await this.load(false);
        return result;
      } finally {
        this.preparing = false;
      }
    },
    async cleanup(id) {
      const result = await api('updates.cleanup', { id }, { silent: true });
      await this.load(false);
      return result;
    },
  },
});
