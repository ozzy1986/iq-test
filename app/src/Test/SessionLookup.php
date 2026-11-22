<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Http\HttpError;
use Iq\Infra\Uuid;

/** Прохождение по id из адреса или 404 «Тест не найден» (и для не-UUIDv4, и для отсутствующего). */
final readonly class SessionLookup
{
    public const string NOT_FOUND = 'Тест не найден';

    public function __construct(private TestSessionRepository $repo)
    {
    }

    /** $forUpdate — только внутри Database::transaction. */
    public function get(string $id, bool $forUpdate = false): TestSession
    {
        $session = Uuid::isValid($id) ? $this->repo->find($id, $forUpdate) : null;
        return $session ?? throw HttpError::notFound(self::NOT_FOUND);
    }
}
