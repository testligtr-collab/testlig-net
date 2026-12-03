<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Exception\HomepageSeoSettingsException;
use App\Security\AdminPermission;
use App\Seo\HomepageSocialImageCatalog;
use App\Seo\ResolvedHomepageSeo;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Homepage\HomepageSeoResolver;
use App\Service\Homepage\HomepageSeoSettingsManager;
use App\Time\UtcInstant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SuperAdmin-only management screen for the public homepage SEO/social metadata.
 */
#[Route('/yonetim/bolum/seo')]
final class AdminSeoController extends AdminBaseController
{
    private const CSRF_SAVE_ID = 'admin_seo_save';
    private const CSRF_RESET_ID = 'admin_seo_reset';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly HomepageSeoResolver $resolver,
        private readonly HomepageSeoSettingsManager $manager,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_seo', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(): Response
    {
        return $this->renderIndex($this->resolver->resolve());
    }

    #[Route('', name: 'app_admin_seo_save', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function save(Request $request): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid(self::CSRF_SAVE_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)) {
            return $this->renderIndex(
                $this->resolver->resolve(),
                'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'error',
            );
        }

        try {
            $result = $this->manager->save(
                $this->requireActorId(),
                (int) $expectedVersionRaw,
                [
                    'title' => $payload['seo_title'] ?? null,
                    'description' => $payload['seo_description'] ?? null,
                    'social_title' => $payload['seo_social_title'] ?? null,
                    'social_description' => $payload['seo_social_description'] ?? null,
                    'social_image' => $payload['seo_social_image'] ?? null,
                ],
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'Ana sayfa SEO bilgileri kaydedildi ve ziyaretçilere uygulanıyor.'
                    : 'SEO bilgilerinde değişiklik yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_seo', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (HomepageSeoSettingsException $e) {
            return $this->renderManagerError($e);
        }
    }

    #[Route('/sifirla', name: 'app_admin_seo_reset', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function reset(Request $request): Response
    {
        $payload = $request->request->all();
        $this->requireCsrfTokenPresent($payload);
        if (!$this->isCsrfTokenValid(self::CSRF_RESET_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }

        $expectedVersionRaw = trim($request->request->getString('expected_version'));
        if (1 !== preg_match('/^\d{1,9}$/', $expectedVersionRaw)) {
            return $this->renderIndex(
                $this->resolver->resolve(),
                'Form sürüm bilgisi eksik veya geçersiz; sayfayı yenileyip tekrar deneyin.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'error',
            );
        }

        try {
            $result = $this->manager->resetToDefault(
                $this->requireActorId(),
                (int) $expectedVersionRaw,
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'Varsayılan SEO bilgilerine dönüldü.'
                    : 'Zaten kod varsayılanı etkin; silinecek kayıt yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_seo', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (HomepageSeoSettingsException $e) {
            return $this->renderManagerError($e);
        }
    }

    private function renderManagerError(HomepageSeoSettingsException $e): Response
    {
        if (HomepageSeoSettingsException::REASON_UNAUTHORIZED === $e->reason()) {
            throw $this->createAccessDeniedException($e->getMessage());
        }
        if (HomepageSeoSettingsException::REASON_CONFLICT === $e->reason()) {
            return $this->renderIndex(
                $this->resolver->resolve(),
                $e->getMessage(),
                Response::HTTP_CONFLICT,
                'warning',
            );
        }

        return $this->renderIndex(
            $this->resolver->resolve(),
            $e->getMessage(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'error',
        );
    }

    private function renderIndex(
        ResolvedHomepageSeo $resolved,
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $errorTone = 'error',
    ): Response {
        return $this->renderAdmin('admin/seo/index.html.twig', [
            'resolved' => $resolved,
            'stored' => $resolved->stored,
            'image_options' => HomepageSocialImageCatalog::all(),
            'default_image' => HomepageSocialImageCatalog::default(),
            'default_title' => HomepageSeoResolver::DEFAULT_TITLE,
            'default_description' => HomepageSeoResolver::DEFAULT_DESCRIPTION,
            'limits' => [
                'title' => HomepageSeoResolver::TITLE_MAX_LENGTH,
                'description' => HomepageSeoResolver::DESCRIPTION_MAX_LENGTH,
                'social_title' => HomepageSeoResolver::SOCIAL_TITLE_MAX_LENGTH,
                'social_description' => HomepageSeoResolver::SOCIAL_DESCRIPTION_MAX_LENGTH,
            ],
            'error_message' => $errorMessage,
            'error_tone' => $errorTone,
            'csrf_save_id' => self::CSRF_SAVE_ID,
            'csrf_reset_id' => self::CSRF_RESET_ID,
            'updated_at_local' => null !== $resolved->updatedAt
                ? UtcInstant::formatForUser($resolved->updatedAt, 'Europe/Istanbul', 'd.m.Y H:i').' (Europe/Istanbul)'
                : null,
        ], new Response(status: $status));
    }
}
