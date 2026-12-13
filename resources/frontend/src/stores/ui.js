import { defineStore } from 'pinia';

let toastId = 0;

export const useUiStore = defineStore('ui', {
  state: () => ({
    modal: null,
    toasts: [],
  }),
  actions: {
    open(config) {
      return new Promise((resolve) => {
        this.modal = {
          type: 'message',
          title: '',
          message: '',
          variant: 'info',
          confirmLabel: 'OK',
          cancelLabel: null,
          inputLabel: '',
          inputValue: '',
          closable: true,
          resolve,
        };
        Object.assign(this.modal, config);
      });
    },
    close(value = null) {
      const modal = this.modal;
      if (!modal) return;
      this.modal = null;
      modal.resolve?.(value);
    },
    alert(message, options = {}) {
      return this.open({
        type: 'message',
        title: options.title ?? 'Information',
        message,
        variant: options.variant ?? 'info',
        confirmLabel: options.confirmLabel ?? 'OK',
        closable: true,
      });
    },
    success(message, title = 'Succès') {
      return this.alert(message, { title, variant: 'success' });
    },
    error(message, title = 'Erreur') {
      return this.alert(message, { title, variant: 'danger' });
    },
    warning(message, title = 'Attention') {
      return this.alert(message, { title, variant: 'warning' });
    },
    confirm(message, options = {}) {
      return this.open({
        type: 'question',
        title: options.title ?? 'Confirmation',
        message,
        variant: options.variant ?? 'warning',
        confirmLabel: options.confirmLabel ?? 'Confirmer',
        cancelLabel: options.cancelLabel ?? 'Annuler',
        closable: true,
      });
    },
    askInput(title, label, value = '') {
      return this.open({
        type: 'input',
        title,
        inputLabel: label,
        inputValue: value,
        confirmLabel: 'Valider',
        cancelLabel: 'Annuler',
        closable: true,
      });
    },
    wait(title = 'Traitement en cours', message = 'Veuillez patienter…') {
      return this.open({
        type: 'wait',
        title,
        message,
        closable: false,
      });
    },
    toast(message, variant = 'success', timeout = 3500) {
      const id = ++toastId;
      this.toasts.push({ id, message, variant });
      window.setTimeout(() => this.dismissToast(id), timeout);
    },
    dismissToast(id) {
      this.toasts = this.toasts.filter((toast) => toast.id !== id);
    },
  },
});
