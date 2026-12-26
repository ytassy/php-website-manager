<template>
  <div class="page system-page">
    <header class="page__header">
      <div>
        <p class="page__eyebrow">Système</p>
        <h1>Journal et audit</h1>
        <p class="page__subtitle">Derniers événements applicatifs et actions sensibles.</p>
      </div>
      <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-secondary" :disabled="loading" @click="load"><i class="bi bi-arrow-clockwise" aria-hidden="true" /> Actualiser</button>
        <button type="button" class="btn btn-outline-danger" :disabled="loading" @click="prune"><i class="bi bi-trash" aria-hidden="true" /> Purger &gt; {{ days }} j</button>
      </div>
    </header>

    <div v-if="error" class="alert alert-warning">{{ error }}</div>
    <div class="btn-group align-self-start" role="group" aria-label="Type de journal">
      <button type="button" class="btn" :class="type === 'app' ? 'btn-primary' : 'btn-outline-secondary'" @click="type = 'app'; load()">Journal</button>
      <button type="button" class="btn" :class="type === 'audit' ? 'btn-primary' : 'btn-outline-secondary'" @click="type = 'audit'; load()">Audit</button>
    </div>

    <section class="card">
      <div v-if="loading" class="card-body text-muted">Chargement…</div>
      <div v-else-if="logs.length === 0" class="card-body text-muted">Aucune entrée.</div>
      <div v-else class="table-responsive">
        <table class="table table-sm align-middle mb-0 system-logs">
          <thead>
            <tr><th>Date</th><th>Niveau / événement</th><th>Message / résultat</th><th>Contexte</th></tr>
          </thead>
          <tbody>
            <tr v-for="(line, index) in logs" :key="index">
              <td class="text-muted small">{{ formatDate(line.ts) }}</td>
              <td>
                <span v-if="type === 'app'" class="badge" :class="levelClass(line.level)">{{ line.level }}</span>
                <span v-else class="badge" :class="line.result === 'success' ? 'text-bg-success' : 'text-bg-warning'">{{ line.event }} · {{ line.result }}</span>
              </td>
              <td class="system-log-message">{{ type === 'app' ? line.message : (line.data?.message || line.data?.reason || '—') }}</td>
              <td class="text-muted small">
                <span v-if="line.user_id">{{ line.user_id }}</span>
                <span v-if="line.ip"> · {{ line.ip }}</span>
                <span v-if="line.request_id"> · {{ line.request_id.slice(0, 8) }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { api } from '../lib/api.js';
import { useUiStore } from '../stores/ui.js';
import { formatDate } from '../lib/files.js';

const ui = useUiStore();
const type = ref('app');
const logs = ref([]);
const loading = ref(false);
const error = ref('');
const days = 90;

onMounted(load);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const data = await api('system.logs', { type: type.value, limit: 250 }, { silent: true });
    logs.value = Array.isArray(data.logs) ? data.logs : [];
  } catch (exception) {
    error.value = exception?.message || 'Journal indisponible.';
  } finally {
    loading.value = false;
  }
}

async function prune() {
  const confirmed = await ui.confirm(`Purger les journaux de plus de ${days} jours ?`, { title: 'Purge des journaux', confirmLabel: 'Purger', variant: 'danger' });
  if (!confirmed) return;
  try {
    const result = await api('system.logs.prune', { days }, { silent: true });
    ui.toast(`${result.deleted} fichier(s) supprimé(s).`);
    await load();
  } catch (exception) {
    ui.error(exception?.message || 'Purge impossible.');
  }
}

function levelClass(level) {
  return { error: 'text-bg-danger', warning: 'text-bg-warning', info: 'text-bg-secondary', debug: 'text-bg-light' }[level] || 'text-bg-secondary';
}
</script>
