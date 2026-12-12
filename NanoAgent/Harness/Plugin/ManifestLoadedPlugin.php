<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Plugin;

/**
 * Adapter for directory-loaded plugins (PK2).
 *
 * Allows plugin.php to return either a Plugin instance or an array of services.
 */
final class ManifestLoadedPlugin implements Plugin
{
    private PluginManifest $manifest;
    /** @var array<string, mixed> */
    private array $services;

    /**
     * @param array<string, mixed> $services
     */
    public function __construct(PluginManifest $manifest, array $services)
    {
        $this->manifest = $manifest;
        $this->services = $services;
    }

    public function name(): string
    {
        return $this->manifest->name;
    }

    public function services(): array
    {
        return $this->services;
    }

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }
}
