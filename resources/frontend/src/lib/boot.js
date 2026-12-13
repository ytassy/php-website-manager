const element = document.getElementById('wm-bootstrap');
if (!element) {
  throw new Error('Bootstrap applicatif introuvable.');
}

let parsed;
try {
  parsed = JSON.parse(element.textContent || '{}');
} catch (error) {
  throw new Error('Bootstrap applicatif invalide.', { cause: error });
}

export const boot = parsed;

if (typeof boot.api_url !== 'string' || boot.api_url === '') {
  throw new Error('URL d’API absente du bootstrap.');
}

export const basePath = boot.base_path || '';

export function assetUrl(path) {
  const normalized = String(path).replace(/^\/+/, '');
  return `${basePath}/${normalized}`;
}
