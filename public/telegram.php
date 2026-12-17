<?php

declare(strict_types=1);

/**
 * Webhook Telegram (validation par numéro et appairage du chat).
 *
 * Point d'entrée public protégé par le secret dérivé de security.app_key,
 * envoyé par Telegram dans l'en-tête X-Telegram-Bot-Api-Secret-Token.
 * Répondre 200 évite les réessais de Telegram ; les erreurs sont journalisées.
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use WebsiteManager\Http\Request;
use WebsiteManager\Kernel;

$request = Request::fromGlobals();
if (!$request->isPost()) {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

try {
    $context = Kernel::boot($root, $request);
} catch (Throwable $error) {
    Kernel::fail($root, 'api', $error);
}

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/plain; charset=utf-8');

$telegram = $context->telegram;
if (!$telegram->available()) {
    http_response_code(404);
    exit;
}

$secret = $request->header('x-telegram-bot-api-secret-token') ?? '';
if (!hash_equals($telegram->webhookSecret(), $secret)) {
    http_response_code(403);
    echo 'forbidden';
    exit;
}

$body = file_get_contents('php://input', false, null, 0, 1048577);
if (!is_string($body) || strlen($body) > 1048576) {
    http_response_code(413);
    exit;
}
try {
    /** @var mixed $update */
    $update = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(400);
    exit;
}
if (!is_array($update) || array_is_list($update)) {
    http_response_code(400);
    exit;
}

$telegram->noteWebhookActive();
try {
    $telegram->handleUpdate($update);
} catch (Throwable $error) {
    $context->logger->error('Webhook Telegram non traité.', [
        'error' => get_class($error),
        'detail' => mb_substr($error->getMessage(), 0, 200),
    ]);
}

http_response_code(200);
echo 'ok';
