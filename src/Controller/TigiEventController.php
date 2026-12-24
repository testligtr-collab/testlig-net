<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\TigiUnansweredDayRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Records an anonymous unanswered-question ping. The request must not carry the question text.
 */
final class TigiEventController extends AbstractController
{
    public function __construct(
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly TigiUnansweredDayRepository $days,
        #[Autowire(service: 'limiter.tigi_olay')]
        private readonly RateLimiterFactory $tigiOlayLimiter,
    ) {
    }

    #[Route('/tigi/olay', name: 'app_tigi_olay', methods: ['POST'])]
    public function unanswered(Request $request): Response
    {
        if (!$this->csrf->isTokenValid(new CsrfToken('tigi_olay', $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        if ('' !== $request->request->getString('website')) {
            throw new AccessDeniedHttpException('İstek reddedildi.');
        }
        foreach (['soru', 'q', 'question', 'text', 'mesaj'] as $forbidden) {
            if ($request->request->has($forbidden) || $request->query->has($forbidden)) {
                throw new BadRequestHttpException('Soru metni kabul edilmez.');
            }
        }
        $limit = $this->tigiOlayLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - time());
        }
        $this->days->incrementToday(new \DateTimeImmutable('now'));

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
