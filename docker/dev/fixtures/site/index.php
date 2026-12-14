<?php

declare(strict_types=1);

$title = 'Site de démonstration';
require __DIR__ . '/partials/header.php';
?>
<section class="hero">
    <h1><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
    <p>Un petit site fictif pour tester l'explorateur de fichiers.</p>
    <p><a class="button" href="contact.php">Nous contacter</a></p>
</section>
<?php require __DIR__ . '/partials/footer.php'; ?>










































