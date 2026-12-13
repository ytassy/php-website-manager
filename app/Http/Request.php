<?php

declare(strict_types=1);

namespace WebsiteManager\Http;

use RuntimeException;

/** Requête HTTP normalisée. */
final class Request
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $query,
        private readonly array $headers,
        public readonly string $ip,
        public readonly string $userAgent,
        public readonly string $requestId,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?: '');
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($key) || !is_string($value) || !str_starts_with($key, 'HTTP_')) {
                continue;
            }
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            $headers[$name] = $value;
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH']) && is_string($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
        }
        if (!isset($headers['authorization'])
            && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $requestId = self::requestId($headers['x-request-id'] ?? null);
        $ip = self::clientIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $agent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
            ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : '';

        return new self($method, $path, $query, $headers, $ip, $agent, $requestId);
    }

    /** @return array<string, mixed> */
    public function jsonBody(int $maxBytes = 1048576): array
    {
        $length = $this->header('content-length');
        if ($length !== null && ctype_digit($length) && (int) $length > $maxBytes) {
            throw new HttpException(413, 'TOO_LARGE', 'La requête est trop volumineuse.');
        }
        $body = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if (!is_string($body)) {
            throw new HttpException(400, 'VALIDATION', 'Corps de requête illisible.');
        }
        if (strlen($body) > $maxBytes) {
            throw new HttpException(413, 'TOO_LARGE', 'La requête est trop volumineuse.');
        }
        if (trim($body) === '') {
            return [];
        }
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'VALIDATION', 'Le corps JSON est invalide.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new HttpException(400, 'VALIDATION', 'Le corps JSON doit être un objet.');
        }
        return $data;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function queryParam(string $name): ?string
    {
        parse_str($this->query, $query);
        $value = $query[$name] ?? null;
        return is_string($value) ? $value : null;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function origin(): ?string
    {
        return $this->header('origin');
    }

    public function fetchSite(): ?string
    {
        return $this->header('sec-fetch-site');
    }

    /** @param array<string, mixed>|null $body */
    public function action(?array $body = null): string
    {
        $action = $body['action'] ?? null;
        if (!is_string($action) && $this->method === 'GET') {
            parse_str($this->query, $query);
            $action = $query['action'] ?? null;
        }
        if (!is_string($action) || $action === '') {
            throw new HttpException(400, 'VALIDATION', 'Action manquante.');
        }
        return $action;
    }

    private static function requestId(?string $value): string
    {
        if (is_string($value) && preg_match('/\A[a-f0-9]{8,64}\z/i', $value) === 1) {
            return strtolower($value);
        }
        return bin2hex(random_bytes(6));
    }

    private static function clientIp(string $value): string
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '0.0.0.0';
    }
}
