<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

use RuntimeException;

/** Lit le manifeste Vite et construit les URL publiques avec base_path. */
final class AssetManifest
{
    /** @var array<string, mixed> */
    private array $manifest;

    public function __construct(
        private readonly string $manifestPath,
        private readonly string $basePath,
        private readonly string $version = '',
    ) {
        $this->manifest = JsonFile::read($this->manifestPath, 2097152);
    }

    /** @return array{css:list<string>, js:list<string>} */
    public function entry(): array
    {
        foreach ($this->manifest as $key => $value) {
            if (!is_array($value) || ($value['isEntry'] ?? false) !== true) {
                continue;
            }
            $file = $value['file'] ?? null;
            if (!is_string($file) || $file === '') {
                continue;
            }
            $css = [];
            if (isset($value['css']) && is_array($value['css'])) {
                foreach ($value['css'] as $stylesheet) {
                    if (is_string($stylesheet) && $stylesheet !== '') {
                        $css[] = $this->assetUrl($stylesheet);
                    }
                }
            }
            return ['css' => $css, 'js' => [$this->assetUrl($file)]];
        }
        throw new RuntimeException('Aucune entrée Vite trouvée dans le manifeste.');
    }

    public function assetUrl(string $file): string
    {
        $url = $this->basePath . '/assets/' . ltrim($file, '/');

        return $this->version === '' ? $url : $url . '?v=' . rawurlencode($this->version);
    }

    public function publicUrl(string $file): string
    {
        return $this->basePath . '/' . ltrim($file, '/');
    }
}
