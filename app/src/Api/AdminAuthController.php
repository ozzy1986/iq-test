<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Admin\AdminCookie;
use Iq\Admin\AdminLog;
use Iq\Admin\AdminSession;
use Iq\Admin\AdminSessions;
use Iq\Admin\PasswordVerifier;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Infra\Config;
use Iq\Infra\Time;

/**
 * Вход и выход администратора. Лимит частоты (5/мин, 20/сутки на адрес) стоит на маршруте и срабатывает
 * в middleware, то есть до проверки пароля: перебор упирается в лимит, а не в argon2.
 */
final readonly class AdminAuthController
{
    /**
     * Хэш случайной строки, которую никто не знает, с параметрами argon2id по умолчанию. Без хэша в config.php
     * пароль проверяется против него: ответ занимает столько же времени и не выдаёт, что вход не настроен.
     */
    private const string NO_HASH = '$argon2id$v=19$m=65536,t=4,p=1$VnlpMkljWVBkcXFNdmJ3Zg$/wyk63W0N2w0pY/moM6WNDX8N+DVKyUvaAPHx5HHY+s';

    public function __construct(
        private Config $config,
        private PasswordVerifier $verifier,
        private AdminSessions $sessions,
        private AdminCookie $cookie,
        private AdminLog $log,
    ) {
    }

    public function login(Request $request): Response
    {
        $password = $request->json()['password'] ?? null;
        $hash = $this->config->adminPasswordHash;
        // Проверка идёт всегда — и для пустого, и для нестрокового пароля: время ответа одно и то же.
        $valid = $this->verifier->verify(is_string($password) ? $password : '', $hash ?? self::NO_HASH);
        if (!$valid || $hash === null) {
            $this->log->record(AdminLog::LOGIN_FAIL, $hash === null ? ['reason' => 'no_password_hash'] : null);
            throw new HttpError(401, 'Неверный пароль');
        }

        // Ротация: прежняя сессия этого браузера (если была) отзывается, выдаётся новая.
        $previous = $this->sessions->find($request->cookies[$this->cookie->name()] ?? null);
        if ($previous !== null) {
            $this->sessions->revoke($previous);
        }
        $session = $this->sessions->start();
        $this->log->record(AdminLog::LOGIN_OK);
        return Response::json(self::state($session))->withHeader('Set-Cookie', $this->cookie->header($session->token));
    }

    public function logout(Request $request): Response
    {
        $this->sessions->revoke(self::session($request));
        $this->log->record(AdminLog::LOGOUT);
        return Response::noContent()->withHeader('Set-Cookie', $this->cookie->clearHeader());
    }

    /** @return array{admin: true, expires_at: string} */
    public function me(Request $request): array
    {
        return self::state(self::session($request));
    }

    /** @return array{admin: true, expires_at: string} */
    private static function state(AdminSession $session): array
    {
        return ['admin' => true, 'expires_at' => Time::toIso($session->expiresAt)];
    }

    /** Сессию кладёт AdminGuard; её нет — маршрут по ошибке оставлен без защиты, отвечаем как без входа. */
    private static function session(Request $request): AdminSession
    {
        return $request->attribute(AdminSession::class) ?? throw new HttpError(401, 'Нужен вход');
    }
}
