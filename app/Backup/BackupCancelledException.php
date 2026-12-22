<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use RuntimeException;

/** Annulation coopérative demandée par l'administrateur. */
final class BackupCancelledException extends RuntimeException
{
}
