import { boot } from './boot.js';

export class ApiError extends Error {
  constructor(message, code = 'INTERNAL', status = 500, details = {}) {
    super(message);
    this.name = 'ApiError';
    this.code = code;
    this.status = status;
    this.details = details;
  }
}

let csrf = boot.csrf || '';
let unauthorizedHandler = null;
let errorHandler = null;

export function getCsrf() {
  return csrf;
}

export function setCsrf(token) {
  if (typeof token === 'string' && token !== '') {
    csrf = token;
  }
}

export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = typeof handler === 'function' ? handler : null;
}

export function setErrorHandler(handler) {
  errorHandler = typeof handler === 'function' ? handler : null;
}

function buildError(payload, status) {
  const error = payload?.error && typeof payload.error === 'object' ? payload.error : {};
  return new ApiError(
    typeof error.message === 'string' && error.message !== '' ? error.message : 'La requête a échoué.',
    typeof error.code === 'string' ? error.code : 'INTERNAL',
    status,
    error.details && typeof error.details === 'object' ? error.details : {},
  );
}

export async function api(action, data = {}, options = {}) {
  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), options.timeout ?? 30000);
  try {
    const response = await fetch(boot.api_url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrf,
      },
      body: JSON.stringify({ action, ...data }),
      signal: controller.signal,
    });

    let payload = null;
    try {
      payload = await response.json();
    } catch {
      payload = null;
    }

    if (!response.ok || !payload?.ok) {
      const error = buildError(payload, response.status);
      if (response.status === 401 && options.skipUnauthorized !== true) {
        unauthorizedHandler?.(error);
      } else if (options.silent !== true) {
        errorHandler?.(error);
      }
      throw error;
    }

    if (payload.data && typeof payload.data.csrf === 'string') {
      setCsrf(payload.data.csrf);
    }
    return payload.data;
  } catch (error) {
    if (error instanceof ApiError) {
      throw error;
    }
    if (error?.name === 'AbortError') {
      const timeoutError = new ApiError('Le serveur ne répond pas. Vérifiez la connexion puis réessayez.', 'TIMEOUT', 0);
      if (options.silent !== true) errorHandler?.(timeoutError);
      throw timeoutError;
    }
    const networkError = new ApiError('Le serveur est injoignable. Vérifiez votre connexion.', 'NETWORK', 0);
    if (options.silent !== true) errorHandler?.(networkError);
    throw networkError;
  } finally {
    window.clearTimeout(timeout);
  }
}

export async function apiGet(action, options = {}) {
  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), options.timeout ?? 30000);
  try {
    const url = new URL(boot.api_url, window.location.href);
    url.searchParams.set('action', action);
    const response = await fetch(url, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    });
    let payload = null;
    try {
      payload = await response.json();
    } catch {
      payload = null;
    }
    if (!response.ok || !payload?.ok) {
      const error = buildError(payload, response.status);
      if (options.silent !== true) errorHandler?.(error);
      throw error;
    }
    if (payload.data && typeof payload.data.csrf === 'string') {
      setCsrf(payload.data.csrf);
    }
    return payload.data;
  } catch (error) {
    if (error instanceof ApiError) throw error;
    const networkError = new ApiError('Le serveur est injoignable. Vérifiez votre connexion.', 'NETWORK', 0);
    if (options.silent !== true) errorHandler?.(networkError);
    throw networkError;
  } finally {
    window.clearTimeout(timeout);
  }
}
