<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\DataImport\AdminDataImportException;
use App\DataImport\AdminDataImports;
use App\Entity\User;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin runs the committed one-time imports (TYMM programs, games/simulations, Tigi) as drafts.
 */
final class AdminDataImportController extends AdminBaseController
{
    private const CONTINUE_KEY = 'admin_data_import_continue';
    private const CONTINUE_TTL = 600;

    public function __construct(AdminNavBuilder $adminNavBuilder, private readonly AdminDataImports $imports, private readonly LoggerInterface $logger)
    {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/veri-aktarimlari', name: 'app_admin_data_imports', methods: ['GET'])]
    #[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
    public function index(Request $request): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            throw new AccessDeniedHttpException();
        }
        $previews = [];
        $errors = [];
        foreach (['tymm' => fn (): array => $this->imports->tymmPreview(), 'interactive' => fn (): array => $this->imports->interactivePreview(), 'tigi' => fn (): array => $this->imports->tigiPreview(), 'catalog' => fn (): array => $this->imports->catalogPreview(), 'konular' => fn (): array => $this->imports->englishTopicsPreview(), 'schools' => fn (): array => $this->imports->schoolsPreview()] as $kind => $preview) {
            try {
                $previews[$kind] = $preview();
            } catch (\Throwable $exception) {
                $this->logger->error('Admin data import preview failed.', ['kind' => $kind, 'exception' => $exception]);
                $errors[$kind] = 'Önizleme hazırlanamadı. Ayrıntı sistem günlüğüne yazıldı.';
            }
        }
        $grant = $request->getSession()->get(self::CONTINUE_KEY);
        $continueKind = \is_array($grant) && ($grant['user'] ?? null) === $actor->getId()->toRfc4122() && ($grant['until'] ?? 0) >= time()
            && \is_string($grant['kind'] ?? null) ? $grant['kind'] : null;
        $response = $this->renderAdmin('admin/data_imports.html.twig', ['previews' => $previews, 'errors' => $errors, 'continue_kind' => $continueKind]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/yonetim/veri-aktarimlari/{kind}', name: 'app_admin_data_import_apply', methods: ['POST'], requirements: ['kind' => 'tymm|catalog|interactive|tigi|schools|konular'])]
    #[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
    public function apply(Request $request, string $kind): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            throw new AccessDeniedHttpException();
        }
        if (!$this->isCsrfTokenValid('admin_data_import_'.$kind, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        ignore_user_abort(true);
        set_time_limit(900);
        try {
            $result = $this->imports->apply($actor, $request->request->getString('current_password'), $kind, $request->request->getString('plan'));
            $this->rememberContinuation($request, $actor, $kind, $result['remaining']);
            $message = match ($kind) {
                'schools' => 'Aktarım tamamlandı: %d okul eklendi, %d okul zaten vardı ya da güncellendi.',
                'catalog' => 'Aktarım tamamlandı: %d ders öğrenci kataloğuna eklendi ve aktif, %d kayıt atlandı.',
                'konular' => 'İngilizce konuları düzeltildi: %d alt tema konu olarak eklendi, %d eski satır arşivlendi.',
                default => 'Aktarım tamamlandı: %d kayıt taslak olarak eklendi, %d kayıt zaten vardı ya da atlandı.',
            };
            $this->addFlash('success', \sprintf($message, $result['created'], $result['skipped']).($result['remaining'] > 0 ? \sprintf(' Kalan %d kayıt sırayla ekleniyor…', $result['remaining']) : ''));
        } catch (AdminDataImportException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }
        $redirect = $this->redirectToRoute('app_admin_data_imports', [], Response::HTTP_SEE_OTHER);
        $redirect->headers->set('Cache-Control', 'no-store, private');

        return $redirect;
    }

    /**
     * Writes the next batch of a batched import (TYMM programs, student catalog) the same Süper Yönetici confirmed with the password in
     * this session during the last few minutes; the page posts here by itself until nothing is left.
     */
    #[Route('/yonetim/veri-aktarimlari/{kind}/devam', name: 'app_admin_data_import_continue', methods: ['POST'], requirements: ['kind' => 'tymm|catalog'])]
    #[IsGranted(AdminPermission::ADMIN_PLATFORM_SETTINGS_MANAGE)]
    public function continue(Request $request, string $kind): Response
    {
        $actor = $this->requireActorUser();
        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            throw new AccessDeniedHttpException();
        }
        if (!$this->isCsrfTokenValid('admin_data_import_continue_'.$kind, $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('CSRF doğrulaması başarısız.');
        }
        $session = $request->getSession();
        $grant = $session->get(self::CONTINUE_KEY);
        if (!\is_array($grant) || ($grant['user'] ?? null) !== $actor->getId()->toRfc4122() || ($grant['until'] ?? 0) < time() || ($grant['kind'] ?? null) !== $kind) {
            $session->remove(self::CONTINUE_KEY);
            $this->addFlash('error', 'Devam onayının süresi doldu. Kalan programlar için adımı parolanla yeniden başlat.');
        } else {
            ignore_user_abort(true);
            set_time_limit(900);
            try {
                $result = $this->imports->continueBatch($actor, $kind);
                $this->rememberContinuation($request, $actor, $kind, $result['remaining']);
                $label = 'catalog' === $kind ? 'ders' : 'program';
                $this->addFlash('success', \sprintf('%d %s daha eklendi.%s', $result['created'], $label, $result['remaining'] > 0 ? \sprintf(' Kalan %d %s sırayla ekleniyor…', $result['remaining'], $label) : ' Aktarım bitti.'));
            } catch (AdminDataImportException $exception) {
                $session->remove(self::CONTINUE_KEY);
                $this->addFlash('error', $exception->getMessage());
            }
        }
        $redirect = $this->redirectToRoute('app_admin_data_imports', [], Response::HTTP_SEE_OTHER);
        $redirect->headers->set('Cache-Control', 'no-store, private');

        return $redirect;
    }

    private function rememberContinuation(Request $request, User $actor, string $kind, int $remaining): void
    {
        if (!\in_array($kind, AdminDataImports::BATCHED, true)) {
            return;
        }
        if ($remaining > 0) {
            $request->getSession()->set(self::CONTINUE_KEY, ['user' => $actor->getId()->toRfc4122(), 'until' => time() + self::CONTINUE_TTL, 'kind' => $kind]);

            return;
        }
        $request->getSession()->remove(self::CONTINUE_KEY);
    }
}
