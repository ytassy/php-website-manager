import { defineStore } from 'pinia';
import { api } from '../lib/api.js';

export const useBackupsStore = defineStore('backups', {
  state: () => ({
    groups: [],
    jobs: [],
    archives: [],
    currentJob: null,
    loading: false,
    error: '',
  }),
  actions: {
    async load() {
      this.loading = true;
      this.error = '';
      try {
        const [groups, jobs, archives] = await Promise.all([
          api('backups.groups', {}, { silent: true }),
          api('backups.jobs', {}, { silent: true }),
          api('backups.archives', {}, { silent: true }),
        ]);
        this.groups = Array.isArray(groups.groups) ? groups.groups : [];
        this.jobs = Array.isArray(jobs.jobs) ? jobs.jobs : [];
        this.archives = Array.isArray(archives.archives) ? archives.archives : [];
      } catch (error) {
        this.error = error?.message || 'Les sauvegardes n’ont pas pu être chargées.';
      } finally {
        this.loading = false;
      }
    },
    async start(group) {
      const job = await api('backups.start', { group }, { silent: true });
      this.currentJob = job;
      await this.load();
      return job;
    },
    async refreshJob(id) {
      const job = await api('backups.job', { id }, { silent: true });
      this.currentJob = job;
      const index = this.jobs.findIndex((item) => item.id === id);
      if (index >= 0) this.jobs[index] = job;
      else this.jobs.unshift(job);
      return job;
    },
    async refresh() {
      await this.load();
    },
  },
});
