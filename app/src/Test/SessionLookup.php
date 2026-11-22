<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Identity\Identity;
use Iq\Infra\Uuid;

/**
 * Единственное место, где прохождение по id из адреса отдаётся запросу — и только его владельцу.
 * Не UUIDv4, нет такого, нет профиля в cookie или профиль чужой — одинаковый 404 «Тест не найден»:
 * по ответу нельзя узнать, существует ли чужое прохождение. Ссылка /t/<id> сама по себе ничего не открывает.
 */
final readonly class SessionLookup
{
    public const string NOT_FOUND = 'Тест не найден';

    public function __construct(private TestSessionRepository $repo)
    {
    }

    /** Прохождение {id} из адреса, принадлежащее профилю запроса. $forUpdate — только внутри Database::transaction. */
    public function forRequest(Request $request, bool $forUpdate = false): TestSession
    {
        return $this->find($request->param('id'), $request->attribute(Identity::class), $forUpdate)
            ?? throw HttpError::notFound(self::NOT_FOUND);
    }

    /** Принадлежит ли прохождение профилю запроса — для мест, где чужое молча отбрасывается (события). */
    public function owns(Request $request, string $id): bool
    {
        return $this->find($id, $request->attribute(Identity::class), false) !== null;
    }

    private function find(string $id, ?Identity $owner, bool $forUpdate): ?TestSession
    {
        if ($owner === null || !Uuid::isValid($id)) {
            return null;
        }
        $session = $this->repo->find($id, $forUpdate);
        return $session !== null && $owner->owns($session->profileId) ? $session : null;
    }
}
