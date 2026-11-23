# Контракт API (v1.1: перенос 1:1 с Python + профиль в cookie, задача 2.13)

Все ответы — JSON в UTF-8. Ошибка всегда имеет вид `{"detail": "<текст для человека>"}`.
Даты — ISO 8601 в UTC с часовым поясом (`2026-11-22T18:00:00+00:00`). Суммы — целые копейки.
Идентификаторы прохождения и профиля — UUIDv4 в нижнем регистре.

**Профиль** (на нём держатся подписка и история) — только в cookie, которую выдаёт сервер. Имя: `__Host-iq_p`
по https (браузер принимает такую cookie только с `Secure`, `Path=/` и без `Domain`, так что соседний
поддомен её не подсунет и не затенит) и `iq_p` по http (локальная разработка: без `Secure` браузеры
отвергают `__Host-`). Значение: `<uuid профиля>.<base64url(HMAC-SHA256(uuid))>` без `=`; ключ подписи
выводится из секрета приложения с меткой назначения. Атрибуты: `HttpOnly; SameSite=Lax; Path=/; Max-Age=34560000`
(400 дней), `Secure` — когда сайт работает по https. Клиент профиль не знает и не передаёт; поддельная или
испорченная cookie равна её отсутствию. Cookie ставит только успешный `POST /api/sessions`, если
действующей cookie не было.

**Посетитель** (только статистика, docs/analytics.md) — cookie `__Host-iq_v` по https / `iq_v` по http, значение —
UUIDv4 без подписи, атрибуты те же, что у профиля. Ставит её страница (`index.php`), если cookie нет или она не UUIDv4.
Ни к чему не даёт доступа; API читает её в `POST /api/sessions` (связь прохождения с посетителем) и `POST /api/collect`.

**Владение.** Все `/api/sessions/{id}/…` (и `GET /api/sessions/{id}`) отвечают только браузеру,
чей профиль создал прохождение. Нет cookie, чужой профиль, нет прохождения или `{id}` не UUIDv4 —
одинаковый 404 `Тест не найден`: по ответу нельзя узнать, существует ли чужое прохождение.
Ссылка `/t/<id>` сама по себе ничего не открывает.

Общие ошибки любого эндпоинта:

| Код | Когда |
|---|---|
| 404 `Тест не найден` | `{id}` не UUIDv4, прохождения нет или оно принадлежит другому профилю (или cookie профиля нет) |
| 411 `Нужен заголовок Content-Length` | POST/PUT с `Transfer-Encoding` без `Content-Length` |
| 413 `Слишком большой запрос` | тело > 4096 байт (у `POST /api/collect` — 16384) или некорректный `Content-Length` |
| 422 | тело не JSON или не проходит валидацию (текст — по-русски) |
| 429 `Слишком много запросов. Попробуйте через минуту.` | превышен лимит частоты; заголовок `Retry-After` — секунды до конца окна сработавшего лимита (минутного: 1..60; суточного: до полуночи UTC) |
| 500 `Внутренняя ошибка. Попробуйте ещё раз.` | всё непредвиденное (подробности — только в логе) |

Лимиты частоты сейчас стоят только на входе в админку (`admin_login`: 5 в минуту и 20 в сутки на адрес).
На пути посетителя (создание теста, ответы, события, лид, оплата, `collect`) лимитов нет: общий IP мобильного оператора
не должен упираться в 429 во время рекламы. Механизм (`'limit'` в маршруте) остаётся; вернуть лимиты — одна строка в маршруте.
Адресом считается IPv4-адрес или сеть /64 для IPv6 (IPv4, записанный как IPv6 `::ffff:a.b.c.d`, считается как IPv4);
лимиты проверяются по порядку, запрос, отклонённый минутным лимитом, суточный не расходует.

---

## Типы

```ts
Plan = { id: "monthly", title: "Подписка", currency: "RUB",
         trial_amount: 2900, trial_days: 7, amount: 39900, period_days: 30 }

Fig = { shape: "circle"|"square"|"triangle"|"diamond"|"cross"|"arrow",
        count: int, fill: "solid"|"none"|"light", rot: int, size: number }   // size: 0.5 | 0.75 | 1
Option   = { text: string } | { fig: Fig }          // text у числовых — строка с числом
Question = { id: "q1".."q30", prompt: string, series?: string,
             figure?: { cols: int, cells: (Fig|null)[] }, options: Option[], category: string }   // category — название категории («Логические выводы»), не ключ
             // НЕТ полей correct, explain, kind, cat, difficulty — они только на сервере

Subscription = { trial: bool, plan: "monthly", status: "active"|"canceled",
                 started_at: iso, current_period_end: iso, active: bool }
   // trial = (current_period_end − started_at) < trial_days + 1 день
   // active = current_period_end > сейчас (отменённая работает до конца периода)

SessionState = {
  id, status: "started"|"finished",                // profile_id больше не отдаётся: профиль — только в cookie
  questions: Question[], answers: { [question_id]: int },
  plan: Plan,
  offer: { trial: bool, amount: int, days: int },  // подписки не было → пробный; была → полная цена
  subscription: Subscription | null,
  access: bool,                                    // = subscription?.active
  email: string|null, lead_email: string|null,
  preview?: { duration_sec, answered, total, categories: string[4] }   // только если finished
}
```

Категории (порядок важен): `pattern` «Визуальные паттерны», `num` «Числовые закономерности»,
`logic` «Логические выводы», `verbal` «Вербальная логика».

---

## Эндпоинты

### `GET /api/health` → 200 `{"status": "ok"}`
Проверяет соединение с БД. При недоступной БД — 503 `{"detail": "БД недоступна"}`.

### `GET /api/plan` → 200 `{ plan: Plan, questions: 30, minutes: 15 }`

### `POST /api/sessions` → 201 `SessionState`
Тело (необязательно): JSON-объект; поле `profile_id` принимается ради старых клиентов, но **игнорируется**.
Профиль — из действующей cookie `iq_p`; если её нет — сервер создаёт новый профиль и ставит cookie
(`Set-Cookie`) в ответ. Создаёт прохождение с новыми 30 заданиями, пишет событие `quiz_start`. Лимит `create`.
Посетитель из cookie посетителя (если она есть и это UUIDv4) запоминается в прохождении; в ответе его нет.

**Первый ответ с главной (задачи 5.1/5.2).** Главная (`index.php`, путь `/`, не бот) вставляет в `<head>` блок данных
`<script type="application/json" id="iq-first">{"token", "question", "offer"}</script>`: `question` — публичное первое
задание свежего теста (как `Question`, без верного ответа), `offer` — как ответ `GET /api/plan`, `token` — непрозрачный
токен (76 символов base64url): libsodium secretbox от `seed` теста и времени выдачи, ключ — HMAC-SHA256 секрета
приложения с меткой `first-question-token`. Seed в страницу не попадает (по нему считаются все верные ответы).
JSON экранирован (`JSON_HEX_TAG|AMP|APOS|QUOT`), блок не исполняется — CSP `script-src 'self'` его не касается.
Просмотр главной прохождения не создаёт.

Необязательное поле тела `first: { token: string ≤ 200, option: int 0..9, ms?: number|null }` — человек ответил на это
задание. Сервер открывает токен, собирает тест из того же seed, создаёт прохождение и в той же транзакции записывает
ответ на `q1` и его время (`ms` — как у `PUT …/answers`). Ответ — 201 `SessionState` с `answers: {"q1": option}`.
`first: null` или его отсутствие — прежнее поведение. Ошибки (ничего не создаётся, cookie профиля не ставится):
- 422 `Задание устарело, обновите страницу` — токен подделан, выдан другим ключом, старше 24 часов (или «из будущего»
  больше чем на минуту); клиент в этом случае создаёт обычное прохождение без `first`
- 422 `Поле first: ожидался объект`, `Поле token: ожидалась строка до 200 символов`, `Поле option: ожидалось целое от 0 до 9`,
  `Поле ms: ожидалось целое число миллисекунд`
- 422 `Нет такого вопроса или варианта` — `option` ≥ числа вариантов первого задания

Токен не одноразовый (выданные токены нигде не хранятся): повтор в течение суток создаёт ещё одно прохождение с теми же
заданиями. Верных ответов это не раскрывает; лимитов на создание нет. Единственный эффект — человек, увидевший разбор
своего оплаченного теста, может за сутки пройти тот же набор ещё раз; это влияет только на его собственный результат.

### `GET /api/sessions/{id}` → 200 `SessionState`

### `PUT /api/sessions/{id}/answers/{question_id}` → 200 `{ answered: int, total: 30 }`
Тело: `{ "option": int 0..9, "ms"?: int|null }`. Ответ можно менять сколько угодно, пока тест не завершён. Лимит `answer`.
`ms` — активное время на вопросе (вкладка видима) с прошлого ответа на него; необязательно, дробное округляется,
обрезается до 0..600000 и прибавляется к статистике вопроса (без `ms` считается только число ответов).
- 422 `Нет такого вопроса или варианта` — нет вопроса или `option` ≥ числа вариантов
- 409 `Тест уже завершён`
- 422 `Поле ms: ожидалось целое число миллисекунд` — `ms` не число

### `POST /api/sessions/{id}/finish` → 200 `SessionState`
Идемпотентно. Считает результат (IRT с откалиброванными сложностями), пишет `quiz_finish`.
Сам результат в ответе НЕ возвращается — он за paywall.
- 409 `Ответьте на все вопросы`

### `POST /api/sessions/{id}/lead` → 200 `SessionState`
Тело: `{ "email": string ≤ 254 }`. Почта: trim + lower, `^[^@\s]+@[^@\s]+\.[^@\s]{2,}$`. Лимит `lead`.
Пишет `lead_captured`, только если почта изменилась.
- 422 `Проверьте адрес почты`
- 409 `Сначала завершите тест`

### `POST /api/sessions/{id}/checkout` → 200 `SessionState`
Тело: `{ "email": string, "expected_amount"?: int|null }`. Лимит `checkout`.
`expected_amount` — сумма в копейках, которую человек видел на кнопке (`offer.amount`); клиенту следует
присылать её всегда. Это не источник суммы, а подтверждение: списывается только сумма из тарифа.

Если доступ уже есть — ничего не списывает (повторный клик безопасен), `expected_amount` не проверяется.
Иначе сумма к оплате считается по профилю **и по почте**: пробный период — один на почту (нормализованную),
если по ней уже был успешный платёж с любого профиля, к оплате полная цена. Сумма к оплате должна совпасть
с `expected_amount` (без него — с `offer` из `SessionState`, который о почте не знает), иначе — 409 с новым
предложением, ничего не списано и не записано; чтобы согласиться, клиент повторяет запрос с
`expected_amount = offer.amount` из ответа.

Платёж записывается до обращения к провайдеру (`pending`), затем подтверждается (`succeeded`) или
отклоняется (`failed`); при успехе — подписка профиля на `offer.days`, `email` на прохождении, событие
`payment_success`. Если прошлая попытка профиля оборвалась (500, таймаут), повтор не списывает второй раз:
сначала доводит её по ответу провайдера; брошенные попытки доводит cron `reconcile.php`.
- 422 `Проверьте адрес почты`
- 422 `Поле expected_amount: ожидалось целое от 1 до 10000000`
- 409 `Сначала завершите тест`
- 409 `{"detail": "Цена изменилась", "offer": { trial, amount, days }}` — сумма к оплате не совпала с `expected_amount`
- 402 `Платёж не прошёл. Попробуйте ещё раз.`
- 503 `Платёж уже обрабатывается. Попробуйте через минуту.` + `Retry-After: 10` — параллельная оплата того же
  профиля или той же почты не закончилась за 10 секунд

### `POST /api/sessions/{id}/subscription/cancel` → 200 `SessionState`
Идемпотентно. `active → canceled`, `canceled_at = сейчас`, событие `subscription_cancel`. Доступ — до конца периода.
- 404 `Подписки нет` (у профиля из cookie)

### `GET /api/sessions/{id}/result` → 200 `Result`
- 409 `Тест ещё не завершён`
- 402 `Результат доступен по подписке`

Пишет событие `result_view`.

```ts
Result = {
  iq: int, margin: int, percentile: int (1..99),
  level: { title, text },
  correct: int, total: 30, duration_sec: int,
  breakdown: { key, title, correct, total }[4],          // порядок категорий как выше
  insights: string[],
  review: { n, category, difficulty, prompt, series: string|null, figure: object|null,
            your: Option|null, right: Option, is_correct: bool, explain: string }[30],
  history: { id, finished_at: iso, iq, current: bool }[],  // все завершённые прохождения профиля по finished_at
  subscription: Subscription
}
```

### `POST /api/events` → 204
Тело: `{ "name": string ≤ 32, "session_id"?: uuid|null }`. Записываются только
`landing_view`, `paywall_view`, `checkout_view`; остальное молча игнорируется (всё равно 204). Лимит `events`.
`session_id` сохраняется, только если прохождение принадлежит профилю из cookie; иначе событие пишется без него.

### `POST /api/collect` → 204
Пачка событий браузерного трекера; формат, разрешённые события и правила — docs/analytics.md, §3.
Лимит тела 16 КБ, лимита частоты нет. Без действующей cookie посетителя — 204, ничего не пишется.
Неизвестные события молча отбрасываются (всё равно 204).
- 422 `Некорректные события` — тело не JSON или пачка не проходит проверку (целиком, ничего не записано)

---

## Серверные события воронки
`quiz_start`, `quiz_finish`, `lead_captured`, `payment_success`, `subscription_cancel`, `result_view`
+ клиентские выше.

---

## Админка (задача 4.7)

Один администратор, вход по паролю. Хэш пароля (argon2id) — в `app/config.php`: `'admin' => ['password_hash' => '…']`
(как получить — `docs/DEPLOY.md`). **Хэша нет — войти нельзя никаким паролем:** ответ тот же 401 `Неверный пароль`,
что и при неверном пароле (по ответу не видно, настроен ли вход), пароль всё равно проверяется против заглушки —
время ответа то же; в `admin_log` пишется `login_fail` с `{"reason": "no_password_hash"}`. Пароля по умолчанию нет.
Хэш есть, но не argon2id (bcrypt, открытый пароль, испорчен подстановкой `$v` в двойных кавычках) — конфигурация
не загружается (как при плохом `secret`).

**Cookie входа:** `__Host-iq_admin` по https, `iq_admin` по http (локальная разработка). Значение — случайный
идентификатор сессии, 256 бит в base64url без `=` (43 символа); на сервере (`admin_sessions`) хранится только
HMAC-SHA256 от него с ключом, выведенным из секрета приложения. Атрибуты: `Max-Age=43200; Path=/; HttpOnly;
SameSite=Strict`, `Secure` по https. Срок — 12 часов от входа, обращения его не продлевают. Выход и новый вход
отзывают прежнюю сессию на сервере: сохранённая копия cookie сразу перестаёт действовать.

**Защита маршрутов.** Всё под `/api/admin/`, кроме входа, без действующей сессии (нет cookie, подделана, истекла,
отозвана) — 401 `{"detail": "Нужен вход"}`. Защита включена по умолчанию для всего префикса (middleware `AdminGuard`);
маршрут может открыть себя только явной опцией `['admin' => false]` (так сделан вход), а маршрут вне префикса —
включить защиту опцией `['admin' => true]`. Обработчик получает `Iq\Admin\AdminSession` атрибутом запроса.
Ответы, как у всего API, — `Cache-Control: no-store`, `X-Robots-Tag: noindex`. Origin-проверка (CSRF) действует
и на вход: POST без нашего `Origin` — 403 `Запрос отклонён`, пароль не проверяется.

### `POST /api/admin/login` → 200 `{ "admin": true, "expires_at": iso }` + `Set-Cookie`
Тело: `{ "password": string }`. Неверный, пустой, нестроковый пароль или хэш не настроен — 401 `{"detail": "Неверный пароль"}`
без cookie. Лимит — на адрес, **до** проверки пароля: `admin_login` 5 в минуту и `admin_login_day` 20 в сутки (UTC);
сверх — 429 с `Retry-After`. Успешный вход тоже расходует лимит.

### `POST /api/admin/logout` → 204 + `Set-Cookie: <имя>=; Max-Age=0; …`
Отзывает текущую сессию и удаляет cookie. Без действующей сессии — 401 `Нужен вход`.

### `GET /api/admin/me` → 200 `{ "admin": true, "expires_at": iso }`
Без действующей сессии — 401 `Нужен вход`. Клиенту админки — чтобы понять, показывать ли форму входа.

**Журнал** `admin_log(at, action, detail)`: `login_ok`, `login_fail`, `logout`. Ни пароль, ни адрес не пишутся.
Закончившиеся сессии удаляются при каждом успешном входе (вход редкий — отдельный cron не нужен).

## Дашборд админки (задача 4.8)

Только чтение, все под `/api/admin/` (без сессии — 401 `Нужен вход`). Даты — календарные дни **по Москве** (UTC+3),
границы включительно. Общие параметры: `from`, `to` (`ГГГГ-ММ-ДД`; по умолчанию `to` = сегодня, `from` = `to` − 6 дней).
Ошибки — 422: `Параметр from — дата вида ГГГГ-ММ-ДД`, `Параметр to — несуществующая дата`, `Начало периода позже конца`,
`Период — не больше 180 дней`. Числа берутся из сводок (`daily_funnel`, `question_stats`, обновляет `cron/rollup.php` каждые
5 минут; `updated_at` — когда это было). Люди за период суммируются по дням.

- `GET /api/admin/summary?from&to&source&experiment` → `{from, to, source, experiment, totals, steps, days, sources, experiments, updated_at}`.
  `experiment` — `ключ:вариант`, `source` — до 64 символов. `totals` — счётчики шагов + `visits`, `revenue_kopecks`,
  `revenue_per_visitor_kopecks`; `steps` — цепочка visitors → landing → quiz_start → q5 → q15 → q30_answered → quiz_finish →
  paywall_view → checkout_view → paid с `pct_of_previous` и `pct_of_visitors` (проценты, 1 знак, `null` — делить не на что;
  больше 100 бывает); `days` — по каждому дню периода (нули, если данных нет).
- `GET /api/admin/sources` → `{sources: [{source, visitors, quiz_start, quiz_start_pct, quiz_finish, quiz_finish_pct, paid, paid_pct, revenue_kopecks, revenue_per_visitor_kopecks}]}`
  по убыванию посетителей. Служебные источники: `direct`, `unknown` (прохождения без cookie посетителя), `other`.
- `GET /api/admin/experiments` → на эксперимент: варианты, посетители, у каждой из метрик `quiz_start`/`quiz_finish`/`paid`
  `{count, rate_pct, p_value, verdict}`; контроль — первый вариант реестра; `p_value` — двусторонний z-тест двух долей
  против контроля, `verdict` — `{code: low_data|better|worse|no_difference, text}`; «данных мало» — меньше 100 посетителей
  в варианте или меньше 10 событий на оба.
- `GET /api/admin/questions` → `{positions: [30 × {position, category, category_title, views, answered, dropoffs, reached, dropoff_pct, timed, median_ms, p75_ms}]}`.
- `GET /api/admin/recent` → последние 50 визитов не-ботов: `{id, visitor_id, started_at, source, landing_path, country, city, device, os, browser, step}`,
  `step` — самый дальний шаг: visit, landing, quiz, finish, paywall, checkout, paid.
- `GET /api/admin/visitor/{id}` → `{id, first_seen, last_seen, is_bot, experiments, visits, events (до 400 последних), sessions, payments}`;
  нет такого или id не UUID — 404 `Посетитель не найден`. Ни IP (его нигде нет), ни почт.

Страницы `/admin`, `/admin/…` отдаёт `index.php` как остальные, но без cookie посетителя и без назначения экспериментов,
с `X-Robots-Tag: noindex` и `<meta name="robots" content="noindex">`.
