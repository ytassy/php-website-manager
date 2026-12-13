<?php

declare(strict_types=1);

namespace WebsiteManager\FileManager;

final readonly class Root
{
    public function __construct(
        public string $id,
        public string $label,
        public string $path,
        public bool $readOnly,
    ) {
    }
}
