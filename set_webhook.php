<?php
// Asosiy botni ulash (bir marta):  php set_webhook.php
require __DIR__ . '/lib.php';
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
db();
print_r(tg('setWebhook', [
    'url' => rtrim(cfg('base_url'), '/') . '/webhook.php?b=0',
    'secret_token' => webhookSecret(0),
    'allowed_updates' => ['message', 'callback_query'],
    'drop_pending_updates' => true,
]));
