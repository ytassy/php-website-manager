<template>
  <Teleport to="body">
    <div :class="['editor-backdrop', { 'editor-backdrop--dragging': dragging || resizing }]">
      <section
        ref="windowElement"
        :class="['editor-window', { 'editor-window--maximized': maximized }]"
        :style="windowStyle"
        aria-label="Éditeur de fichiers"
        @keydown="onKeydown"
      >
        <header class="editor-window__titlebar" @pointerdown="startDrag" @dblclick="toggleMaximize">
          <div class="editor-window__title">
            <i class="bi bi-code-square" aria-hidden="true" />
            <span>Éditeur</span>
            <span class="editor-window__count">{{ tabs.length }} fichier{{ tabs.length > 1 ? 's' : '' }}</span>
          </div>
          <div class="editor-window__controls">
            <button type="button" class="editor-window__control" :title="maximized ? 'Restaurer' : 'Agrandir'" @pointerdown.stop @click.stop="toggleMaximize">
              <i :class="maximized ? 'bi bi-fullscreen-exit' : 'bi bi-fullscreen'" aria-hidden="true" />
            </button>
            <button type="button" class="editor-window__control editor-window__control--close" title="Fermer" @pointerdown.stop @click.stop="requestClose">
              <i class="bi bi-x-lg" aria-hidden="true" />
            </button>
          </div>
        </header>

        <div class="editor-tabs">
          <button
            v-for="tab in tabs"
            :key="tab.id"
            type="button"
            :class="['editor-tab', { 'is-active': tab.id === activeId }]"
            @click="activate(tab.id)"
          >
            <i :class="['bi', tabIcon(tab)]" aria-hidden="true" />
            <span class="editor-tab__name" :title="tab.path">{{ tab.name }}</span>
            <span v-if="tab.dirty" class="editor-tab__dirty" aria-label="Modifié">●</span>
            <span class="editor-tab__close" role="button" tabindex="0" title="Fermer l’onglet" @click.stop="closeTab(tab.id)" @keydown.enter.stop="closeTab(tab.id)">×</span>
          </button>
        </div>

        <div class="editor-toolbar">
          <button type="button" class="btn btn-sm btn-primary" :disabled="!activeTab || !activeTab.editable || activeTab.loading || saving" @click="saveActive">
            <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true" />
            <i v-else class="bi bi-save" aria-hidden="true" />
            Enregistrer
          </button>
          <button type="button" class="btn btn-sm btn-outline-secondary" title="Annuler" @click="undoActive"><i class="bi bi-arrow-counterclockwise" aria-hidden="true" /></button>
          <button type="button" class="btn btn-sm btn-outline-secondary" title="Rétablir" @click="redoActive"><i class="bi bi-arrow-clockwise" aria-hidden="true" /></button>
          <button type="button" class="btn btn-sm btn-outline-secondary" title="Rechercher" @click="openSearch"><i class="bi bi-search" aria-hidden="true" /></button>
          <button type="button" class="btn btn-sm" :class="wrap ? 'btn-primary' : 'btn-outline-secondary'" title="Retour à la ligne" @click="toggleWrap"><i class="bi bi-text-wrap" aria-hidden="true" /></button>
          <select v-model="eol" class="form-select form-select-sm editor-eol" :disabled="!activeTab || activeTab.loading" @change="setEol">
            <option value="LF">LF</option>
            <option value="CRLF">CRLF</option>
          </select>
          <span class="editor-toolbar__spacer" />
          <span v-if="message" class="editor-message" :class="{ 'text-danger': messageIsError }">{{ message }}</span>
          <button type="button" class="btn btn-sm btn-outline-secondary" title="Recharger le fichier" :disabled="!activeTab || activeTab.loading" @click="reloadActive">
            <i class="bi bi-arrow-repeat" aria-hidden="true" />
          </button>
        </div>

        <div class="editor-body">
          <div v-if="!activeTab" class="editor-empty">Aucun fichier ouvert.</div>
          <div v-else-if="activeTab.loading" class="editor-empty">
            <div class="spinner-border spinner-border-sm text-primary" role="status" aria-hidden="true" />
            Chargement…
          </div>
          <div v-else-if="activeTab.error" class="editor-empty text-danger">{{ activeTab.error }}</div>
          <div v-else ref="editorHost" class="editor-code" />
        </div>

        <footer class="editor-statusbar">
          <span v-if="activeTab">{{ activeTab.path }}</span>
          <span class="editor-statusbar__spacer" />
          <span>Ln {{ cursor.line }}, Col {{ cursor.column }}</span>
          <span>{{ activeTab?.language ?? '—' }}</span>
          <span>UTF-8</span>
          <span>{{ eol }}</span>
          <span v-if="activeTab && !activeTab.editable" class="text-warning">lecture seule</span>
        </footer>

        <template v-if="!maximized">
          <div class="editor-resize-handle editor-resize-handle--n" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'n')" />
          <div class="editor-resize-handle editor-resize-handle--s" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 's')" />
          <div class="editor-resize-handle editor-resize-handle--e" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'e')" />
          <div class="editor-resize-handle editor-resize-handle--w" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'w')" />
          <div class="editor-resize-handle editor-resize-handle--ne" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'ne')" />
          <div class="editor-resize-handle editor-resize-handle--nw" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'nw')" />
          <div class="editor-resize-handle editor-resize-handle--se" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'se')" />
          <div class="editor-resize-handle editor-resize-handle--sw" title="Redimensionner" @pointerdown.stop.prevent="startResize($event, 'sw')" />
        </template>
      </section>
    </div>
  </Teleport>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { basicSetup } from 'codemirror';
import { EditorView, keymap } from '@codemirror/view';
import { EditorState } from '@codemirror/state';
import { indentWithTab, redo, undo } from '@codemirror/commands';
import { openSearchPanel } from '@codemirror/search';
import { php } from '@codemirror/lang-php';
import { html } from '@codemirror/lang-html';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { json } from '@codemirror/lang-json';
import { markdown } from '@codemirror/lang-markdown';
import { sql } from '@codemirror/lang-sql';
import { useFilesStore } from '../stores/files.js';
import { useUiStore } from '../stores/ui.js';

const props = defineProps({
  root: { type: String, required: true },
  entries: { type: Array, required: true },
});
const emit = defineEmits(['close', 'saved', 'tab-closed']);
const files = useFilesStore();
const ui = useUiStore();

const windowElement = ref(null);
const editorHost = ref(null);
const tabs = reactive([]);
const activeId = ref(null);
const saving = ref(false);
const message = ref('');
const messageIsError = ref(false);
const wrap = ref(false);
const eol = ref('LF');
const cursor = reactive({ line: 1, column: 1 });
const maximized = ref(false);
const dragging = ref(false);
const resizing = ref(false);
const geometry = reactive({ left: 80, top: 60, width: 1000, height: 700 });
const states = new Map();
// Position de défilement par onglet : l'état CodeMirror ne la contient pas et
// la vue est recréée à chaque changement d'onglet.
const scrollSnapshots = new Map();
let view = null;
let dragOffsetX = 0;
let dragOffsetY = 0;
let resizeStartX = 0;
let resizeStartY = 0;
let resizeStartWidth = 0;
let resizeStartHeight = 0;
let resizeStartLeft = 0;
let resizeStartTop = 0;
let resizeDirection = 'se';
let previousGeometry = null;
let dirtyPromptOpen = false;

const windowStyle = computed(() => ({
  left: `${geometry.left}px`,
  top: `${geometry.top}px`,
  width: `${geometry.width}px`,
  height: `${geometry.height}px`,
}));
const activeTab = computed(() => tabs.find((tab) => tab.id === activeId.value) ?? null);

const lightTheme = EditorView.theme({
  '&': { height: '100%', fontSize: '13px', backgroundColor: '#fff' },
  '.cm-scroller': { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace', overflow: 'auto' },
  '.cm-content': { minHeight: '100%' },
  '.cm-gutters': { backgroundColor: '#f8f9ff', color: '#8990b3', border: 'none' },
  '&.cm-focused': { outline: 'none' },
  // CodeMirror peint sa couche de sélection sous le contenu (z-index -1) : un
  // fond opaque sur la ligne active masquerait la sélection tant qu'elle tient
  // sur cette seule ligne. La teinte translucide ci-dessous donne le même rendu
  // qu'un fond opaque #f5f7ff sur blanc, tout en laissant voir la sélection.
  '.cm-activeLine': { backgroundColor: 'rgba(235, 239, 255, 0.5)' },
  '.cm-activeLineGutter': { backgroundColor: '#eef1ff' },
  '.cm-selectionBackground': { backgroundColor: '#c5cdf0' },
  '&.cm-focused > .cm-scroller > .cm-selectionLayer .cm-selectionBackground': { backgroundColor: '#c5cdf0' },
});

onMounted(async () => {
  initializeGeometry();
  window.addEventListener('resize', onWindowResize);
  window.addEventListener('keydown', onGlobalKeydown);
  for (const entry of props.entries.filter((item) => item.type === 'file').slice(0, 12)) {
    tabs.push(reactive({
      id: entry.path,
      path: entry.path,
      name: entry.name,
      content: '',
      savedContent: '',
      hash: '',
      eol: 'LF',
      language: 'Texte',
      editable: false,
      loading: true,
      error: '',
      dirty: false,
    }));
  }
  if (tabs.length === 0) {
    message.value = 'Aucun fichier texte à ouvrir.';
    messageIsError.value = true;
    return;
  }
  activeId.value = tabs[0].id;
  await Promise.all(tabs.map(loadTab));
  await nextTick();
  renderActive();
  // eslint-disable-next-line no-unused-expressions
  view?.focus();
});

onBeforeUnmount(() => {
  stopDrag();
  stopResize();
  window.removeEventListener('resize', onWindowResize);
  window.removeEventListener('keydown', onGlobalKeydown);
  view?.destroy();
});

watch(activeId, async () => {
  await nextTick();
  renderActive();
});

watch(() => props.entries, async (entries) => {
  await addEntries(entries);
});

async function addEntries(entries) {
  const existing = new Set(tabs.map((tab) => tab.id));
  const incoming = entries
    .filter((entry) => entry.type === 'file' && !existing.has(entry.path))
    .slice(0, Math.max(0, 12 - tabs.length));
  if (incoming.length === 0) return;
  rememberViewState();
  const added = [];
  for (const entry of incoming) {
    const tab = reactive({
      id: entry.path,
      path: entry.path,
      name: entry.name,
      content: '',
      savedContent: '',
      hash: '',
      eol: 'LF',
      language: 'Texte',
      editable: false,
      loading: true,
      error: '',
      dirty: false,
    });
    tabs.push(tab);
    added.push(tab);
  }
  await Promise.all(added.map(loadTab));
  if (added.length > 0) activeId.value = added[added.length - 1].id;
}

async function loadTab(tab) {
  try {
    const data = await files.read(props.root, tab.path, true);
    if (data.binary) {
      throw new Error('Ce fichier est binaire ou n’est pas en UTF-8.');
    }
    tab.content = String(data.content ?? '').replaceAll('\r\n', '\n').replaceAll('\r', '\n');
    tab.savedContent = tab.content;
    tab.hash = data.hash;
    tab.eol = data.eol === 'CRLF' ? 'CRLF' : 'LF';
    tab.language = data.language || 'Texte';
    tab.editable = data.editable === true;
    tab.dirty = false;
    tab.loading = false;
    if (tab.id === activeId.value) eol.value = tab.eol;
  } catch (error) {
    tab.loading = false;
    tab.error = error?.message || 'Lecture impossible.';
  }
}

function renderActive() {
  const tab = activeTab.value;
  if (!tab || tab.loading || tab.error || !editorHost.value) return;
  if (view) {
    view.destroy();
    view = null;
  }
  editorHost.value.innerHTML = '';
  const state = states.get(tab.id) ?? createState(tab);
  view = new EditorView({ state, parent: editorHost.value, scrollTo: scrollSnapshots.get(tab.id) });
  eol.value = tab.eol;
  updateCursor();
  view.focus();
}

/** Mémorise l'état et la position de défilement de l'onglet actif. */
function rememberViewState() {
  if (!view || !activeTab.value) return;
  states.set(activeTab.value.id, view.state);
  scrollSnapshots.set(activeTab.value.id, view.scrollSnapshot());
}

function createState(tab) {
  return EditorState.create({
    doc: tab.content,
    extensions: [
      basicSetup,
      keymap.of([indentWithTab]),
      languageExtension(tab.language),
      lightTheme,
      EditorView.updateListener.of((update) => {
        if (update.docChanged) {
          tab.content = update.state.doc.toString();
          tab.dirty = tab.content !== tab.savedContent;
        }
        if (update.selectionSet || update.docChanged) {
          updateCursor();
        }
      }),
      wrap.value ? EditorView.lineWrapping : [],
    ],
  });
}

function languageExtension(language) {
  return {
    PHP: php(),
    HTML: html(),
    CSS: css(),
    SCSS: css(),
    JavaScript: javascript(),
    JSON: json(),
    Markdown: markdown(),
    SQL: sql(),
  }[language] ?? [];
}

function updateCursor() {
  if (!view) return;
  const head = view.state.selection.main.head;
  const line = view.state.doc.lineAt(head);
  cursor.line = line.number;
  cursor.column = head - line.from + 1;
}

function activate(id) {
  if (id === activeId.value) return;
  rememberViewState();
  activeId.value = id;
}

async function saveActive() {
  const tab = activeTab.value;
  if (!tab || !tab.editable || saving.value || !view) return;
  saving.value = true;
  message.value = '';
  messageIsError.value = false;
  try {
    const content = view.state.doc.toString();
    const data = await files.save(props.root, tab.path, content, tab.hash, tab.eol);
    tab.hash = data.hash;
    tab.savedContent = content;
    tab.content = content;
    tab.dirty = false;
    tab.eol = data.eol;
    eol.value = data.eol;
    message.value = 'Enregistré.';
    emit('saved', tab.path);
  } catch (error) {
    message.value = error?.message || 'Enregistrement impossible.';
    messageIsError.value = true;
  } finally {
    saving.value = false;
  }
}

async function reloadActive() {
  const tab = activeTab.value;
  if (!tab) return;
  states.delete(tab.id);
  scrollSnapshots.delete(tab.id);
  tab.loading = true;
  tab.error = '';
  await loadTab(tab);
  await nextTick();
  renderActive();
  message.value = 'Fichier rechargé.';
  messageIsError.value = false;
}

function setEol() {
  if (!activeTab.value) return;
  activeTab.value.eol = eol.value;
  activeTab.value.dirty = true;
}

function undoActive() {
  if (view) undo(view);
}

function redoActive() {
  if (view) redo(view);
}

function openSearch() {
  if (view) openSearchPanel(view);
}

function toggleWrap() {
  wrap.value = !wrap.value;
  // Recreate the active state to apply/remove the wrapping extension cleanly.
  if (view && activeTab.value) {
    scrollSnapshots.set(activeTab.value.id, view.scrollSnapshot());
    states.delete(activeTab.value.id);
    view.destroy();
    view = null;
    renderActive();
  }
}

async function closeTab(id) {
  const tab = tabs.find((item) => item.id === id);
  if (!tab) return;
  if (tab.dirty) {
    if (dirtyPromptOpen) return;
    dirtyPromptOpen = true;
    const confirmed = await ui.confirm(`Fermer « ${tab.name} » sans enregistrer ?`, { title: 'Modifications non enregistrées', confirmLabel: 'Fermer', variant: 'danger' });
    dirtyPromptOpen = false;
    if (!confirmed) return;
  }
  const index = tabs.findIndex((item) => item.id === id);
  states.delete(id);
  scrollSnapshots.delete(id);
  tabs.splice(index, 1);
  emit('tab-closed', id);
  if (tabs.length === 0) {
    emit('close');
    return;
  }
  if (activeId.value === id) activeId.value = tabs[Math.max(0, index - 1)].id;
}

async function requestClose() {
  if (tabs.some((tab) => tab.dirty)) {
    if (dirtyPromptOpen) return;
    dirtyPromptOpen = true;
    const confirmed = await ui.confirm('Fermer l’éditeur sans enregistrer les modifications ?', { title: 'Modifications non enregistrées', confirmLabel: 'Fermer', variant: 'danger' });
    dirtyPromptOpen = false;
    if (!confirmed) return;
  }
  emit('close');
}

function initializeGeometry() {
  const width = Math.min(1100, Math.max(520, window.innerWidth - 40));
  const height = Math.min(760, Math.max(360, window.innerHeight - 40));
  geometry.width = width;
  geometry.height = height;
  geometry.left = Math.max(0, (window.innerWidth - width) / 2);
  geometry.top = Math.max(0, (window.innerHeight - height) / 2);
  previousGeometry = { ...geometry };
}

function startDrag(event) {
  if (event.button !== 0 || event.target.closest('button')) return;
  event.preventDefault();
  dragging.value = true;
  dragOffsetX = event.clientX - geometry.left;
  dragOffsetY = event.clientY - geometry.top;
  window.addEventListener('pointermove', onDragMove);
  window.addEventListener('pointerup', stopDrag, { once: true });
}

function onDragMove(event) {
  if (!dragging.value) return;
  geometry.left = Math.max(0, Math.min(window.innerWidth - geometry.width, event.clientX - dragOffsetX));
  geometry.top = Math.max(0, Math.min(window.innerHeight - geometry.height, event.clientY - dragOffsetY));
}

function stopDrag() {
  dragging.value = false;
  window.removeEventListener('pointermove', onDragMove);
  window.removeEventListener('pointerup', stopDrag);
}

function startResize(event, direction = 'se') {
  if (event.button !== 0 || maximized.value) return;
  resizing.value = true;
  resizeDirection = direction;
  resizeStartX = event.clientX;
  resizeStartY = event.clientY;
  resizeStartWidth = geometry.width;
  resizeStartHeight = geometry.height;
  resizeStartLeft = geometry.left;
  resizeStartTop = geometry.top;
  const cursors = {
    n: 'ns-resize', s: 'ns-resize', e: 'ew-resize', w: 'ew-resize',
    ne: 'nesw-resize', sw: 'nesw-resize', nw: 'nwse-resize', se: 'nwse-resize',
  };
  document.body.style.cursor = cursors[direction] ?? '';
  document.body.style.userSelect = 'none';
  window.addEventListener('pointermove', onResizeMove);
  window.addEventListener('pointerup', stopResize, { once: true });
}

function onResizeMove(event) {
  if (!resizing.value) return;
  const minWidth = 520;
  const minHeight = 360;
  const deltaX = event.clientX - resizeStartX;
  const deltaY = event.clientY - resizeStartY;

  if (resizeDirection.includes('e')) {
    const maxWidth = Math.max(minWidth, window.innerWidth - geometry.left);
    geometry.width = Math.max(minWidth, Math.min(maxWidth, resizeStartWidth + deltaX));
  }
  if (resizeDirection.includes('w')) {
    const right = Math.min(resizeStartLeft + resizeStartWidth, window.innerWidth);
    const left = Math.max(0, Math.min(resizeStartLeft + deltaX, right - minWidth));
    geometry.left = left;
    geometry.width = right - left;
  }
  if (resizeDirection.includes('s')) {
    const maxHeight = Math.max(minHeight, window.innerHeight - geometry.top);
    geometry.height = Math.max(minHeight, Math.min(maxHeight, resizeStartHeight + deltaY));
  }
  if (resizeDirection.includes('n')) {
    const bottom = Math.min(resizeStartTop + resizeStartHeight, window.innerHeight);
    const top = Math.max(0, Math.min(resizeStartTop + deltaY, bottom - minHeight));
    geometry.top = top;
    geometry.height = bottom - top;
  }
}

function stopResize() {
  resizing.value = false;
  document.body.style.cursor = '';
  document.body.style.userSelect = '';
  window.removeEventListener('pointermove', onResizeMove);
  window.removeEventListener('pointerup', stopResize);
}

function toggleMaximize() {
  if (!maximized.value) {
    previousGeometry = { ...geometry };
    maximized.value = true;
    geometry.left = 0;
    geometry.top = 0;
    geometry.width = window.innerWidth;
    geometry.height = window.innerHeight;
  } else {
    maximized.value = false;
    if (previousGeometry) Object.assign(geometry, previousGeometry);
  }
  nextTick(() => view?.requestMeasure());
}

function onWindowResize() {
  if (maximized.value) {
    geometry.width = window.innerWidth;
    geometry.height = window.innerHeight;
  } else {
    geometry.left = Math.max(0, Math.min(geometry.left, window.innerWidth - 160));
    geometry.top = Math.max(0, Math.min(geometry.top, window.innerHeight - 80));
    geometry.width = Math.min(geometry.width, Math.max(0, window.innerWidth - geometry.left));
    geometry.height = Math.min(geometry.height, Math.max(0, window.innerHeight - geometry.top));
  }
}

function onGlobalKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault();
    requestClose();
    return;
  }
  if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
    event.preventDefault();
    saveActive();
  }
}

function onKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault();
    requestClose();
  }
}

function tabIcon(tab) {
  if (tab.error) return 'bi-exclamation-triangle';
  if (tab.loading) return 'bi-hourglass-split';
  return tab.language === 'PHP' ? 'bi-filetype-php' : 'bi-file-earmark-code';
}
</script>
