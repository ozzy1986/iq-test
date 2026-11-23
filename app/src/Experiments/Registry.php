<?php

declare(strict_types=1);

namespace Iq\Experiments;

/**
 * A/B-эксперименты описаны в коде (docs/analytics.md, §2): ключ → варианты с весами и флаг активности.
 * Выключить эксперимент — active => false: варианты перестают назначаться и попадать в страницу,
 * а уже записанные назначения остаются для отчётов.
 *
 * @phpstan-type Experiment array{variants: array<string, int>, active: bool}
 */
final readonly class Registry
{
    /** Ключ эксперимента и имя варианта: только то, что безопасно в meta-теге и в колонках таблицы. */
    private const string KEY = '/^[a-z0-9_]{1,32}$/D';
    private const string VARIANT = '/^[a-z0-9_]{1,16}$/D';

    /** @var array<string, Experiment> */
    public const array DEFAULT = [
        // Служебный: ничего не меняет в интерфейсе, проверяет механику назначения и отчётов.
        'smoke' => ['variants' => ['a' => 50, 'b' => 50], 'active' => true],
    ];

    /** @var array<string, Experiment> */
    private array $experiments;

    /** @param array<string, Experiment> $experiments */
    public function __construct(array $experiments = self::DEFAULT)
    {
        foreach ($experiments as $key => $experiment) {
            if (preg_match(self::KEY, $key) !== 1) {
                throw new \InvalidArgumentException("Эксперимент «{$key}»: ключ — [a-z0-9_]{1,32}");
            }
            $total = 0;
            foreach ($experiment['variants'] as $variant => $weight) {
                if (preg_match(self::VARIANT, (string) $variant) !== 1 || $weight < 0) {
                    throw new \InvalidArgumentException("Эксперимент «{$key}»: вариант [a-z0-9_]{1,16} с весом ≥ 0");
                }
                $total += $weight;
            }
            if ($total <= 0) {
                throw new \InvalidArgumentException("Эксперимент «{$key}»: сумма весов должна быть больше нуля");
            }
        }
        $this->experiments = $experiments;
    }

    /** @return array<string, array<string, int>> ключ → варианты с весами, только активные */
    public function active(): array
    {
        $out = [];
        foreach ($this->experiments as $key => $experiment) {
            if ($experiment['active']) {
                $out[$key] = $experiment['variants'];
            }
        }
        return $out;
    }
}
