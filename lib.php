<?php
$CFG = require __DIR__ . '/config.php';
$BOT = ['id' => 0, 'token' => $CFG['bot_token']];

function cfg(string $k) { global $CFG; return $CFG[$k]; }

// ───────── baza ─────────
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dir = cfg('data_dir');
    foreach ([$dir, "$dir/media", "$dir/receipts"] as $d) if (!is_dir($d)) mkdir($d, 0775, true);
    $pdo = new PDO('sqlite:' . $dir . '/bot.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT);
    CREATE TABLE IF NOT EXISTS bots(
        id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT UNIQUE, username TEXT,
        owner_tg INTEGER, active INTEGER DEFAULT 1, created_at INTEGER);
    CREATE TABLE IF NOT EXISTS users(
        bot_id INTEGER, tg_id INTEGER, name TEXT, username TEXT,
        expires_at INTEGER DEFAULT 0, state TEXT DEFAULT '', tmp TEXT DEFAULT '{}',
        reminded INTEGER DEFAULT 0, created_at INTEGER, PRIMARY KEY(bot_id, tg_id));
    CREATE TABLE IF NOT EXISTS categories(id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT UNIQUE);
    CREATE TABLE IF NOT EXISTS prompts(
        id INTEGER PRIMARY KEY AUTOINCREMENT, category_id INTEGER, title TEXT, description TEXT,
        media_path TEXT, media_kind TEXT, body TEXT, created_at INTEGER);
    CREATE TABLE IF NOT EXISTS media_cache(prompt_id INTEGER, bot_id INTEGER, file_id TEXT, PRIMARY KEY(prompt_id, bot_id));
    CREATE TABLE IF NOT EXISTS payments(
        id INTEGER PRIMARY KEY AUTOINCREMENT, bot_id INTEGER, tg_id INTEGER, plan TEXT, amount INTEGER,
        receipt_path TEXT, receipt_kind TEXT, status TEXT DEFAULT 'pending', created_at INTEGER, decided_at INTEGER, decided_by INTEGER);
    ");
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function row(string $sql, array $p = []) { return q($sql, $p)->fetch(); }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }

// ───────── sozlamalar (botdan o'zgartiriladi) ─────────
function setting(string $k, $default = null) { $r = row('SELECT v FROM settings WHERE k=?', [$k]); return $r ? $r['v'] : $default; }
function setSetting(string $k, string $v) { q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, $v]); }
function plans(): array { $j = setting('plans'); return $j ? json_decode($j, true) : cfg('plans'); }
function card(): array { return [setting('card_number', cfg('card_number')), setting('card_owner', cfg('card_owner'))]; }
function admins(): array {
    $extra = json_decode(setting('admins', '[]'), true) ?: [];
    return array_values(array_unique(array_map('intval', array_merge(cfg('admin_ids'), $extra))));
}
function isAdmin(int $id): bool { return bot()['id'] === 0 && in_array($id, admins(), true); }

// ───────── qaysi bot ishlayapti (asosiy yoki mirror) ─────────
function bot(): array { global $BOT; return $BOT; }
function useBot(int $id): bool {
    global $BOT;
    if ($id === 0) { $BOT = ['id' => 0, 'token' => cfg('bot_token')]; return true; }
    $b = row('SELECT * FROM bots WHERE id=? AND active=1', [$id]);
    if (!$b) return false;
    $BOT = ['id' => $id, 'token' => $b['token']];
    return true;
}
function withBot(int $id, callable $fn) {
    $prev = bot()['id'];
    if (!useBot($id)) { useBot($prev); return null; }
    try { return $fn(); } finally { useBot($prev); }
}
function webhookSecret(int $botId): string { return substr(hash_hmac('sha256', "bot$botId", cfg('webhook_secret')), 0, 40); }

// ───────── Telegram ─────────
function tg(string $method, array $params = [], ?string $token = null) {
    $token = $token ?? bot()['token'];
    $multipart = false;
    foreach ($params as $v) if ($v instanceof CURLFile) $multipart = true;
    $ch = curl_init("https://api.telegram.org/bot$token/$method");
    if ($multipart) {
        foreach ($params as $k => $v) if (is_array($v)) $params[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
        $opts = [CURLOPT_POSTFIELDS => $params, CURLOPT_TIMEOUT => 300];
    } else {
        $opts = [CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                 CURLOPT_POSTFIELDS => json_encode($params, JSON_UNESCAPED_UNICODE), CURLOPT_TIMEOUT => 30];
    }
    curl_setopt_array($ch, $opts + [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true]);
    $r = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    return $r;
}
function h(string $s): string { return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function send(int $chat, string $text, ?array $kb = null) {
    $p = ['chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => true];
    if ($kb) $p['reply_markup'] = ['inline_keyboard' => $kb];
    return tg('sendMessage', $p);
}
function money(int $n): string { return number_format($n, 0, '.', ' ') . ' ' . cfg('currency'); }

/** Telegram faylini serverga yuklab oladi (hozirgi bot tokeni bilan). Yo'l yoki null qaytaradi. */
function downloadFile(string $fileId, string $destNoExt): ?string {
    $r = tg('getFile', ['file_id' => $fileId]);
    if (empty($r['ok'])) return null;
    $tp = $r['result']['file_path'];
    $ext = pathinfo($tp, PATHINFO_EXTENSION) ?: 'bin';
    $dest = "$destNoExt.$ext";
    $fp = fopen($dest, 'wb');
    $ch = curl_init('https://api.telegram.org/file/bot' . bot()['token'] . '/' . $tp);
    curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_TIMEOUT => 300, CURLOPT_FOLLOWLOCATION => true]);
    $ok = curl_exec($ch); curl_close($ch); fclose($fp);
    return $ok ? $dest : null;
}

// file_id botlar orasida ishlamaydi, shuning uchun media serverda saqlanadi
// va har bir botga bir marta yuklanib, file_id keshlanadi.
function sendPreview(int $chat, array $p, string $caption, array $kb) {
    $caption = mb_substr($caption, 0, 1000);
    if (!$p['media_path'] || !is_file($p['media_path'])) return send($chat, $caption, $kb);
    $kind = $p['media_kind'] === 'video' ? 'video' : 'photo';
    $bid = bot()['id'];
    $c = row('SELECT file_id FROM media_cache WHERE prompt_id=? AND bot_id=?', [$p['id'], $bid]);
    $params = ['chat_id' => $chat, 'caption' => $caption, 'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => $kb]];
    if ($kind === 'video') $params['supports_streaming'] = true;
    $params[$kind] = $c ? $c['file_id'] : new CURLFile($p['media_path']);
    $r = tg($kind === 'video' ? 'sendVideo' : 'sendPhoto', $params);
    if ($c && empty($r['ok'])) { q('DELETE FROM media_cache WHERE prompt_id=? AND bot_id=?', [$p['id'], $bid]); return sendPreview($chat, $p, $caption, $kb); }
    if (!$c && !empty($r['ok'])) {
        $fid = $kind === 'video' ? $r['result']['video']['file_id'] : end($r['result']['photo'])['file_id'];
        q('INSERT OR REPLACE INTO media_cache VALUES(?,?,?)', [$p['id'], $bid, $fid]);
    }
    return $r;
}

// ───────── foydalanuvchi ─────────
function getUser(int $tgId): ?array { return row('SELECT * FROM users WHERE bot_id=? AND tg_id=?', [bot()['id'], $tgId]) ?: null; }
function isActive(array $u): bool { return (int)$u['expires_at'] > time(); }
function setState(int $tgId, string $state, array $tmp = []) {
    q('UPDATE users SET state=?, tmp=? WHERE bot_id=? AND tg_id=?', [$state, json_encode($tmp, JSON_UNESCAPED_UNICODE), bot()['id'], $tgId]);
}
function extendSub(int $botId, int $tgId, int $days) {
    q('INSERT OR IGNORE INTO users(bot_id,tg_id,created_at) VALUES(?,?,?)', [$botId, $tgId, time()]);
    $u = row('SELECT expires_at FROM users WHERE bot_id=? AND tg_id=?', [$botId, $tgId]);
    q('UPDATE users SET expires_at=?, reminded=0 WHERE bot_id=? AND tg_id=?', [max(time(), (int)$u['expires_at']) + $days * 86400, $botId, $tgId]);
}
