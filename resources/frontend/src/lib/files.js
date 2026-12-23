import { boot } from './boot.js';

const imageExtensions = new Set(['apng', 'avif', 'bmp', 'gif', 'ico', 'jfif', 'jpeg', 'jpg', 'png', 'svg', 'webp']);
const textExtensions = new Set([
  'php', 'phtml', 'inc', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'ts',
  'json', 'jsonl', 'ndjson', 'html', 'htm', 'xml', 'md', 'markdown', 'txt', 'yml', 'yaml', 'sql',
  'ini', 'conf', 'env', 'sh', 'bash', 'twig', 'tpl', 'log',
]);

export function extension(entry) {
  if (entry?.type === 'dir') return null;
  if (typeof entry?.extension === 'string' && entry.extension !== '') return entry.extension.toLowerCase();
  const name = String(entry?.name ?? '');
  if (name === '.htaccess' || name.startsWith('.htaccess.')) return 'htaccess';
  const dot = name.lastIndexOf('.');
  return dot > 0 ? name.slice(dot + 1).toLowerCase() : null;
}

export function isImage(entry) {
  return imageExtensions.has(extension(entry));
}

export function isText(entry) {
  return textExtensions.has(extension(entry)) || extension(entry) === 'htaccess';
}

export function fileIcon(entry) {
  if (entry?.type === 'dir') return 'bi bi-folder-fill text-warning';
  if (isImage(entry)) return 'bi bi-file-earmark-image text-success';
  const ext = extension(entry);
  if (['zip', 'tar', 'gz', 'bz2', '7z', 'rar'].includes(ext)) return 'bi bi-file-earmark-zip text-warning';
  if (['pdf'].includes(ext)) return 'bi bi-file-earmark-pdf text-danger';
  if (['mp3', 'wav', 'ogg', 'flac'].includes(ext)) return 'bi bi-file-earmark-music text-info';
  if (['mp4', 'webm', 'mov', 'avi'].includes(ext)) return 'bi bi-file-earmark-play text-info';
  if (isText(entry)) return 'bi bi-file-earmark-code text-primary';
  return 'bi bi-file-earmark text-secondary';
}

export function formatSize(size) {
  if (size === null || size === undefined || Number.isNaN(Number(size))) return '—';
  const value = Number(size);
  if (value < 1024) return `${value} o`;
  if (value < 1024 * 1024) return `${(value / 1024).toFixed(1).replace('.', ',')} Ko`;
  if (value < 1024 * 1024 * 1024) return `${(value / (1024 * 1024)).toFixed(1).replace('.', ',')} Mo`;
  return `${(value / (1024 * 1024 * 1024)).toFixed(1).replace('.', ',')} Go`;
}

export function formatDate(value) {
  if (!value) return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('fr-FR', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
  }).format(date);
}

export function formatCount(value) {
  return new Intl.NumberFormat('fr-FR').format(Number(value) || 0);
}

export function describePermissions(mode, isDir = false) {
  const octal = typeof mode === 'number' ? mode.toString(8) : String(mode ?? '0');
  const digits = octal.padStart(3, '0').slice(-3);
  const labels = { owner: 'Propriétaire', group: 'Groupe', others: 'Tout le monde' };
  const execute = isDir ? 'entrer' : 'exécuter';
  return ['owner', 'group', 'others'].map((key, index) => {
    const digit = Number.parseInt(digits[index] ?? '0', 10) || 0;
    const actions = [];
    if ((digit & 4) !== 0) actions.push('lire');
    if ((digit & 2) !== 0) actions.push('écrire');
    if ((digit & 1) !== 0) actions.push(execute);
    return `${labels[key]} : ${actions.length > 0 ? actions.join(', ') : 'aucun accès'}`;
  }).join(' · ');
}

export function fileUrl(root, path, inline = false) {
  const url = new URL(boot.api_url, window.location.href);
  url.searchParams.set('action', 'files.download');
  url.searchParams.set('root', root);
  url.searchParams.set('path', path);
  if (inline) url.searchParams.set('inline', '1');
  return url.toString();
}
