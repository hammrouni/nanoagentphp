<?php

declare(strict_types=1);

namespace NanoAgent\Events;

use NanoAgent\Usage\UsageEntry;

/**
 * Standard event logger for capturing Agent activity.
 * capable of formatting logs for display or debugging.
 */
class ActivityLogger
{
    private array $logs = [];

    public function __invoke(string $event, mixed $data): void
    {
        $this->logs[] = [
            'event' => $event,
            'data' => $data,
            'timestamp' => microtime(true)
        ];
    }

    /**
     * Get raw structured logs.
     */
    public function getLogs(): array
    {
        return $this->logs;
    }

    /**
     * Get simple string messages for display.
     * 
     * @return string[]
     */
    public function getMessages(): array
    {
        $messages = [];
        foreach ($this->logs as $log) {
            $evt = $log['event'];
            $data = $log['data'];

            if ($evt === 'tool.execute') {
                // Unescaped flags keep non-ASCII args/results human-readable in logs
                // instead of rendered as \uXXXX escape sequences.
                $args = json_encode($data['args'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $messages[] = "⚙️ Executing: {$data['name']} with $args";
            } elseif ($evt === 'tool.result') {
                $output = is_string($data['output'])
                    ? $data['output']
                    : json_encode($data['output'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $messages[] = "✅ Result from {$data['name']}: $output";
            } elseif ($evt === 'request.start_stream') {
                $messages[] = "📡 Streaming response started...";
            } elseif ($evt === 'usage' && $data instanceof UsageEntry) {
                $messages[] = sprintf(
                    "💰 Usage: %d in / %d out / %d total tokens on %s (%s) — est. $%.6f",
                    $data->promptTokens,
                    $data->completionTokens,
                    $data->totalTokens,
                    $data->model !== '' ? $data->model : 'unknown model',
                    $data->provider,
                    $data->estimatedCost
                );
            }
        }
        return $messages;
    }
}
