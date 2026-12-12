<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Plugin;

class PluginKernel
{
    /** @var array<string, Plugin> */
    private array $plugins = [];

    /** @var array<string, mixed> */
    private array $services = [];

    /** @var array<string, PluginManifest> */
    private array $manifests = [];

    /**
     * Register an in-code plugin (existing path, preserved for BC).
     */
    public function register(Plugin $plugin): void
    {
        $this->registerPlugin($plugin, null);
    }

    /**
     * Scan a plugins directory for plugin folders containing plugin.json manifests (PK2),
     * resolve requires/provides ordering (PK3), fail loudly on missing/circular deps (PK4),
     * and honor config-driven enable/disable (PK5).
     *
     * Config shapes supported (explicit config input):
     * - ['plugins' => ['name' => ['enabled' => bool, ...]]]
     * - ['enabled' => ['name' => bool]]  (map)
     * - ['disabled' => ['name', ...]]    (list)
     *
     * @param array<string, mixed> $config
     * @return list<PluginManifest> loaded manifests in load order
     */
    public function loadFromDirectory(string $directory, array $config = []): array
    {
        $manifests = $this->scanManifests($directory);
        $enabled = $this->filterEnabled($manifests, $config);
        $ordered = $this->resolveLoadOrder($enabled);

        // Validate everything we can before running any plugin code: name clashes
        // with already-registered plugins and every entrypoint path.
        $files = [];
        foreach ($ordered as $manifest) {
            if (isset($this->plugins[$manifest->name])) {
                throw new PluginException("Plugin already registered: {$manifest->name}");
            }
            $files[$manifest->name] = $this->resolveEntrypoint($manifest);
        }

        // Load all plugins first, then commit them together, so a failure (bad
        // entrypoint result, service clash) registers nothing. Entrypoints that
        // already ran may still have had side effects of their own.
        $plugins = [];
        $newServices = [];
        foreach ($ordered as $manifest) {
            $plugin = $this->loadManifestPlugin($manifest, $files[$manifest->name]);
            foreach (array_keys($plugin->services()) as $serviceName) {
                if (array_key_exists($serviceName, $this->services) || isset($newServices[$serviceName])) {
                    throw new PluginException(
                        "Service already registered: {$serviceName} (plugin {$manifest->name})"
                    );
                }
                $newServices[$serviceName] = true;
            }
            $plugins[] = [$plugin, $manifest];
        }

        $loaded = [];
        foreach ($plugins as [$plugin, $manifest]) {
            $this->registerPlugin($plugin, $manifest);
            $loaded[] = $manifest;
        }

        return $loaded;
    }

    /**
     * @return list<PluginManifest>
     */
    public function scanManifests(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new PluginException("Plugin directory not found: {$directory}");
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new PluginException("Plugin directory unreadable: {$directory}");
        }

        $manifests = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $pluginDir = $directory . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($pluginDir)) {
                continue;
            }
            $manifestFile = $pluginDir . DIRECTORY_SEPARATOR . 'plugin.json';
            if (!is_file($manifestFile)) {
                continue;
            }
            $manifests[] = PluginManifest::fromFile($manifestFile);
        }

        usort($manifests, static fn(PluginManifest $a, PluginManifest $b): int => strcmp($a->name, $b->name));
        return $manifests;
    }

    /**
     * @param list<PluginManifest> $manifests
     * @param array<string, mixed> $config
     * @return list<PluginManifest>
     */
    public function filterEnabled(array $manifests, array $config): array
    {
        $enabled = [];
        foreach ($manifests as $manifest) {
            if ($this->isEnabled($manifest->name, $config)) {
                $enabled[] = $manifest;
            }
        }
        return $enabled;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function isEnabled(string $pluginName, array $config): bool
    {
        // Shape 1: ['plugins' => ['name' => ['enabled' => bool]]]
        if (isset($config['plugins']) && is_array($config['plugins'])) {
            $plugins = $config['plugins'];
            if (array_key_exists($pluginName, $plugins) && is_array($plugins[$pluginName])) {
                $pluginConfig = $plugins[$pluginName];
                if (array_key_exists('enabled', $pluginConfig)) {
                    return (bool) $pluginConfig['enabled'];
                }
            }
        }

        // Shape 2: ['enabled' => ['name' => bool]] (explicit map)
        if (isset($config['enabled']) && is_array($config['enabled'])) {
            $enabledMap = $config['enabled'];
            // Distinguish map from list: if it's a list of names, treat as allowlist.
            if ($this->isList($enabledMap)) {
                /** @var list<mixed> $enabledMap */
                return in_array($pluginName, $enabledMap, true);
            }
            if (array_key_exists($pluginName, $enabledMap)) {
                return (bool) $enabledMap[$pluginName];
            }
        }

        // Shape 3: ['disabled' => ['name', ...]]
        if (isset($config['disabled']) && is_array($config['disabled'])) {
            /** @var array<mixed> $disabled */
            $disabled = $config['disabled'];
            if (in_array($pluginName, $disabled, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve deterministic load order by requires/provides (PK3).
     * Fails loudly on missing dependencies and circular dependencies (PK4).
     *
     * @param list<PluginManifest> $manifests
     * @return list<PluginManifest>
     */
    public function resolveLoadOrder(array $manifests): array
    {
        /** @var array<string, PluginManifest> $byName */
        $byName = [];
        /** @var array<string, string> $providedBy capability/service -> plugin name */
        $providedBy = [];

        foreach ($manifests as $manifest) {
            if (isset($byName[$manifest->name])) {
                throw new PluginException("Duplicate plugin manifest name: {$manifest->name}");
            }
            $byName[$manifest->name] = $manifest;
        }

        // Build provider map: plugin name and each provides entry can satisfy requirements.
        foreach ($manifests as $manifest) {
            $this->registerProvider($providedBy, $manifest->name, $manifest->name, $manifest->name);
            foreach ($manifest->provides as $provided) {
                $this->registerProvider($providedBy, $provided, $manifest->name, $manifest->name);
            }
        }

        // Plugins already registered (in code via register(), or by an earlier
        // loadFromDirectory()) satisfy requirements without adding ordering edges.
        $alreadyLoaded = [];
        foreach ($this->plugins as $loadedName => $loadedPlugin) {
            $alreadyLoaded[$loadedName] = true;
            $loadedManifest = $this->manifests[$loadedName] ?? null;
            foreach ($loadedManifest !== null ? $loadedManifest->provides : [] as $provided) {
                $alreadyLoaded[$provided] = true;
            }
        }

        // Validate missing dependencies and build dependency edges.
        /** @var array<string, array<string, true>> $deps name -> required plugin names */
        $deps = [];
        foreach ($manifests as $manifest) {
            $deps[$manifest->name] = [];
            foreach ($manifest->requires as $requirement) {
                if (!isset($providedBy[$requirement]) && isset($alreadyLoaded[$requirement])) {
                    continue;
                }
                $provider = $providedBy[$requirement] ?? null;
                if ($provider === null) {
                    throw new PluginException(
                        "Plugin '{$manifest->name}' requires '{$requirement}', but no loaded plugin provides it"
                    );
                }
                if ($provider !== $manifest->name) {
                    $deps[$manifest->name][$provider] = true;
                }
            }
        }

        // Deterministic topological sort (Kahn's algorithm) with alphabetical tie-breaking.
        /** @var array<string, int> $inDegree */
        $inDegree = [];
        /** @var array<string, array<string, true>> $dependents provider -> dependents */
        $dependents = [];
        $names = array_keys($byName);
        sort($names);
        foreach ($names as $name) {
            $inDegree[$name] = count($deps[$name]);
            $dependents[$name] = [];
        }
        foreach ($deps as $name => $reqs) {
            foreach (array_keys($reqs) as $reqName) {
                $dependents[$reqName][$name] = true;
            }
        }

        /** @var list<string> $ready */
        $ready = [];
        foreach ($names as $name) {
            if ($inDegree[$name] === 0) {
                $ready[] = $name;
            }
        }
        sort($ready);

        /** @var list<PluginManifest> $ordered */
        $ordered = [];
        while ($ready !== []) {
            $current = array_shift($ready);
            $ordered[] = $byName[$current];

            $dependentNames = array_keys($dependents[$current]);
            sort($dependentNames);
            foreach ($dependentNames as $dependent) {
                $inDegree[$dependent]--;
                if ($inDegree[$dependent] === 0) {
                    $ready[] = $dependent;
                    sort($ready);
                }
            }
        }

        if (count($ordered) !== count($byName)) {
            $cycleNodes = [];
            foreach ($names as $name) {
                if ($inDegree[$name] > 0) {
                    $cycleNodes[] = $name;
                }
            }
            sort($cycleNodes);
            throw new PluginException(
                'Circular plugin dependency detected: ' . implode(' -> ', $this->describeCycle($cycleNodes, $deps))
            );
        }

        return $ordered;
    }

    public function getService(string $serviceName): mixed
    {
        if (!array_key_exists($serviceName, $this->services)) {
            throw new \InvalidArgumentException("Service not found: $serviceName");
        }

        return $this->services[$serviceName];
    }

    public function hasService(string $serviceName): bool
    {
        return array_key_exists($serviceName, $this->services);
    }

    /**
     * @return array<string, Plugin>
     */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /**
     * @return array<string, PluginManifest>
     */
    public function getManifests(): array
    {
        return $this->manifests;
    }

    public function getPlugin(string $name): Plugin
    {
        if (!isset($this->plugins[$name])) {
            throw new \InvalidArgumentException("Plugin not found: $name");
        }
        return $this->plugins[$name];
    }

    private function registerPlugin(Plugin $plugin, ?PluginManifest $manifest): void
    {
        $name = $plugin->name();
        if (isset($this->plugins[$name])) {
            throw new \InvalidArgumentException("Plugin already registered: $name");
        }

        // Check every service before touching state, so a clash never leaves a
        // half-registered plugin behind.
        $services = $plugin->services();
        foreach (array_keys($services) as $serviceName) {
            if (array_key_exists($serviceName, $this->services)) {
                throw new PluginException("Service already registered: $serviceName");
            }
        }

        $this->plugins[$name] = $plugin;
        if ($manifest !== null) {
            $this->manifests[$name] = $manifest;
        }
        foreach ($services as $serviceName => $service) {
            $this->services[$serviceName] = $service;
        }
    }

    /**
     * Resolve a manifest's entrypoint to a real file inside the plugin's own
     * directory. Absolute paths, ".." segments and symlinks that escape the
     * directory are refused, so a manifest cannot make the kernel run an
     * arbitrary PHP file elsewhere on disk.
     */
    private function resolveEntrypoint(PluginManifest $manifest): string
    {
        $entrypoint = str_replace('\\', '/', $manifest->entrypoint);
        if (
            str_starts_with($entrypoint, '/')
            || preg_match('#^[A-Za-z]:#', $entrypoint) === 1
            || in_array('..', explode('/', $entrypoint), true)
        ) {
            throw new PluginException(
                "Plugin '{$manifest->name}' entrypoint must be a relative path inside its directory: {$manifest->entrypoint}"
            );
        }

        $baseDir = realpath($manifest->path !== '' ? $manifest->path : '.');
        $file = $baseDir !== false ? realpath($baseDir . DIRECTORY_SEPARATOR . $entrypoint) : false;
        if ($baseDir === false || $file === false || !is_file($file)) {
            throw new PluginException(
                "Plugin '{$manifest->name}' entrypoint not found: {$manifest->entrypoint}"
            );
        }
        if (!str_starts_with($file, rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            throw new PluginException(
                "Plugin '{$manifest->name}' entrypoint resolves outside its directory: {$manifest->entrypoint}"
            );
        }

        return $file;
    }

    private function loadManifestPlugin(PluginManifest $manifest, string $file): Plugin
    {
        $result = require $file;

        if ($result instanceof Plugin) {
            return $this->adaptPlugin($result, $manifest);
        }

        if (is_array($result)) {
            /** @var array<string, mixed> $result */
            return new ManifestLoadedPlugin($manifest, $result);
        }

        throw new PluginException(
            "Plugin '{$manifest->name}' entrypoint must return a Plugin instance or array of services: {$file}"
        );
    }

    private function adaptPlugin(Plugin $plugin, PluginManifest $manifest): Plugin
    {
        // Ensure manifest name is authoritative for directory-loaded plugins.
        if ($plugin->name() === $manifest->name) {
            return $plugin;
        }

        return new ManifestLoadedPlugin($manifest, $plugin->services());
    }

    /**
     * @param array<string, string> $providedBy
     */
    private function registerProvider(array &$providedBy, string $key, string $provider, string $manifestName): void
    {
        if (isset($providedBy[$key]) && $providedBy[$key] !== $provider) {
            throw new PluginException(
                "Duplicate provider for '{$key}': '{$providedBy[$key]}' and '{$provider}' (manifest {$manifestName})"
            );
        }
        $providedBy[$key] = $provider;
    }

    /**
     * @param array<mixed> $value
     */
    private function isList(array $value): bool
    {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }
        $i = 0;
        foreach ($value as $k => $_) {
            if ($k !== $i) {
                return false;
            }
            $i++;
        }
        return true;
    }

    /**
     * @param list<string> $cycleNodes
     * @param array<string, array<string, true>> $deps
     * @return list<string>
     */
    private function describeCycle(array $cycleNodes, array $deps): array
    {
        if ($cycleNodes === []) {
            return ['<unknown>'];
        }

        $cycleSet = array_fill_keys($cycleNodes, true);
        $start = $cycleNodes[0];
        $path = [$start];
        $visited = [$start => true];
        $current = $start;

        for ($i = 0; $i < count($cycleNodes) + 5; $i++) {
            $nextCandidates = [];
            foreach (array_keys($deps[$current] ?? []) as $dep) {
                if (isset($cycleSet[$dep])) {
                    $nextCandidates[] = $dep;
                }
            }
            sort($nextCandidates);
            if ($nextCandidates === []) {
                break;
            }

            $next = null;
            foreach ($nextCandidates as $candidate) {
                if (!isset($visited[$candidate])) {
                    $next = $candidate;
                    break;
                }
            }
            if ($next === null) {
                $next = $nextCandidates[0];
            }

            $path[] = $next;
            if ($next === $start) {
                return $path;
            }
            if (isset($visited[$next])) {
                // Found a cycle not starting at $start; rotate to show it clearly.
                $idx = array_search($next, $path, true);
                if ($idx !== false) {
                    $cycle = array_slice($path, $idx);
                    $cycle[] = $next;
                    return $cycle;
                }
                break;
            }
            $visited[$next] = true;
            $current = $next;
        }

        // Fallback: list involved nodes.
        $path = $cycleNodes;
        $path[] = $cycleNodes[0];
        return $path;
    }
}
