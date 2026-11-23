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
];
