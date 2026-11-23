<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Billing\AccessPolicy;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Scoring\Scorer;
use Iq\Share\Certificate;
use Iq\Share\ShareImages;
use Iq\Share\ShareRepository;
use Iq\Test\SessionLookup;
use Iq\Test\TestSession;

/** «Поделиться» результатом и сертификат. Оба — только владельцу прохождения и только при действующей подписке. */
final readonly class ShareController
{
    public function __construct(
        private SessionLookup $lookup,
        private AccessPolicy $access,
        private ShareRepository $shares,
        private ShareImages $images,
        private Certificate $certificate,
        private string $origin,
    ) {
    }

    /** @return array{url: string, image: string} */
    public function create(Request $request): array
    {
        $session = $this->paidResult($request);
        $id = $this->shares->ensure($session->id);
        return ['url' => $this->origin . '/s/' . $id, 'image' => $this->origin . '/api/share/' . $id . '.png'];
    }

    /** Публичная картинка: без cookie и без прохождения в адресе — доступна по секретному share_id. */
    public function image(Request $request): Response
    {
        $result = $this->shares->find($request->param('share_id'));
        if ($result === null) {
            throw HttpError::notFound();
        }
        return new Response(200, $this->images->png($result), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
            // Превью берут соцсети и мессенджеры; для остального API CORP — same-origin (SecurityHeaders).
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }

    public function certificate(Request $request): Response
    {
        $session = $this->paidResult($request);
        $iq = $session->iq;
        $percentile = $session->percentile;
        $finishedAt = $session->finishedAt;
        if ($iq === null || $percentile === null || $finishedAt === null) {
            throw new \LogicException('У завершённого прохождения нет результата');
        }
        $name = Certificate::cleanName($request->query['name'] ?? '');
        $pdf = $this->certificate->render($iq, $percentile, Scorer::levelFor($iq)['title'], $finishedAt, $name);
        return new Response(200, $pdf, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="iq-certificate.pdf"',
        ]);
    }

    /** Те же условия и порядок ошибок, что у /result: чужое — 404, не завершено — 409, нет подписки — 402. */
    private function paidResult(Request $request): TestSession
    {
        $session = $this->lookup->forRequest($request);
        if (!$session->isFinished()) {
            throw HttpError::conflict('Тест ещё не завершён');
        }
        $subscription = $this->access->subscriptionOf($session->profileId);
        if (!$this->access->hasAccess($subscription)) {
            throw new HttpError(402, 'Результат доступен по подписке');
        }
        return $session;
    }
}
