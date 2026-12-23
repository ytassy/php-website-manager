import { defineStore } from 'pinia';
import { api } from '../lib/api.js';

export const useBackupsStore = defineStore('backups', {
  state: () => ({
    groups: [],
    jobs: [],
    archives: [],
    services: { s3: [], notifications: {} },
    s3Archives: {},
    currentJob: null,
    loading: false,
    error: '',
  }),
  actions: {
    async load() {
      this.loading = true;
      this.error = '';
      try {
        const [groups, jobs, archives, services] = await Promise.all([
          api('backups.groups', {}, { silent: true }),
          api('backups.jobs', {}, { silent: true }),
          api('backups.archives', {}, { silent: true }),
          api('backups.services', {}, { silent: true }),
        ]);
        this.groups = Array.isArray(groups.groups) ? groups.groups : [];
        this.jobs = Array.isArray(jobs.jobs) ? jobs.jobs : [];
        this.archives = Array.isArray(archives.archives) ? archives.archives : [];
        this.services = {
          s3: Array.isArray(services.s3) ? services.s3 : [],
          notifications: services.notifications && typeof services.notifications === 'object' ? services.notifications : {},
        };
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
      const fresh = this.jobs.find((item) => item.id === job.id);
      if (fresh) {
        this.currentJob = { ...job, ...fresh, dispatch: job.dispatch, launched: job.launched };
        return this.currentJob;
      }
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
    async cancel(id) {
      const job = await api('backups.cancel', { id }, { silent: true });
      const index = this.jobs.findIndex((item) => item.id === id);
      if (index >= 0) this.jobs[index] = { ...this.jobs[index], ...job };
      if (this.currentJob?.id === id) this.currentJob = { ...this.currentJob, ...job };
      await this.load();
      if (this.currentJob?.id === id) {
        const fresh = this.jobs.find((item) => item.id === id);
        if (fresh) this.currentJob = fresh;
      }
      return job;
    },
    async purgeJobs() {
      const result = await api('backups.jobs.purge', {}, { silent: true });
      const currentId = this.currentJob?.id;
      await this.load();
      if (currentId && !this.jobs.some((item) => item.id === currentId)) {
        this.currentJob = null;
      }
      return result;
    },
    async testS3(disk) {
      return await api('backups.s3.test', { disk }, { silent: true });
    },
    async listS3(disk, prefix = '') {
      const data = await api('backups.s3.archives', { disk, prefix }, { silent: true });
      this.s3Archives[disk] = Array.isArray(data.archives) ? data.archives : [];
      return this.s3Archives[disk];
    },
    async testNotification(channel, failure = false) {
      return await api('backups.notifications.test', { channel, event: failure ? 'failure' : 'success' }, { silent: true });
    },
    async refresh() {
      await this.load();
    },
  },
});
