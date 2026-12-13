<?php

declare(strict_types=1);

namespace WebsiteManager\Http;

use RuntimeException;

/** Exception HTTP normalisée, sans fuite de détail technique. */
final class HttpException extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function validation(string $message): self
    {
        return new self(400, 'VALIDATION', $message);
    }

    public static function unauthorized(string $message = 'Authentification requise.'): self
    {
        return new self(401, 'AUTH_REQUIRED', $message);
    }

    public static function forbidden(string $message = 'Action non autorisée.'): self
    {
        return new self(403, 'FORBIDDEN', $message);
    }

    public static function notFound(string $message = 'Ressource introuvable.'): self
    {
        return new self(404, 'NOT_FOUND', $message);
    }

    public static function conflict(string $message): self
    {
        return new self(409, 'CONFLICT', $message);
    }

    public static function unavailable(string $message = 'Service temporairement indisponible.'): self
    {
        return new self(503, 'UNAVAILABLE', $message);
    }
}
