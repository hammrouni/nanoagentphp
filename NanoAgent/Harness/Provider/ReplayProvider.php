<?php

declare(strict_types=1);

namespace NanoAgent\Harness\Provider;

use NanoAgent\Contracts\Provider;

/**
 * ReplayProvider allows for deterministic testing by supplying scripted responses.
 */
class ReplayProvider implements Provider
{
    /** @var array<int, array> */
    private array $responses;
    private int $currentIndex = 0;
    /** @var array<int, array> */
    private array $requests = [];

    /**
     * @param array<int, array> $responses
     */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function send(array $messages, array $tools = []): array
    {
        $this->requests[] = ['messages' => $messages, 'tools' => $tools];

        if (!isset($this->responses[$this->currentIndex])) {
            throw new \RuntimeException("No more responses for replay.");
        }

        return $this->responses[$this->currentIndex++];
    }

    public function stream(array $messages, callable $onToken, array $tools = []): array
    {
        $this->requests[] = ['messages' => $messages, 'tools' => $tools];

        if (!isset($this->responses[$this->currentIndex])) {
            throw new \RuntimeException("No more responses for replay.");
        }

        $response = $this->responses[$this->currentIndex++];

        if (isset($response['content']) && is_string($response['content'])) {
            // Streaming behavior: treat each character as a token. Split by UTF-8
            // character, not byte, so non-ASCII text never yields broken tokens;
            // fall back to bytes only for content that is not valid UTF-8.
            $chars = preg_split('//u', $response['content'], -1, PREG_SPLIT_NO_EMPTY);
            if ($chars === false) {
                $chars = str_split($response['content']);
            }
            foreach ($chars as $char) {
                $onToken($char);
            }
        }

        return $response;
    }

    /**
     * @return array<int, array>
     */
    public function getRequests(): array
    {
        return $this->requests;
    }
}
