(() => {
  const stateElement = document.getElementById('wm-updater-state');
  let state = {};
  try {
    state = JSON.parse(stateElement?.textContent || '{}');
  } catch {
    state = {};
  }

  const button = document.getElementById('wm-action');
  const progress = document.getElementById('wm-progress');
  const bar = document.getElementById('wm-progress-bar');
  const progressText = document.getElementById('wm-progress-text');
  const errorBox = document.getElementById('wm-action-error');
  const errorText = document.getElementById('wm-action-error-text');

  function setBusy(busy) {
    if (!button) return;
    button.disabled = busy;
    button.classList.toggle('is-busy', busy);
    if (busy) {
      if (!button.dataset.label) {
        button.dataset.label = button.textContent.trim();
      }
      button.textContent = 'Traitement en cours…';
    } else if (button.dataset.label) {
      button.textContent = button.dataset.label;
    }
  }

  function showError(message) {
    if (!errorBox || !errorText) return;
    errorText.textContent = message;
    errorBox.hidden = false;
    errorBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function clearError() {
    if (errorBox) errorBox.hidden = true;
  }

  function updateProgress(result) {
    if (!progress || !bar || !progressText) return;
    const data = result?.progress;
    progress.hidden = false;
    if (data && Number(data.total) > 0) {
      const percent = Math.max(0, Math.min(100, Math.round((Number(data.current) / Number(data.total)) * 100)));
      bar.style.width = `${percent}%`;
      bar.setAttribute('aria-valuenow', String(percent));
      progressText.textContent = `${data.current} / ${data.total} (${percent} %)`;
    } else {
      bar.style.width = '100%';
      bar.setAttribute('aria-valuenow', '100');
      progressText.textContent = result?.message || 'Terminé.';
    }
  }

  async function run() {
    if (!button || button.disabled) return;
    clearError();
    setBusy(true);

    try {
      for (;;) {
        const response = await fetch(window.location.pathname, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({ action: 'next' }),
        });
        const payload = await response.json().catch(() => null);

        if (!response.ok || !payload?.ok) {
          showError(payload?.error?.message || `Erreur HTTP ${response.status}.`);
          setBusy(false);
          if (button) button.textContent = 'Réessayer';
          return;
        }

        updateProgress(payload.data);

        if (payload.data.done || payload.data.paused) {
          window.location.reload();
          return;
        }

        await new Promise((resolve) => window.setTimeout(resolve, 120));
      }
    } catch {
      showError('Connexion interrompue. Rechargez la page pour reprendre à l’étape courante.');
      setBusy(false);
      if (button) button.textContent = 'Réessayer';
    }
  }

  if (button && state.status !== 'done') {
    button.addEventListener('click', run);
  }
})();
