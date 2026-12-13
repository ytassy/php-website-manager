import { defineStore } from 'pinia';
import { api } from '../lib/api.js';

export const useRestoresStore = defineStore('restores', {
  state: () => ({
    archives: [],
    groups: [],
    roots: [],
    sessions: [],
    inspection: null,
    current: null,
    loading: false,
    error: '',
  }),
  actions: {
    async load() {
      this.loading = true;
      this.error = '';
      try {
        const [archives, groups, roots, sessions] = await Promise.all([
          api('backups.archives', {}, { silent: true }),
          api('backups.groups', {}, { silent: true }),
          api('files.roots', {}, { silent: true }),
          api('restore.list', {}, { silent: true }),
        ]);
        this.archives = Array.isArray(archives.archives) ? archives.archives : [];
        this.groups = Array.isArray(groups.groups) ? groups.groups : [];
        this.roots = Array.isArray(roots.roots) ? roots.roots : [];
        this.sessions = Array.isArray(sessions.sessions) ? sessions.sessions : [];
      } catch (error) {
        this.error = error?.message || 'Les restaurations n’ont pas pu être chargées.';
      } finally {
        this.loading = false;
      }
    },
    async inspect(archive) {
      this.inspection = await api('restore.inspect', { archive }, { silent: true });
      return this.inspection;
    },
    async start(options) {
      this.current = await api('restore.start', options, { silent: true });
      await this.load();
      return this.current;
    },
    async step(id) {
      this.current = await api('restore.step', { id }, { silent: true });
      return this.current;
    },
    async cancel(id) {
      this.current = await api('restore.cancel', { id }, { silent: true });
      return this.current;
    },
    async get(id) {
      this.current = await api('restore.get', { id }, { silent: true });
      return this.current;
    },
  },
});
