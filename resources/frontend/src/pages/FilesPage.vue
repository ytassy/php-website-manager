<template>
  <div class="files-page" :style="{ '--file-sidebar-width': `${sidebarWidth}px` }" @dragover="onExternalDragOver" @drop="onExternalDrop" @dragleave="onExternalDragLeave">
    <aside class="file-sidebar card">
      <div class="card-header">Dossiers</div>
      <div class="file-sidebar__body">
        <div v-if="files.favorites.length > 0" class="file-favorites">
          <div class="file-section-title"><i class="bi bi-star-fill text-warning" aria-hidden="true" /> Favoris</div>
          <button
            v-for="favorite in files.favorites"
            :key="`${favorite.root}:${favorite.path}`"
            type="button"
            class="file-favorite__row"
            :title="favorite.path || favorite.label"
            @click="openFavorite(favorite)"
          >
            <i :class="favorite.kind === 'file' ? 'bi bi-file-earmark' : 'bi bi-folder'" aria-hidden="true" />
            <span>{{ favorite.label }}</span>
          </button>
        </div>

        <div v-if="roots.length === 0" class="text-muted small p-2">Aucune racine n’est configurée.</div>
        <div v-for="root in roots" :key="root.id" class="file-root">
          <button
            type="button"
            :class="['file-root__row', { 'is-current': rootId === root.id && path === '', 'is-drop-target': dropTargetRoot === root.id && dropTargetPath === '' }]"
            @click="openRoot(root)"
            @dragover.prevent="setDropTarget(root.id, '')"
            @dragleave="clearDropTarget(root.id, '')"
            @drop.stop.prevent="dropOnRoot($event, root)"
          >
            <i class="bi bi-hdd text-primary" aria-hidden="true" />
            <span>{{ root.label }}</span>
            <span v-if="root.read_only" class="badge text-bg-secondary ms-auto">lecture seule</span>
          </button>
          <div class="file-root__children">
            <FileTreeNode
              v-for="entry in tree[`${root.id}:`] ?? []"
              :key="entry.path"
              :root="root"
              :entry="entry"
              :current-root="rootId"
              :current-path="path"
              :expanded="expanded"
              :tree="tree"
              @navigate="openEntryFromTree"
              @toggle="toggleFolder"
              @drop="dropOnTree"
              @drag-over="(entryPath) => { if (entryPath === null) clearDropTarget(root.id, null); else setDropTarget(root.id, entryPath); }"
              :drop-root="dropTargetRoot"
              :drop-path="dropTargetPath"
            />
          </div>
        </div>
      </div>
    </aside>

    <div
      class="file-resizer"
      role="separator"
      aria-orientation="vertical"
      aria-label="Ajuster la largeur de l’arborescence"
      :aria-valuenow="Math.round(sidebarWidth)"
      aria-valuemin="200"
      aria-valuemax="560"
      tabindex="0"
      title="Glisser pour redimensionner · double-clic pour réinitialiser"
      @pointerdown.prevent="startResize"
      @keydown="onResizeKeydown"
      @dblclick="resetSidebarWidth"
    />

    <section class="file-browser card">
      <div class="file-toolbar">
        <div class="file-toolbar__nav">
          <button type="button" class="btn btn-sm btn-outline-secondary" title="Dossier parent" :disabled="!rootId || path === ''" @click="up">
            <i class="bi bi-arrow-up" aria-hidden="true" />
          </button>
          <button type="button" class="btn btn-sm btn-outline-secondary" title="Rafraîchir" :disabled="!rootId || files.loading" @click="refresh">
            <i class="bi bi-arrow-clockwise" aria-hidden="true" />
          </button>
          <nav class="file-breadcrumb" aria-label="Chemin courant">
            <template v-for="(crumb, index) in breadcrumbs" :key="crumb.path">
              <span v-if="index > 0" class="file-breadcrumb__sep">/</span>
              <button
                type="button"
                :class="['file-breadcrumb__item', { 'is-drop-target': dropTargetRoot === rootId && dropTargetPath === crumb.path }]"
                @click="openPath(crumb.path)"
                @dragover.prevent="setDropTarget(rootId, crumb.path)"
                @dragleave="clearDropTarget(rootId, crumb.path)"
                @drop.stop.prevent="dropOnFolder($event, crumb.path)"
              >
                {{ crumb.name }}
              </button>
            </template>
          </nav>
        </div>

        <div class="file-toolbar__actions">
          <span class="text-muted small">{{ total }} élément{{ total > 1 ? 's' : '' }}</span>
          <button v-if="files.hasMore && !files.all" type="button" class="btn btn-sm btn-outline-primary" @click="showAllEntries">
            Tout afficher
          </button>
          <button v-else-if="files.all && total > 1000" type="button" class="btn btn-sm btn-outline-secondary" @click="paginate">
            Afficher par pages
          </button>
          <div v-if="!files.all && maxPage > 1" class="btn-group btn-group-sm" aria-label="Pagination">
            <button type="button" class="btn btn-outline-secondary" :disabled="page <= 1" title="Page précédente" @click="goPage(-1)"><i class="bi bi-chevron-left" aria-hidden="true" /></button>
            <button type="button" class="btn btn-outline-secondary" :disabled="page >= maxPage" title="Page suivante" @click="goPage(1)"><i class="bi bi-chevron-right" aria-hidden="true" /></button>
          </div>
          <div class="btn-group btn-group-sm" role="group" aria-label="Mode d’affichage">
            <button type="button" class="btn" :class="viewMode === 'grid' ? 'btn-primary' : 'btn-outline-secondary'" title="Icônes" @click="setViewMode('grid')">
              <i class="bi bi-grid" aria-hidden="true" />
            </button>
            <button type="button" class="btn" :class="viewMode === 'list' ? 'btn-primary' : 'btn-outline-secondary'" title="Liste" @click="setViewMode('list')">
              <i class="bi bi-list-ul" aria-hidden="true" />
            </button>
          </div>
          <select v-model="sort" class="form-select form-select-sm file-sort" aria-label="Trier" @change="reload">
            <option value="name">Nom</option>
            <option value="mtime">Date</option>
            <option value="size">Taille</option>
          </select>
          <button type="button" class="btn btn-sm btn-outline-secondary" :title="direction === 'asc' ? 'Tri croissant' : 'Tri décroissant'" @click="toggleDirection">
            <i :class="direction === 'asc' ? 'bi bi-sort-down' : 'bi bi-sort-up'" aria-hidden="true" />
          </button>
          <label class="form-check form-check-inline mb-0">
            <input v-model="showHidden" class="form-check-input" type="checkbox" @change="reload">
            <span class="form-check-label small">Cachés</span>
          </label>
          <button type="button" class="btn btn-sm btn-outline-primary" title="Nouveau dossier" :disabled="files.readOnly" @click="newFolder">
            <i class="bi bi-folder-plus" aria-hidden="true" />
          </button>
          <button type="button" class="btn btn-sm btn-outline-primary" title="Nouveau fichier" :disabled="files.readOnly" @click="newFile">
            <i class="bi bi-file-plus" aria-hidden="true" />
          </button>
          <button type="button" class="btn btn-sm btn-primary" title="Téléverser des fichiers" :disabled="files.readOnly" @click="fileInput?.click()">
            <i class="bi bi-upload" aria-hidden="true" /> <span class="d-none d-xl-inline">Téléverser</span>
          </button>
          <button type="button" class="btn btn-sm btn-outline-primary" title="Téléverser un dossier" :disabled="files.readOnly" @click="folderInput?.click()">
            <i class="bi bi-cloud-arrow-up" aria-hidden="true" />
          </button>
        </div>
      </div>

      <div class="file-selection-bar" :class="{ 'file-selection-bar--empty': selected.size === 0 }">
        <span v-if="selected.size > 0" class="file-selection-bar__label">{{ selected.size }} sélectionné{{ selected.size > 1 ? 's' : '' }}</span>
        <span v-else class="file-selection-bar__label text-muted">Aucun élément sélectionné</span>
        <template v-if="selected.size > 0">
        <button type="button" class="btn btn-sm btn-outline-secondary" @click="copySelected"><i class="bi bi-files" aria-hidden="true" /> Copier</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="files.readOnly" @click="cutSelected"><i class="bi bi-scissors" aria-hidden="true" /> Couper</button>
        <button v-if="clipboard" type="button" class="btn btn-sm btn-outline-secondary" :disabled="files.readOnly" title="Coller en ignorant les conflits" @click="paste('ignore')"><i class="bi bi-clipboard-check" aria-hidden="true" /> Coller (ignorer)</button>
        <button v-if="clipboard" type="button" class="btn btn-sm btn-outline-secondary" :disabled="files.readOnly" title="Coller en écrasant les fichiers existants" @click="paste('overwrite')"><i class="bi bi-clipboard-check" aria-hidden="true" /> Coller (écraser)</button>
        <button type="button" class="btn btn-sm btn-outline-danger" :disabled="files.readOnly" @click="deleteSelected"><i class="bi bi-trash" aria-hidden="true" /> Supprimer</button>
        <button v-if="selected.size === 1 && selectedEntries[0]?.type === 'file'" type="button" class="btn btn-sm btn-outline-secondary" @click="downloadSelected"><i class="bi bi-download" aria-hidden="true" /> Télécharger</button>
        <button v-if="selectedEntries.some((entry) => entry.type === 'file')" type="button" class="btn btn-sm btn-outline-secondary" :disabled="files.readOnly" @click="openEditorSelected"><i class="bi bi-pencil-square" aria-hidden="true" /> Modifier</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="files.readOnly" @click="compressSelected"><i class="bi bi-file-zip" aria-hidden="true" /> Compresser</button>
        <button v-if="selected.size === 1" type="button" class="btn btn-sm btn-outline-secondary" :disabled="files.readOnly" @click="chmodSelected"><i class="bi bi-shield-lock" aria-hidden="true" /> Permissions</button>
        <button v-if="selected.size === 1" type="button" class="btn btn-sm btn-outline-secondary" @click="propertiesSelected"><i class="bi bi-info-circle" aria-hidden="true" /> Propriétés</button>
        <button v-if="selected.size === 1" type="button" class="btn btn-sm btn-outline-secondary" @click="favoriteSelectedEntry"><i :class="favoriteSelected ? 'bi bi-star-fill text-warning' : 'bi bi-star'" aria-hidden="true" /> Favori</button>
        <button type="button" class="btn btn-sm btn-link ms-auto" @click="clearSelection">Désélectionner</button>
        </template>
        <span v-else class="file-selection-bar__hint">Cliquez sur un fichier pour le sélectionner · double-clic pour ouvrir</span>
      </div>

      <div
        :class="['file-browser__body', { 'is-dragover': externalDragOver, 'is-drop-target': backgroundDrop }]"
        @click="onBodyClick"
        @dragover.prevent="onCentralDragOver"
        @dragleave="onCentralDragLeave"
        @drop="onExternalDrop"
        @pointerdown="startMarquee"
        @contextmenu="onBodyContextMenu"
      >
        <div v-if="files.error" class="alert alert-warning m-3" role="alert">{{ files.error }}</div>

        <div v-if="files.loading" class="file-loading">
          <div class="spinner-border text-primary" role="status" aria-hidden="true" />
          <span>Chargement…</span>
        </div>

        <div v-else-if="files.entries.length === 0" class="file-empty">
          <i class="bi bi-folder2-open" aria-hidden="true" />
          <p>Ce dossier est vide.</p>
        </div>

        <div v-else-if="viewMode === 'grid'" class="file-grid">
          <button
            v-for="entry in files.entries"
            :key="entry.path"
            type="button"
            :class="['file-card', { 'is-selected': selected.has(entry.path), 'is-drop-target': entry.type === 'dir' && dropTargetRoot === rootId && dropTargetPath === entry.path }]"
            :title="entry.name"
            :data-file-path="entry.path"
            :draggable="!files.readOnly"
            @click.stop="selectEntry(entry, $event)"
            @dblclick.stop="openEntry(entry)"
            @contextmenu.prevent.stop="openContextMenu($event, entry)"
            @dragstart="startDrag($event, entry)"
            @dragend="endDrag"
            @dragover.prevent="entry.type === 'dir' ? setDropTarget(rootId, entry.path) : null"
            @dragleave="entry.type === 'dir' ? clearDropTarget(rootId, entry.path) : null"
            @drop.stop.prevent="dropOnEntry($event, entry)"
          >
            <i v-if="selected.has(entry.path)" class="bi bi-check-circle-fill file-card__check" aria-hidden="true" />
            <i :class="['file-card__icon', fileIcon(entry)]" aria-hidden="true" />
            <span class="file-card__name">{{ entry.name }}</span>
            <span class="file-card__meta">{{ entry.type === 'dir' ? 'Dossier' : formatSize(entry.size) }}</span>
          </button>
        </div>

        <div v-else class="file-list">
          <div class="file-list__head">
            <span>Nom</span><span>Type</span><span>Taille</span><span>Modifié</span><span>Droits</span>
          </div>
          <button
            v-for="entry in files.entries"
            :key="entry.path"
            type="button"
            :class="['file-list__row', { 'is-selected': selected.has(entry.path), 'is-drop-target': entry.type === 'dir' && dropTargetRoot === rootId && dropTargetPath === entry.path }]"
            :data-file-path="entry.path"
            :draggable="!files.readOnly"
            @click.stop="selectEntry(entry, $event)"
            @dblclick.stop="openEntry(entry)"
            @contextmenu.prevent.stop="openContextMenu($event, entry)"
            @dragstart="startDrag($event, entry)"
            @dragend="endDrag"
            @dragover.prevent="entry.type === 'dir' ? setDropTarget(rootId, entry.path) : null"
            @dragleave="entry.type === 'dir' ? clearDropTarget(rootId, entry.path) : null"
            @drop.stop.prevent="dropOnEntry($event, entry)"
          >
            <span class="file-list__name"><i v-if="selected.has(entry.path)" class="bi bi-check-circle-fill me-1 text-primary" aria-hidden="true" /><i :class="['me-2', fileIcon(entry)]" aria-hidden="true" />{{ entry.name }}</span>
            <span>{{ entry.type === 'dir' ? 'Dossier' : (entry.extension ? entry.extension.toUpperCase() : 'Fichier') }}</span>
            <span>{{ entry.type === 'dir' ? '—' : formatSize(entry.size) }}</span>
            <span>{{ formatDate(entry.mtime) }}</span>
            <span><code>{{ entry.mode_text }}</code></span>
          </button>
        </div>
      </div>

      <div class="file-statusbar">
        <span v-if="rootId">{{ path === '' ? 'Racine' : path }}</span>
        <span v-if="files.readOnly" class="text-muted">Lecture seule</span>
      </div>
    </section>

    <div v-if="marquee" class="marquee-box" :style="marqueeStyle" aria-hidden="true" />

    <div v-if="externalDragOver" class="file-drop-overlay">
      <i class="bi bi-cloud-arrow-up" aria-hidden="true" />
      <span>Déposez vos fichiers ou dossiers ici</span>
    </div>

    <FileContextMenu
      v-if="contextMenu"
      :menu="contextMenu"
      :selected-count="contextMenu.entry ? selected.size : 0"
      :clipboard="clipboard"
      :is-favorite="contextFavorite"
      :read-only="files.readOnly"
      @action="handleContextAction"
      @close="contextMenu = null"
    />

    <ChmodModal
      v-if="chmodTarget"
      :entry="chmodTarget"
      :saving="chmodSaving"
      :error="chmodError"
      @close="closeChmod"
      @submit="submitChmod"
    />

    <FilePropertiesModal
      v-if="propertiesTarget"
      :root="rootId"
      :entry="propertiesTarget"
      @close="propertiesTarget = null"
    />

    <UploadModal
      v-if="uploadItems.length > 0"
      :items="uploadItems"
      :root="rootId"
      :path="uploadBasePath"
      @close="uploadItems = []"
      @done="onUploadDone"
    />

    <FilePreviewModal
      v-if="preview"
      :root="preview.root"
      :entry="preview.entry"
      @close="preview = null"
    />

    <PasswordPromptModal
      v-if="passwordPrompt"
      :title="passwordPrompt.title"
      :message="passwordPrompt.message"
      :confirm-label="passwordPrompt.confirmLabel"
      :confirm="passwordPrompt.confirm"
      :saving="passwordSaving"
      :error="passwordError"
      @close="closePasswordPrompt"
      @submit="submitPassword"
    />

    <FileEditorWindow
      v-if="editorEntries.length > 0"
      :root="rootId"
      :entries="editorEntries"
      @close="editorEntries = []"
      @saved="onEditorSaved"
      @tab-closed="onEditorTabClosed"
    />

    <input ref="fileInput" class="visually-hidden" type="file" multiple @change="onFileInput">
    <input ref="folderInput" class="visually-hidden" type="file" webkitdirectory multiple @change="onFolderInput">
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import FileTreeNode from '../components/FileTreeNode.vue';
import FileContextMenu from '../components/FileContextMenu.vue';
import ChmodModal from '../components/ChmodModal.vue';
import FilePropertiesModal from '../components/FilePropertiesModal.vue';
import UploadModal from '../components/UploadModal.vue';
import FilePreviewModal from '../components/FilePreviewModal.vue';
import FileEditorWindow from '../components/FileEditorWindow.vue';
import PasswordPromptModal from '../components/PasswordPromptModal.vue';
import { useFilesStore } from '../stores/files.js';
import { useUiStore } from '../stores/ui.js';
import { fileIcon, fileUrl, formatDate, formatSize, isText } from '../lib/files.js';

const files = useFilesStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();

const roots = ref([]);
const rootId = ref(null);
const path = ref('');
const expanded = reactive(new Set());
const tree = ref({});
const breadcrumbs = ref([]);
const total = ref(0);
const page = ref(1);
const preview = ref(null);
const editorEntries = ref([]);
const passwordPrompt = ref(null);
const passwordSaving = ref(false);
const passwordError = ref('');
const viewMode = ref(window.localStorage.getItem('wm.files.view') === 'list' ? 'list' : 'grid');
const storedSidebarWidth = Number(window.localStorage.getItem('wm.files.sidebar-width'));
const sidebarWidth = ref(Number.isFinite(storedSidebarWidth) && storedSidebarWidth > 0 ? clampSidebarWidth(storedSidebarWidth) : 280);
let resizeStartX = 0;
let resizeStartWidth = 280;
const showHidden = ref(window.localStorage.getItem('wm.files.hidden') !== '0');
const sort = ref(window.localStorage.getItem('wm.files.sort') || 'name');
const direction = ref(window.localStorage.getItem('wm.files.direction') || 'asc');
const selected = reactive(new Set());
const anchorIndex = ref(-1);
const contextMenu = ref(null);
const chmodTarget = ref(null);
const chmodSaving = ref(false);
const chmodError = ref('');
const propertiesTarget = ref(null);
const uploadItems = ref([]);
const uploadBasePath = ref('');
const fileInput = ref(null);
const folderInput = ref(null);
const internalDrag = ref(false);
const marquee = ref(null);
const dropTargetRoot = ref(null);
const dropTargetPath = ref(null);
const backgroundDrop = ref(false);
const marqueeMoved = ref(false);
let marqueeAdditive = false;
let suppressClick = false;
const dragPaths = ref([]);
const externalDragOver = ref(false);
let dragDepth = 0;

const clipboard = computed(() => files.clipboard);
const selectedEntries = computed(() => files.entries.filter((entry) => selected.has(entry.path)));
const maxPage = computed(() => Math.max(1, Math.ceil(total.value / (files.pageSize || 1000))));
const contextFavorite = computed(() => {
  const entry = contextMenu.value?.entry;
  return entry ? isFavoriteFor(entry) : false;
});
const favoriteSelected = computed(() => selectedEntries.value.length === 1 ? isFavoriteFor(selectedEntries.value[0]) : false);
const marqueeStyle = computed(() => {
  if (!marquee.value) return {};
  const left = Math.min(marquee.value.startX, marquee.value.x);
  const top = Math.min(marquee.value.startY, marquee.value.y);
  return {
    left: `${left}px`,
    top: `${top}px`,
    width: `${Math.abs(marquee.value.x - marquee.value.startX)}px`,
    height: `${Math.abs(marquee.value.y - marquee.value.startY)}px`,
  };
});

onMounted(async () => {
  window.addEventListener('keydown', onKeydown);
  await load();
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown);
  stopMarqueeListeners();
  stopResize();
});

async function load() {
  try {
    roots.value = await files.loadRoots();
    await files.loadFavorites().catch(() => {});
    if (roots.value.length === 0) return;
    const requestedRoot = typeof route.query.root === 'string' ? route.query.root : '';
    const chosen = roots.value.find((root) => root.id === requestedRoot) ?? roots.value[0];
    const requestedPath = typeof route.query.path === 'string' ? route.query.path : '';
    await open(chosen.id, requestedPath, false);
  } catch (error) {
    ui.error(error?.message || 'Le gestionnaire de fichiers n’a pas pu être chargé.');
  }
}

async function open(id, nextPath, updateUrl = true, nextPage = 1, nextAll = files.all) {
  try {
    files.showHidden = showHidden.value;
    files.sort = sort.value;
    files.direction = direction.value;
    await files.load(id, nextPath, nextPage, nextAll);
    rootId.value = files.rootId;
    path.value = files.path;
    breadcrumbs.value = files.breadcrumbs;
    total.value = files.total;
    page.value = files.page;
    tree.value = files.tree;
    selected.clear();
    anchorIndex.value = -1;
    contextMenu.value = null;
    expanded.clear();
    await files.loadTree(id, '');
    const parts = files.path.split('/').filter(Boolean);
    let current = '';
    for (const part of parts) {
      current = current === '' ? part : current + '/' + part;
      expanded.add(current);
      await files.loadTree(id, current);
    }
    if (updateUrl) {
      await router.replace({ name: 'files', query: { root: id, path: files.path } });
    }
  } catch (error) {
    ui.error(error?.message || 'Le dossier n’a pas pu être chargé.');
  }
}

function openRoot(root) {
  open(root.id, '');
}

async function openEntryFromTree(entry) {
  await open(rootId.value, entry.path);
}

function openEntry(entry) {
  if (entry.type === 'dir') {
    open(rootId.value, entry.path);
  } else if (isText(entry) && !files.readOnly) {
    openEditor([entry]);
  } else {
    preview.value = { root: rootId.value, entry };
  }
}

async function openPath(nextPath) {
  await open(rootId.value, nextPath);
}

async function openFavorite(favorite) {
  if (favorite.kind === 'root') {
    await open(favorite.root, '');
    return;
  }
  if (favorite.kind === 'dir') {
    await open(favorite.root, favorite.path);
    return;
  }
  preview.value = {
    root: favorite.root,
    entry: { name: favorite.label, path: favorite.path, type: 'file', size: null, mtime: null, mode: null, mode_text: '', extension: favorite.path.split('.').pop()?.toLowerCase() },
  };
}

function selectEntry(entry, event) {
  const index = files.entries.findIndex((item) => item.path === entry.path);
  if (index < 0) return;

  if (event.shiftKey) {
    if (anchorIndex.value < 0) anchorIndex.value = index;
    if (!event.ctrlKey && !event.metaKey) selected.clear();
    const start = Math.min(anchorIndex.value, index);
    const end = Math.max(anchorIndex.value, index);
    for (let i = start; i <= end; i += 1) {
      if (files.entries[i]) selected.add(files.entries[i].path);
    }
    return;
  }

  if (event.ctrlKey || event.metaKey) {
    if (selected.has(entry.path)) selected.delete(entry.path);
    else selected.add(entry.path);
    anchorIndex.value = index;
    return;
  }

  selected.clear();
  selected.add(entry.path);
  anchorIndex.value = index;
}

function onBodyClick(event) {
  if (suppressClick) {
    suppressClick = false;
    return;
  }
  if (event.target.closest('.file-card, .file-list__row, button, a, input')) return;
  clearSelection();
}

function clearSelection() {
  selected.clear();
  anchorIndex.value = -1;
}

function startMarquee(event) {
  if (event.button !== 0) return;
  if (event.target.closest('.file-card, .file-list__row, .file-toolbar, .file-statusbar, .file-selection-bar, button, a, input')) return;
  marqueeAdditive = event.ctrlKey || event.metaKey;
  if (!marqueeAdditive) selected.clear();
  anchorIndex.value = -1;
  marqueeMoved.value = false;
  suppressClick = false;
  marquee.value = { startX: event.clientX, startY: event.clientY, x: event.clientX, y: event.clientY };
  document.body.classList.add('is-marquee');
  window.addEventListener('pointermove', onMarqueeMove);
  window.addEventListener('pointerup', endMarquee, { once: true });
  window.addEventListener('pointercancel', endMarquee, { once: true });
}

function onMarqueeMove(event) {
  if (!marquee.value) return;
  marquee.value.x = event.clientX;
  marquee.value.y = event.clientY;
  if (Math.abs(marquee.value.x - marquee.value.startX) < 4 && Math.abs(marquee.value.y - marquee.value.startY) < 4) {
    return;
  }
  marqueeMoved.value = true;
  const box = {
    left: Math.min(marquee.value.startX, marquee.value.x),
    right: Math.max(marquee.value.startX, marquee.value.x),
    top: Math.min(marquee.value.startY, marquee.value.y),
    bottom: Math.max(marquee.value.startY, marquee.value.y),
  };
  if (!marqueeAdditive) selected.clear();
  document.querySelectorAll('.file-browser__body [data-file-path]').forEach((element) => {
    const rect = element.getBoundingClientRect();
    const intersects = rect.left < box.right && rect.right > box.left && rect.top < box.bottom && rect.bottom > box.top;
    if (intersects) {
      const path = element.getAttribute('data-file-path');
      if (path) selected.add(path);
    }
  });
}

function endMarquee() {
  if (marqueeMoved.value) suppressClick = true;
  marquee.value = null;
  marqueeMoved.value = false;
  document.body.classList.remove('is-marquee');
  stopMarqueeListeners();
  window.setTimeout(() => { suppressClick = false; }, 0);
}

function stopMarqueeListeners() {
  window.removeEventListener('pointermove', onMarqueeMove);
  window.removeEventListener('pointerup', endMarquee);
  window.removeEventListener('pointercancel', endMarquee);
}

function openContextMenu(event, entry) {
  event.preventDefault();
  if (!selected.has(entry.path)) {
    selected.clear();
    selected.add(entry.path);
  }
  contextMenu.value = { x: event.clientX, y: event.clientY, entry };
}

function onBodyContextMenu(event) {
  if (event.target.closest('.file-card, .file-list__row')) return;
  openBackgroundContext(event);
}

function openBackgroundContext(event) {
  event.preventDefault();
  contextMenu.value = { x: event.clientX, y: event.clientY, entry: null };
}

async function handleContextAction(action) {
  const entry = contextMenu.value?.entry;
  contextMenu.value = null;
  switch (action) {
    case 'open': openSelected(); break;
    case 'download': downloadSelected(); break;
    case 'edit': openEditorSelected(); break;
    case 'compress': compressSelected(); break;
    case 'compress-encrypted': requestEncryptedCompress(); break;
    case 'extract-encrypted': requestEncryptedExtract(entry); break;
    case 'extract-here': extractEntry(entry, 'here'); break;
    case 'extract-folder': extractEntry(entry, 'subfolder'); break;
    case 'rename': renameSelected(); break;
    case 'copy': copySelected(); break;
    case 'cut': cutSelected(); break;
    case 'paste-ignore': paste('ignore'); break;
    case 'paste-overwrite': paste('overwrite'); break;
    case 'delete': deleteSelected(); break;
    case 'chmod': chmodSelected(); break;
    case 'properties': if (entry) propertiesTarget.value = entry; break;
    case 'favorite': toggleFavorite(entry); break;
    case 'new-folder': newFolder(); break;
    case 'new-file': newFile(); break;
    case 'refresh': refresh(); break;
  }
}

function openSelected() {
  if (selectedEntries.value.length !== 1) return;
  openEntry(selectedEntries.value[0]);
}

function downloadSelected() {
  if (selectedEntries.value.length !== 1 || selectedEntries.value[0].type !== 'file') {
    ui.warning('Sélectionnez un seul fichier à télécharger.');
    return;
  }
  window.location.href = fileUrl(rootId.value, selectedEntries.value[0].path, false);
}

function openEditorSelected() {
  openEditor(selectedEntries.value);
}

function openEditor(entries) {
  const textFiles = entries.filter((entry) => entry.type === 'file');
  if (textFiles.length === 0) {
    ui.warning('Sélectionnez au moins un fichier à modifier.');
    return;
  }
  const existing = new Set(editorEntries.value.map((entry) => entry.path));
  const incoming = textFiles.filter((entry) => !existing.has(entry.path));
  if (incoming.length === 0) return;
  if (editorEntries.value.length + incoming.length > 12) {
    ui.warning('L’éditeur est limité à 12 onglets à la fois.');
  }
  editorEntries.value = [...editorEntries.value, ...incoming].slice(0, 12);
  contextMenu.value = null;
}

function onEditorTabClosed(path) {
  editorEntries.value = editorEntries.value.filter((entry) => entry.path !== path);
}

async function onEditorSaved() {
  if (rootId.value !== null) {
    await open(rootId.value, path.value, false);
  }
}

async function compressSelected() {
  if (files.readOnly || selectedEntries.value.length === 0) return;
  const defaultName = selectedEntries.value.length === 1
    ? `${selectedEntries.value[0].name.replace(/\.[^.]+$/, '')}.zip`
    : 'archive.zip';
  const name = await ui.askInput('Compresser', 'Nom de l’archive', defaultName);
  if (!name) return;
  try {
    await files.zip(rootId.value, selectedEntries.value.map((entry) => entry.path), name, path.value);
    await reload();
    ui.toast('Archive créée.');
  } catch (error) {
    ui.error(error?.message || 'La création de l’archive a échoué.');
  }
}

async function requestEncryptedCompress() {
  if (files.readOnly || selectedEntries.value.length === 0) return;
  const defaultName = selectedEntries.value.length === 1
    ? `${selectedEntries.value[0].name.replace(/\.[^.]+$/, '')}.zip`
    : 'archive.zip';
  const name = await ui.askInput('Compresser avec cryptage', 'Nom de l’archive', defaultName);
  if (!name) return;
  passwordError.value = '';
  passwordPrompt.value = {
    kind: 'compress',
    name,
    paths: selectedEntries.value.map((entry) => entry.path),
    title: 'Mot de passe de l’archive',
    message: 'Choisissez le mot de passe qui protégera cette archive ZIP AES-256.',
    confirmLabel: 'Créer l’archive',
    confirm: true,
  };
}

async function requestEncryptedExtract(entry = null) {
  const target = entry ?? (selectedEntries.value.length === 1 ? selectedEntries.value[0] : null);
  if (!target || target.type !== 'file' || !target.name.toLowerCase().endsWith('.zip')) {
    ui.warning('Sélectionnez une archive ZIP à extraire.');
    return;
  }
  passwordError.value = '';
  passwordPrompt.value = {
    kind: 'extract',
    entry: target,
    title: 'Archive cryptée',
    message: 'Saisissez le mot de passe de cette archive pour l’extraire ici.',
    confirmLabel: 'Extraire',
    confirm: false,
  };
}

async function submitPassword(password) {
  if (!passwordPrompt.value || passwordSaving.value) return;
  passwordSaving.value = true;
  passwordError.value = '';
  try {
    if (passwordPrompt.value.kind === 'compress') {
      await files.zip(rootId.value, passwordPrompt.value.paths, passwordPrompt.value.name, path.value, password);
      await reload();
      ui.toast('Archive chiffrée créée.');
    } else {
      await files.unzip(rootId.value, passwordPrompt.value.entry.path, '', 'here', password);
      await reload();
      ui.toast('Archive chiffrée extraite.');
    }
    passwordPrompt.value = null;
  } catch (error) {
    passwordError.value = error?.message || 'Le mot de passe est incorrect ou l’opération a échoué.';
  } finally {
    passwordSaving.value = false;
  }
}

function closePasswordPrompt() {
  if (passwordSaving.value) return;
  passwordPrompt.value = null;
  passwordError.value = '';
}

async function extractEntry(entry = null, mode = 'subfolder') {
  const target = entry ?? (selectedEntries.value.length === 1 ? selectedEntries.value[0] : null);
  if (!target || target.type !== 'file' || !target.name.toLowerCase().endsWith('.zip')) {
    ui.warning('Sélectionnez une archive ZIP à extraire.');
    return;
  }
  try {
    await files.unzip(rootId.value, target.path, '', mode);
    await reload();
    ui.toast(mode === 'here' ? 'Archive extraite ici.' : 'Archive extraite dans un dossier du même nom.');
  } catch (error) {
    ui.error(error?.message || 'L’extraction de l’archive a échoué.');
  }
}

async function renameSelected() {
  if (selectedEntries.value.length !== 1) return;
  const entry = selectedEntries.value[0];
  const name = await ui.askInput('Renommer', 'Nouveau nom', entry.name);
  if (!name || name === entry.name) return;
  try {
    await files.rename(rootId.value, entry.path, name);
    await reload();
    ui.toast('Élément renommé.');
  } catch (error) {
    ui.error(error?.message || 'Le renommage a échoué.');
  }
}

function copySelected() {
  if (selectedEntries.value.length === 0) return;
  files.setClipboard('copy', rootId.value, selectedEntries.value.map((entry) => entry.path));
  ui.toast('Sélection copiée.');
}

function cutSelected() {
  if (files.readOnly || selectedEntries.value.length === 0) return;
  files.setClipboard('cut', rootId.value, selectedEntries.value.map((entry) => entry.path));
  ui.toast('Sélection coupée.');
}

async function paste(conflict = 'ignore') {
  if (files.readOnly || !files.clipboard) return;
  try {
    const result = await files.paste(rootId.value, path.value, conflict);
    await reload();
    const skipped = Number(result?.skipped ?? 0);
    const failed = Number(result?.failed ?? 0);
    if (failed > 0) ui.warning(`${failed} élément(s) n’ont pas pu être collés.`);
    else if (skipped > 0) ui.warning(`${skipped} élément(s) existent déjà et ont été ignorés. Utilisez « Coller en écrasant » pour les remplacer.`);
    else ui.toast(conflict === 'overwrite' ? 'Collage avec écrasement effectué.' : 'Collage effectué.');
  } catch (error) {
    ui.error(error?.message || 'Le collage a échoué.');
  }
}

async function deleteSelected() {
  if (files.readOnly || selectedEntries.value.length === 0) return;
  const count = selectedEntries.value.length;
  const names = selectedEntries.value.slice(0, 4).map((entry) => entry.name).join(', ');
  const confirmed = await ui.confirm(
    `Supprimer définitivement ${count} élément${count > 1 ? 's' : ''} ?\n${names}${count > 4 ? '…' : ''}`,
    { title: 'Suppression définitive', confirmLabel: 'Supprimer', variant: 'danger' },
  );
  if (!confirmed) return;
  try {
    const result = await files.delete(rootId.value, selectedEntries.value.map((entry) => entry.path));
    await reload();
    if (result.failed > 0) ui.warning(`${result.failed} élément(s) n’ont pas pu être supprimés.`);
    else ui.toast('Suppression effectuée.');
  } catch (error) {
    ui.error(error?.message || 'La suppression a échoué.');
  }
}

function chmodSelected() {
  if (files.readOnly || selectedEntries.value.length !== 1) return;
  chmodTarget.value = selectedEntries.value[0];
  chmodError.value = '';
}

function propertiesSelected() {
  if (selectedEntries.value.length !== 1) return;
  propertiesTarget.value = selectedEntries.value[0];
}

function closeChmod() {
  if (chmodSaving.value) return;
  chmodTarget.value = null;
  chmodError.value = '';
}

async function submitChmod({ mode, recursive }) {
  if (!chmodTarget.value) return;
  chmodSaving.value = true;
  chmodError.value = '';
  try {
    await files.chmod(rootId.value, chmodTarget.value.path, mode, recursive);
    chmodTarget.value = null;
    await reload();
    ui.toast('Permissions modifiées.');
  } catch (error) {
    chmodError.value = error?.message || 'La modification des permissions a échoué.';
  } finally {
    chmodSaving.value = false;
  }
}

async function newFolder() {
  if (files.readOnly) return;
  const name = await ui.askInput('Nouveau dossier', 'Nom du dossier', 'nouveau-dossier');
  if (!name) return;
  try {
    await files.create(rootId.value, path.value, name, 'dir');
    await reload();
    ui.toast('Dossier créé.');
  } catch (error) {
    ui.error(error?.message || 'Le dossier n’a pas pu être créé.');
  }
}

async function newFile() {
  if (files.readOnly) return;
  const name = await ui.askInput('Nouveau fichier', 'Nom du fichier', 'nouveau-fichier.txt');
  if (!name) return;
  try {
    await files.create(rootId.value, path.value, name, 'file');
    await reload();
    ui.toast('Fichier créé.');
  } catch (error) {
    ui.error(error?.message || 'Le fichier n’a pas pu être créé.');
  }
}

function isFavoriteFor(entry) {
  const kind = entry.type === 'dir' ? 'dir' : 'file';
  return files.favorites.some((favorite) => favorite.root === rootId.value && favorite.path === entry.path && favorite.kind === kind);
}

async function toggleFavorite(entry = null) {
  const target = entry ?? (selectedEntries.value.length === 1 ? selectedEntries.value[0] : null);
  if (!target) return;
  try {
    if (isFavoriteFor(target)) {
      await files.removeFavorite(rootId.value, target.path);
      ui.toast('Favori retiré.');
    } else {
      await files.addFavorite(target.type === 'dir' ? 'dir' : 'file', rootId.value, target.path, target.name);
      ui.toast('Favori ajouté.');
    }
  } catch (error) {
    ui.error(error?.message || 'Le favori n’a pas pu être modifié.');
  }
}

function favoriteSelectedEntry() {
  if (selectedEntries.value.length === 1) toggleFavorite(selectedEntries.value[0]);
}

async function up() {
  if (path.value === '') return;
  const parts = path.value.split('/');
  parts.pop();
  await open(rootId.value, parts.join('/'));
}

async function refresh() {
  if (rootId.value === null) return;
  await files.loadTree(rootId.value, '').catch(() => {});
  await open(rootId.value, path.value, false);
}

async function reload() {
  window.localStorage.setItem('wm.files.hidden', showHidden.value ? '1' : '0');
  window.localStorage.setItem('wm.files.sort', sort.value);
  window.localStorage.setItem('wm.files.direction', direction.value);
  if (rootId.value === null) return;
  files.tree = {};
  tree.value = files.tree;
  await open(rootId.value, path.value, false);
}

async function toggleDirection() {
  direction.value = direction.value === 'asc' ? 'desc' : 'asc';
  await reload();
}

function setViewMode(mode) {
  viewMode.value = mode;
  window.localStorage.setItem('wm.files.view', mode);
}

async function toggleFolder(entry) {
  if (expanded.has(entry.path)) {
    expanded.delete(entry.path);
    return;
  }
  expanded.add(entry.path);
  try {
    await files.loadTree(rootId.value, entry.path);
    tree.value = files.tree;
  } catch (error) {
    expanded.delete(entry.path);
    ui.error(error?.message || 'Le sous-dossier n’a pas pu être chargé.');
  }
}

async function goPage(delta) {
  const target = page.value + delta;
  if (target < 1 || target > maxPage.value) return;
  await open(rootId.value, path.value, false, target, false);
}

async function showAllEntries() {
  await open(rootId.value, path.value, false, 1, true);
}

async function paginate() {
  await open(rootId.value, path.value, false, 1, false);
}

function clampSidebarWidth(value) {
  return Math.max(200, Math.min(560, value));
}

function startResize(event) {
  if (event.button !== 0) return;
  resizeStartX = event.clientX;
  resizeStartWidth = sidebarWidth.value;
  document.body.classList.add('is-resizing');
  window.addEventListener('pointermove', onResizeMove);
  window.addEventListener('pointerup', endResize, { once: true });
  window.addEventListener('pointercancel', endResize, { once: true });
}

function onResizeMove(event) {
  sidebarWidth.value = clampSidebarWidth(resizeStartWidth + event.clientX - resizeStartX);
}

function endResize() {
  stopResize();
  window.localStorage.setItem('wm.files.sidebar-width', String(sidebarWidth.value));
}

function stopResize() {
  document.body.classList.remove('is-resizing');
  window.removeEventListener('pointermove', onResizeMove);
  window.removeEventListener('pointerup', endResize);
  window.removeEventListener('pointercancel', endResize);
}

function resetSidebarWidth() {
  sidebarWidth.value = 280;
  window.localStorage.setItem('wm.files.sidebar-width', '280');
}

function onResizeKeydown(event) {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  if (event.key === 'Home') sidebarWidth.value = 200;
  else if (event.key === 'End') sidebarWidth.value = 560;
  else sidebarWidth.value = clampSidebarWidth(sidebarWidth.value + (event.key === 'ArrowRight' ? 20 : -20));
  window.localStorage.setItem('wm.files.sidebar-width', String(sidebarWidth.value));
}

function isUsefulDropTarget(destination) {
  if (!internalDrag.value) return true;
  if (dragPaths.value.length === 0) return false;
  if (destination === path.value) return false;
  return dragPaths.value.every((source) => destination !== source && !destination.startsWith(source + '/'));
}

function setDropTarget(root, path) {
  if (!isUsefulDropTarget(path)) {
    clearDropTarget(root, null);
    backgroundDrop.value = false;
    return;
  }
  dropTargetRoot.value = root;
  dropTargetPath.value = path;
  backgroundDrop.value = false;
}

function clearDropTarget(root, path) {
  if (dropTargetRoot.value === root && (path === null || dropTargetPath.value === path)) {
    dropTargetRoot.value = null;
    dropTargetPath.value = null;
  }
}

function onCentralDragOver(event) {
  if (!internalDrag.value) return;
  if (event.target.closest('.file-card, .file-list__row')) {
    backgroundDrop.value = false;
    return;
  }
  if (!isUsefulDropTarget(path.value)) {
    backgroundDrop.value = false;
    clearDropTarget(rootId.value, null);
    return;
  }
  setDropTarget(rootId.value, path.value);
  backgroundDrop.value = true;
}

function onCentralDragLeave(event) {
  if (event.relatedTarget && event.currentTarget?.contains(event.relatedTarget)) return;
  backgroundDrop.value = false;
  if (dropTargetPath.value === path.value) {
    dropTargetRoot.value = null;
    dropTargetPath.value = null;
  }
}

function startDrag(event, entry) {
  if (files.readOnly) return;
  if (!selected.has(entry.path)) {
    selected.clear();
    selected.add(entry.path);
  }
  internalDrag.value = true;
  dragPaths.value = [...selected];
  dropTargetRoot.value = null;
  dropTargetPath.value = null;
  backgroundDrop.value = false;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', dragPaths.value.join('\n'));
}

function endDrag() {
  internalDrag.value = false;
  dragPaths.value = [];
  dropTargetRoot.value = null;
  dropTargetPath.value = null;
  backgroundDrop.value = false;
}

async function dropOnEntry(event, entry) {
  dropTargetRoot.value = null;
  dropTargetPath.value = null;
  backgroundDrop.value = false;
  if (internalDrag.value) {
    if (entry.type === 'dir' && isUsefulDropTarget(entry.path)) await movePaths(entry.path);
    return;
  }
  const dropped = await collectDroppedEntries(event.dataTransfer);
  if (dropped.length > 0) startUpload(dropped, entry.type === 'dir' ? entry.path : path.value);
}

async function dropOnFolder(event, destination) {
  dropTargetRoot.value = null;
  dropTargetPath.value = null;
  backgroundDrop.value = false;
  if (internalDrag.value) {
    if (isUsefulDropTarget(destination)) await movePaths(destination);
    return;
  }
  const dropped = await collectDroppedEntries(event.dataTransfer);
  if (dropped.length > 0) startUpload(dropped, destination);
}

async function dropOnRoot(event, root) {
  dropTargetRoot.value = null;
  dropTargetPath.value = null;
  backgroundDrop.value = false;
  if (internalDrag.value) {
    if (isUsefulDropTarget('')) await movePaths('');
    return;
  }
  const dropped = await collectDroppedEntries(event.dataTransfer);
  if (dropped.length > 0) startUpload(dropped, '');
}

async function dropOnTree(entry) {
  dropTargetRoot.value = null;
  dropTargetPath.value = null;
  backgroundDrop.value = false;
  if (internalDrag.value && isUsefulDropTarget(entry.path)) await movePaths(entry.path);
}

async function movePaths(destination) {
  if (dragPaths.value.length === 0) return;
  if (dragPaths.value.some((path) => destination === path || destination.startsWith(path + '/'))) {
    dragPaths.value = [];
    internalDrag.value = false;
    ui.warning('Impossible de déplacer un élément dans un dossier sélectionné (ou dans son propre contenu).');
    return;
  }
  try {
    const result = await files.move(rootId.value, dragPaths.value, destination);
    await reload();
    if (result.failed > 0) ui.warning(`${result.failed} élément(s) n’ont pas pu être déplacés.`);
    else ui.toast('Déplacement effectué.');
  } catch (error) {
    ui.error(error?.message || 'Le déplacement a échoué.');
  } finally {
    dragPaths.value = [];
    internalDrag.value = false;
  }
}

function onExternalDragOver(event) {
  if (internalDrag.value) return;
  if (event.dataTransfer?.types?.includes('Files')) {
    event.preventDefault();
    externalDragOver.value = true;
  }
}

function onExternalDragLeave(event) {
  if (event.relatedTarget && event.currentTarget?.contains(event.relatedTarget)) return;
  externalDragOver.value = false;
}

async function onExternalDrop(event) {
  externalDragOver.value = false;
  if (internalDrag.value) return;
  event.preventDefault();
  const dropped = await collectDroppedEntries(event.dataTransfer);
  if (dropped.length > 0) startUpload(dropped, path.value);
}

async function collectDroppedEntries(dataTransfer) {
  const items = dataTransfer?.items;
  if (items && items.length > 0 && typeof items[0].webkitGetAsEntry === 'function') {
    const result = [];
    for (const item of items) {
      const entry = item.webkitGetAsEntry?.();
      if (entry) await walkEntry(entry, '', result);
    }
    if (result.length > 0) return result;
  }
  return Array.from(dataTransfer?.files ?? []).map((file) => ({ file, relativePath: '' }));
}

async function walkEntry(entry, prefix, result) {
  if (entry.isFile) {
    const file = await new Promise((resolve) => entry.file(resolve));
    result.push({ file, relativePath: prefix + file.name });
    return;
  }
  if (!entry.isDirectory) return;
  const reader = entry.createReader();
  let batch = [];
  do {
    batch = await new Promise((resolve) => reader.readEntries(resolve));
    for (const child of batch) {
      await walkEntry(child, prefix + entry.name + '/', result);
    }
  } while (batch.length > 0);
}

function startUpload(items, basePath = path.value) {
  if (items.length === 0) return;
  uploadBasePath.value = basePath;
  uploadItems.value = items;
}

function onFileInput(event) {
  const selectedFiles = Array.from(event.target.files ?? []);
  event.target.value = '';
  startUpload(selectedFiles.map((file) => ({ file, relativePath: '' })));
}

function onFolderInput(event) {
  const selectedFiles = Array.from(event.target.files ?? []);
  event.target.value = '';
  startUpload(selectedFiles.map((file) => ({ file, relativePath: file.webkitRelativePath || file.name })));
}

async function onUploadDone() {
  await reload();
}

function onKeydown(event) {
  const target = event.target;
  if (target instanceof HTMLElement && (target.matches('input, textarea, select') || target.isContentEditable)) return;
  const modifier = event.ctrlKey || event.metaKey;
  if (event.key === 'Escape') {
    contextMenu.value = null;
    clearSelection();
    return;
  }
  if (modifier && event.key.toLowerCase() === 'a') { event.preventDefault(); selected.clear(); files.entries.forEach((entry) => selected.add(entry.path)); anchorIndex.value = 0; return; }
  if (modifier && event.key.toLowerCase() === 'c') { event.preventDefault(); copySelected(); return; }
  if (modifier && event.key.toLowerCase() === 'x') { event.preventDefault(); cutSelected(); return; }
  if (modifier && event.key.toLowerCase() === 'v') { event.preventDefault(); paste('ignore'); return; }
  if (event.key === 'Delete') { event.preventDefault(); deleteSelected(); return; }
  if (event.key === 'F2') { event.preventDefault(); renameSelected(); return; }
  if (event.key === 'Enter') { event.preventDefault(); openSelected(); }
}
</script>
