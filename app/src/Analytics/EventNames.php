<?php

declare(strict_types=1);

namespace Iq\Analytics;

/**
 * Разрешённые события трекера и их свойства (docs/analytics.md, §3). Неизвестное имя — событие отбрасывается;
 * известное свойство с недопустимым значением — пачка некорректна; свойства, которых нет в таблице, не храним:
 * в отчёты они не идут, а сохранять «что прислали» — путь к случайно записанным личным данным.
 */
final class EventNames
{
    /** Экраны приложения (screen_view.screen). */
    public const array SCREENS = ['landing', 'quiz', 'analyzing', 'paywall', 'checkout', 'result', 'notfound'];

    /** Имя → [свойство → правило]. Правило: 'path', 'msg', регулярное выражение или список допустимых значений. */
    public const array EVENTS = [
        'page_view' => ['path' => 'path'],
        'screen_view' => ['screen' => self::SCREENS],
        'click' => ['id' => '/^[a-z0-9_]{1,48}$/D'],
        'scroll_depth' => ['pct' => [25, 50, 75, 100]],
        'visibility' => ['state' => ['hidden', 'visible']],
        'question_view' => ['qid' => '/^q[0-9]{1,3}$/D', 'n' => 'int'],
        'paywall_view' => [],
        'checkout_view' => [],
        'checkout_submit' => [],
        'share_click' => ['method' => '/^[a-z0-9_]{1,24}$/D'],
        'js_error' => ['msg' => 'msg'],
        // Главная «превратилась» в тест после первого ответа (режим фокуса, задача 5.2).
        'focus_enter' => [],
    ];

    public static function isKnown(string $name): bool
    {
        return isset(self::EVENTS[$name]);
    }

    /**
     * Свойства известного события, которые сохраняются; null — сохранять нечего.
     * Значения уже прошли общую проверку пачки (строка ≤ 128, целое, bool, null).
     *
     * @param array<string, string|int|bool|null> $props
     * @return array<string, string|int>|null
     * @throws \DomainException недопустимое значение известного свойства
     */
    public static function props(string $name, array $props): ?array
    {
        $out = [];
        foreach (self::EVENTS[$name] ?? [] as $key => $rule) {
            $value = $props[$key] ?? null;
            if ($value === null) {
                continue;  // свойства необязательны: трекер может не знать значения
            }
            $out[$key] = self::check($rule, $value);
        }
        return $out === [] ? null : $out;
    }

    /** @param string|list<string|int> $rule */
    private static function check(string|array $rule, string|int|bool $value): string|int
    {
        if (is_array($rule)) {
            return in_array($value, $rule, true) ? $value : throw new \DomainException('значение не из списка');
        }
        return match ($rule) {
            'int' => is_int($value) && $value >= 0 && $value <= 1000 ? $value : throw new \DomainException('не целое'),
            'path' => is_string($value) && str_starts_with($value, '/') ? Batch::path($value) : throw new \DomainException('не путь'),
            // Сообщение об ошибке может содержать адрес с query (токены, почта): query и фрагмент вырезаем.
            'msg' => is_string($value)
                ? (string) preg_replace('~(\bhttps?://[^\s?#]*)[?#]\S*~i', '$1', $value)
                : throw new \DomainException('не строка'),
            default => is_string($value) && preg_match($rule, $value) === 1 ? $value : throw new \DomainException('не по шаблону'),
        };
    }
}
