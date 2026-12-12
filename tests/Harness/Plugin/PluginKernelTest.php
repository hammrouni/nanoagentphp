<?php

declare(strict_types=1);

namespace NanoAgent\Tests\Harness\Plugin;

use NanoAgent\Harness\Plugin\ManifestLoadedPlugin;
use NanoAgent\Harness\Plugin\Plugin;
use NanoAgent\Harness\Plugin\PluginException;
use NanoAgent\Harness\Plugin\PluginKernel;
use NanoAgent\Harness\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

class PluginKernelTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tempDirs) as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testRegistrationAndResolution(): void
    {
        $kernel = new PluginKernel();
        
        $plugin = new class implements Plugin {
            public function name(): string { return 'test-plugin'; }
            public function services(): array { return ['foo' => 'bar']; }
        };

        $kernel->register($plugin);
        
        $this->assertSame('bar', $kernel->getService('foo'));
    }

    public function testDuplicatePluginRejection(): void
    {
        $kernel = new PluginKernel();
        
        $plugin = new class implements Plugin {
            public function name(): string { return 'test-plugin'; }
            public function services(): array { return []; }
        };

        $kernel->register($plugin);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Plugin already registered: test-plugin");
        $kernel->register($plugin);
    }

    public function testMissingServiceRejection(): void
    {
        $kernel = new PluginKernel();
        
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Service not found: missing");
        $kernel->getService('missing');
    }

    public function testDuplicateServiceRejection(): void
    {
        $kernel = new PluginKernel();
        
        $plugin1 = new class implements Plugin {
            public function name(): string { return 'p1'; }
            public function services(): array { return ['foo' => 'v1']; }
        };
        $plugin2 = new class implements Plugin {
            public function name(): string { return 'p2'; }
            public function services(): array { return ['foo' => 'v2']; }
        };

        $kernel->register($plugin1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Service already registered: foo");
        $kernel->register($plugin2);
    }

    public function testManifestParsing(): void
    {
        $dir = $this->makeTempDir();
        $manifestPath = $dir . DIRECTORY_SEPARATOR . 'plugin.json';
        file_put_contents($manifestPath, json_encode([
            'name' => 'demo-plugin',
            'version' => '1.2.3',
            'provides' => ['demo.service', 'demo.capability'],
            'requires' => ['core'],
            'capabilities' => ['observe', 'trace'],
        ], JSON_THROW_ON_ERROR));

        $manifest = PluginManifest::fromFile($manifestPath);

        $this->assertSame('demo-plugin', $manifest->name);
        $this->assertSame('1.2.3', $manifest->version);
        $this->assertSame(['demo.service', 'demo.capability'], $manifest->provides);
        $this->assertSame(['core'], $manifest->requires);
        $this->assertSame(['observe', 'trace'], $manifest->capabilities);
        $this->assertSame('plugin.php', $manifest->entrypoint);
        $this->assertSame($dir, $manifest->path);
    }

    public function testManifestParsingFailsOnMissingRequiredField(): void
    {
        $dir = $this->makeTempDir();
        $manifestPath = $dir . DIRECTORY_SEPARATOR . 'plugin.json';
        file_put_contents($manifestPath, json_encode([
            'name' => 'broken',
            'version' => '1.0.0',
            'provides' => [],
            'requires' => [],
            // capabilities missing
        ], JSON_THROW_ON_ERROR));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("missing required field 'capabilities'");
        PluginManifest::fromFile($manifestPath);
    }

    public function testFolderScanDiscoveryLoadsManifests(): void
    {
        $pluginsDir = $this->makeTempDir();
        $this->writePlugin($pluginsDir, 'alpha', [
            'name' => 'alpha',
            'version' => '1.0.0',
            'provides' => ['alpha.service'],
            'requires' => [],
            'capabilities' => ['alpha-cap'],
        ], "<?php\nreturn ['alpha.service' => (object)['name' => 'alpha']];\n");

        $this->writePlugin($pluginsDir, 'beta', [
            'name' => 'beta',
            'version' => '0.1.0',
            'provides' => ['beta.service'],
            'requires' => [],
            'capabilities' => [],
        ], "<?php\nreturn ['beta.service' => 'beta'];\n");

        $kernel = new PluginKernel();
        $loaded = $kernel->loadFromDirectory($pluginsDir);

        $this->assertCount(2, $loaded);
        $this->assertSame('alpha', $loaded[0]->name);
        $this->assertSame('beta', $loaded[1]->name);
        $this->assertTrue($kernel->hasService('alpha.service'));
        $this->assertTrue($kernel->hasService('beta.service'));
        $this->assertSame('beta', $kernel->getService('beta.service'));
        $this->assertInstanceOf(ManifestLoadedPlugin::class, $kernel->getPlugin('alpha'));
    }

    public function testRequiresOrderingIsDeterministic(): void
    {
        $pluginsDir = $this->makeTempDir();
        // Intentionally create in names that would sort alphabetically as c, b, a,
        // but dependency order requires a -> b -> c.
        $this->writePlugin($pluginsDir, 'c-plugin', [
            'name' => 'c-plugin',
            'version' => '1.0.0',
            'provides' => ['c.service'],
            'requires' => ['b.service'],
            'capabilities' => [],
        ], "<?php\nreturn ['c.service' => 'c'];\n");
        $this->writePlugin($pluginsDir, 'a-plugin', [
            'name' => 'a-plugin',
            'version' => '1.0.0',
            'provides' => ['a.service'],
            'requires' => [],
            'capabilities' => [],
        ], "<?php\nreturn ['a.service' => 'a'];\n");
        $this->writePlugin($pluginsDir, 'b-plugin', [
            'name' => 'b-plugin',
            'version' => '1.0.0',
            'provides' => ['b.service'],
            'requires' => ['a.service'],
            'capabilities' => [],
        ], "<?php\nreturn ['b.service' => 'b'];\n");

        $kernel = new PluginKernel();
        $loaded = $kernel->loadFromDirectory($pluginsDir);

        $this->assertSame(['a-plugin', 'b-plugin', 'c-plugin'], array_map(
            static fn(PluginManifest $m): string => $m->name,
            $loaded
        ));
    }

    public function testMissingDependencyFailsLoudly(): void
    {
        $pluginsDir = $this->makeTempDir();
        $this->writePlugin($pluginsDir, 'needs-missing', [
            'name' => 'needs-missing',
            'version' => '1.0.0',
            'provides' => [],
            'requires' => ['missing.capability'],
            'capabilities' => [],
        ], "<?php\nreturn [];\n");

        $kernel = new PluginKernel();

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage("requires 'missing.capability'");
        $kernel->loadFromDirectory($pluginsDir);
    }

    public function testCircularDependencyFailsLoudly(): void
    {
        $pluginsDir = $this->makeTempDir();
        $this->writePlugin($pluginsDir, 'a', [
            'name' => 'a',
            'version' => '1.0.0',
            'provides' => ['a.cap'],
            'requires' => ['b.cap'],
            'capabilities' => [],
        ], "<?php\nreturn ['a.cap' => true];\n");
        $this->writePlugin($pluginsDir, 'b', [
            'name' => 'b',
            'version' => '1.0.0',
            'provides' => ['b.cap'],
            'requires' => ['a.cap'],
            'capabilities' => [],
        ], "<?php\nreturn ['b.cap' => true];\n");

        $kernel = new PluginKernel();

        $this->expectException(PluginException::class);
        $this->expectExceptionMessage('Circular plugin dependency detected');
        $kernel->loadFromDirectory($pluginsDir);
    }

    public function testConfigEnableDisableFiltersPlugins(): void
    {
        $pluginsDir = $this->makeTempDir();
        $this->writePlugin($pluginsDir, 'enabled-plugin', [
            'name' => 'enabled-plugin',
            'version' => '1.0.0',
            'provides' => ['enabled.service'],
            'requires' => [],
            'capabilities' => [],
        ], "<?php\nreturn ['enabled.service' => 'on'];\n");
        $this->writePlugin($pluginsDir, 'disabled-plugin', [
            'name' => 'disabled-plugin',
            'version' => '1.0.0',
            'provides' => ['disabled.service'],
            'requires' => [],
            'capabilities' => [],
        ], "<?php\nreturn ['disabled.service' => 'off'];\n");

        $kernel = new PluginKernel();
        $loaded = $kernel->loadFromDirectory($pluginsDir, [
            'plugins' => [
                'disabled-plugin' => ['enabled' => false],
                'enabled-plugin' => ['enabled' => true],
            ],
        ]);

        $this->assertSame(['enabled-plugin'], array_map(
            static fn(PluginManifest $m): string => $m->name,
            $loaded
        ));
        $this->assertTrue($kernel->hasService('enabled.service'));
        $this->assertFalse($kernel->hasService('disabled.service'));
    }

    public function testConfigDisabledListAndEnabledMapShapes(): void
    {
        $pluginsDir = $this->makeTempDir();
        $this->writePlugin($pluginsDir, 'p1', [
            'name' => 'p1', 'version' => '1.0.0', 'provides' => ['p1.s'], 'requires' => [], 'capabilities' => [],
        ], "<?php\nreturn ['p1.s' => 1];\n");
        $this->writePlugin($pluginsDir, 'p2', [
            'name' => 'p2', 'version' => '1.0.0', 'provides' => ['p2.s'], 'requires' => [], 'capabilities' => [],
        ], "<?php\nreturn ['p2.s' => 2];\n");

        $kernel1 = new PluginKernel();
        $kernel1->loadFromDirectory($pluginsDir, ['disabled' => ['p2']]);
        $this->assertTrue($kernel1->hasService('p1.s'));
        $this->assertFalse($kernel1->hasService('p2.s'));

        $kernel2 = new PluginKernel();
        $kernel2->loadFromDirectory($pluginsDir, ['enabled' => ['p2' => false, 'p1' => true]]);
        $this->assertTrue($kernel2->hasService('p1.s'));
        $this->assertFalse($kernel2->hasService('p2.s'));
    }

    public function testDisabledPluginDoesNotSatisfyDependency(): void
    {
        $pluginsDir = $this->makeTempDir();
        $this->writePlugin($pluginsDir, 'provider', [
            'name' => 'provider', 'version' => '1.0.0', 'provides' => ['dep.cap'], 'requires' => [], 'capabilities' => [],
        ], "<?php\nreturn ['dep.cap' => true];\n");
        $this->writePlugin($pluginsDir, 'consumer', [
            'name' => 'consumer', 'version' => '1.0.0', 'provides' => [], 'requires' => ['dep.cap'], 'capabilities' => [],
        ], "<?php\nreturn [];\n");

        $kernel = new PluginKernel();
        $this->expectException(PluginException::class);
        $this->expectExceptionMessage("requires 'dep.cap'");
        $kernel->loadFromDirectory($pluginsDir, ['plugins' => ['provider' => ['enabled' => false]]]);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writePlugin(string $pluginsDir, string $folder, array $manifest, string $entrypointCode): void
    {
        $dir = $pluginsDir . DIRECTORY_SEPARATOR . $folder;
        if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create plugin dir: {$dir}");
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'plugin.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'plugin.php', $entrypointCode);
    }

    private function makeTempDir(): string
    {
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nanoagent-plugin-test-';
        $dir = $base . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create temp dir: {$dir}");
        }
        $this->tempDirs[] = $dir;
        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
