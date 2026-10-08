# Prompt Bot (PHP + SQLite) — video katalog, obuna, mirror botlar

## Qanday ishlaydi
- Katalogda har bir sayt = **video** + qisqa tavsif. Obunasiz foydalanuvchi faqat video va tavsifni ko'radi.
- Obunali foydalanuvchi saytni bossa, **to'liq prompt** keladi (nusxa olish oson).
- To'lov: karta → chek rasmi → **sizga (admin)** ✅/❌ bilan keladi → tasdiqlasangiz obuna ochiladi.
- **Mirror**: istalgan odam "🤖 O'z botingni yarat" orqali BotFather tokenini beradi, uning boti xuddi shu katalog bilan ishlaydi.
  Mirror botdagi barcha to'lovlar **sizning asosiy botingizga** keladi, siz tasdiqlaysiz.

## Talab
PHP 8.1+, kengaytmalar `curl`, `pdo_sqlite`, `mbstring`. Domen **HTTPS** bilan (Telegram webhook uchun).

## O'rnatish (hosting)
1. `promptbot/` ichidagi hamma narsani saytga yuklang (masalan `public_html/bot/`).
2. `config.php`ni to'ldiring: **o'zingizning yangi tokeningiz**, `admin_ids` (ID'ni @userinfobot'dan biling), `base_url` (masalan `https://domen.uz/bot`), `webhook_secret` (uzun tasodifiy satr).
3. `data/` papkasiga yozish huquqi bering. **Muhim:** unda SQLite bazasi, mirror tokenlar, cheklar bor. Web'dan yopiq bo'lsin:
   - Apache: `data/.htaccess` bor (`Require all denied`).
   - Nginx: `location ^~ /bot/data { deny all; }`.
   - Eng yaxshisi: `data_dir`ni `public_html` **tashqarisiga** ko'chiring.
4. Terminal/SSH yoki hosting paneldagi "Run PHP script" orqali: `php set_webhook.php`
5. Cron (har soat): `0 * * * * php /to/liq/yol/cron.php`
6. Botga `/admin` yozing.

## Birinchi sozlash
```
/addcat Dark SaaS
/addprompt            → kategoriya → sayt nomi → tavsif → VIDEO → to'liq prompt
/setcard 8600123412341234 ISM FAMILIYA
/setprice m1 59000
/plans
```
Video 20 MB gacha bo'lishi kerak (Telegram bot API chekloviga ko'ra). Ekran yozuvini 720p/10–15 soniya qilib siqing.

## Admin buyruqlari
`/admin` hammasini ko'rsatadi: `/setcard`, `/setprice`, `/addadmin`, `/deladmin`, `/bots`, `/delbot`, `/mirror on|off`, `/grant`, `/stats`, `/broadcast`.

## Xavfsizlik
- Webhook har bot uchun alohida maxfiy kalit bilan himoyalangan.
- Mirror token yuborilgan xabar chatdan darhol o'chiriladi.
- To'lov ikki marta tasdiqlanmaydi.
- Mirror tokenlar bazada ochiq matnda saqlanadi, shuning uchun `data/` ni yopiq saqlang.
- Tokenlar chatga/gitga tushsa, BotFather'da `/revoke` qiling.

## Macga ko'chirish
```bash
git clone https://github.com/cubercaat/promptbot.git   # yoki zip'ni oching
cd promptbot
```
Kodni tahrirlash uchun hozir ham, hostingga yuklashdan oldin ham shu papka yetarli. Mahalliy sinash uchun (ixtiyoriy): `brew install php`, so'ng `php -l webhook.php lib.php cron.php` sintaksisni tekshiradi.
Hostingga yuklash: papka ichidagi fayllarni (`.git` siz) `public_html`ga ko'chiring va yuqoridagi "O'rnatish" qadamlarini bajaring.

## Fayllar
| Fayl | Vazifasi |
|---|---|
| `config.php` | token, admin ID, domen, boshlang'ich karta/tariflar |
| `lib.php` | baza, Telegram API, mirror bot almashtirish |
| `webhook.php` | botning asosiy mantiqi (menyu, to'lov, admin, mirror) |
| `cron.php` | obuna eslatmalari |
| `set_webhook.php` | asosiy botni ulash |
| `data/` | baza, media, cheklar (web'dan yopiq bo'lsin) |
