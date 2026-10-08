<?php
require __DIR__ . '/lib.php';

$botId = (int)($_GET['b'] ?? 0);
if (!hash_equals(webhookSecret($botId), $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) { http_response_code(403); exit; }
if (!useBot($botId)) { http_response_code(200); exit; }
$upd = json_decode(file_get_contents('php://input'), true);
http_response_code(200);
if (!$upd) exit;

try {
    if (isset($upd['message'])) onMessage($upd['message']);
    elseif (isset($upd['callback_query'])) onCallback($upd['callback_query']);
} catch (Throwable $e) {
    error_log('[bot ' . $botId . '] ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
}

// ───────────────────────── umumiy ─────────────────────────
function mainMenu(): array {
    $kb = [
        [['text' => '🗂 Prompt katalogi', 'callback_data' => 'cats']],
        [['text' => '💳 Obuna / Tariflar', 'callback_data' => 'plans'], ['text' => '👤 Profil', 'callback_data' => 'me']],
    ];
    if (bot()['id'] === 0 && setting('mirror_open', '1') === '1') $kb[] = [['text' => "🤖 O'z botingni yarat", 'callback_data' => 'mk']];
    return $kb;
}
function welcome(int $chat, array $u) {
    $s = isActive($u) ? "✅ Obunangiz <b>" . date('d.m.Y', $u['expires_at']) . "</b> gacha faol."
                      : "🔒 Obunangiz yo'q. Videolarni ko'rishingiz mumkin, to'liq promptlar obunachilarga ochiq.";
    send($chat, "👋 Salom! Bu yerda tayyor <b>sayt dizayn promptlari</b>: har bir saytning videosi va uni AI'ga berib xuddi shunday sayt yasatadigan prompti.\n\n$s", mainMenu());
}
function planKb(): array {
    $kb = [];
    foreach (plans() as $k => [$name, $days, $price]) $kb[] = [['text' => "$name — " . money($price), 'callback_data' => "buy:$k"]];
    $kb[] = [['text' => '⬅️ Menyu', 'callback_data' => 'menu']];
    return $kb;
}
function sendBody(int $chat, string $title, string $body) {
    send($chat, "📋 <b>" . h($title) . "</b>");
    foreach (mb_str_split($body, 3500) as $part) send($chat, '<pre>' . h($part) . '</pre>');
}

// ───────────────────────── xabarlar ─────────────────────────
function onMessage(array $m) {
    if (($m['chat']['type'] ?? '') !== 'private') return;
    $id = (int)$m['from']['id'];
    $name = trim(($m['from']['first_name'] ?? '') . ' ' . ($m['from']['last_name'] ?? ''));
    q('INSERT OR IGNORE INTO users(bot_id,tg_id,name,username,created_at) VALUES(?,?,?,?,?)', [bot()['id'], $id, $name, $m['from']['username'] ?? '', time()]);
    $u = getUser($id);
    $text = trim($m['text'] ?? '');

    if ($text === '/start' || $text === '/menu') { setState($id, ''); return welcome($id, $u); }
    if ($text === '/cancel') { setState($id, ''); return send($id, 'Bekor qilindi.', mainMenu()); }

    // mirror bot yaratish: token kutilmoqda
    if ($u['state'] === 'mk_token' && bot()['id'] === 0) return createMirror($id, $m, $text);

    if (isAdmin($id) && adminCommand($id, $u, $m, $text)) return;

    // chek kutilmoqda
    if (str_starts_with($u['state'], 'receipt:')) {
        $plan = substr($u['state'], 8);
        $file = null; $isPhoto = false;
        if (!empty($m['photo'])) { $file = end($m['photo'])['file_id']; $isPhoto = true; }
        elseif (!empty($m['document']['file_id'])) $file = $m['document']['file_id'];
        if (!$file) return send($id, "Iltimos, to'lov chekining <b>rasmini</b> yuboring (yoki /cancel).");
        return newPayment($id, $u, $plan, $file, $isPhoto);
    }
    send($id, 'Menyudan foydalaning 👇', mainMenu());
}

function newPayment(int $id, array $u, string $plan, string $file, bool $isPhoto) {
    $plans = plans();
    if (!isset($plans[$plan])) return;
    $bid = bot()['id'];
    if (row("SELECT id FROM payments WHERE bot_id=? AND tg_id=? AND status='pending'", [$bid, $id])) {
        setState($id, '');
        return send($id, "⏳ Oldingi to'lovingiz hali tekshirilmoqda. Iltimos, kuting.");
    }
    [$pname, , $price] = $plans[$plan];
    // chekni shu bot orqali yuklab olamiz (file_id boshqa bot uchun ishlamaydi)
    $tmp = downloadFile($file, cfg('data_dir') . '/receipts/tmp_' . $bid . '_' . $id . '_' . time());
    if (!$tmp) return send($id, "Chekni qabul qilib bo'lmadi, qayta yuboring.");
    q('INSERT INTO payments(bot_id,tg_id,plan,amount,receipt_path,receipt_kind,created_at) VALUES(?,?,?,?,?,?,?)',
        [$bid, $id, $plan, $price, $tmp, $isPhoto ? 'photo' : 'document', time()]);
    $pid = (int)db()->lastInsertId();
    $newPath = cfg('data_dir') . "/receipts/$pid." . pathinfo($tmp, PATHINFO_EXTENSION);
    rename($tmp, $newPath);
    q('UPDATE payments SET receipt_path=? WHERE id=?', [$newPath, $pid]);
    setState($id, '');
    send($id, "✅ Chek qabul qilindi. Admin tekshirgach sizga xabar beramiz.");

    $src = $bid === 0 ? 'Asosiy bot' : 'Mirror bot @' . (row('SELECT username FROM bots WHERE id=?', [$bid])['username'] ?? $bid);
    $cap = "💰 <b>Yangi to'lov #$pid</b>\n🤖 $src\n👤 " . h($u['name']) . ($u['username'] ? " (@{$u['username']})" : '') . "\n🆔 <code>$id</code>\n📦 $pname — " . money($price);
    $kb = [[['text' => '✅ Tasdiqlash', 'callback_data' => "ap:$pid"], ['text' => '❌ Rad etish', 'callback_data' => "rj:$pid"]]];
    // adminlarga doim ASOSIY bot orqali boradi
    withBot(0, function () use ($isPhoto, $newPath, $cap, $kb) {
        foreach (admins() as $a) {
            tg($isPhoto ? 'sendPhoto' : 'sendDocument', ['chat_id' => $a, $isPhoto ? 'photo' : 'document' => new CURLFile($newPath),
                'caption' => $cap, 'parse_mode' => 'HTML', 'reply_markup' => ['inline_keyboard' => $kb]]);
        }
    });
}

// ───────────────────────── mirror bot ─────────────────────────
function createMirror(int $id, array $m, string $text) {
    // token xabarini darhol o'chiramiz
    tg('deleteMessage', ['chat_id' => $id, 'message_id' => $m['message_id']]);
    if (!preg_match('~^\d{6,}:[A-Za-z0-9_-]{30,}$~', $text)) return send($id, "Bu token ko'rinishida emas. BotFather bergan tokenni yuboring yoki /cancel.");
    if (row('SELECT id FROM bots WHERE token=?', [$text]) || $text === cfg('bot_token')) return send($id, 'Bu bot allaqachon ulangan.');
    $me = tg('getMe', [], $text);
    if (empty($me['ok'])) return send($id, "Token noto'g'ri yoki bekor qilingan. Qayta yuboring yoki /cancel.");
    q('INSERT INTO bots(token,username,owner_tg,created_at) VALUES(?,?,?,?)', [$text, $me['result']['username'], $id, time()]);
    $nid = (int)db()->lastInsertId();
    $r = tg('setWebhook', ['url' => rtrim(cfg('base_url'), '/') . "/webhook.php?b=$nid", 'secret_token' => webhookSecret($nid),
        'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => true], $text);
    if (empty($r['ok'])) { q('DELETE FROM bots WHERE id=?', [$nid]); return send($id, "Webhook o'rnatilmadi: " . h($r['description'] ?? '?')); }
    setState($id, '');
    send($id, "🎉 Tayyor! Botingiz: @" . h($me['result']['username']) . "\nUndagi barcha to'lovlar tekshiruv uchun asosiy adminga boradi.\n\n⚠️ Token chatda ko'rinmasligi uchun xabaringizni o'chirdim.");
    foreach (admins() as $a) send($a, "🤖 Yangi mirror bot: @" . h($me['result']['username']) . " (ID $nid), egasi <code>$id</code>.\nO'chirish: /delbot $nid");
}

// ───────────────────────── admin buyruqlari ─────────────────────────
function adminCommand(int $id, array $u, array $m, string $text): bool {
    $st = $u['state']; $tmp = json_decode($u['tmp'], true) ?: [];

    if ($text === '/admin') {
        send($id, "🛠 <b>Admin</b>\n\n<b>Kontent</b>\n/addcat Nomi\n/addprompt — yangi prompt (video + matn)\n/delprompt ID\n/prompts — ro'yxat\n\n<b>To'lov</b>\n/setcard 8600... ISM FAMILIYA\n/setprice m1 49000\n/plans — tariflar\n/grant BOT_ID TG_ID KUN — qo'lda obuna (asosiy bot uchun BOT_ID=0)\n\n<b>Boshqaruv</b>\n/addadmin TG_ID, /deladmin TG_ID\n/bots — mirror botlar, /delbot ID\n/mirror on|off\n/stats\n/broadcast Matn");
        return true;
    }
    if (preg_match('~^/addcat\s+(.+)$~u', $text, $mm)) { q('INSERT OR IGNORE INTO categories(title) VALUES(?)', [trim($mm[1])]); send($id, "✅ Kategoriya qo'shildi."); return true; }
    if ($text === '/prompts') {
        $t = "📋 Promptlar:\n"; foreach (rows('SELECT id,title FROM prompts ORDER BY id DESC LIMIT 100') as $p) $t .= "{$p['id']}. " . h($p['title']) . "\n";
        send($id, $t); return true;
    }
    if (preg_match('~^/delprompt\s+(\d+)$~', $text, $mm)) {
        $p = row('SELECT media_path FROM prompts WHERE id=?', [$mm[1]]);
        if ($p && $p['media_path'] && is_file($p['media_path'])) @unlink($p['media_path']);
        q('DELETE FROM prompts WHERE id=?', [$mm[1]]); q('DELETE FROM media_cache WHERE prompt_id=?', [$mm[1]]);
        send($id, "🗑 O'chirildi."); return true;
    }
    if (preg_match('~^/setcard\s+([\d\s]{12,25}?)\s+(\S.*)$~u', $text, $mm)) {
        setSetting('card_number', trim($mm[1])); setSetting('card_owner', trim($mm[2]));
        send($id, "✅ Karta yangilandi:\n<code>" . h(trim($mm[1])) . "</code> — " . h(trim($mm[2]))); return true;
    }
    if (preg_match('~^/setprice\s+(\w+)\s+(\d+)$~', $text, $mm)) {
        $pl = plans();
        if (!isset($pl[$mm[1]])) { send($id, 'Tarif topilmadi. /plans'); return true; }
        $pl[$mm[1]][2] = (int)$mm[2]; setSetting('plans', json_encode($pl, JSON_UNESCAPED_UNICODE));
        send($id, '✅ Narx yangilandi.'); return true;
    }
    if ($text === '/plans') {
        $t = "💳 Tariflar:\n"; foreach (plans() as $k => [$n, $d, $p]) $t .= "<code>$k</code> — $n, $d kun, " . money($p) . "\n";
        [$cn, $co] = card(); send($id, $t . "\nKarta: <code>" . h($cn) . "</code> — " . h($co)); return true;
    }
    if (preg_match('~^/grant\s+(\d+)\s+(\d+)\s+(\d+)$~', $text, $mm)) {
        extendSub((int)$mm[1], (int)$mm[2], (int)$mm[3]);
        withBot((int)$mm[1], fn() => send((int)$mm[2], "🎁 Sizga <b>{$mm[3]} kun</b> obuna berildi!"));
        send($id, '✅ Berildi.'); return true;
    }
    if (preg_match('~^/(addadmin|deladmin)\s+(\d+)$~', $text, $mm)) {
        $ex = json_decode(setting('admins', '[]'), true) ?: [];
        $ex = $mm[1] === 'addadmin' ? array_unique(array_merge($ex, [(int)$mm[2]])) : array_values(array_diff($ex, [(int)$mm[2]]));
        setSetting('admins', json_encode(array_values($ex))); send($id, '✅ Bajarildi.'); return true;
    }
    if ($text === '/bots') {
        $t = "🤖 Mirror botlar:\n";
        foreach (rows('SELECT b.*, (SELECT COUNT(*) FROM users u WHERE u.bot_id=b.id) n FROM bots b') as $b)
            $t .= "{$b['id']}. @" . h($b['username']) . " — {$b['n']} user, " . ($b['active'] ? 'faol' : "o'chiq") . ", egasi {$b['owner_tg']}\n";
        send($id, $t); return true;
    }
    if (preg_match('~^/delbot\s+(\d+)$~', $text, $mm)) {
        $b = row('SELECT * FROM bots WHERE id=?', [$mm[1]]);
        if ($b) { tg('deleteWebhook', [], $b['token']); q('UPDATE bots SET active=0 WHERE id=?', [$mm[1]]); }
        send($id, $b ? "🗑 Mirror o'chirildi." : 'Topilmadi.'); return true;
    }
    if (preg_match('~^/mirror\s+(on|off)$~', $text, $mm)) { setSetting('mirror_open', $mm[1] === 'on' ? '1' : '0'); send($id, 'OK'); return true; }
    if ($text === '/stats') {
        $a = row('SELECT COUNT(*) c FROM users')['c'];
        $b = row('SELECT COUNT(*) c FROM users WHERE expires_at>?', [time()])['c'];
        $c = row("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE status='ok'")['s'];
        $d = row('SELECT COUNT(*) c FROM prompts')['c'];
        $e = row('SELECT COUNT(*) c FROM bots WHERE active=1')['c'];
        send($id, "📊 Foydalanuvchilar: $a\n✅ Faol obunachilar: $b\n💰 Tushum: " . money((int)$c) . "\n📋 Promptlar: $d\n🤖 Mirror botlar: $e"); return true;
    }
    if (preg_match('~^/broadcast\s+(.+)$~su', $text, $mm)) {
        $n = 0;
        foreach (rows('SELECT bot_id,tg_id FROM users') as $r) {
            $x = withBot((int)$r['bot_id'], fn() => send((int)$r['tg_id'], $mm[1]));
            if ($x['ok'] ?? false) $n++; usleep(50000);
        }
        send($id, "📣 Yuborildi: $n"); return true;
    }

    // prompt qo'shish: kategoriya → nom → tavsif → video/rasm → to'liq prompt
    if ($text === '/addprompt') {
        $cats = rows('SELECT * FROM categories ORDER BY title');
        if (!$cats) { send($id, "Avval kategoriya qo'shing: /addcat Dark SaaS"); return true; }
        send($id, 'Kategoriyani tanlang:', array_map(fn($c) => [['text' => $c['title'], 'callback_data' => 'apc:' . $c['id']]], $cats)); return true;
    }
    if ($st === 'ap_title' && $text !== '') { $tmp['title'] = $text; setState($id, 'ap_desc', $tmp); send($id, "Qisqa tavsif yuboring (bepul ko'rinadi):"); return true; }
    if ($st === 'ap_desc' && $text !== '') { $tmp['desc'] = $text; setState($id, 'ap_media', $tmp); send($id, "Saytning <b>videosini</b> yuboring (20 MB gacha, yoki rasm). O'tkazib yuborish: /skip"); return true; }
    if ($st === 'ap_media') {
        $fid = null; $kind = null;
        if (!empty($m['video'])) { $fid = $m['video']['file_id']; $kind = 'video'; }
        elseif (!empty($m['animation'])) { $fid = $m['animation']['file_id']; $kind = 'video'; }
        elseif (!empty($m['photo'])) { $fid = end($m['photo'])['file_id']; $kind = 'photo'; }
        elseif ($text !== '/skip') { send($id, 'Video/rasm yuboring yoki /skip.'); return true; }
        if ($fid) {
            $path = downloadFile($fid, cfg('data_dir') . '/media/' . bin2hex(random_bytes(8)));
            if (!$path) { send($id, "Faylni yuklab bo'lmadi (20 MB dan katta bo'lishi mumkin). Kichikroq video yuboring."); return true; }
            $tmp['media'] = $path; $tmp['kind'] = $kind;
        }
        setState($id, 'ap_body', $tmp); send($id, "Endi <b>to'liq prompt matnini</b> yuboring (obunachilarga beriladi):"); return true;
    }
    if ($st === 'ap_body' && $text !== '') {
        q('INSERT INTO prompts(category_id,title,description,media_path,media_kind,body,created_at) VALUES(?,?,?,?,?,?,?)',
            [$tmp['cat'], $tmp['title'], $tmp['desc'], $tmp['media'] ?? null, $tmp['kind'] ?? null, $text, time()]);
        setState($id, ''); send($id, "✅ Prompt qo'shildi (ID " . db()->lastInsertId() . ')'); return true;
    }
    return false;
}

// ───────────────────────── tugmalar ─────────────────────────
function onCallback(array $cb) {
    $id = (int)$cb['from']['id'];
    $chat = (int)$cb['message']['chat']['id'];
    $mid = (int)$cb['message']['message_id'];
    $d = $cb['data'] ?? '';
    tg('answerCallbackQuery', ['callback_query_id' => $cb['id']]);
    q('INSERT OR IGNORE INTO users(bot_id,tg_id,name,username,created_at) VALUES(?,?,?,?,?)', [bot()['id'], $id, $cb['from']['first_name'] ?? '', $cb['from']['username'] ?? '', time()]);
    $u = getUser($id);

    if ($d === 'menu') return send($chat, 'Asosiy menyu:', mainMenu());

    if ($d === 'me') {
        $s = isActive($u) ? "✅ Faol, <b>" . date('d.m.Y', $u['expires_at']) . "</b> gacha" : "🔒 Obuna yo'q";
        return send($chat, "👤 <b>Profil</b>\nID: <code>$id</code>\nObuna: $s", [[['text' => '💳 Obuna olish', 'callback_data' => 'plans']], [['text' => '⬅️ Menyu', 'callback_data' => 'menu']]]);
    }
    if ($d === 'mk' && bot()['id'] === 0) {
        if (setting('mirror_open', '1') !== '1') return send($chat, "Hozircha yopiq.");
        setState($id, 'mk_token');
        return send($chat, "🤖 <b>O'z botingizni yarating</b>\n\n1) @BotFather → /newbot orqali bot oching\n2) Bergan <b>tokenni</b> shu yerga yuboring\n\nBotingiz mening katalogim bilan bir xil ishlaydi. To'lovlar tekshiruv uchun asosiy adminga boradi.\nBekor: /cancel");
    }
    if ($d === 'plans') {
        $t = "💳 <b>Tariflar</b>\n\n";
        foreach (plans() as [$n, , $p]) $t .= "• $n — <b>" . money($p) . "</b>\n";
        return send($chat, $t . "\nTanlang 👇", planKb());
    }
    if (str_starts_with($d, 'buy:')) {
        $k = substr($d, 4); $pl = plans();
        if (!isset($pl[$k])) return;
        [$n, , $p] = $pl[$k]; [$cn, $co] = card();
        setState($id, "receipt:$k");
        return send($chat, "📦 Tarif: <b>$n</b>\n💰 Summa: <b>" . money($p) . "</b>\n\n💳 Karta: <code>" . h($cn) . "</code>\n👤 " . h($co) .
            "\n\nTo'lovni qiling va <b>chek skrinshotini shu yerga yuboring</b>. Admin tasdiqlagach obuna ochiladi.\nBekor qilish: /cancel");
    }
    if ($d === 'cats') {
        $cats = rows('SELECT c.*, (SELECT COUNT(*) FROM prompts p WHERE p.category_id=c.id) n FROM categories c ORDER BY title');
        if (!$cats) return send($chat, "Hozircha kategoriyalar yo'q.");
        $kb = array_map(fn($c) => [['text' => "{$c['title']} ({$c['n']})", 'callback_data' => "cat:{$c['id']}:0"]], $cats);
        $kb[] = [['text' => '⬅️ Menyu', 'callback_data' => 'menu']];
        return send($chat, '🗂 Kategoriyani tanlang:', $kb);
    }
    if (preg_match('~^cat:(\d+):(\d+)$~', $d, $mm)) {
        $ps = cfg('page_size'); $off = (int)$mm[2] * $ps;
        $list = rows('SELECT id,title FROM prompts WHERE category_id=? ORDER BY id DESC LIMIT ? OFFSET ?', [$mm[1], $ps + 1, $off]);
        if (!$list) return send($chat, "Bu yerda hozircha prompt yo'q.");
        $kb = [];
        foreach (array_slice($list, 0, $ps) as $p) $kb[] = [['text' => (isActive($u) ? '📋 ' : '🔒 ') . $p['title'], 'callback_data' => 'p:' . $p['id']]];
        $nav = [];
        if ($off > 0) $nav[] = ['text' => '◀️', 'callback_data' => "cat:{$mm[1]}:" . ((int)$mm[2] - 1)];
        if (count($list) > $ps) $nav[] = ['text' => '▶️', 'callback_data' => "cat:{$mm[1]}:" . ((int)$mm[2] + 1)];
        if ($nav) $kb[] = $nav;
        $kb[] = [['text' => '⬅️ Kategoriyalar', 'callback_data' => 'cats']];
        return send($chat, 'Saytni tanlang:', $kb);
    }
    if (preg_match('~^p:(\d+)$~', $d, $mm)) {
        $p = row('SELECT * FROM prompts WHERE id=?', [$mm[1]]);
        if (!$p) return send($chat, 'Topilmadi.');
        $active = isActive($u) || isAdmin($id);
        $cap = "<b>" . h($p['title']) . "</b>\n\n" . h($p['description']) . ($active ? '' : "\n\n🔒 To'liq prompt faqat obunachilar uchun.");
        $kb = $active ? [[['text' => '⬅️ Orqaga', 'callback_data' => 'cats']]]
                      : [[['text' => '💳 Obuna olish', 'callback_data' => 'plans']], [['text' => '⬅️ Orqaga', 'callback_data' => 'cats']]];
        sendPreview($chat, $p, $cap, $kb);
        if ($active) sendBody($chat, $p['title'], $p['body']);
        return;
    }

    // ── faqat admin (asosiy bot) ──
    if (!isAdmin($id)) return;

    if (preg_match('~^apc:(\d+)$~', $d, $mm)) { setState($id, 'ap_title', ['cat' => (int)$mm[1]]); return send($chat, 'Prompt (sayt) nomini yuboring:'); }

    if (preg_match('~^(ap|rj):(\d+)$~', $d, $mm)) {
        $pay = row('SELECT * FROM payments WHERE id=?', [$mm[2]]);
        if (!$pay) return;
        $ok = $mm[1] === 'ap';
        $r = q("UPDATE payments SET status=?, decided_at=?, decided_by=? WHERE id=? AND status='pending'", [$ok ? 'ok' : 'no', time(), $id, $pay['id']]);
        if ($r->rowCount() === 0) return send($chat, "Bu to'lov allaqachon ko'rib chiqilgan.");
        tg('editMessageCaption', ['chat_id' => $chat, 'message_id' => $mid, 'caption' => ($ok ? '✅ TASDIQLANDI' : '❌ RAD ETILDI') . " (to'lov #{$pay['id']})"]);
        $bid = (int)$pay['bot_id']; $uid = (int)$pay['tg_id'];
        if ($ok) {
            extendSub($bid, $uid, (int)(plans()[$pay['plan']][1] ?? 30));
            $e = row('SELECT expires_at FROM users WHERE bot_id=? AND tg_id=?', [$bid, $uid])['expires_at'];
            withBot($bid, fn() => send($uid, "🎉 To'lov tasdiqlandi! Obunangiz <b>" . date('d.m.Y', $e) . "</b> gacha faol.", mainMenu()));
        } else {
            withBot($bid, fn() => send($uid, "❌ To'lovingiz tasdiqlanmadi. Muammo bo'lsa adminga murojaat qiling yoki qayta urinib ko'ring.", [[['text' => '💳 Qayta urinish', 'callback_data' => 'plans']]]));
        }
    }
}
