<?php

declare(strict_types=1);

namespace WebsiteManager\FileManager;

final readonly class Root
{
    /** @param list<string> $hiddenPaths */
    public function __construct(
        public string $id,
        public string $label,
        public string $path,
        public bool $readOnly,
        public array $hiddenPaths = [],
    ) {
    }

    public function isHidden(string $absolute): bool
    {
        foreach ($this->hiddenPaths as $hidden) {
            if ($absolute === $hidden || str_starts_with($absolute . DIRECTORY_SEPARATOR, rtrim($hidden, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }
}
