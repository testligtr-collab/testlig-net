<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Contact\ResolvedContactSupport;
use App\Entity\SitePage;
use App\Exception\ContactSupportSettingsException;
use App\Repository\SitePageRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\Contact\ContactSupportResolver;
use App\Service\Contact\ContactSupportSettingsManager;
use App\Time\UtcInstant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only management screen for public contact/support channels.
 */
#[Route('/yonetim/bolum/iletisim')]
final class AdminContactSupportController extends AdminBaseController
{
    private const CSRF_SAVE_ID = 'admin_contact_support_save';
    private const CSRF_RESET_ID = 'admin_contact_support_reset';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly ContactSupportResolver $resolver,
        private readonly ContactSupportSettingsManager $manager,
        private readonly SitePageRepository $pages,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('', name: 'app_admin_contact_support', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(): Response
    {
        return $this->renderIndex($this->resolver->resolve());
    }

    #[Route('', name: 'app_admin_contact_support_save', methods: ['POST'], priority: 10)]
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
                    'support_email' => $payload['support_email'] ?? null,
                    'description' => $payload['support_description'] ?? null,
                    'help_page_id' => $payload['help_page_id'] ?? null,
                ],
            );
            $this->addFlash(
                'success',
                $result->changed
                    ? 'İletişim ve destek bilgileri kaydedildi ve ziyaretçilere uygulanıyor.'
                    : 'İletişim bilgilerinde değişiklik yok.',
            );

            $redirect = $this->redirectToRoute('app_admin_contact_support', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (ContactSupportSettingsException $e) {
            return $this->renderManagerError($e);
        }
    }

    #[Route('/sifirla', name: 'app_admin_contact_support_reset', methods: ['POST'], priority: 10)]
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
                    ? 'Varsayılan iletişim durumuna dönüldü.'
                    : 'Zaten kayıt yok; silinecek ayar bulunamadı.',
            );

            $redirect = $this->redirectToRoute('app_admin_contact_support', [], Response::HTTP_SEE_OTHER);
            $this->applyNoStore($redirect);

            return $redirect;
        } catch (ContactSupportSettingsException $e) {
            return $this->renderManagerError($e);
        }
    }

    private function renderManagerError(ContactSupportSettingsException $e): Response
    {
        if (ContactSupportSettingsException::REASON_UNAUTHORIZED === $e->reason()) {
            throw $this->createAccessDeniedException($e->getMessage());
        }
        if (ContactSupportSettingsException::REASON_CONFLICT === $e->reason()) {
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
        ResolvedContactSupport $resolved,
        ?string $errorMessage = null,
        int $status = Response::HTTP_OK,
        string $errorTone = 'error',
    ): Response {
        $publishedPages = $this->pages->findPublishedPickerList();
        $selectedHelpPage = $this->resolveSelectedHelpPage($resolved->stored['help_page_id']);
        $selectedHelpInPublishedList = false;
        if (null !== $selectedHelpPage) {
            $selectedId = $selectedHelpPage->getId()->toRfc4122();
            foreach ($publishedPages as $publishedPage) {
                if ($publishedPage->getId()->toRfc4122() === $selectedId) {
                    $selectedHelpInPublishedList = true;
                    break;
                }
            }
        }

        return $this->renderAdmin('admin/contact_support/index.html.twig', [
            'resolved' => $resolved,
            'stored' => $resolved->stored,
            'published_pages' => $publishedPages,
            'selected_help_page' => $selectedHelpPage,
            'selected_help_in_published_list' => $selectedHelpInPublishedList,
            'limits' => [
                'description' => ContactSupportResolver::DESCRIPTION_MAX_LENGTH,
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

    private function resolveSelectedHelpPage(string $helpPageId): ?SitePage
    {
        if ('' === $helpPageId) {
            return null;
        }

        try {
            $id = Uuid::fromString($helpPageId);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $page = $this->pages->findOneById($id);

        return $page instanceof SitePage ? $page : null;
    }
}
