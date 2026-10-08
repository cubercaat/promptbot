<?php
// Boshlang'ich sozlamalar. Karta, narx va adminlarni keyin botning o'zidan o'zgartirasiz.
// TOKENNI FAQAT SHU YERGA O'ZINGIZ YOZING (chatga/gitga tashlamang).
return [
    'bot_token'      => getenv('BOT_TOKEN') ?: 'BOTFATHER_TOKEN_SHU_YERGA',
    'webhook_secret' => getenv('WEBHOOK_SECRET') ?: 'uzun-tasodifiy-satr-oz-qiymatingizni-yozing',
    'base_url'       => getenv('BASE_URL') ?: 'https://sizning-domen.uz',   // webhook.php shu yerda turadi (oxirida / siz)
    'admin_ids'      => [123456789],                                         // asosiy admin (siz) Telegram ID
    'data_dir'       => __DIR__ . '/data',                                   // web'dan yopiq joyga olib chiqsangiz yaxshi

    'card_number'    => '8600 0000 0000 0000',
    'card_owner'     => 'ISM FAMILIYA',
    'currency'       => "so'm",

    // kalit => [nomi, kun, narx]
    'plans' => [
        'm1'  => ['1 oylik',  30,  49000],
        'm3'  => ['3 oylik',  90,  119000],
        'm12' => ['12 oylik', 365, 399000],
    ],
    'remind_days_before' => 3,
    'page_size' => 8,
];
