<?php

// Demo plugin for examples/harness.php: exposes one tool as the "tool.get_weather" service.
use NanoAgent\Tools\FunctionTool;

return [
    'tool.get_weather' => new FunctionTool(
        'get_weather',
        'Current weather for a city',
        ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
        fn(array $args) => "Sunny in {$args['city']}"
    ),
];
