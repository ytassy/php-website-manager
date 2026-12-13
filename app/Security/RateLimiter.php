<?php

declare(strict_types=1);

namespace WebsiteManager\Security;

use WebsiteManager\Support\Paths;

/** Compteur à fenêtre glissante stocké en fichier, sans base de données. */
final class RateLimiter
{
    public function __construct(private readonly string $directory)
    {
    }

    public function consume(string $key, int $maxAttempts, int $windowSeconds): RateLimitResult
    {
        if ($key === '' || $maxAttempts < 1 || $windowSeconds < 1) {
            return new RateLimitResult(false, 0, $windowSeconds);
        }
        Paths::directory($this->directory);
        $path = $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        if (is_link($path)) {
            return new RateLimitResult(false, 0, $windowSeconds);
        }
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            return new RateLimitResult(false, 0, $windowSeconds);
        }
        try {
            @chmod($path, 0600);
            if (!flock($handle, LOCK_EX)) {
                return new RateLimitResult(false, 0, $windowSeconds);
            }
            $now = time();
            $contents = stream_get_contents($handle);
            $state = is_string($contents) && $contents !== '' ? json_decode($contents, true) : null;
            if (!is_array($state) || !isset($state['count'], $state['reset_at'])
                || !is_int($state['count']) || !is_int($state['reset_at'])
                || $state['reset_at'] <= $now) {
                $state = ['count' => 0, 'reset_at' => $now + $windowSeconds];
            }

            if ($state['count'] >= $maxAttempts) {
                return new RateLimitResult(false, 0, max(1, $state['reset_at'] - $now));
            }

            ++$state['count'];
            $encoded = json_encode($state, JSON_THROW_ON_ERROR);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $encoded);
            fflush($handle);
            flock($handle, LOCK_UN);

            return new RateLimitResult(true, max(0, $maxAttempts - $state['count']), 0);
        } catch (\JsonException) {
            return new RateLimitResult(false, 0, $windowSeconds);
        } finally {
            if (is_resource($handle)) {
                @flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    public function clear(string $key): void
    {
        if ($key === '') {
            return;
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        if (is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }
}
