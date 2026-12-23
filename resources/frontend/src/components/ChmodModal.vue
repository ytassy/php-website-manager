<template>
  <Modal title="Permissions" width="600px" @close="$emit('close')">
    <form id="chmod-form" novalidate @submit.prevent="submit">
      <div class="chmod-target">
        <span class="chmod-target__name">
          <i :class="isDir ? 'bi bi-folder2-open' : 'bi bi-file-earmark'" aria-hidden="true" />
          {{ entry.name }}
        </span>
        <div class="chmod-target__current">
          Permissions actuelles : <strong>{{ describe(initialBits) }}</strong>
        </div>
      </div>

      <table class="chmod-matrix">
        <caption class="visually-hidden">Permissions par rôle</caption>
        <thead>
          <tr>
            <th scope="col"></th>
            <th scope="col">Lire</th>
            <th scope="col">Écrire</th>
            <th scope="col">{{ isDir ? 'Entrer' : 'Exécuter' }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.key">
            <th scope="row">{{ row.label }}</th>
            <td v-for="column in columns" :key="column.key">
              <label class="chmod-check" :for="`chmod-${row.key}-${column.key}`">
                <input
                  :id="`chmod-${row.key}-${column.key}`"
                  class="form-check-input"
                  type="checkbox"
                  :checked="bits[row.key][column.key]"
                  :aria-label="`${column.label} : ${row.label}`"
                  @change="setBit(row.key, column.key, $event.target.checked)"
                >
              </label>
            </td>
          </tr>
        </tbody>
      </table>

      <ul class="chmod-help">
        <li><strong>Propriétaire</strong> : votre compte (ou le compte du site).</li>
        <li><strong>Groupe</strong> : les autres comptes du même groupe système.</li>
        <li><strong>Tout le monde</strong> : tous les autres utilisateurs.</li>
        <li>
          <strong>Lire</strong> : {{ isDir ? 'voir la liste des fichiers du dossier' : 'ouvrir et lire le fichier' }} ·
          <strong>Écrire</strong> : {{ isDir ? 'créer, renommer ou supprimer son contenu' : 'modifier ou remplacer le fichier' }} ·
          <strong>{{ isDir ? 'Entrer' : 'Exécuter' }}</strong> :
          {{ isDir ? 'accéder au contenu du dossier' : 'lancer le fichier comme un programme ou un script' }}.
        </li>
      </ul>

      <div class="chmod-presets">
        <div class="chmod-presets__title">Réglages courants</div>
        <div class="chmod-presets__grid">
          <button
            v-for="preset in presets"
            :key="preset.mode"
            type="button"
            class="chmod-preset"
            :class="{ 'is-active': mode === preset.mode }"
            @click="applyPreset(preset.mode)"
          >
            <span class="chmod-preset__label">{{ preset.label }}</span>
            <span class="chmod-preset__desc">{{ preset.description }}</span>
          </button>
        </div>
      </div>

      <div v-if="entry.type === 'dir'" class="form-check chmod-recursive">
        <input id="chmod-recursive" v-model="recursive" class="form-check-input" type="checkbox">
        <label class="form-check-label" for="chmod-recursive">
          Appliquer aussi à tout le contenu du dossier (sous-dossiers et fichiers)
        </label>
      </div>

      <div class="chmod-summary">
        <span>Nouvelles permissions : <strong>{{ describe(bits) }}</strong></span>
        <span class="chmod-octal">Équivalent technique : <code>{{ mode }}</code></span>
      </div>

      <div v-if="error" class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error }}</div>
    </form>
    <template #footer>
      <button type="button" class="btn btn-outline-secondary" @click="$emit('close')">Annuler</button>
      <button type="submit" class="btn btn-primary" form="chmod-form" :disabled="saving || !valid">
        <span v-if="saving" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
        Appliquer
      </button>
    </template>
  </Modal>
</template>

<script setup>
import { computed, ref } from 'vue';
import Modal from './Modal.vue';

const props = defineProps({
  entry: { type: Object, required: true },
  saving: { type: Boolean, default: false },
  error: { type: String, default: '' },
});
const emit = defineEmits(['close', 'submit']);

const rows = [
  { key: 'owner', label: 'Propriétaire' },
  { key: 'group', label: 'Groupe' },
  { key: 'others', label: 'Tout le monde' },
];

const isDir = computed(() => props.entry.type === 'dir');
const columns = computed(() => [
  { key: 'r', label: 'Lire' },
  { key: 'w', label: 'Écrire' },
  { key: 'x', label: isDir.value ? 'Entrer' : 'Exécuter' },
]);

function parseMode(value) {
  const digits = String(value ?? '0000').padStart(3, '0').slice(-3);
  const result = {};
  ['owner', 'group', 'others'].forEach((key, index) => {
    const digit = Number.parseInt(digits[index] ?? '0', 10) || 0;
    result[key] = { r: (digit & 4) !== 0, w: (digit & 2) !== 0, x: (digit & 1) !== 0 };
  });
  return result;
}

const initialOctal = (Number(props.entry.mode ?? 0)).toString(8).padStart(4, '0');
const initialBits = parseMode(initialOctal);
const bits = ref(parseMode(initialOctal));
const recursive = ref(false);

const mode = computed(() => {
  const digits = ['owner', 'group', 'others'].map((key) => {
    const permission = bits.value[key];
    return (permission.r ? 4 : 0) + (permission.w ? 2 : 0) + (permission.x ? 1 : 0);
  });
  return `0${digits.join('')}`;
});
const valid = computed(() => /^0?[0-7]{3}$/.test(mode.value));

const presets = computed(() => isDir.value ? [
  { mode: '0700', label: 'Privé', description: 'Vous seul pouvez entrer dans le dossier et le modifier.' },
  { mode: '0750', label: 'Groupe en lecture', description: 'Votre groupe peut entrer et lire, vous modifiez.' },
  { mode: '0755', label: 'Ouvert en lecture', description: 'Recommandé pour un dossier de site : tout le monde lit, vous modifiez.' },
  { mode: '0775', label: 'Modifiable par le groupe', description: 'Votre groupe peut aussi créer et supprimer des fichiers.' },
] : [
  { mode: '0600', label: 'Privé', description: 'Vous seul pouvez lire et modifier le fichier.' },
  { mode: '0640', label: 'Groupe en lecture', description: 'Votre groupe peut lire, vous seul modifiez.' },
  { mode: '0644', label: 'Ouvert en lecture', description: 'Recommandé pour un fichier de site : tout le monde lit, vous modifiez.' },
  { mode: '0664', label: 'Modifiable par le groupe', description: 'Votre groupe peut aussi modifier le fichier.' },
]);

function setBit(owner, action, checked) {
  bits.value[owner][action] = checked;
}

function applyPreset(value) {
  bits.value = parseMode(value);
}

function describe(value) {
  const labels = { owner: 'Propriétaire', group: 'Groupe', others: 'Tout le monde' };
  const execute = isDir.value ? 'entrer' : 'exécuter';
  return ['owner', 'group', 'others'].map((key) => {
    const permission = value[key] ?? {};
    const actions = [];
    if (permission.r) actions.push('lire');
    if (permission.w) actions.push('écrire');
    if (permission.x) actions.push(execute);
    return `${labels[key]} : ${actions.length > 0 ? actions.join(', ') : 'aucun accès'}`;
  }).join(' · ');
}

function submit() {
  if (!valid.value || props.saving) return;
  emit('submit', { mode: mode.value, recursive: recursive.value });
}
</script>
