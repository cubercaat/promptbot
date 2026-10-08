<?php
// Har soatda:  php cron.php
require __DIR__ . '/lib.php';
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$days = cfg('remind_days_before');
$soon = time() + $days * 86400;
$btn = fn($t) => [[['text' => $t, 'callback_data' => 'plans']]];

foreach (rows('SELECT bot_id, tg_id, expires_at FROM users WHERE expires_at>? AND expires_at<=? AND reminded=0', [time(), $soon]) as $u) {
    withBot((int)$u['bot_id'], fn() => send((int)$u['tg_id'], "⏰ Obunangiz <b>" . date('d.m.Y', $u['expires_at']) . "</b> da tugaydi. Oldindan yangilang.", $btn('💳 Yangilash')));
    q('UPDATE users SET reminded=1 WHERE bot_id=? AND tg_id=?', [$u['bot_id'], $u['tg_id']]);
    usleep(50000);
}
foreach (rows('SELECT bot_id, tg_id FROM users WHERE expires_at>0 AND expires_at<=? AND reminded<2', [time()]) as $u) {
    withBot((int)$u['bot_id'], fn() => send((int)$u['tg_id'], "🔒 Obunangiz tugadi. Promptlarni ko'rish uchun yangilang.", $btn('💳 Obuna olish')));
    q('UPDATE users SET reminded=2 WHERE bot_id=? AND tg_id=?', [$u['bot_id'], $u['tg_id']]);
    usleep(50000);
}
