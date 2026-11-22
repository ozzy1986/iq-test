<?php

declare(strict_types=1);

namespace Iq;

/**
 * Минимальный контейнер: ленивые фабрики по имени класса/интерфейса, каждый сервис — один экземпляр.
 * Сервисы регистрируются в app/services/*.php — по файлу на модуль, чтобы модули не мешали друг другу.
 */
final class Container
{
    /** @var array<string, \Closure(Container): object> */
    private array $factories = [];
    /** @var array<string, object> */
    private array $instances = [];
    /** @var array<string, true> подменённые через instance(): их сброс не трогает */
    private array $explicit = [];

    /**
     * @template T of object
     * @param class-string<T> $id
     * @param \Closure(Container): T $factory
     */
    public function set(string $id, \Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id], $this->explicit[$id]);
    }

    /**
     * Подменяет готовый экземпляр (для тестов: замороженные часы, фиктивный провайдер оплаты).
     * Уже собранные фабриками сервисы сбрасываются: они могли захватить прежнюю зависимость
     * (Billing — провайдера, AccessPolicy — часы) и при следующем обращении собираются заново.
     *
     * @template T of object
     * @param class-string<T> $id
     * @param T $instance
     */
    public function instance(string $id, object $instance): void
    {
        $this->explicit[$id] = true;
        $this->instances = array_intersect_key($this->instances, $this->explicit);
        $this->instances[$id] = $instance;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (!isset($this->instances[$id])) {
            $factory = $this->factories[$id] ?? throw new \LogicException("Сервис не зарегистрирован: $id");
            $this->instances[$id] = $factory($this);
        }
        /** @var T */
        return $this->instances[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || isset($this->factories[$id]);
    }
}
