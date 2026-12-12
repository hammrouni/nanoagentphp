<?php

declare(strict_types=1);

namespace NanoAgent\Governance;

/**
 * Rule-based policy engine (G1/VOS-814).
 *
 * Loads a policy.json file with ordered rules, first match wins.
 * Effects: allow, deny, require-approval. Default behavior is deny-by-default
 * for write/unclassified tools.
 */
final class PolicyEngine implements Policy
{
    /** @var array<int, array<string, mixed>> */
    private array $rules;

    /** @var array{read: string, write: string, unclassified: string} */
    private array $defaults;

    /** @var string[] */
    private array $writeTools;

    /** @var string[] */
    private array $readTools;

    /**
     * @param array<string, mixed> $config Parsed policy config.
     */
    private function __construct(array $config)
    {
        $defaults = $config['default'] ?? [];
        if (!is_array($defaults)) {
            throw new PolicyException('Policy "default" must be an object.');
        }

        $readDefault = $defaults['read'] ?? 'allow';
        $writeDefault = $defaults['write'] ?? 'deny';
        $unclassifiedDefault = $defaults['unclassified'] ?? 'deny';

        if (!in_array($readDefault, [PolicyDecision::ALLOW, PolicyDecision::REQUIRE_APPROVAL], true)) {
            throw new PolicyException('Policy default.read must be "allow" or "require-approval".');
        }
        if ($writeDefault !== PolicyDecision::DENY) {
            throw new PolicyException('Policy default.write must be "deny" in v1.');
        }
        if ($unclassifiedDefault !== PolicyDecision::DENY) {
            throw new PolicyException('Policy default.unclassified must be "deny" in v1.');
        }

        $this->defaults = [
            'read' => $readDefault,
            'write' => $writeDefault,
            'unclassified' => $unclassifiedDefault,
        ];

        $this->writeTools = $this->normalizeStringList($config['write_tools'] ?? [], 'write_tools');
        $this->readTools = $this->normalizeStringList($config['read_tools'] ?? [], 'read_tools');

        $rules = $config['rules'] ?? [];
        if (!is_array($rules)) {
            throw new PolicyException('Policy "rules" must be an array.');
        }

        $seenIds = [];
        $validatedRules = [];
        foreach ($rules as $index => $rule) {
            if (!is_array($rule)) {
                throw new PolicyException("Policy rule at index {$index} must be an object.");
            }
            $validatedRules[] = $this->validateRule($rule, $index, $seenIds);
            $seenIds[(string) $rule['id']] = true;
        }

        $this->rules = $validatedRules;
        $this->warnShadowedRules($validatedRules);
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new PolicyException("Policy file not found: {$path}");
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new PolicyException("Unable to read policy file: {$path}");
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new PolicyException("Invalid JSON in policy file {$path}: " . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new PolicyException("Policy file {$path} must decode to an object.");
        }

        return self::fromArray($decoded);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $version = $config['version'] ?? null;
        if ($version !== 1) {
            throw new PolicyException('Unsupported policy version: ' . var_export($version, true));
        }
        return new self($config);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function decide(string $action, array $context): PolicyDecision
    {
        $tool = $this->resolveTool($action, $context);
        $args = $this->resolveArgs($context);
        $ctx = $this->resolveCtx($context);
        $roles = $this->resolveRoles($context);
        $toolCallId = isset($context['tool_call_id']) && is_string($context['tool_call_id']) ? $context['tool_call_id'] : '';

        foreach ($this->rules as $rule) {
            if (!$this->ruleMatchesRoles($rule, $roles)) {
                continue;
            }
            if (!$this->ruleMatchesTool($rule, $tool)) {
                continue;
            }
            if (!$this->conditionMatches($rule['when'] ?? null, $args, $ctx)) {
                continue;
            }

            $reason = isset($rule['reason']) && is_string($rule['reason']) ? $rule['reason'] : '';
            return new PolicyDecision(
                (string) $rule['effect'],
                (string) $rule['id'],
                $reason,
                $toolCallId,
                $tool
            );
        }

        return $this->defaultDecision($tool, $toolCallId);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function resolveTool(string $action, array $context): string
    {
        $tool = $context['tool'] ?? $action;
        return is_string($tool) && $tool !== '' ? $tool : $action;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null Null means invalid/missing args for condition evaluation.
     */
    private function resolveArgs(array $context): ?array
    {
        if (!array_key_exists('args', $context)) {
            // Backward-compatible: if no explicit args key, treat context as args-like input
            // only when it does not look like a governance context envelope.
            $envelopeKeys = ['role', 'roles', 'groups', 'ctx', 'tool', 'tenant_id', 'session_id', 'run_id', 'trace_id', 'principal', 'tool_call_id'];
            foreach ($envelopeKeys as $key) {
                if (array_key_exists($key, $context)) {
                    return [];
                }
            }
            return $context;
        }

        $args = $context['args'];
        return is_array($args) ? $args : null;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function resolveCtx(array $context): array
    {
        $ctx = $context['ctx'] ?? [];
        if (!is_array($ctx)) {
            $ctx = [];
        }

        // Promote common envelope fields into ctx for convenient conditions.
        foreach (['tenant_id', 'tenantId', 'session_id', 'sessionId', 'run_id', 'runId', 'trace_id', 'traceId', 'env'] as $key) {
            if (array_key_exists($key, $context) && !array_key_exists($key, $ctx)) {
                $ctx[$key] = $context[$key];
            }
        }

        $principal = $context['principal'] ?? null;
        if (is_array($principal)) {
            foreach ($principal as $key => $value) {
                if (is_string($key) && !array_key_exists($key, $ctx)) {
                    $ctx[$key] = $value;
                }
            }
        }

        return $ctx;
    }

    /**
     * @param array<string, mixed> $context
     * @return string[]
     */
    private function resolveRoles(array $context): array
    {
        $roles = [];
        $role = $context['role'] ?? null;
        if (is_string($role) && $role !== '') {
            $roles[] = $role;
        }

        foreach (['roles', 'groups'] as $key) {
            $value = $context[$key] ?? null;
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && $item !== '') {
                        $roles[] = $item;
                    }
                }
            }
        }

        $principal = $context['principal'] ?? null;
        if (is_array($principal)) {
            foreach (['role', 'roles', 'groups'] as $key) {
                $value = $principal[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    $roles[] = $value;
                }
                if (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_string($item) && $item !== '') {
                            $roles[] = $item;
                        }
                    }
                }
            }
        }

        $roles = array_values(array_unique($roles));
        return $roles;
    }

    /**
     * @param array<string, mixed> $rule
     * @param string[] $roles
     */
    private function ruleMatchesRoles(array $rule, array $roles): bool
    {
        $ruleRoles = $rule['roles'];
        if (in_array('*', $ruleRoles, true)) {
            return true;
        }
        foreach ($roles as $role) {
            if (in_array($role, $ruleRoles, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function ruleMatchesTool(array $rule, string $tool): bool
    {
        $patterns = $rule['tools'];
        foreach ($patterns as $pattern) {
            if ($pattern === '*' || fnmatch($pattern, $tool)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param mixed $when
     * @param array<string, mixed>|null $args
     * @param array<string, mixed> $ctx
     */
    private function conditionMatches($when, ?array $args, array $ctx): bool
    {
        if ($when === null) {
            return true;
        }
        if (!is_array($when)) {
            return false;
        }

        if (isset($when['all'])) {
            $all = $when['all'];
            if (!is_array($all)) {
                return false;
            }
            foreach ($all as $condition) {
                if (!$this->conditionMatches($condition, $args, $ctx)) {
                    return false;
                }
            }
            return true;
        }

        if (isset($when['any'])) {
            $any = $when['any'];
            if (!is_array($any)) {
                return false;
            }
            foreach ($any as $condition) {
                if ($this->conditionMatches($condition, $args, $ctx)) {
                    return true;
                }
            }
            return false;
        }

        if (isset($when['not'])) {
            return !$this->conditionMatches($when['not'], $args, $ctx);
        }

        return $this->leafMatches($when, $args, $ctx);
    }

    /**
     * @param array<string, mixed> $leaf
     * @param array<string, mixed>|null $args
     * @param array<string, mixed> $ctx
     */
    private function leafMatches(array $leaf, ?array $args, array $ctx): bool
    {
        $source = $leaf['source'] ?? null;
        $op = $leaf['op'] ?? null;
        if (!is_string($source) || !is_string($op)) {
            return false;
        }

        [$exists, $value] = $this->resolveSource($source, $args, $ctx);
        $expected = $leaf['value'] ?? null;

        if ($op === 'exists') {
            $wantExists = $expected === null ? true : (bool) $expected;
            return $wantExists ? $exists : !$exists;
        }

        if (!$exists) {
            return false;
        }

        return $this->compare($op, $value, $expected);
    }

    /**
     * @param array<string, mixed>|null $args
     * @param array<string, mixed> $ctx
     * @return array{0: bool, 1: mixed}
     */
    private function resolveSource(string $source, ?array $args, array $ctx): array
    {
        if (str_starts_with($source, 'args.')) {
            if ($args === null) {
                return [false, null];
            }
            $key = substr($source, 5);
            if ($key === '' || str_contains($key, '.')) {
                return [false, null];
            }
            if (!array_key_exists($key, $args)) {
                return [false, null];
            }
            $value = $args[$key];
            if ($value === null) {
                return [false, null];
            }
            return [true, $value];
        }

        if (str_starts_with($source, 'ctx.')) {
            $key = substr($source, 4);
            if ($key === '' || str_contains($key, '.')) {
                return [false, null];
            }
            if (!array_key_exists($key, $ctx)) {
                return [false, null];
            }
            $value = $ctx[$key];
            if ($value === null) {
                return [false, null];
            }
            return [true, $value];
        }

        return [false, null];
    }

    private function compare(string $op, mixed $actual, mixed $expected): bool
    {
        switch ($op) {
            case 'eq':
                return $actual === $expected;
            case 'neq':
                return $actual !== $expected;
            case 'in':
                return is_array($expected) && in_array($actual, $expected, true);
            case 'not_in':
                return is_array($expected) && !in_array($actual, $expected, true);
            case 'contains':
                return is_string($actual) && is_string($expected) && str_contains($actual, $expected);
            case 'not_contains':
                return is_string($actual) && is_string($expected) && !str_contains($actual, $expected);
            case 'contains_any':
                if (!is_array($actual) || !is_array($expected)) {
                    return false;
                }
                foreach ($actual as $item) {
                    if (in_array($item, $expected, true)) {
                        return true;
                    }
                }
                return false;
            case 'gt':
            case 'gte':
            case 'lt':
            case 'lte':
                if (!is_numeric($actual) || !is_numeric($expected)) {
                    return false;
                }
                $a = (float) $actual;
                $b = (float) $expected;
                return match ($op) {
                    'gt' => $a > $b,
                    'gte' => $a >= $b,
                    'lt' => $a < $b,
                    'lte' => $a <= $b,
                };
            case 'matches':
                return is_string($actual) && is_string($expected)
                    && fnmatch($expected, self::resolveDotSegments($actual));
            default:
                return false;
        }
    }

    /**
     * Resolve "." and ".." path segments before a glob match, so "/docs/*" does
     * not match "/docs/../etc/passwd". Values without such segments are returned
     * unchanged. Tools must still resolve and confine paths themselves (symlinks,
     * URL encoding, case); this only keeps the policy check honest.
     */
    private static function resolveDotSegments(string $value): string
    {
        if (preg_match('#(^|[/\\\\])\.{1,2}([/\\\\]|$)#', $value) !== 1) {
            return $value;
        }

        $value = str_replace('\\', '/', $value);
        $absolute = $value[0] === '/';
        $segments = [];
        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments); // never climbs above the root
                continue;
            }
            $segments[] = $segment;
        }

        return ($absolute ? '/' : '') . implode('/', $segments);
    }

    private function defaultDecision(string $tool, string $toolCallId): PolicyDecision
    {
        if ($this->toolMatchesAny($tool, $this->writeTools)) {
            return PolicyDecision::deny('default.write', 'No matching rule; write tools denied by default.', $toolCallId, $tool);
        }
        if ($this->toolMatchesAny($tool, $this->readTools)) {
            $effect = $this->defaults['read'];
            $ruleId = 'default.read';
            $reason = 'No matching rule; read tool default applied.';
            return new PolicyDecision($effect, $ruleId, $reason, $toolCallId, $tool);
        }

        return PolicyDecision::deny('default.unclassified', 'No matching rule; unclassified tools denied by default.', $toolCallId, $tool);
    }

    /**
     * @param string[] $patterns
     */
    private function toolMatchesAny(string $tool, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '*' || fnmatch($pattern, $tool)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, bool> $seenIds
     * @return array<string, mixed>
     */
    private function validateRule(array $rule, int $index, array $seenIds): array
    {
        $id = $rule['id'] ?? null;
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            throw new PolicyException("Policy rule at index {$index} has invalid id.");
        }
        if (isset($seenIds[$id])) {
            throw new PolicyException("Duplicate policy rule id: {$id}");
        }

        $roles = $rule['roles'] ?? null;
        if (!is_array($roles) || count($roles) === 0) {
            throw new PolicyException("Policy rule {$id} must have non-empty roles.");
        }
        foreach ($roles as $role) {
            if (!is_string($role) || $role === '') {
                throw new PolicyException("Policy rule {$id} has invalid role.");
            }
        }

        $tools = $rule['tools'] ?? null;
        if (!is_array($tools) || count($tools) === 0) {
            throw new PolicyException("Policy rule {$id} must have non-empty tools.");
        }
        foreach ($tools as $tool) {
            if (!is_string($tool) || $tool === '') {
                throw new PolicyException("Policy rule {$id} has invalid tool pattern.");
            }
        }

        $effect = $rule['effect'] ?? null;
        if (!in_array($effect, [PolicyDecision::ALLOW, PolicyDecision::DENY, PolicyDecision::REQUIRE_APPROVAL], true)) {
            throw new PolicyException("Policy rule {$id} has invalid effect.");
        }

        if (array_key_exists('when', $rule)) {
            $this->validateCondition($rule['when'], $id);
        }

        $reason = $rule['reason'] ?? '';
        if (!is_string($reason)) {
            throw new PolicyException("Policy rule {$id} reason must be a string.");
        }

        return [
            'id' => $id,
            'roles' => array_values($roles),
            'tools' => array_values($tools),
            'effect' => $effect,
            'when' => $rule['when'] ?? null,
            'reason' => $reason,
        ];
    }

    /**
     * @param mixed $condition
     */
    private function validateCondition($condition, string $ruleId): void
    {
        if (!is_array($condition)) {
            throw new PolicyException("Policy rule {$ruleId} has invalid condition.");
        }

        $keys = array_keys($condition);
        if (isset($condition['all'])) {
            if ($keys !== ['all'] || !is_array($condition['all'])) {
                throw new PolicyException("Policy rule {$ruleId} has invalid 'all' condition.");
            }
            foreach ($condition['all'] as $child) {
                $this->validateCondition($child, $ruleId);
            }
            return;
        }
        if (isset($condition['any'])) {
            if ($keys !== ['any'] || !is_array($condition['any'])) {
                throw new PolicyException("Policy rule {$ruleId} has invalid 'any' condition.");
            }
            foreach ($condition['any'] as $child) {
                $this->validateCondition($child, $ruleId);
            }
            return;
        }
        if (isset($condition['not'])) {
            if ($keys !== ['not']) {
                throw new PolicyException("Policy rule {$ruleId} has invalid 'not' condition.");
            }
            $this->validateCondition($condition['not'], $ruleId);
            return;
        }

        $source = $condition['source'] ?? null;
        $op = $condition['op'] ?? null;
        if (!is_string($source) || !is_string($op)) {
            throw new PolicyException("Policy rule {$ruleId} has invalid leaf condition.");
        }
        if (!$this->isValidSource($source)) {
            throw new PolicyException("Policy rule {$ruleId} has invalid condition source: {$source}");
        }

        $allowedOps = ['eq', 'neq', 'in', 'not_in', 'contains', 'not_contains', 'contains_any', 'gt', 'gte', 'lt', 'lte', 'matches', 'exists'];
        if (!in_array($op, $allowedOps, true)) {
            throw new PolicyException("Policy rule {$ruleId} has invalid operator: {$op}");
        }

        if ($op !== 'exists' && !array_key_exists('value', $condition)) {
            throw new PolicyException("Policy rule {$ruleId} condition operator {$op} requires value.");
        }

        if (in_array($op, ['in', 'not_in', 'contains_any'], true) && !is_array($condition['value'] ?? null)) {
            throw new PolicyException("Policy rule {$ruleId} condition operator {$op} requires array value.");
        }

        if (in_array($op, ['contains', 'not_contains', 'matches'], true) && !is_string($condition['value'] ?? null)) {
            throw new PolicyException("Policy rule {$ruleId} condition operator {$op} requires string value.");
        }

        if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && !is_numeric($condition['value'] ?? null)) {
            throw new PolicyException("Policy rule {$ruleId} condition operator {$op} requires numeric value.");
        }
    }

    private function isValidSource(string $source): bool
    {
        if (str_starts_with($source, 'args.')) {
            $key = substr($source, 5);
            return $key !== '' && !str_contains($key, '.');
        }
        if (str_starts_with($source, 'ctx.')) {
            $key = substr($source, 4);
            return $key !== '' && !str_contains($key, '.');
        }
        return false;
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private function normalizeStringList($value, string $field): array
    {
        if (!is_array($value)) {
            throw new PolicyException("Policy \"{$field}\" must be an array.");
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw new PolicyException("Policy \"{$field}\" entries must be non-empty strings.");
            }
            $out[] = $item;
        }
        return array_values($out);
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     */
    private function warnShadowedRules(array $rules): void
    {
        $count = count($rules);
        for ($i = 0; $i < $count; $i++) {
            $rule = $rules[$i];
            if (($rule['when'] ?? null) !== null) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $later = $rules[$j];
                if (($later['when'] ?? null) !== null) {
                    continue;
                }
                if ($rule['roles'] === $later['roles'] && $rule['tools'] === $later['tools']) {
                    fwrite(STDERR, "Warning: policy rule {$later['id']} is shadowed by {$rule['id']}.\n");
                }
            }
        }
    }
}
