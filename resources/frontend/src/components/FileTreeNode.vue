<template>
  <div class="file-tree-node">
    <div :class="['file-tree-node__row', { 'is-current': isCurrent, 'is-drop-target': isDropTarget }]" @dragover.prevent="$emit('drag-over', entry.path)" @dragleave="$emit('drag-over', null)" @drop.stop.prevent="$emit('drop', entry)">
      <button
        v-if="entry.has_children"
        type="button"
        class="file-tree-node__toggle"
        :aria-expanded="isExpanded"
        :aria-label="isExpanded ? 'Replier' : 'Déplier'"
        @click.stop="$emit('toggle', entry)"
      >
        <i :class="isExpanded ? 'bi bi-chevron-down' : 'bi bi-chevron-right'" aria-hidden="true" />
      </button>
      <span v-else class="file-tree-node__toggle" aria-hidden="true" />
      <button type="button" class="file-tree-node__name" :title="entry.path" @click="$emit('navigate', entry)">
        <i class="bi bi-folder text-warning" aria-hidden="true" />
        <span>{{ entry.name }}</span>
      </button>
    </div>
    <div v-if="isExpanded && entry.has_children" class="file-tree-node__children">
      <FileTreeNode
        v-for="child in children"
        :key="child.path"
        :root="root"
        :entry="child"
        :current-root="currentRoot"
        :current-path="currentPath"
        :expanded="expanded"
        :tree="tree"
        :drop-root="dropRoot"
        :drop-path="dropPath"
        @navigate="$emit('navigate', $event)"
        @toggle="$emit('toggle', $event)"
        @drop="$emit('drop', $event)"
        @drag-over="$emit('drag-over', $event)"
      />
      <div v-if="children.length === 0" class="file-tree-node__empty">Vide</div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';

defineOptions({ name: 'FileTreeNode' });

const props = defineProps({
  root: { type: Object, required: true },
  entry: { type: Object, required: true },
  currentRoot: { type: String, default: null },
  currentPath: { type: String, default: '' },
  expanded: { type: Object, required: true },
  tree: { type: Object, required: true },
  dropRoot: { type: String, default: null },
  dropPath: { type: String, default: null },
});

defineEmits(['navigate', 'toggle', 'drop', 'drag-over']);

const isExpanded = computed(() => props.expanded.has(props.entry.path));
const isCurrent = computed(() => props.currentRoot === props.root.id && props.currentPath === props.entry.path);
const isDropTarget = computed(() => props.dropRoot === props.root.id && props.dropPath === props.entry.path);
const children = computed(() => props.tree[`${props.root.id}:${props.entry.path}`] ?? []);
</script>
