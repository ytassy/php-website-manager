import { defineStore } from 'pinia';
import { boot } from '../lib/boot.js';
import { api, apiGet, setCsrf } from '../lib/api.js';

function initialState() {
  return {
    authenticated: boot.authenticated === true,
    user: boot.user ?? null,
    twoFactorPending: boot.two_factor_required === true,
    emailHint: boot.email_hint ?? null,
    mustChangePassword: boot.must_change_password === true,
  };
}

export const useAuthStore = defineStore('auth', {
  state: initialState,
  getters: {
    displayName: (state) => state.user?.display_name ?? '',
    isTwoFactorEnabled: (state) => state.user?.two_factor === true,
  },
  actions: {
    applySession(data) {
      this.authenticated = data.authenticated === true;
      this.user = data.user ?? null;
      this.twoFactorPending = data.two_factor_required === true;
      this.emailHint = data.email_hint ?? null;
      this.mustChangePassword = data.must_change_password === true;
      if (typeof data.csrf === 'string') setCsrf(data.csrf);
    },
    applyUser(user) {
      if (user && typeof user === 'object') {
        this.user = user;
        this.mustChangePassword = user.must_change_password === true;
      }
    },
    async refresh() {
      try {
        const data = await apiGet('session', { silent: true });
        this.applySession(data);
        return data;
      } catch {
        return null;
      }
    },
    async login(username, password) {
      const data = await api('auth.login', { username, password }, { silent: true, skipUnauthorized: true });
      if (typeof data.csrf === 'string') setCsrf(data.csrf);
      this.twoFactorPending = data.two_factor_required === true;
      this.emailHint = data.email_hint ?? null;
      this.authenticated = data.authenticated === true;
      if (data.user) this.applyUser(data.user);
      return data;
    },
    async verify(code) {
      const data = await api('auth.verify', { code }, { silent: true, skipUnauthorized: true });
      this.applySession({ ...data, two_factor_required: false, email_hint: null });
      return data;
    },
    async resend() {
      const data = await api('auth.resend', {}, { silent: true, skipUnauthorized: true });
      this.emailHint = data.email_hint ?? this.emailHint;
      return data;
    },
    async logout() {
      try {
        await api('auth.logout', {}, { silent: true });
      } catch {
        // La déconnexion locale reste valable même si le serveur ne répond plus.
      }
      this.reset();
    },
    reset() {
      this.authenticated = false;
      this.user = null;
      this.twoFactorPending = false;
      this.emailHint = null;
      this.mustChangePassword = false;
    },
    async updateProfile(displayName, email) {
      const data = await api('account.profile', { display_name: displayName, email }, { silent: true });
      this.applyUser(data.user);
      return data.user;
    },
    async changePassword(currentPassword, newPassword) {
      const data = await api('account.password', {
        current_password: currentPassword,
        new_password: newPassword,
      }, { silent: true });
      this.applyUser(data.user);
      this.mustChangePassword = false;
      return data.user;
    },
    async setTwoFactor(enabled, password) {
      const data = await api('account.two_factor', { enabled, password }, { silent: true });
      this.applyUser(data.user);
      return data.user;
    },
  },
});
