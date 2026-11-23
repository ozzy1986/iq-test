# Загрузка на хостинг (Timeweb, PHP 8.5 + MySQL 8)

Корень проекта зеркалит корень сайта на сервере: `/home/c/cv55478/iq.ozzy1986.com`.
Загружаются только `app/` и `public_html/`, всё остальное — локальные инструменты.

## 1. Подготовка на компьютере

```powershell
composer --working-dir=app install --no-dev --optimize-autoloader
```
```powershell
npm --prefix web ci
```
```powershell
npm --prefix web run build
```

После сборки есть `public_html/assets/*` и `app/views/app.html`.

## 2. Что загружать

| Загружать | Не загружать |
|---|---|
| `app/bootstrap.php`, `app/middleware.php`, `app/composer.json`, `app/config.example.php` | `app/config.php` (на сервере свой, см. шаг 3) |
| `app/src/`, `app/services/`, `app/routes/`, `app/cron/`, `app/migrations/`, `app/views/`, `app/vendor/` | `app/var/` (сервер ведёт свой) |
| `public_html/` целиком, **включая скрытый `.htaccess`** | старый Python: `app/*.py`, `app/__pycache__/`, `requirements.txt` |
| | `web/`, `tests/`, `tools/`, `docs/`, `deploy/`, `.venv/`, `*.db`, `.git*`, `.claude/` |

Порядок: сначала `app/`, потом `public_html/`. Тогда новая страница не придёт раньше нового кода.
При повторной загрузке старые `public_html/assets/*` можно удалять только после загрузки новых.

## 3. Первый запуск (один раз)

1. В панели создать базу MySQL и пользователя, записать имя, логин и пароль.
2. На сервере скопировать `app/config.example.php` в `app/config.php` и заполнить:
   - `env` — `prod`;
   - `origin` — `https://iq.ozzy1986.com`;
   - `secret` — 64 hex-символа. Сгенерировать локально командой ниже. Секрет не менять: смена разлогинит все профили.
   - `db` — данные из шага 1.
   ```powershell
   php -r "echo bin2hex(random_bytes(32));"
   ```
3. Пароль админки (`/api/admin/login`). Без него войти в админку нельзя — пароля по умолчанию нет.
   - Проверить, что PHP хостинга умеет argon2id (должно быть `bool(true)`):
     ```
     /opt/php8.5/bin/php -r "var_dump(defined('PASSWORD_ARGON2ID'));"
     ```
   - Получить хэш — локально или в консоли хостинга. Команда ждёт пароль на входе: ввести его и нажать Enter
     (так пароль не попадёт в историю команд). Пароль — длинный и случайный, нигде больше не используемый.
     ```
     php -r "echo password_hash(trim(fgets(STDIN)), PASSWORD_ARGON2ID), PHP_EOL;"
     ```
   - Вписать хэш в `app/config.php` **в одинарных кавычках** (в двойных PHP подставит `$v…`, `$m…` —
     хэш испортится, и сайт не загрузит конфигурацию):
     ```php
     'admin' => ['password_hash' => '$argon2id$v=19$m=65536,t=4,p=1$…$…'],
     ```
   - Сменить пароль — заменить хэш тем же способом. Уже выданные cookie входа живут до 12 часов; чтобы выкинуть
     всех сразу — `DELETE FROM admin_sessions;` в phpMyAdmin.
   - После правки открыть `/api/health` (сайт жив) и войти: `POST /api/admin/login` — 200.
4. Убедиться, что `app/var/` можно записывать (там логи и кэш версии схемы). Если папки нет — создать `app/var/log`.
5. Открыть `https://iq.ozzy1986.com/api/health` — должно быть `{"status":"ok"}`. Таблицы создаются сами при первом запросе.

## 4. Cron (панель → Планировщик)

```
17 4 * * * /opt/php8.5/bin/php /home/c/cv55478/iq.ozzy1986.com/app/cron/calibrate.php >> /home/c/cv55478/iq.ozzy1986.com/app/var/log/cron-calibrate.log 2>&1
43 4 * * * /opt/php8.5/bin/php /home/c/cv55478/iq.ozzy1986.com/app/cron/cleanup.php >> /home/c/cv55478/iq.ozzy1986.com/app/var/log/cron-cleanup.log 2>&1
*/10 * * * * /opt/php8.5/bin/php /home/c/cv55478/iq.ozzy1986.com/app/cron/reconcile.php >> /home/c/cv55478/iq.ozzy1986.com/app/var/log/cron-reconcile.log 2>&1
*/5 * * * * /opt/php8.5/bin/php /home/c/cv55478/iq.ozzy1986.com/app/cron/rollup.php >> /home/c/cv55478/iq.ozzy1986.com/app/var/log/cron-rollup.log 2>&1
```

`rollup` каждые 5 минут пересчитывает сводки дашборда (после выкладки один раз вручную `php app/cron/rollup.php --days=30`, если нужна история; на хостинге — `/opt/php8.5/bin/php`).
`reconcile` каждые 10 минут доводит платежи, зависшие между списанием и записью в базу.

Путь к PHP именно `/opt/php8.5/bin/php`: просто `php` в консоли хостинга — это 8.2.

## 4а. База гео (DB-IP City Lite)

Города и страны посетителей определяются по локальной бинарной базе из бесплатного «IP to City Lite» от DB-IP.
Файлы в git не лежат (≈ 100 МБ) — собираются на компьютере и загружаются на хостинг вместе с кодом.

Раз в месяц (DB-IP выходит в начале месяца):

1. Скачать `https://download.db-ip.com/free/dbip-city-lite-ГГГГ-ММ.csv.gz` в `tools/geo/raw/` (папка в `.gitignore`).
2. `php tools/geo/build.php` (из корня; около 3-4 минут, памяти < 50 МБ). Результат — `app/data/geo/ipv4.bin`,
   `ipv6.bin`, `locations.bin`.
3. Загрузить `app/data/geo/` целиком на хостинг в `app/data/geo/`. Нет файлов или они битые — гео просто пусто
   (null), запросы не падают. Все три файла заменять вместе: они согласованы по индексам.

**Атрибуция (CC BY 4.0) обязательна:** на сайте должна быть ссылка «IP Geolocation by DB-IP» на https://db-ip.com
(например, в подвале).

## 5. Проверка после загрузки

Проверяет Claude по живому сайту; здесь — список, чтобы ничего не забыть.

- [ ] `REMOTE_ADDR` — настоящий адрес посетителя, а не nginx; присланные `X-Forwarded-For` / `X-Real-IP` на него не влияют.
- [ ] `/.htaccess`, `/.git/HEAD`, `/app/config.php`, `/app/var/log/`, `/foo.php` — 403/404, без содержимого.
- [ ] `/assets/` без списка файлов; несуществующий `/assets/x.js` — 404.
- [ ] Страницы (`/`, `/t/<uuid>`): CSP, HSTS, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, COOP.
- [ ] API: `Cache-Control: no-store`, `default-src 'none'`, CORP same-origin; nginx не кэширует ответы.
- [ ] Cookie `__Host-iq_p`: `HttpOnly; SameSite=Lax; Secure; Path=/`.
- [ ] POST без Origin и с `Origin: null` — 403.
- [ ] Админка: `GET /api/admin/me` без cookie — 401; вход — cookie `__Host-iq_admin`: `HttpOnly; SameSite=Strict; Secure; Path=/; Max-Age=43200`; шестая неверная попытка за минуту — 429.
- [ ] http → https и www → без www, 301.
- [ ] `display_errors` выключен: сломанный `config.php` показывает пустую 500.
- [ ] Версия MySQL ≥ 8.0.19, `GET_LOCK` работает.
- [ ] Через сутки: cron отработал (логи в `app/var/log`), таблица `rate_limits` не растёт бесконечно.
