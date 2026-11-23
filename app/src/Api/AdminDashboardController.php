<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Infra\Clock;
use Iq\Summary\Dashboard;
use Iq\Summary\MoscowDay;
use Iq\Summary\VisitorTimeline;

/**
 * Отчёты админки (GET /api/admin/*, docs/api.md). Защиту даёт AdminGuard по префиксу маршрута.
 * Параметры периода — from/to, даты по Москве включительно; по умолчанию последние 7 дней по сегодня.
 */
final readonly class AdminDashboardController
{
    public const int MAX_DAYS = 180;
    private const string DATE = '/^\d{4}-\d{2}-\d{2}$/D';
    private const string EXPERIMENT = '/^([a-z0-9_]{1,32}):([a-z0-9_]{1,16})$/D';
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private Dashboard $dashboard, private VisitorTimeline $timeline, private Clock $clock)
    {
    }

    /** @return array<string, mixed> */
    public function summary(Request $request): array
    {
        [$from, $to] = $this->period($request);
        $source = $request->query['source'] ?? '';
        if (mb_strlen($source) > 64) {
            throw HttpError::unprocessable('Источник — до 64 символов');
        }
        $experiment = $variant = null;
        if (($request->query['experiment'] ?? '') !== '') {
            if (preg_match(self::EXPERIMENT, $request->query['experiment'], $m) !== 1) {
                throw HttpError::unprocessable('Эксперимент — вида ключ:вариант');
            }
            [, $experiment, $variant] = $m;
        }
        return $this->dashboard->summary($from, $to, $source === '' ? null : mb_strtolower($source), $experiment, $variant);
    }

    /** @return array<string, mixed> */
    public function sources(Request $request): array
    {
        return $this->dashboard->sources(...$this->period($request));
    }

    /** @return array<string, mixed> */
    public function experiments(Request $request): array
    {
        return $this->dashboard->experiments(...$this->period($request));
    }

    /** @return array<string, mixed> */
    public function questions(Request $request): array
    {
        return $this->dashboard->questions(...$this->period($request));
    }

    /** @return array<string, mixed> */
    public function recent(): array
    {
        return $this->dashboard->recent();
    }

    /** @return array<string, mixed> */
    public function visitor(Request $request): array
    {
        $id = $request->param('id');
        if (preg_match(self::UUID, $id) !== 1) {
            throw HttpError::notFound('Посетитель не найден');
        }
        return $this->timeline->find($id) ?? throw HttpError::notFound('Посетитель не найден');
    }

    /** @return array{MoscowDay, MoscowDay} */
    private function period(Request $request): array
    {
        $today = MoscowDay::containing($this->clock->now());
        $fromRaw = $request->query['from'] ?? '';
        $toRaw = $request->query['to'] ?? '';
        $to = $toRaw === '' ? $today : self::date($toRaw, 'to');
        $from = $fromRaw === '' ? $to->plusDays(-6) : self::date($fromRaw, 'from');
        if ($from->daysTo($to) < 0) {
            throw HttpError::unprocessable('Начало периода позже конца');
        }
        if ($from->daysTo($to) + 1 > self::MAX_DAYS) {
            throw HttpError::unprocessable('Период — не больше ' . self::MAX_DAYS . ' дней');
        }
        return [$from, $to];
    }

    private static function date(string $value, string $name): MoscowDay
    {
        if (preg_match(self::DATE, $value) !== 1) {
            throw HttpError::unprocessable("Параметр $name — дата вида ГГГГ-ММ-ДД");
        }
        try {
            return MoscowDay::of($value);
        } catch (\InvalidArgumentException) {
            throw HttpError::unprocessable("Параметр $name — несуществующая дата");
        }
    }
}
