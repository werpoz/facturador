<?php

return [
    // Comma separated IPs or CIDRs of the reverse proxy in front of the app, or "*".
    // Leave empty when the app terminates HTTPS itself.
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
