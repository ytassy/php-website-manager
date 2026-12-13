<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

/** Journal applicatif JSONL, sans secret. */
final class Logger
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];

    private readonly JsonLineWriter $writer;
    private readonly int $threshold;

    public function __construct(string $directory, private readonly string $level, private readonly string $requestId)
    {
        $this->writer = new JsonLineWriter($directory);
        $this->threshold = self::LEVELS[$level] ?? self::LEVELS['error'];
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        if ((self::LEVELS[$level] ?? 99) < $this->threshold) {
            return;
        }
        $record = [
            'ts' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'request_id' => $this->requestId,
        ];
        if ($context !== []) {
            $record['context'] = self::sanitize($context);
        }
        $this->writer->append('app-' . gmdate('Y-m-d') . '.jsonl', $record);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sanitize(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $name = strtolower((string) $key);
            if (preg_match('/password|passwd|secret|token|authorization|cookie|app_key|private_key/i', $name) === 1) {
                $clean[(string) $key] = '[masqué]';
                continue;
            }
            if (is_array($value)) {
                $clean[(string) $key] = self::sanitize($value);
                continue;
            }
            $clean[(string) $key] = $value;
        }
        return $clean;
    }
}
