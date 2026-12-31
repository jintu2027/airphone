<?php

return [
    // Keep disabled until the Laravel webhook route is explicitly routed by Caddy.
    'webhooks_enabled' => (bool) env('TELEGRAM_WEBHOOKS_ENABLED', false),
];
