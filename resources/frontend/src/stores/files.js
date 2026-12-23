import { defineStore } from 'pinia';
import { api } from '../lib/api.js';

function treeKey(root, path) {
  return `${root}:${path}`;
}

export const useFilesStore = defineStore('files', {
  state: () => ({
    roots: [],
    rootId: null,
    path: '',
    entries: [],
    total: 0,
    page: 1,
    pageSize: 1000,
    hasMore: false,
    all: false,
    breadcrumbs: [],
    readOnly: false,
    loading: false,
    error: '',
    showHidden: true,
    sort: 'name',
    direction: 'asc',
    tree: {},
    favorites: [],
    clipboard: null,
    viewMode: 'grid',
  }),
  actions: {
    async loadRoots() {
      const data = await api('files.roots', {}, { silent: true });
      this.roots = Array.isArray(data.roots) ? data.roots : [];
      return this.roots;
    },
    async load(rootId, path = '', page = 1, all = false) {
      this.loading = true;
      this.error = '';
      try {
        const data = await api('files.list', {
          root: rootId,
          path,
          page,
          size: this.pageSize,
          all,
          show_hidden: this.showHidden,
          sort: this.sort,
          direction: this.direction,
        }, { silent: true });
        this.rootId = data.root;
        this.path = data.path;
        this.entries = Array.isArray(data.entries) ? data.entries : [];
        this.total = Number(data.total ?? 0);
        this.page = Number(data.page ?? 1);
        this.pageSize = Number(data.page_size ?? 1000);
        this.all = all;
        this.hasMore = data.has_more === true;
        this.breadcrumbs = Array.isArray(data.breadcrumbs) ? data.breadcrumbs : [];
        this.readOnly = data.read_only === true;
        return data;
      } catch (error) {
        this.error = error?.message || 'Le dossier n’a pas pu être chargé.';
        this.entries = [];
        throw error;
      } finally {
        this.loading = false;
      }
    },
    async loadTree(rootId, path = '') {
      const key = treeKey(rootId, path);
      if (Object.prototype.hasOwnProperty.call(this.tree, key)) {
        return this.tree[key];
      }
      const data = await api('files.tree', {
        root: rootId,
        path,
        show_hidden: this.showHidden,
      }, { silent: true });
      this.tree[key] = Array.isArray(data.entries) ? data.entries : [];
      return this.tree[key];
    },
    async read(rootId, path, forEdit = false) {
      return await api('files.read', { root: rootId, path, for_edit: forEdit }, { silent: true });
    },
    async save(rootId, path, content, baseHash, eol) {
      return await api('files.write', { root: rootId, path, content, base_hash: baseHash, eol }, { silent: true });
    },
    async zip(rootId, paths, name, destination = '', password = '') {
      return await api('files.zip', { root: rootId, paths, name, destination, password }, { silent: true });
    },
    async unzip(rootId, path, destination = '', mode = 'subfolder', password = '') {
      return await api('files.unzip', { root: rootId, path, destination, mode, password }, { silent: true });
    },
    async loadFavorites() {
      const data = await api('files.favorites', {}, { silent: true });
      this.favorites = Array.isArray(data.favorites) ? data.favorites : [];
      return this.favorites;
    },
    async addFavorite(kind, root, path, label) {
      const data = await api('files.favorite.add', { kind, root, path, label }, { silent: true });
      await this.loadFavorites();
      return data;
    },
    async removeFavorite(root, path) {
      await api('files.favorite.remove', { root, path }, { silent: true });
      await this.loadFavorites();
    },
    setClipboard(mode, root, paths) {
      this.clipboard = { mode, root, paths: [...paths] };
    },
    clearClipboard() {
      this.clipboard = null;
    },
    async paste(root, destination, conflict = 'ignore') {
      if (!this.clipboard || this.clipboard.paths.length === 0) {
        return null;
      }
      const action = this.clipboard.mode === 'cut' ? 'files.move' : 'files.copy';
      const data = await api(action, {
        root,
        paths: this.clipboard.paths,
        destination,
        overwrite: conflict === 'overwrite',
        ignore_existing: conflict === 'ignore',
      }, { silent: true });
      if (this.clipboard.mode === 'cut') {
        this.clearClipboard();
      }
      return data;
    },
    async create(root, path, name, type) {
      const data = await api('files.create', { root, path, name, type }, { silent: true });
      return data.entry;
    },
    async rename(root, path, newName) {
      const data = await api('files.rename', { root, path, new_name: newName }, { silent: true });
      return data.entry;
    },
    async copy(root, paths, destination) {
      return await api('files.copy', { root, paths, destination }, { silent: true });
    },
    async move(root, paths, destination) {
      return await api('files.move', { root, paths, destination }, { silent: true });
    },
    async delete(root, paths) {
      return await api('files.delete', { root, paths }, { silent: true });
    },
    async chmod(root, path, mode, recursive = false) {
      return await api('files.chmod', { root, path, mode, recursive }, { silent: true });
    },
    async properties(root, path) {
      return await api('files.properties', { root, path }, { silent: true });
    },
    invalidateTree(rootId, path = '') {
      for (const key of Object.keys(this.tree)) {
        if (key === treeKey(rootId, path) || key.startsWith(`${rootId}:${path === '' ? '' : path + '/'}`)) {
          delete this.tree[key];
        }
      }
    },
  },
});
