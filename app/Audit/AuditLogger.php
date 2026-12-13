<?php

declare(strict_types=1);

namespace WebsiteManager\Audit;

use WebsiteManager\Support\JsonLineWriter;
use WebsiteManager\Support\Logger;

/** Journal d'audit des actions sensibles. */
final class AuditLogger
{
    private readonly JsonLineWriter $writer;

    public function __construct(
        string $directory,
        private readonly string $requestId,
        private readonly string $ip,
        private readonly string $userAgent,
    ) {
        $this->writer = new JsonLineWriter($directory);
    }

    /** @param array<string, mixed> $data */
    public function record(string $event, string $result, ?string $userId = null, array $data = []): void
    {
        $record = [
            'ts' => gmdate('c'),
            'event' => $event,
            'result' => $result,
            'user_id' => $userId,
            'ip' => $this->ip,
            'ua' => mb_substr($this->userAgent, 0, 255),
            'request_id' => $this->requestId,
        ];
        if ($data !== []) {
            $record['data'] = Logger::sanitize($data);
        }
        $this->writer->append('audit-' . gmdate('Y-m-d') . '.jsonl', $record);
    }
}
