<?php
// Скопируйте в app/config.php и заполните. app/config.php не хранится в git и не перезаписывается при загрузке.
// Секрет: 64 случайных hex-символа, например `php -r "echo bin2hex(random_bytes(32));"`.
declare(strict_types=1);

return [
    'env' => 'prod',                               // prod | dev | test
    'origin' => 'https://iq.ozzy1986.com',         // разрешённый Origin для POST/PUT
    'secret' => 'замените-на-64-hex-символа',       // подписи cookie, хэши адресов для лимитов
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'cv55478_iq',
        'user' => 'cv55478_iq',
        'pass' => '',
    ],
    // Вход в админку (/api/admin/login). Без этой секции войти нельзя никаким паролем — пароля по умолчанию нет.
    // Хэш argon2id, строго в ОДИНАРНЫХ кавычках (в двойных PHP подставит «$v…» и config не загрузится):
    //   php -r "echo password_hash(trim(fgets(STDIN)), PASSWORD_ARGON2ID), PHP_EOL;"
    // (команда ждёт пароль на входе: введите его и нажмите Enter — в историю команд он не попадёт).
    // 'admin' => ['password_hash' => '$argon2id$v=19$m=65536,t=4,p=1$…$…'],

    // Функции клуба (docs/PLAN-SUBSCRIPTION.md). На боевом сайте всё выключено, пока здесь не стоит true;
    // выключенная функция отвечает 404, как будто её нет. Включать по одной, после загрузки кода и проверки.
    'features' => [
        'club' => false,      // кабинет, задача дня, тренировка
        'email' => false,     // вход по ссылке из письма (нужна секция mail)
        'telegram' => false,  // бот (нужна секция telegram)
        'duels' => false,
        'weekly' => false,
        'tests' => false,
        'renewal' => false,   // автопродление — только с настоящим платёжным провайдером
        'family' => false,
        'prep' => false,
    ],
    // Почта для писем со ссылкой входа и уведомлений (SMTP хостинга). Нужна, если включён флаг email.
    // 'mail' => ['host' => 'smtp.timeweb.ru', 'port' => 465, 'user' => 'bot@iq.ozzy1986.com', 'pass' => '…',
    //            'from' => 'bot@iq.ozzy1986.com', 'from_name' => 'IQ-тест'],
    // Telegram-бот. Нужен, если включён флаг telegram. webhook_secret — 16+ символов A-Z a-z 0-9 _ -.
    // 'telegram' => ['bot_token' => '123456:…', 'bot_username' => 'имя_бота', 'webhook_secret' => '…'],
];
