<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Plugin;

/**
 * Parsed and validated plugin.json manifest (PK2).
 *
 * Required fields: name, version, provides, requires, capabilities.
 */
final class PluginManifest
{
    public string $name;
    public string $version;
    /** @var list<string> */
    public array $provides;
    /** @var list<string> */
    public array $requires;
    /** @var list<string> */
    public array $capabilities;
    public string $entrypoint;
    public string $path;

    /**
     * @param list<string> $provides
     * @param list<string> $requires
     * @param list<string> $capabilities
     */
    public function __construct(
        string $name,
        string $version,
        array $provides,
        array $requires,
        array $capabilities,
        string $entrypoint = 'plugin.php',
        string $path = ''
    ) {
        $this->name = $name;
        $this->version = $version;
        $this->provides = array_values($provides);
        $this->requires = array_values($requires);
        $this->capabilities = array_values($capabilities);
        $this->entrypoint = $entrypoint;
        $this->path = $path;
    }

    /**
     * Parse and validate a plugin.json file.
     *
     * @throws \InvalidArgumentException on missing/invalid fields.
     */
    public static function fromFile(string $filePath): self
    {
        if (!is_file($filePath)) {
            throw new \InvalidArgumentException("Plugin manifest not found: {$filePath}");
        }

        $raw = file_get_contents($filePath);
        if ($raw === false) {
            throw new \InvalidArgumentException("Plugin manifest unreadable: {$filePath}");
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(
                "Plugin manifest is not valid JSON: {$filePath}: {$e->getMessage()}",
                0,
                $e
            );
        }

        if (!is_array($decoded)) {
            throw new \InvalidArgumentException("Plugin manifest must be a JSON object: {$filePath}");
        }

        /** @var array<string, mixed> $decoded */
        return self::fromArray($decoded, $filePath);
    }

    /**
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException
     */
    public static function fromArray(array $data, string $source = 'plugin.json'): self
    {
        foreach (['name', 'version', 'provides', 'requires', 'capabilities'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new \InvalidArgumentException(
                    "Plugin manifest missing required field '{$field}': {$source}"
                );
            }
        }

        $name = $data['name'];
        $version = $data['version'];
        if (!is_string($name) || trim($name) === '') {
            throw new \InvalidArgumentException("Plugin manifest field 'name' must be a non-empty string: {$source}");
        }
        if (!is_string($version) || trim($version) === '') {
            throw new \InvalidArgumentException("Plugin manifest field 'version' must be a non-empty string: {$source}");
        }

        $provides = self::stringList($data['provides'], 'provides', $source);
        $requires = self::stringList($data['requires'], 'requires', $source);
        $capabilities = self::stringList($data['capabilities'], 'capabilities', $source);

        $entrypoint = $data['entrypoint'] ?? 'plugin.php';
        if (!is_string($entrypoint) || trim($entrypoint) === '') {
            throw new \InvalidArgumentException("Plugin manifest field 'entrypoint' must be a non-empty string: {$source}");
        }

        $path = dirname($source);
        if ($path === '.') {
            $path = '';
        }

        return new self($name, $version, $provides, $requires, $capabilities, $entrypoint, $path);
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private static function stringList(mixed $value, string $field, string $source): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException(
                "Plugin manifest field '{$field}' must be an array of strings: {$source}"
            );
        }

        $out = [];
        foreach ($value as $i => $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new \InvalidArgumentException(
                    "Plugin manifest field '{$field}[{$i}]' must be a non-empty string: {$source}"
                );
            }
            $out[] = $item;
        }

        return $out;
    }
}
