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
];
