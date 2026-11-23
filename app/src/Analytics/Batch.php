<?php

declare(strict_types=1);

namespace Iq\Analytics;

use Iq\Http\HttpError;

/**
 * Пачка событий трекера после проверки (docs/analytics.md, §3). Любое нарушение формы — вся пачка 422;
 * неизвестные события отброшены. Из контекста остаётся только то, что идёт в таблицы: путь входа,
 * хост источника (без пути и query), UTM, ширина экрана и navigator.webdriver.
 */
final readonly class Batch
{
    public const int MAX_EVENTS = 50;
    /** t — не больше 30 минут от первого события пачки. */
    public const int MAX_T = 30 * 60 * 1000;
    public const int MAX_PROPS = 8;
    public const int MAX_STRING = 128;
    public const array UTM_KEYS = ['source', 'medium', 'campaign', 'content', 'term'];
    private const string INVALID = 'Некорректные события';

    /**
     * @param array{source: ?string, medium: ?string, campaign: ?string, content: ?string, term: ?string} $utm
     * @param list<array{name: string, t: int, props: array<string, string|int>|null}> $events только известные
     */
    public function __construct(
        public string $path,
        public ?string $referrerHost,
        public array $utm,
        public ?int $screenWidth,
        public bool $webdriver,
        public array $events,
        public int $maxT,
    ) {
    }

    /**
     * @param string $ownHost хост нашего сайта: переход со своей же страницы — не источник
     * @throws HttpError 422 «Некорректные события»
     */
    public static function fromJson(string $body, string $ownHost): self
    {
        try {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            return self::fromArray($data, $ownHost);
        } catch (\JsonException | \DomainException) {
            throw HttpError::unprocessable(self::INVALID);
        }
    }

    /** @throws \DomainException */
    private static function fromArray(mixed $data, string $ownHost): self
    {
        $root = self::object($data);
        if (($root['v'] ?? null) !== 1) {
            throw new \DomainException('v');
        }
        $ctx = self::object($root['ctx'] ?? null);
        $path = $ctx['path'] ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > 2048) {
            throw new \DomainException('ctx.path');
        }

        $events = $root['events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || $events === [] || count($events) > self::MAX_EVENTS) {
            throw new \DomainException('events');
        }
        $known = [];
        $maxT = 0;
        foreach ($events as $event) {
            [$name, $t, $props] = self::event($event);
            $maxT = max($maxT, $t);
            if (EventNames::isKnown($name)) {
                $known[] = ['name' => $name, 't' => $t, 'props' => EventNames::props($name, $props)];
            }
        }

        self::optional($ctx, 'sh', 'int');
        self::optional($ctx, 'dpr', 'number');
        self::optional($ctx, 'tz', 'string');
        self::optional($ctx, 'lang', 'string');
        self::experiments($ctx['exp'] ?? null);
        $wd = $ctx['wd'] ?? false;
        if (!is_bool($wd)) {
            throw new \DomainException('ctx.wd');
        }

        return new self(
            path: self::path($path),
            referrerHost: self::referrerHost($ctx['ref'] ?? null, $ownHost),
            utm: self::utm($ctx['utm'] ?? null),
            screenWidth: self::optional($ctx, 'sw', 'int'),
            webdriver: $wd,
            events: $known,
            maxT: $maxT,
        );
    }

    /** Путь без query и фрагмента, не длиннее колонки. */
    public static function path(string $path): string
    {
        return mb_strcut((string) preg_replace('/[?#].*$/s', '', $path), 0, 255);
    }

    /**
     * @return array{string, int, array<string, string|int|bool|null>}
     * @throws \DomainException
     */
    private static function event(mixed $event): array
    {
        $event = self::object($event);
        $name = $event['n'] ?? null;
        $t = $event['t'] ?? null;
        if (!is_string($name) || preg_match('/^[a-z_]{1,24}$/D', $name) !== 1) {
            throw new \DomainException('n');
        }
        if (!is_int($t) || $t < 0 || $t > self::MAX_T) {
            throw new \DomainException('t');
        }
        $p = $event['p'] ?? [];
        $p = self::object($p);
        if (count($p) > self::MAX_PROPS) {
            throw new \DomainException('p');
        }
        $props = [];
        foreach ($p as $key => $value) {
            if (preg_match('/^[a-z_]{1,24}$/D', (string) $key) !== 1) {
                throw new \DomainException('p.key');
            }
            if (!(is_int($value) || is_bool($value) || $value === null || is_string($value) && mb_strlen($value) <= self::MAX_STRING)) {
                throw new \DomainException('p.value');
            }
            $props[(string) $key] = $value;
        }
        return [$name, $t, $props];
    }

    /**
     * JSON-объект; пустой {} после json_decode неотличим от [] — оба допустимы.
     *
     * @return array<string, mixed>
     * @throws \DomainException
     */
    private static function object(mixed $value): array
    {
        if (!is_array($value) || $value !== [] && array_is_list($value)) {
            throw new \DomainException('ожидался объект');
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $ctx
     * @param 'int'|'number'|'string' $type
     * @throws \DomainException
     */
    private static function optional(array $ctx, string $key, string $type): ?int
    {
        $value = $ctx[$key] ?? null;
        $ok = match ($type) {
            'int' => $value === null || is_int($value) && $value >= 0 && $value <= 20000,
            'number' => $value === null || (is_int($value) || is_float($value)) && $value >= 0 && $value <= 10,
            'string' => $value === null || is_string($value) && strlen($value) <= 64,
        };
        if (!$ok) {
            throw new \DomainException("ctx.$key");
        }
        return is_int($value) ? $value : null;
    }

    /** Варианты из пачки на веру не принимаются (отчёты джойнят experiment_assignments) — только форма. */
    private static function experiments(mixed $exp): void
    {
        if ($exp === null) {
            return;
        }
        $exp = self::object($exp);
        if (count($exp) > 16) {
            throw new \DomainException('ctx.exp');
        }
        foreach ($exp as $key => $value) {
            if (strlen((string) $key) > 32 || !is_string($value) || strlen($value) > 16) {
                throw new \DomainException('ctx.exp');
            }
        }
    }

    /**
     * Только хост: путь и query чужой страницы могут содержать что угодно, вплоть до почты и токенов.
     *
     * @throws \DomainException
     */
    private static function referrerHost(mixed $ref, string $ownHost): ?string
    {
        if ($ref === null || $ref === '') {
            return null;
        }
        if (!is_string($ref) || strlen($ref) > 2048) {
            throw new \DomainException('ctx.ref');
        }
        $host = parse_url($ref, PHP_URL_HOST);
        if (!is_string($host) || preg_match('/^[a-z0-9.\-\[\]:]{1,255}$/Di', $host) !== 1) {
            return null;  // не URL или экзотика (android-app://…) — источник неизвестен, но пачка корректна
        }
        $host = strtolower($host);
        return $host === strtolower($ownHost) ? null : $host;
    }

    /**
     * @return array{source: ?string, medium: ?string, campaign: ?string, content: ?string, term: ?string}
     * @throws \DomainException
     */
    private static function utm(mixed $utm): array
    {
        $utm = $utm === null ? [] : self::object($utm);
        $out = ['source' => null, 'medium' => null, 'campaign' => null, 'content' => null, 'term' => null];
        foreach ($utm as $key => $value) {
            if (!in_array($key, self::UTM_KEYS, true)) {
                throw new \DomainException('ctx.utm');
            }
            if ($value !== null && (!is_string($value) || mb_strlen($value) > 64)) {
                throw new \DomainException('ctx.utm');
            }
            $out[$key] = $value === '' ? null : $value;
        }
        return $out;
    }
}
