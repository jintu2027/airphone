<?php

return [
    // Keep disabled until the Laravel webhook route is explicitly routed by Caddy.
    'webhooks_enabled' => (bool) env('TELEGRAM_WEBHOOKS_ENABLED', false),
    'commands_per_minute' => max(1, (int) env('TELEGRAM_COMMANDS_PER_MINUTE', 10)),
];
