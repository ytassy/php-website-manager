<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupProgress;

final class BackupProgressTest extends TestCase
{
    /** @param array<string, mixed> $job
     *  @return array<string, array<string, mixed>> */
    private function phases(array $job, bool $encryption = false, bool $upload = false): array
    {
        $phases = (new BackupProgress())->attach($job, [
            'encryption' => $encryption,
            'upload' => $upload,
        ])['phases'];

        $byId = [];
        foreach ($phases as $phase) {
            $byId[(string) $phase['id']] = $phase;
        }
        return $byId;
    }

    public function testQueuedJobListsAllPhasesPending(): void
    {
        $phases = $this->phases([
            'status' => 'pending',
            'phase' => 'queued',
            'progress' => ['percent' => 0],
        ]);

        self::assertArrayNotHasKey('encrypt', $phases);
        self::assertArrayNotHasKey('upload', $phases);
        self::assertSame(
            ['preflight', 'plan', 'collect', 'verify', 'seal', 'hash', 'publish'],
            array_keys($phases),
        );
        foreach ($phases as $phase) {
            self::assertSame('pending', $phase['status']);
            self::assertSame(0.0, $phase['progress']);
        }
    }

    public function testRunningVerifyJobShowsPreviousPhasesDone(): void
    {
        $phases = $this->phases([
            'status' => 'running',
            'phase' => 'verify',
            'progress' => ['percent' => 80.5],
        ]);

        self::assertSame('done', $phases['preflight']['status']);
        self::assertSame(1.0, $phases['preflight']['progress']);
        self::assertSame('done', $phases['plan']['status']);
        self::assertSame('done', $phases['collect']['status']);
        self::assertSame('running', $phases['verify']['status']);
        self::assertSame(0.5, $phases['verify']['progress']);
        self::assertSame('pending', $phases['seal']['status']);
        self::assertSame(0.0, $phases['seal']['progress']);
    }

    public function testPendingJobBetweenStepsKeepsPhaseProgress(): void
    {
        $phases = $this->phases([
            'status' => 'pending',
            'phase' => 'collect',
            'progress' => ['percent' => 45],
        ]);

        self::assertSame('done', $phases['plan']['status']);
        self::assertSame('pending', $phases['collect']['status']);
        self::assertSame(0.5, $phases['collect']['progress']);
        self::assertSame('pending', $phases['verify']['status']);
    }

    public function testEncryptionPhaseIsShownWhenEnabled(): void
    {
        $phases = $this->phases([
            'status' => 'running',
            'phase' => 'encrypt',
            'progress' => ['percent' => 85],
        ], true, false);

        self::assertArrayHasKey('encrypt', $phases);
        self::assertArrayNotHasKey('upload', $phases);
        self::assertSame('running', $phases['encrypt']['status']);
        self::assertSame(0.5, $phases['encrypt']['progress']);
        self::assertSame('pending', $phases['hash']['status']);
    }

    public function testUploadProgressIsReported(): void
    {
        $phases = $this->phases([
            'status' => 'running',
            'phase' => 'upload',
            'progress' => ['percent' => 94.5],
        ], false, true);

        self::assertArrayNotHasKey('encrypt', $phases);
        self::assertSame('running', $phases['upload']['status']);
        self::assertSame(0.5, $phases['upload']['progress']);
    }

    public function testFinishedJobMarksEveryApplicablePhaseDone(): void
    {
        $phases = $this->phases([
            'status' => 'succeeded',
            'phase' => 'done',
            'progress' => ['percent' => 100],
        ], true, true);

        foreach ($phases as $phase) {
            self::assertSame('done', $phase['status'], (string) $phase['id']);
            self::assertSame(1.0, $phase['progress'], (string) $phase['id']);
        }
    }

    public function testFailedJobMarksOnlyTheCurrentPhaseFailed(): void
    {
        $phases = $this->phases([
            'status' => 'failed',
            'phase' => 'failed',
            'progress' => ['percent' => 85],
        ], true, false);

        self::assertSame('done', $phases['seal']['status']);
        self::assertSame('failed', $phases['encrypt']['status']);
        self::assertSame(0.5, $phases['encrypt']['progress']);
        self::assertSame('pending', $phases['hash']['status']);
    }
}
