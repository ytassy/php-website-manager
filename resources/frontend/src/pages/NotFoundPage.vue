<template>
  <div class="page">
    <div class="not-found">
      <p class="not-found__code">404</p>
      <h1>Page introuvable</h1>
      <p class="text-muted">La page demandée n’existe pas ou a été déplacée.</p>
      <RouterLink :to="{ name: 'dashboard' }" class="btn btn-primary">Retour à l’accueil</RouterLink>
    </div>
  </div>
</template>
