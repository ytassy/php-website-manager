<template>
  <Teleport to="body">
    <div
      ref="menuElement"
      class="file-context-menu"
      :style="positionStyle"
      role="menu"
      aria-label="Actions du fichier"
      @click.stop
    >
      <template v-if="menu.entry">
        <button v-if="selectedCount <= 1" type="button" class="file-context-menu__item" role="menuitem" @click="choose('open')">
          <i class="bi bi-box-arrow-up-right" aria-hidden="true" /> Ouvrir
        </button>
        <button v-if="menu.entry.type === 'file' && selectedCount <= 1" type="button" class="file-context-menu__item" role="menuitem" @click="choose('download')">
          <i class="bi bi-download" aria-hidden="true" /> Télécharger
        </button>
        <button v-if="menu.entry.type === 'file'" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('edit')">
          <i class="bi bi-pencil-square" aria-hidden="true" /> Modifier
        </button>
        <button v-if="menu.entry.name.toLowerCase().endsWith('.zip')" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('extract-here')">
          <i class="bi bi-file-earmark-zip" aria-hidden="true" /> Extraire ici
        </button>
        <button v-if="menu.entry.name.toLowerCase().endsWith('.zip')" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('extract-encrypted')">
          <i class="bi bi-shield-lock" aria-hidden="true" /> Extraire ici l’archive cryptée
        </button>
        <button v-if="menu.entry.name.toLowerCase().endsWith('.zip')" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('extract-folder')">
          <i class="bi bi-folder-symlink" aria-hidden="true" /> Extraire dans un dossier du même nom
        </button>
        <button type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('compress')">
          <i class="bi bi-file-zip" aria-hidden="true" /> Compresser
        </button>
        <button type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('compress-encrypted')">
          <i class="bi bi-shield-lock" aria-hidden="true" /> Compresser avec cryptage
        </button>
        <div class="file-context-menu__separator" />
        <button v-if="selectedCount === 1" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('rename')">
          <i class="bi bi-pencil" aria-hidden="true" /> Renommer
        </button>
        <button type="button" class="file-context-menu__item" role="menuitem" @click="choose('copy')">
          <i class="bi bi-files" aria-hidden="true" /> Copier
        </button>
        <button type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('cut')">
          <i class="bi bi-scissors" aria-hidden="true" /> Couper
        </button>
        <button v-if="clipboard" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('paste-ignore')">
          <i class="bi bi-clipboard-check" aria-hidden="true" /> Coller en ignorant les conflits
        </button>
        <button v-if="clipboard" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('paste-overwrite')">
          <i class="bi bi-clipboard-check" aria-hidden="true" /> Coller en écrasant
        </button>
        <div class="file-context-menu__separator" />
        <button type="button" class="file-context-menu__item text-danger" role="menuitem" :disabled="readOnly" @click="choose('delete')">
          <i class="bi bi-trash" aria-hidden="true" /> Supprimer
        </button>
        <button v-if="selectedCount === 1" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('chmod')">
          <i class="bi bi-shield-lock" aria-hidden="true" /> Permissions
        </button>
        <button v-if="selectedCount === 1" type="button" class="file-context-menu__item" role="menuitem" @click="choose('properties')">
          <i class="bi bi-info-circle" aria-hidden="true" /> Propriétés
        </button>
        <div class="file-context-menu__separator" />
        <button v-if="selectedCount === 1" type="button" class="file-context-menu__item" role="menuitem" @click="choose('favorite')">
          <i :class="isFavorite ? 'bi bi-star-fill text-warning' : 'bi bi-star'" aria-hidden="true" />
          {{ isFavorite ? 'Retirer des favoris' : 'Ajouter aux favoris' }}
        </button>
      </template>

      <template v-else>
        <button type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('new-folder')">
          <i class="bi bi-folder-plus" aria-hidden="true" /> Nouveau dossier
        </button>
        <button type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('new-file')">
          <i class="bi bi-file-plus" aria-hidden="true" /> Nouveau fichier
        </button>
        <button v-if="clipboard" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('paste-ignore')">
          <i class="bi bi-clipboard-check" aria-hidden="true" /> Coller en ignorant les conflits
        </button>
        <button v-if="clipboard" type="button" class="file-context-menu__item" role="menuitem" :disabled="readOnly" @click="choose('paste-overwrite')">
          <i class="bi bi-clipboard-check" aria-hidden="true" /> Coller en écrasant
        </button>
        <div class="file-context-menu__separator" />
        <button type="button" class="file-context-menu__item" role="menuitem" @click="choose('refresh')">
          <i class="bi bi-arrow-clockwise" aria-hidden="true" /> Rafraîchir
        </button>
      </template>
    </div>
  </Teleport>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
  menu: { type: Object, required: true },
  selectedCount: { type: Number, default: 0 },
  clipboard: { type: Object, default: null },
  isFavorite: { type: Boolean, default: false },
  readOnly: { type: Boolean, default: false },
});
const emit = defineEmits(['action', 'close']);
const menuElement = ref(null);

const positionStyle = computed(() => {
  const width = 260;
  const height = props.menu.entry ? 380 : 190;
  const left = Math.max(8, Math.min(props.menu.x, window.innerWidth - width - 8));
  const top = Math.max(8, Math.min(props.menu.y, window.innerHeight - height - 8));
  return { left: `${left}px`, top: `${top}px` };
});

function choose(action) {
  emit('action', action);
  emit('close');
}

function onPointerDown(event) {
  if (menuElement.value && !menuElement.value.contains(event.target)) {
    emit('close');
  }
}

function onKeydown(event) {
  if (event.key === 'Escape') emit('close');
}

onMounted(() => {
  document.addEventListener('pointerdown', onPointerDown, true);
  window.addEventListener('keydown', onKeydown);
  window.addEventListener('scroll', () => emit('close'), { once: true, passive: true });
});
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onPointerDown, true);
  window.removeEventListener('keydown', onKeydown);
});
</script>
