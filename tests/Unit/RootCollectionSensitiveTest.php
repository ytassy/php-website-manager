<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Config\Configuration;
use WebsiteManager\FileManager\FileManagerConfigurationException;
use WebsiteManager\FileManager\FileManagerService;
use WebsiteManager\FileManager\PathResolver;
use WebsiteManager\FileManager\RootCollection;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Tests\Support\TempDir;

final class RootCollectionSensitiveTest extends TestCase
{
    private TempDir $temp;
    private string $project;

    protected function setUp(): void
    {
        $this->temp = new TempDir('wm-roots-');
        $this->project = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testProjectRootIsRefusedByDefault(): void
    {
        $this->expectException(FileManagerConfigurationException::class);
        RootCollection::fromConfiguration($this->config($this->project, null));
    }

    public function testProjectRootIsRefusedWhenExplicitlyFalse(): void
    {
        $this->expectException(FileManagerConfigurationException::class);
        RootCollection::fromConfiguration($this->config($this->project, false));
    }

    public function testProjectRootIsAllowedOnlyWithExplicitOptIn(): void
    {
        $collection = RootCollection::fromConfiguration($this->config($this->project, true));
        self::assertSame($this->project, $collection->get('projet')->path);
    }

    public function testParentRootIsAllowedAndHidesProjectByDefault(): void
    {
        $parent = dirname($this->project);
        $collection = RootCollection::fromConfiguration($this->config($parent, null));
        $root = $collection->get('projet');

        self::assertSame($this->project, $root->hiddenPaths[0]);
        $this->expectException(HttpException::class);
        (new PathResolver())->resolve($root, basename($this->project) . '/config/Configuration.php');
    }

    public function testParentRootDoesNotListProjectDirectoryByDefault(): void
    {
        $parent = dirname($this->project);
        $config = $this->config($parent, null);
        $files = new FileManagerService($config);
        $result = $files->list('projet', '', 1, 1000, 'name', 'asc', true, true);
        $names = array_column($result['entries'], 'name');

        self::assertNotContains(basename($this->project), $names);
    }

    public function testParentRootRevealsProjectOnlyWithOptIn(): void
    {
        $parent = dirname($this->project);
        $collection = RootCollection::fromConfiguration($this->config($parent, true));
        $root = $collection->get('projet');

        self::assertSame([], $root->hiddenPaths);
        $path = (new PathResolver())->resolve($root, basename($this->project) . '/config/Configuration.php');
        self::assertStringEndsWith('/config/Configuration.php', $path);
    }

    public function testOptionMustBeBoolean(): void
    {
        $this->expectException(FileManagerConfigurationException::class);
        RootCollection::fromConfiguration($this->config($this->project, 'yes'));
    }

    private function config(string $root, mixed $allowSensitive): Configuration
    {
        $values = [
            'schema' => 1,
            'app' => [
                'url' => 'https://localhost',
                'data_dir' => $this->temp->path('data'),
                'archive_dir' => $this->temp->path('archives'),
            ],
            'security' => ['app_key' => str_repeat('a', 64)],
            'mail' => [
                'transport' => 'mail',
                'from' => ['address' => 'test@example.test', 'name' => 'Test'],
            ],
            'file_manager' => [
                'roots' => [['id' => 'projet', 'label' => 'Projet', 'path' => $root]],
            ],
        ];
        if ($allowSensitive !== null) {
            $values['file_manager']['allow_sensitive_roots'] = $allowSensitive;
        }
        return Configuration::fromArray($values, dirname(__DIR__, 2));
    }
}
