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

    /**
     * @template T of object
     * @param class-string<T> $id
     * @param \Closure(Container): T $factory
     */
    public function set(string $id, \Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    /**
     * Подменяет готовый экземпляр (для тестов: замороженные часы, фиктивный провайдер оплаты).
     *
     * @template T of object
     * @param class-string<T> $id
     * @param T $instance
     */
    public function instance(string $id, object $instance): void
    {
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
