<template>
  <div class="page">
    <header class="page__header">
      <div>
        <p class="page__eyebrow">Tableau de bord</p>
        <h1>Bonjour {{ auth.displayName || auth.user?.id }}</h1>
        <p class="page__subtitle">Votre espace de gestion est prêt.</p>
      </div>
      <RouterLink :to="{ name: 'account' }" class="btn btn-outline-primary">
        <i class="bi bi-person-gear" aria-hidden="true" /> Mon compte
      </RouterLink>
    </header>

    <section class="card dashboard-update">
      <div class="card-body">
        <div class="dashboard-card__head">
          <div class="d-flex align-items-center gap-3">
            <span class="dashboard-card__icon"><i class="bi bi-arrow-repeat" aria-hidden="true" /></span>
            <div>
              <h2 class="h5 mb-0">Mise à jour</h2>
              <p class="text-muted small mb-0">
                Version installée : <strong>{{ updates.status?.current || boot.version }}</strong>
              </p>
            </div>
          </div>
          <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="updates.loading" @click="checkUpdates(true)">
            <i class="bi bi-arrow-clockwise" aria-hidden="true" /> Vérifier
          </button>
        </div>

        <div v-if="updates.loading && !updates.status" class="d-flex align-items-center gap-2 mt-3 text-muted">
          <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true" />
          <span>Vérification de la dernière release…</span>
        </div>

        <div v-if="updates.error || updates.status?.error" class="alert alert-warning py-2 mt-3 mb-0" role="alert">
          <i class="bi bi-exclamation-triangle" aria-hidden="true" />
          {{ updates.error || updates.status?.error }}
          <span v-if="updates.status?.stale" class="d-block small">La dernière version connue est affichée.</span>
        </div>

        <template v-if="updates.status">
          <div class="dashboard-update__summary mt-3">
            <div>
              <span class="text-muted small">Dernière version</span>
              <p class="mb-0 fw-semibold">
                {{ updates.status.latest || '—' }}
                <span v-if="updates.status.available" class="badge text-bg-success ms-1">Disponible</span>
                <span v-else-if="!updates.status.error" class="badge text-bg-secondary ms-1">À jour</span>
              </p>
            </div>
            <div>
              <span class="text-muted small">Dernière vérification</span>
              <p class="mb-0">{{ formatDate(updates.status.checked_at) }}</p>
            </div>
            <div>
              <span class="text-muted small">Source</span>
              <p class="mb-0">
                <a :href="updates.status.repository_url" target="_blank" rel="noopener noreferrer">{{ updates.status.repository }}</a>
              </p>
            </div>
          </div>

          <div v-if="updates.status.available" class="mt-3">
            <p class="mb-2">
              La version <strong>{{ updates.status.latest }}</strong> est disponible.
              <a v-if="updates.status.html_url" :href="updates.status.html_url" target="_blank" rel="noopener noreferrer" class="ms-1">Voir la release</a>
            </p>
            <div v-if="updates.status.sha256" class="mb-3">
              <p class="text-muted small mb-1">SHA-256 de l’archive (à comparer avec la release GitHub) :</p>
              <code class="dashboard-update__sha">{{ updates.status.sha256 }}</code>
            </div>
            <p v-else class="text-muted small mb-3">
              Le SHA-256 sera récupéré et affiché au moment de la préparation.
            </p>
            <div v-if="!updates.status.can_prepare && updates.status.blocked_reasons?.length" class="alert alert-secondary py-2">
              <ul class="mb-0 small ps-3">
                <li v-for="reason in updates.status.blocked_reasons" :key="reason">{{ reason }}</li>
              </ul>
            </div>
            <button type="button" class="btn btn-primary" :disabled="!updates.status.can_prepare || updates.preparing" @click="prepareUpdate">
              <span v-if="updates.preparing" class="spinner-border spinner-border-sm me-2" aria-hidden="true" />
              <i v-else class="bi bi-cloud-arrow-down me-1" aria-hidden="true" />
              Préparer la mise à jour
            </button>
          </div>

          <div v-if="updates.leftovers.length" class="dashboard-update__leftovers mt-3">
            <h3 class="h6">Dossiers temporaires</h3>
            <div v-for="item in updates.leftovers" :key="item.id" class="dashboard-update__leftover">
              <div class="dashboard-update__leftover-head">
                <code>updater_{{ item.id }}</code>
                <span class="badge text-bg-light">{{ leftoverLabel(item) }}</span>
                <span v-if="item.version" class="text-muted small">version {{ item.version }}</span>
              </div>
              <div class="dashboard-update__link">
                <a :href="item.url" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary">
                  <i class="bi bi-box-arrow-up-right" aria-hidden="true" /> Ouvrir
                </a>
                <button type="button" class="btn btn-sm btn-outline-secondary" @click="copyLink(item.url)">
                  <i class="bi bi-clipboard" aria-hidden="true" /> Copier le lien
                </button>
                <button v-if="!item.active" type="button" class="btn btn-sm btn-outline-danger" @click="removeLeftover(item)">
                  <i class="bi bi-trash" aria-hidden="true" /> Supprimer
                </button>
              </div>
              <div v-if="item.sha256" class="dashboard-update__sha-wrap">
                <span class="text-muted small">SHA-256 attendu :</span>
                <code class="dashboard-update__sha">{{ item.sha256 }}</code>
              </div>
            </div>
          </div>
        </template>
      </div>
    </section>

    <div class="row g-3">
      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <div class="dashboard-card__head">
              <span class="dashboard-card__icon"><i class="bi bi-folder2-open" aria-hidden="true" /></span>
              <RouterLink :to="{ name: 'files' }" class="btn btn-sm btn-outline-primary">Ouvrir</RouterLink>
            </div>
            <h2 class="h5 mt-3">Gestionnaire de fichiers</h2>
            <p class="text-muted mb-0">
              Navigation, arborescence, aperçu, édition, upload, opérations de
              fichiers, permissions et favoris.
            </p>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <div class="dashboard-card__head">
              <span class="dashboard-card__icon"><i class="bi bi-shield-check" aria-hidden="true" /></span>
              <div class="d-flex gap-2">
                <RouterLink :to="{ name: 'backups' }" class="btn btn-sm btn-outline-primary">Ouvrir</RouterLink>
                <RouterLink :to="{ name: 'restore' }" class="btn btn-sm btn-outline-secondary">Restaurer</RouterLink>
              </div>
            </div>
            <h2 class="h5 mt-3">Sauvegardes locales</h2>
            <p class="text-muted mb-0">
              Groupes, archives ZIP AES-256, manifeste, historique des tâches,
              upload S3 et notifications.
            </p>
          </div>
        </section>
      </div>

      <div class="col-12">
        <section class="card dashboard-install">
          <div class="card-body">
            <div class="dashboard-card__head">
              <div class="d-flex align-items-center gap-3">
                <span class="dashboard-card__icon"><i class="bi bi-sliders" aria-hidden="true" /></span>
                <div>
                  <h2 class="h5 mb-0">Installation</h2>
                  <p class="text-muted small mb-0">
                    Quelques réglages facultatifs pour tirer le meilleur parti de l’outil.
                  </p>
                </div>
              </div>
              <span class="badge text-bg-light">À consulter</span>
            </div>

            <div class="dashboard-install__menu mt-3">
              <div class="dashboard-install__item">
                <button
                  type="button"
                  class="dashboard-install__toggle"
                  :aria-expanded="cronOpen ? 'true' : 'false'"
                  aria-controls="install-cron"
                  @click="cronOpen = !cronOpen"
                >
                  <span><i class="bi bi-clock-history" aria-hidden="true" /> URL CRON des sauvegardes</span>
                  <i class="bi" :class="cronOpen ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true" />
                </button>
                <div v-show="cronOpen" id="install-cron" class="dashboard-install__content">
                  <p class="mb-2">
                    Aucun cron n’est nécessaire : une sauvegarde se lance à la demande depuis
                    la page <RouterLink :to="{ name: 'backups' }">Sauvegardes</RouterLink>.
                    Pour les planifier, déclarez d’abord un jeton dans
                    <code>security.worker_tokens</code> en n’y enregistrant que
                    <code>hash('sha256', $jeton)</code>, puis appelez périodiquement l’URL du
                    worker depuis le cron de votre hébergement ou un service externe.
                  </p>
                  <p class="mb-1">Générer un jeton et son hash :</p>
                  <div class="dashboard-install__code">
                    <code>php -r "define('TOKEN', bin2hex(random_bytes(32))); echo 'Token: ' . TOKEN, PHP_EOL, 'Hash: ' . hash('sha256', TOKEN), PHP_EOL;"</code>
                  </div>
                  <p class="mb-1 text-muted small">Affiche le jeton sur la première ligne, son hash sur la seconde.</p>
                  <p class="mb-1">
                    Dans <code>config/Configuration.php</code>, section <code>security</code> :
                  </p>
                  <pre class="dashboard-install__snippet"><code>'worker_tokens' => [
    [
        'id' => 'cron-reprise',
        'hash' => 'hash-sha256-issu-de-la-commande',
        'actions' => ['pending'],
        'groups' => ['*'],
        'enabled' => true,
    ],
],</code></pre>
                  <ul class="dashboard-install__notes mb-2">
                    <li><code>id</code> : libellé libre.</li>
                    <li><code>hash</code> : le hash SHA-256 (2<sup>e</sup> ligne de la commande) ; ne jamais mettre le jeton en clair dans ce fichier.</li>
                    <li><code>actions</code> : actions autorisées : <code>['pending']</code> pour reprendre uniquement les tâches en attente, <code>['run']</code> pour lancer une sauvegarde, <code>['*']</code> pour tout (défaut si absent).</li>
                    <li><code>groups</code> : groupes autorisés, défaut <code>['*']</code> (tous).</li>
                    <li><code>enabled</code> : <code>false</code> désactive le jeton sans le supprimer.</li>
                  </ul>
                  <p class="mb-1">URL à appeler par le cron :</p>
                  <div class="dashboard-install__code">
                    <code>{{ cronBaseUrl }}</code>
                    <code>{{ cronBaseUrl }}&amp;group=site-principal</code>
                    <code>{{ cronBaseUrl }}&amp;pending=1</code>
                  </div>
                  <ul class="dashboard-install__notes mb-0">
                    <li>Sans paramètre : tous les groupes activés. <code>&amp;group=id</code> exécute un groupe précis (obligatoire si le jeton est limité à certains groupes) ; <code>&amp;groups=id1,id2</code> sélectionne plusieurs groupes avec un jeton de portée <code>['*']</code> ; <code>&amp;pending=1</code> reprend les tâches en attente.</li>
                    <li>Si <code>index.php</code> et <code>api.php</code> sont protégés par HTTP Basic, le cron doit envoyer l’en-tête <code>Authorization</code> (par exemple <code>curl -u …</code>).</li>
                  </ul>
                  <p class="mb-1 mt-3"><strong>Hébergement mutualisé — reprise des tâches en attente :</strong></p>
                  <p class="mb-1">
                    La sauvegarde est construite par étapes ; entre deux étapes, l’outil tente de
                    se rappeler lui-même (loopback). Si cette reprise automatique est coupée
                    (timeout, serveur mono-thread, URL interne inaccessible), la tâche reste en
                    attente. Ajoutez un cron de reprise régulier pour garantir qu’elle aille au bout :
                  </p>
                  <div class="dashboard-install__code">
                    <code>{{ cronBaseUrl }}&amp;pending=1</code>
                  </div>
                  <ul class="dashboard-install__notes mb-0">
                    <li>Un appel toutes les 5 à 15 minutes poursuit les tâches en attente ; sans tâche en attente, il ne fait rien.</li>
                    <li>N’appelez pas l’URL <code>groups=…</code> trop souvent : chaque appel crée de nouvelles tâches. Gardez-la pour la planification (par exemple une fois par jour) et utilisez <code>&amp;pending=1</code> pour la reprise.</li>
                    <li>Pour le cron de reprise, utilisez un jeton dédié avec <code>'actions' => ['pending']</code> : il ne peut que reprendre les tâches, jamais en lancer.</li>
                    <li>Avec un jeton limité à certains groupes, ajoutez <code>&amp;group=&lt;id&gt;</code> à l’URL <code>pending=1</code> (ou utilisez un jeton de portée <code>['*']</code>).</li>
                  </ul>
                </div>
              </div>

              <div class="dashboard-install__item">
                <button
                  type="button"
                  class="dashboard-install__toggle"
                  :aria-expanded="downloadsOpen ? 'true' : 'false'"
                  aria-controls="install-downloads"
                  @click="downloadsOpen = !downloadsOpen"
                >
                  <span><i class="bi bi-download" aria-hidden="true" /> Téléchargement des sauvegardes (NAS)</span>
                  <i class="bi" :class="downloadsOpen ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true" />
                </button>
                <div v-show="downloadsOpen" id="install-downloads" class="dashboard-install__content">
                  <p class="mb-2">
                    L’API en lecture seule <code>backups.php</code> permet à un NAS ou à une autre
                    machine de récupérer les archives locales et leurs métadonnées. Le client PHP
                    autonome (PHP 8.3+) est fourni dans
                    <code>tools/download_backups/</code>.
                  </p>
                  <p class="mb-1"><strong>Client et documentation :</strong></p>
                  <ul class="dashboard-install__notes mb-2">
                    <li>
                      <a :href="toolsUrl" target="_blank" rel="noopener noreferrer">
                        <i class="bi bi-github" aria-hidden="true" /> Dossier tools/download_backups sur GitHub
                      </a>
                    </li>
                    <li>
                      <a :href="toolsReadmeUrl" target="_blank" rel="noopener noreferrer">
                        <i class="bi bi-book" aria-hidden="true" /> Notice d’utilisation
                      </a>
                    </li>
                  </ul>
                  <p class="mb-1">
                    L’API est désactivée par défaut. Déclarez un jeton dans
                    <code>security.backup_download_tokens</code> :
                  </p>
                  <div class="dashboard-install__code">
                    <code>php -r "define('TOKEN', bin2hex(random_bytes(32))); echo 'Token: ' . TOKEN, PHP_EOL, 'Hash: ' . hash('sha256', TOKEN), PHP_EOL;"</code>
                  </div>
                  <p class="mb-1 text-muted small">Affiche le jeton sur la première ligne, son hash sur la seconde.</p>
                  <pre class="dashboard-install__snippet"><code>'backup_download_tokens' => [
    [
        'id' => 'synology',
        'hash' => 'hash-sha256-issu-de-la-commande',
        'groups' => ['*'],
        'enabled' => true,
    ],
],</code></pre>
                  <ul class="dashboard-install__notes mb-2">
                    <li><code>groups</code> limite les archives récupérables ; <code>['*']</code> autorise tous les groupes.</li>
                    <li>Le jeton est transmis dans un en-tête, jamais dans l’URL.</li>
                    <li>Sans jeton déclaré, l’API est désactivée. Le jeton en clair se place dans le <code>conf.php</code> du client, côté NAS.</li>
                  </ul>
                  <p class="mb-1">Configuration rapide du client :</p>
                  <div class="dashboard-install__code">
                    <code>cp tools/download_backups/conf.example.php tools/download_backups/conf.php</code>
                    <code>php tools/download_backups/get.php --dry-run</code>
                    <code>php tools/download_backups/get.php --keep=30 --min-age-days=7</code>
                  </div>
                  <ul class="dashboard-install__notes mb-0">
                    <li>Le client télécharge les archives et leurs métadonnées et vérifie leur intégrité.</li>
                    <li><code>keep</code> conserve N archives récentes par groupe (<code>0</code> = désactivé) ; <code>min_age_days</code> protège les plus récentes.</li>
                    <li>La suppression roulante est locale au NAS et ne touche pas au serveur.</li>
                    <li>Une notification de succès ou d’échec peut être envoyée sur Telegram, Discord ou Slack.</li>
                  </ul>
                </div>
              </div>

              <div class="dashboard-install__item">
                <button
                  type="button"
                  class="dashboard-install__toggle"
                  :aria-expanded="securityOpen ? 'true' : 'false'"
                  aria-controls="install-security"
                  @click="securityOpen = !securityOpen"
                >
                  <span><i class="bi bi-shield-lock" aria-hidden="true" /> Recommandations de sécurité</span>
                  <i class="bi" :class="securityOpen ? 'bi-chevron-up' : 'bi-chevron-down'" aria-hidden="true" />
                </button>
                <div v-show="securityOpen" id="install-security" class="dashboard-install__content">
                  <ul class="dashboard-install__list mb-0">
                    <li>
                      <strong>Protégez au minimum <code>index.php</code> et <code>api.php</code> par HTTP Basic si ce n'est pas déjà fait</strong>
                      ou par une liste d’IP. Si votre cron le permet, protégez aussi
                      <code>runjobs.php</code>. Les exemples Apache sont commentés dans
                      <code>public/.htaccess</code> ; le fichier <code>.htpasswd</code> doit rester hors de <code>public/</code>.
                    </li>
                    <li>
                      <strong>Vérifiez que seul le dossier <code>public/</code> est accessible depuis Internet</strong>
                      L’application expose <code>public/</code> et garde
                      <code>app/</code>, <code>config/</code>, <code>var/</code> et
                      <code>vendor/</code> privés. L’idéal est de faire pointer la
                      racine web sur <code>public/</code>. Sinon, sur un mutualisé
                      sans Alias, déployez dans <code>www/manager-xxxxxx/</code>, copiez
                      <code>.htaccess.sample.txt</code> en <code>.htaccess</code>
                      dans ce dossier (pas dans <code>public/</code>), mettez
                      <code>app.base_path</code> à <code>/manager-xxxxxx</code> et ouvrez
                      <code>https://votre-site/manager-xxxxxx/</code>.
                      <code>/manager-xxxxxx/public/...</code> et les dossiers privés sont
                      refusés. Si possible, préférez une racine web pointant sur
                      <code>public/</code> ou un lien symbolique : le rewrite est un
                      garde-fou, pas une garantie.
                    </li>
                  </ul>
                </div>
              </div>
            </div>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <h2 class="h6">Votre compte</h2>
            <dl class="row mb-0 mt-3">
              <dt class="col-4 text-muted fw-normal">Identifiant</dt>
              <dd class="col-8">{{ auth.user?.id }}</dd>
              <dt class="col-4 text-muted fw-normal">E-mail</dt>
              <dd class="col-8">{{ auth.user?.email }}</dd>
              <dt class="col-4 text-muted fw-normal">Double authentification</dt>
              <dd class="col-8">
                <span :class="auth.isTwoFactorEnabled ? 'text-success' : 'text-muted'">
                  {{ auth.isTwoFactorEnabled ? 'Activée' : 'Désactivée' }}
                </span>
              </dd>
            </dl>
          </div>
        </section>
      </div>

      <div class="col-lg-6">
        <section class="card h-100">
          <div class="card-body">
            <div class="d-flex justify-content-between align-items-center">
              <h2 class="h6 mb-0">Système</h2>
              <button type="button" class="btn btn-sm btn-outline-secondary" :disabled="loadingInfo" @click="loadInfo">
                <i class="bi bi-arrow-clockwise" aria-hidden="true" /> Actualiser
              </button>
            </div>
            <div v-if="info" class="mt-3">
              <p class="mb-1 small"><span class="text-muted">PHP :</span> {{ info.php }}</p>
              <p class="mb-1 small"><span class="text-muted">Base d’URL :</span> {{ info.base_path || '/' }}</p>
              <p class="mb-1 small"><span class="text-muted">Dossier de données accessible :</span>
                <span :class="info.data_dir_writable ? 'text-success' : 'text-danger'">{{ info.data_dir_writable ? 'oui' : 'non' }}</span>
              </p>
              <p v-if="!info.ok" class="text-danger small mb-0">
                <i class="bi bi-exclamation-triangle" aria-hidden="true" /> Certains contrôles nécessitent votre attention.
              </p>
            </div>
            <p v-else class="text-muted small mb-0 mt-3">Chargement du diagnostic…</p>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { boot } from '../lib/boot.js';
import { useAuthStore } from '../stores/auth.js';
import { useUpdatesStore } from '../stores/updates.js';
import { useUsersStore } from '../stores/users.js';
import { useUiStore } from '../stores/ui.js';

const auth = useAuthStore();
const updates = useUpdatesStore();
const users = useUsersStore();
const ui = useUiStore();
const info = ref(null);
const loadingInfo = ref(false);
const cronOpen = ref(false);
const downloadsOpen = ref(false);
const securityOpen = ref(false);
const cronBaseUrl = `${window.location.origin}${boot.base_path || ''}/runjobs.php?token=<jeton worker>`;
const toolsUrl = 'https://github.com/ytassy/php-website-manager/tree/main/tools/download_backups';
const toolsReadmeUrl = 'https://github.com/ytassy/php-website-manager/blob/main/tools/download_backups/README.md';

async function loadInfo() {
  loadingInfo.value = true;
  try {
    info.value = await users.loadInfo();
  } catch (error) {
    ui.error(error.message || 'Le diagnostic n’a pas pu être chargé.');
  } finally {
    loadingInfo.value = false;
  }
}

async function checkUpdates(force = false) {
  await updates.load(force);
}

async function prepareUpdate() {
  const latest = updates.status?.latest || '';
  const confirmed = await ui.confirm(
    `Préparer la mise à jour vers ${latest} ? Le code sera remplacé après confirmation dans l’utilitaire.`,
    { title: 'Préparer la mise à jour', confirmLabel: 'Préparer', variant: 'warning' },
  );
  if (!confirmed) return;

  try {
    await updates.prepare();
    ui.toast('Mise à jour préparée. Ouvrez le lien affiché ci-dessous.');
  } catch (error) {
    ui.error(error?.message || 'La mise à jour n’a pas pu être préparée.');
  }
}

async function removeLeftover(item) {
  const confirmed = await ui.confirm(
    `Supprimer le dossier temporaire updater_${item.id} et son état ?`,
    { title: 'Nettoyage', confirmLabel: 'Supprimer', variant: 'warning' },
  );
  if (!confirmed) return;

  try {
    await updates.cleanup(item.id);
    ui.toast('Dossier temporaire supprimé.');
  } catch (error) {
    ui.error(error?.message || 'Le dossier n’a pas pu être supprimé.');
  }
}

async function copyLink(url) {
  try {
    await navigator.clipboard.writeText(new URL(url, window.location.origin).toString());
    ui.toast('Lien copié.');
  } catch {
    ui.error('La copie du lien a échoué.');
  }
}

function formatDate(value) {
  if (!value) return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('fr-FR', { dateStyle: 'short', timeStyle: 'short' }).format(date);
}

function leftoverLabel(item) {
  const labels = {
    prepared: 'Préparée',
    running: 'En cours',
    paused: 'En attente',
    done: 'Terminée',
    error: 'En erreur',
    orphan: 'Sans état',
  };
  return labels[item.status] || item.status;
}

onMounted(() => {
  loadInfo();
  updates.load(false);
});
</script>
