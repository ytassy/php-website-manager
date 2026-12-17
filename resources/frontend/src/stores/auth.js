import { defineStore } from 'pinia';
import { boot } from '../lib/boot.js';
import { api, apiGet, setCsrf } from '../lib/api.js';

function initialState() {
  return {
    authenticated: boot.authenticated === true,
    user: boot.user ?? null,
    twoFactorPending: boot.two_factor_required === true,
    twoFactorMethod: boot.two_factor_method ?? null,
    twoFactorHint: boot.two_factor_hint ?? boot.email_hint ?? null,
    twoFactorNumber: boot.two_factor_number ?? null,
    emailHint: boot.email_hint ?? null,
    mustChangePassword: boot.must_change_password === true,
    mfa: null,
  };
}

export const useAuthStore = defineStore('auth', {
  state: initialState,
  getters: {
    displayName: (state) => state.user?.display_name ?? '',
    isTwoFactorEnabled: (state) => state.user?.two_factor === true,
    mfaMethod: (state) => state.mfa?.method ?? state.user?.mfa_method ?? 'email',
    telegramLinked: (state) => state.mfa?.telegram?.linked ?? state.user?.telegram_linked === true,
  },
  actions: {
    applySession(data) {
      this.authenticated = data.authenticated === true;
      this.user = data.user ?? null;
      this.twoFactorPending = data.two_factor_required === true;
      this.twoFactorMethod = data.two_factor_method ?? data.method ?? null;
      this.twoFactorHint = data.two_factor_hint ?? data.hint ?? null;
      this.twoFactorNumber = data.two_factor_number ?? data.number ?? null;
      this.emailHint = data.email_hint ?? this.twoFactorHint ?? null;
      this.mustChangePassword = data.must_change_password === true;
      if (typeof data.csrf === 'string') setCsrf(data.csrf);
    },
    applyUser(user) {
      if (user && typeof user === 'object') {
        this.user = user;
        this.mustChangePassword = user.must_change_password === true;
      }
    },
    applyMfa(data) {
      if (data && typeof data === 'object') {
        this.mfa = data.mfa ?? data;
        if (data.user) this.applyUser(data.user);
        if (this.mfa?.method) this.user = { ...(this.user ?? {}), mfa_method: this.mfa.method };
      }
      return this.mfa;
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
      this.twoFactorMethod = data.method ?? null;
      this.twoFactorHint = data.hint ?? data.email_hint ?? null;
      this.twoFactorNumber = data.number ?? null;
      this.emailHint = data.email_hint ?? this.twoFactorHint ?? null;
      this.authenticated = data.authenticated === true;
      if (data.user) this.applyUser(data.user);
      return data;
    },
    async verify(code) {
      const data = await api('auth.verify', { code }, { silent: true, skipUnauthorized: true });
      this.applySession({
        ...data,
        two_factor_required: false,
        two_factor_method: null,
        two_factor_hint: null,
        two_factor_number: null,
        email_hint: null,
      });
      return data;
    },
    async status() {
      const data = await api('auth.status', {}, { silent: true, skipUnauthorized: true });
      if (data.authenticated === true) {
        this.applySession({
          ...data,
          two_factor_required: false,
          two_factor_method: null,
          two_factor_hint: null,
          two_factor_number: null,
          email_hint: null,
        });
        return data;
      }
      this.twoFactorPending = data.two_factor_required === true;
      this.twoFactorMethod = data.method ?? this.twoFactorMethod;
      this.twoFactorHint = data.hint ?? this.twoFactorHint;
      this.twoFactorNumber = data.number ?? this.twoFactorNumber;
      this.emailHint = this.twoFactorHint;
      if (!this.twoFactorPending) {
        this.authenticated = false;
        this.user = null;
      }
      return data;
    },
    async resend() {
      const data = await api('auth.resend', {}, { silent: true, skipUnauthorized: true });
      this.twoFactorMethod = data.method ?? this.twoFactorMethod;
      this.twoFactorHint = data.hint ?? this.twoFactorHint;
      this.twoFactorNumber = data.number ?? this.twoFactorNumber;
      this.emailHint = data.email_hint ?? this.twoFactorHint;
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
      this.twoFactorMethod = null;
      this.twoFactorHint = null;
      this.twoFactorNumber = null;
      this.emailHint = null;
      this.mustChangePassword = false;
      this.mfa = null;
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
      return this.applyMfa(data);
    },
    async loadMfa() {
      const data = await api('account.mfa', {}, { silent: true });
      if (data?.user) this.applyUser(data.user);
      this.mfa = data;
      return data;
    },
    async setMfaSettings(enabled, method, password) {
      const data = await api('account.mfa.update', { enabled, method, password }, { silent: true });
      return this.applyMfa(data);
    },
    async startTelegramLink(password) {
      return api('account.telegram.link.start', { password }, { silent: true });
    },
    async telegramLinkStatus() {
      const data = await api('account.telegram.link.status', {}, { silent: true });
      this.applyMfa(data);
      // Renvoyer la charge brute : elle porte `linked` au premier niveau,
      // alors que `applyMfa` ne renvoie que le bloc `mfa`.
      return data;
    },
    async unlinkTelegram(password) {
      return this.applyMfa(await api('account.telegram.unlink', { password }, { silent: true }));
    },
    async testTelegram(password) {
      return api('account.telegram.test', { password }, { silent: true });
    },
  },
});
