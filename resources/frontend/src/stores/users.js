import { defineStore } from 'pinia';
import { api } from '../lib/api.js';

export const useUsersStore = defineStore('users', {
  state: () => ({
    users: [],
    active: 0,
    loading: false,
    info: null,
  }),
  actions: {
    async load() {
      this.loading = true;
      try {
        const data = await api('settings.users', {}, { silent: true });
        this.users = Array.isArray(data.users) ? data.users : [];
        this.active = Number(data.active ?? 0);
      } finally {
        this.loading = false;
      }
    },
    async loadInfo() {
      this.info = await api('settings.info', {}, { silent: true });
      return this.info;
    },
    async create(payload) {
      const data = await api('settings.user.create', payload, { silent: true });
      await this.load();
      return data;
    },
    async update(id, changes) {
      const data = await api('settings.user.update', { id, ...changes }, { silent: true });
      await this.load();
      return data.user;
    },
    async resetPassword(id) {
      const data = await api('settings.user.reset', { id }, { silent: true });
      await this.load();
      return data;
    },
  },
});
