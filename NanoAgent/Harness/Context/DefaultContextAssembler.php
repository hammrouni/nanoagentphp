<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Context;

use InvalidArgumentException;

/**
 * Default context assembler: validates RunContext input and builds token-budgeted context.
 *
 * Trimming policy (deterministic):
 * 1. Token estimation is deterministic and dependency-free: estimateTokens() uses
 *    max(1, ceil(mb_strlen(text, 'UTF-8') / 4)). For message arrays, text includes
 *    role, content, name, and JSON-encoded tool_calls/tool_call_id when present.
 * 2. Messages are classified as critical or trim-eligible. Critical messages are preserved:
 *    - role === "system"
 *    - message['critical'] === true
 *    - message['pinned'] === true
 *    - message['metadata']['critical'|'pinned'] === true
 * 3. If total estimated tokens are within budget, messages are returned unchanged.
 * 4. Otherwise trim-eligible messages are dropped oldest-first (in original order) until
 *    the remaining messages fit the budget. Relative order of kept messages is preserved.
 *    An assistant message with tool_calls and the tool results answering it are dropped
 *    together, never one without the other; such a group is kept whole if any member
 *    is critical.
 * 5. If critical messages alone still exceed budget, remaining over-budget content is
 *    truncated deterministically from the end of non-system critical messages first, then
 *    system messages as an absolute last resort. Truncation appends " [...trimmed]".
 * 6. Identical input and budget always produce identical output.
 *
 * In assemble(), the prompt and the messages share one token budget: the prompt is
 * built first and the messages get the remainder.
 */
class DefaultContextAssembler implements ContextAssembler
{
    private const TRUNCATION_SUFFIX = ' [...trimmed]';

    /**
     * @param array<string, mixed> $input
     */
    public function assemble(array $input): RunContext
    {
        $tenantId = $this->requireString($input, 'tenantId', ['tenant_id']);
        $sessionId = $this->requireString($input, 'sessionId', ['session_id']);

        $runId = $this->optionalString($input, 'runId', ['run_id']) ?? uniqid('run_', true);
        $traceId = $this->optionalString($input, 'traceId', ['trace_id']) ?? $runId;
        $userId = $this->optionalString($input, 'userId', ['user_id']) ?? 'anonymous';

        $budget = $input['budget'] ?? [];
        if (!is_array($budget)) {
            throw new InvalidArgumentException('Invalid budget: expected array');
        }

        $deadline = $input['deadline'] ?? null;
        if ($deadline !== null && !is_int($deadline)) {
            throw new InvalidArgumentException('Invalid deadline: expected int|null');
        }

        $contextData = $input['contextData'] ?? ($input['context_data'] ?? []);
        if (!is_array($contextData)) {
            throw new InvalidArgumentException('Invalid contextData: expected array');
        }

        $roles = $this->resolveStringList($input, 'roles', 'role');
        $groups = $this->resolveStringList($input, 'groups', 'group');

        $principal = $input['principal'] ?? null;
        if (is_array($principal)) {
            $roles = array_values(array_unique(array_merge(
                $roles,
                $this->resolveStringList($principal, 'roles', 'role')
            )));
            $groups = array_values(array_unique(array_merge(
                $groups,
                $this->resolveStringList($principal, 'groups', 'group')
            )));
        }

        $tokenBudget = $this->extractTokenBudget($budget);
        $messages = $input['messages'] ?? null;
        $prompt = $input['prompt'] ?? $input['systemPrompt'] ?? null;

        // The prompt and the messages share ONE budget. The prompt (system
        // instructions + context data) is built first; the messages get what is
        // left, with at least 1 token so critical messages are still truncated
        // rather than dropped silently.
        $promptTokens = 0;
        if (is_string($prompt) && $tokenBudget !== null) {
            $contextData['prompt'] = $this->buildPrompt($prompt, $contextData, $tokenBudget);
            $promptTokens = $this->estimateTokens($contextData['prompt']);
        } elseif (is_string($prompt)) {
            $contextData['prompt'] = $prompt;
        }

        $hasMessages = is_array($messages);
        $messageTokens = 0;
        if ($hasMessages) {
            /** @var array<int, array<string, mixed>> $messages */
            $contextData['messages'] = $tokenBudget !== null
                ? $this->build($messages, max(1, $tokenBudget - $promptTokens))
                : array_values($messages);
            $messageTokens = $this->estimateMessagesTokens($contextData['messages']);
        }

        if ($tokenBudget !== null && (is_string($prompt) || $hasMessages)) {
            $contextData['token_budget'] = $tokenBudget;
            $contextData['token_estimate'] = $promptTokens + $messageTokens;
        }

        return new RunContext(
            tenantId: $tenantId,
            sessionId: $sessionId,
            runId: $runId,
            userId: $userId,
            budget: $budget,
            deadline: $deadline,
            contextData: $contextData,
            traceId: $traceId,
            roles: $roles,
            groups: $groups,
        );
    }

    /**
     * Deterministically trim messages to fit within a token budget.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public function build(array $messages, int $tokenBudget): array
    {
        if ($tokenBudget < 1) {
            throw new InvalidArgumentException('tokenBudget must be >= 1');
        }

        $normalized = array_values($messages);
        if ($normalized === []) {
            return [];
        }

        if ($this->estimateMessagesTokens($normalized) <= $tokenBudget) {
            return $normalized;
        }

        // Trim oldest-first, one unit at a time, preserving original relative order.
        // A unit is a single message, or an assistant message with tool_calls
        // together with the tool results answering it: providers reject a tool
        // result whose request is missing (and vice versa), so they go together.
        // A unit containing a critical message is never dropped.
        $eligibleUnits = [];
        foreach ($this->groupToolExchanges($normalized) as $unit) {
            $critical = false;
            foreach ($unit as $index) {
                if ($this->isCriticalMessage($normalized[$index])) {
                    $critical = true;
                    break;
                }
            }
            if (!$critical) {
                $eligibleUnits[] = $unit;
            }
        }

        $dropCount = 0;
        $dropped = [];
        $totalEligible = count($eligibleUnits);
        while ($dropCount < $totalEligible) {
            $candidateDropped = $dropped;
            foreach ($eligibleUnits[$dropCount] as $index) {
                $candidateDropped[$index] = true;
            }
            $candidate = [];
            foreach ($normalized as $index => $message) {
                if (!isset($candidateDropped[$index])) {
                    $candidate[] = $message;
                }
            }
            $dropped = $candidateDropped;
            $dropCount++;
            if ($this->estimateMessagesTokens($candidate) <= $tokenBudget) {
                return array_values($candidate);
            }
        }

        // All eligible messages dropped; keep critical only (in original order).
        $criticalOnly = [];
        foreach ($normalized as $index => $message) {
            if (!isset($dropped[$index])) {
                $criticalOnly[] = $message;
            }
        }
        if ($this->estimateMessagesTokens($criticalOnly) <= $tokenBudget) {
            return array_values($criticalOnly);
        }

        // Critical-only still exceeds budget: truncate deterministically.
        if ($criticalOnly === []) {
            return [];
        }
        return array_values($this->truncateToBudget($criticalOnly, $tokenBudget));
    }

    /**
     * Build a prompt string within a token budget.
     *
     * The system prompt is preserved first; context segments are included in deterministic
     * key order and trimmed oldest-first by segment order when over budget.
     *
     * @param array<string, mixed> $context
     */
    public function buildPrompt(string $systemPrompt, array $context, int $tokenBudget): string
    {
        if ($tokenBudget < 1) {
            throw new InvalidArgumentException('tokenBudget must be >= 1');
        }

        $segments = $this->normalizePromptContext($context);
        $rendered = $this->renderPrompt($systemPrompt, $segments);
        if ($this->estimateTokens($rendered) <= $tokenBudget) {
            return $rendered;
        }

        while ($segments !== [] && $this->estimateTokens($this->renderPrompt($systemPrompt, $segments)) > $tokenBudget) {
            array_shift($segments);
        }

        $rendered = $this->renderPrompt($systemPrompt, $segments);
        if ($this->estimateTokens($rendered) <= $tokenBudget) {
            return $rendered;
        }

        return $this->truncateTextToBudget($rendered, $tokenBudget);
    }

    /**
     * Deterministic token estimate. Dependency-free heuristic.
     */
    public function estimateTokens(string $text): int
    {
        if ($text === '') {
            return 1;
        }

        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        return max(1, (int) ceil($length / 4));
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    public function estimateMessagesTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $message) {
            $total += $this->estimateMessageTokens($message);
        }
        return $total;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function estimateMessageTokens(array $message): int
    {
        $parts = [];
        foreach (['role', 'content', 'name', 'tool_call_id'] as $key) {
            $value = $message[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $parts[] = $key . ':' . $value;
            }
        }

        if (isset($message['tool_calls'])) {
            $parts[] = 'tool_calls:' . json_encode($message['tool_calls'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if (isset($message['function_call'])) {
            $parts[] = 'function_call:' . json_encode($message['function_call'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($parts === []) {
            $parts[] = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $this->estimateTokens(implode("\n", $parts));
    }

    /**
     * @param array<string, mixed> $message
     */
    private function isCriticalMessage(array $message): bool
    {
        $role = $message['role'] ?? null;
        if ($role === 'system') {
            return true;
        }
        if (($message['critical'] ?? false) === true || ($message['pinned'] ?? false) === true) {
            return true;
        }
        $metadata = $message['metadata'] ?? null;
        if (is_array($metadata) && (($metadata['critical'] ?? false) === true || ($metadata['pinned'] ?? false) === true)) {
            return true;
        }
        return false;
    }

    /**
     * Split messages into droppable units: an assistant message carrying
     * tool_calls plus every later "tool" message whose tool_call_id belongs to
     * it forms one unit; every other message is a unit of its own.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return list<list<int>> Units in order of their first message.
     */
    private function groupToolExchanges(array $messages): array
    {
        $units = [];
        /** @var array<string, int> $unitByCallId tool_call_id => unit position */
        $unitByCallId = [];

        foreach ($messages as $index => $message) {
            $role = $message['role'] ?? null;
            $callId = $message['tool_call_id'] ?? null;

            if ($role === 'tool' && is_string($callId) && isset($unitByCallId[$callId])) {
                $units[$unitByCallId[$callId]][] = $index;
                continue;
            }

            $units[] = [$index];
            $position = count($units) - 1;

            $toolCalls = $message['tool_calls'] ?? null;
            if ($role === 'assistant' && is_array($toolCalls)) {
                foreach ($toolCalls as $toolCall) {
                    $id = is_array($toolCall) ? ($toolCall['id'] ?? null) : null;
                    if (is_string($id) && $id !== '') {
                        $unitByCallId[$id] = $position;
                    }
                }
            }
        }

        return $units;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function truncateToBudget(array $messages, int $tokenBudget): array
    {
        $result = array_values($messages);
        if ($this->estimateMessagesTokens($result) <= $tokenBudget) {
            return $result;
        }

        // Truncate non-system messages first (oldest first among them), then system messages.
        $indices = array_keys($result);
        $nonSystem = [];
        $system = [];
        foreach ($indices as $idx) {
            $role = $result[$idx]['role'] ?? null;
            if ($role === 'system') {
                $system[] = $idx;
            } else {
                $nonSystem[] = $idx;
            }
        }
        $orderedIndices = array_merge($nonSystem, $system);

        while ($this->estimateMessagesTokens($result) > $tokenBudget) {
            $changed = false;
            foreach ($orderedIndices as $idx) {
                if (!isset($result[$idx])) {
                    continue;
                }
                $content = $result[$idx]['content'] ?? '';
                if (!is_string($content)) {
                    $content = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $content = is_string($content) ? $content : '';
                }
                $trimmed = $this->shrinkContent($content, $tokenBudget, $result, $idx);
                if ($trimmed !== $content) {
                    $result[$idx]['content'] = $trimmed;
                    $changed = true;
                    if ($this->estimateMessagesTokens($result) <= $tokenBudget) {
                        return $result;
                    }
                }
            }
            if (!$changed) {
                // Absolute last resort: drop messages from oldest non-system, then oldest system.
                foreach ($orderedIndices as $pos => $idx) {
                    if (isset($result[$idx])) {
                        unset($result[$idx], $orderedIndices[$pos]);
                        $result = array_values($result);
                        $orderedIndices = array_values(array_map(static fn($i) => $i > $idx ? $i - 1 : $i, $orderedIndices));
                        $changed = true;
                        break;
                    }
                }
            }
            if (!$changed) {
                break;
            }
            $result = array_values($result);
            // Recompute indices after reindexing.
            $indices = array_keys($result);
            $nonSystem = [];
            $system = [];
            foreach ($indices as $i) {
                $role = $result[$i]['role'] ?? null;
                if ($role === 'system') {
                    $system[] = $i;
                } else {
                    $nonSystem[] = $i;
                }
            }
            $orderedIndices = array_merge($nonSystem, $system);
            if ($result === []) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    private function shrinkContent(string $content, int $tokenBudget, array $messages, int $index): string
    {
        $current = $content;
        $suffix = self::TRUNCATION_SUFFIX;
        if ($current === '') {
            return $current;
        }

        $withoutSuffix = str_ends_with($current, $suffix) ? substr($current, 0, -strlen($suffix)) : $current;
        $length = function_exists('mb_strlen') ? mb_strlen($withoutSuffix, 'UTF-8') : strlen($withoutSuffix);
        if ($length <= 1) {
            $candidate = $suffix;
        } else {
            $nextLength = max(0, (int) floor($length * 0.75));
            $candidateBody = function_exists('mb_substr')
                ? mb_substr($withoutSuffix, 0, $nextLength, 'UTF-8')
                : substr($withoutSuffix, 0, $nextLength);
            $candidate = rtrim($candidateBody) . $suffix;
        }

        if ($this->estimateTokens($candidate) >= $this->estimateTokens($current)) {
            // Guarantee progress.
            $nextLength = max(0, ((function_exists('mb_strlen') ? mb_strlen($withoutSuffix, 'UTF-8') : strlen($withoutSuffix))) - 8);
            $candidateBody = function_exists('mb_substr')
                ? mb_substr($withoutSuffix, 0, $nextLength, 'UTF-8')
                : substr($withoutSuffix, 0, $nextLength);
            $candidate = rtrim($candidateBody) . $suffix;
        }

        return $candidate;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int, array{key: string, value: string}>
     */
    private function normalizePromptContext(array $context): array
    {
        $segments = [];
        $excluded = ['messages', 'prompt', 'token_budget', 'token_estimate'];
        foreach ($context as $key => $value) {
            if (in_array($key, $excluded, true)) {
                continue;
            }
            if (is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))) {
                $segments[] = ['key' => (string) $key, 'value' => trim((string) $value)];
                continue;
            }
            if (is_array($value)) {
                $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $segments[] = ['key' => (string) $key, 'value' => is_string($json) ? $json : ''];
            }
        }
        return $segments;
    }

    /**
     * @param array<int, array{key: string, value: string}> $segments
     */
    private function renderPrompt(string $systemPrompt, array $segments): string
    {
        $prompt = $systemPrompt;
        if ($segments === []) {
            return $prompt;
        }
        $prompt .= "\n\n---\nContext Data:\n";
        foreach ($segments as $segment) {
            $prompt .= sprintf("\n[%s]:\n%s\n", $segment['key'], $segment['value']);
        }
        $prompt .= "\n---\n";
        return $prompt;
    }

    private function truncateTextToBudget(string $text, int $tokenBudget): string
    {
        if ($this->estimateTokens($text) <= $tokenBudget) {
            return $text;
        }
        $suffix = self::TRUNCATION_SUFFIX;
        $current = $text;
        while ($this->estimateTokens($current) > $tokenBudget) {
            $length = function_exists('mb_strlen') ? mb_strlen($current, 'UTF-8') : strlen($current);
            if ($length <= strlen($suffix) + 1) {
                $current = $suffix;
                break;
            }
            $nextLength = max(0, $length - 16);
            $body = function_exists('mb_substr') ? mb_substr($current, 0, $nextLength, 'UTF-8') : substr($current, 0, $nextLength);
            $current = rtrim($body) . $suffix;
        }
        return $current;
    }

    /**
     * @param array<string, mixed> $budget
     */
    private function extractTokenBudget(array $budget): ?int
    {
        foreach (['maxTokens', 'max_tokens', 'tokens', 'tokenBudget', 'token_budget'] as $key) {
            if (!array_key_exists($key, $budget)) {
                continue;
            }
            $value = $budget[$key];
            if (is_int($value) && $value > 0) {
                return $value;
            }
            if (is_numeric($value) && (int) $value > 0) {
                return (int) $value;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @param string[] $aliases
     */
    private function requireString(array $input, string $key, array $aliases = []): string
    {
        $value = $this->optionalString($input, $key, $aliases);
        if ($value === null || trim($value) === '') {
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        return trim($value);
    }

    /**
     * @param array<string, mixed> $input
     * @param string[] $aliases
     */
    private function optionalString(array $input, string $key, array $aliases = []): ?string
    {
        foreach (array_merge([$key], $aliases) as $candidate) {
            if (!array_key_exists($candidate, $input)) {
                continue;
            }
            $value = $input[$candidate];
            if (is_string($value)) {
                return $value;
            }
            throw new InvalidArgumentException("Missing or invalid {$key}");
        }
        return null;
    }

    /**
     * @param array<string, mixed> $input
     * @return string[]
     */
    private function resolveStringList(array $input, string $listKey, string $singleKey): array
    {
        $values = [];

        if (array_key_exists($listKey, $input)) {
            $raw = $input[$listKey];
            if (!is_array($raw)) {
                throw new InvalidArgumentException("Invalid {$listKey}: expected string[]");
            }
            foreach ($raw as $item) {
                if (!is_string($item) || $item === '') {
                    throw new InvalidArgumentException("Invalid {$listKey}: expected non-empty strings");
                }
                $values[] = $item;
            }
        }

        if (array_key_exists($singleKey, $input)) {
            $single = $input[$singleKey];
            if (!is_string($single) || $single === '') {
                throw new InvalidArgumentException("Invalid {$singleKey}: expected non-empty string");
            }
            $values[] = $single;
        }

        return array_values(array_unique($values));
    }
}
