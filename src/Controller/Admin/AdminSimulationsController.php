<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Dto\AdminSimulationDraftCreateRequest;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Subject;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\SubjectStatus;
use App\Exception\AccessEntitlementException;
use App\Exception\LearningContentException;
use App\Form\AdminSimulationDraftCreateFormType;
use App\Http\LenientInt;
use App\Interactive\InteractiveAdminWorkbench;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\CurriculumLearningOutcomeRepository;
use App\Repository\SubjectRepository;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use App\Service\LearningContentManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * SuperAdmin-only platform simulation list, paragraph draft create, and engine publish.
 */
final class AdminSimulationsController extends AdminBaseController
{
    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly LearningContentManager $contentManager,
        private readonly SubjectRepository $subjects,
        private readonly CurriculumLearningOutcomeRepository $outcomes,
        private readonly InteractiveAdminWorkbench $workbench,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/bolum/simulasyonlar', name: 'app_admin_simulations', methods: ['GET'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function index(Request $request): Response
    {
        $list = $this->workbench->list(LearningContentType::Simulation, LenientInt::get($request->query, 'page', 1), $request->query->all());

        return $this->renderAdmin('admin/interactive/index.html.twig', $list + [
            'kind' => 'simulations',
            'heading' => 'Simülasyonlar',
            'description' => 'Platform simülasyonları. Çalışan simülasyonlar yayımlanabilir; yalnız yazıdan oluşan taslaklar öğrenciye açılmaz.',
            'list_route' => 'app_admin_simulations',
            'detail_route' => 'app_admin_simulation',
            'create_href' => $this->generateUrl('app_admin_simulations_new'),
        ]);
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}', name: 'app_admin_simulation', methods: ['GET'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function detail(string $id): Response
    {
        try {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
        } catch (LearningContentException) {
            throw $this->createNotFoundException();
        }

        return $this->renderAdmin('admin/interactive/detail.html.twig', [
            'kind' => 'simulations',
            'heading' => 'Simülasyon paketi',
            'list_route' => 'app_admin_simulations',
            'detail_route' => 'app_admin_simulation',
            'row' => $this->workbench->detail($content),
            'csrf_id' => 'interactive_admin_'.$id,
        ]);
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}/json', name: 'app_admin_simulation_json', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function saveJson(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, function (string $id) use ($request): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $this->workbench->savePayload($content, $this->requireActorUser(), (string) $request->request->get('payload_json', ''));
            $this->addFlash('success', 'Paket kaydedildi.');
        });
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}/klonla', name: 'app_admin_simulation_clone', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function cloneRevision(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $this->workbench->cloneDraft($content, $this->requireActorUser());
            $this->addFlash('success', 'Yeni taslak sürüm açıldı.');
        });
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}/incelemeye-gonder', name: 'app_admin_simulation_submit', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function submit(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $this->workbench->submit($content, $this->requireActorUser());
            $this->addFlash('success', 'İncelemeye gönderildi.');
        });
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}/yayimla', name: 'app_admin_simulation_publish', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function publish(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $this->workbench->publish($content, $this->requireActorUser());
            $this->addFlash('success', 'Yayımlandı.');
        });
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}/geri-cek', name: 'app_admin_simulation_unpublish', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function unpublish(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, function (string $id): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $this->workbench->unpublish($content, $this->requireActorUser());
            $this->addFlash('success', 'Yayından çekildi.');
        });
    }

    #[Route('/yonetim/bolum/simulasyonlar/{id}/kazanim', name: 'app_admin_simulation_outcome', methods: ['POST'], priority: 10, requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function bindOutcome(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, function (string $id) use ($request): void {
            $content = $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $code = (string) $request->request->get('outcome_code', '');
            $bound = '' === $code
                ? $this->workbench->applySuggestedOutcome($content, $this->requireActorUser())
                : $this->workbench->applyOutcomeCode($content, $this->requireActorUser(), $code);
            $this->addFlash($bound ? 'success' : 'error', $bound ? 'Kazanım bağlandı.' : 'Bağlanabilir yayımlı kazanım yok.');
        });
    }

    #[Route('/yonetim/bolum/simulasyonlar/toplu', name: 'app_admin_simulations_bulk', methods: ['POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function bulk(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('interactive_bulk_simulations', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
        if ('suzgec' === $request->request->getString('kapsam')) {
            $ids = $this->workbench->filteredIds(LearningContentType::Simulation, $request->request->all('suzgec'));
        } else {
            $raw = $request->request->all('ids');
            $ids = array_values(array_filter($raw, static fn (mixed $id): bool => \is_string($id) && Uuid::isValid($id)));
        }
        if ([] === $ids) {
            $this->addFlash('warning', 'Önce listeden en az bir kayıt seç.');
        } elseif ('submit' === $request->request->getString('islem')) {
            $result = $this->workbench->bulkSubmit(LearningContentType::Simulation, $ids, $this->requireActorUser());
            $this->addFlash('success', \sprintf('%d kayıt incelemeye gönderildi.', $result['sent']).($result['skipped'] > 0 ? \sprintf(' %d kayıt taslak olmadığı ya da gönderilemediği için atlandı.', $result['skipped']) : ''));
        } elseif ('publish' === $request->request->getString('islem')) {
            $result = $this->workbench->bulkPublish(LearningContentType::Simulation, $ids, $this->requireActorUser());
            $message = \sprintf('%d kayıt yayımlandı.', $result['published']);
            if ($result['own'] > 0) {
                $message .= \sprintf(' %d kaydı sen hazırladığın için atlandı; onlarını başka bir yayın yetkilisi verir.', $result['own']);
            }
            if ($result['skipped'] > 0) {
                $message .= \sprintf(' %d kayıt incelemede olmadığı ya da yayın kuralını geçmediği için atlandı.', $result['skipped']);
            }
            $this->addFlash($result['published'] > 0 ? 'success' : 'warning', $message);
        } else {
            $this->addFlash('error', 'Bu toplu işlem desteklenmiyor.');
        }

        return $this->redirect($this->safeBack($request) ?? $this->generateUrl('app_admin_simulations'));
    }

    private function safeBack(Request $request): ?string
    {
        $back = $request->request->getString('_back');

        return 1 === preg_match('#^/yonetim/bolum/(oyunlar|simulasyonlar)(\?[^\s]*)?$#', $back) ? $back : null;
    }

    /**
     * @param callable(string): void $action
     */
    private function mutate(Request $request, string $id, callable $action): Response
    {
        if (!$this->isCsrfTokenValid('interactive_admin_'.$id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
        try {
            $this->workbench->requireInteractive($id, LearningContentType::Simulation);
            $action($id);
        } catch (LearningContentException $e) {
            $this->addFlash('error', $e->getMessage());
        } catch (AccessEntitlementException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        $back = $this->safeBack($request);

        return null !== $back ? $this->redirect($back) : $this->redirectToRoute('app_admin_simulation', ['id' => $id]);
    }

    #[Route('/yonetim/bolum/simulasyonlar/yeni', name: 'app_admin_simulations_new', methods: ['GET', 'POST'], priority: 10)]
    #[IsGranted(AdminPermission::ADMIN_SECTION_ENTRY)]
    public function create(Request $request): Response
    {
        $dto = new AdminSimulationDraftCreateRequest();
        $form = $this->createForm(AdminSimulationDraftCreateFormType::class, $dto, [
            'subject_choices' => $this->subjectChoiceMap(),
            'outcome_choices' => $this->outcomeChoiceMap(),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted()) {
            if ($this->formHasCsrfFailure($form)) {
                throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
            }
            if ($form->isValid()) {
                try {
                    $gradeLevel = $dto->gradeLevel;
                    if (!$gradeLevel instanceof GradeLevel) {
                        $this->addFlash('error', 'Sınıf seviyesi zorunludur.');
                    } else {
                        $subject = $this->requireActiveSubject((string) $dto->subjectId);
                        $outcome = $this->requireOutcomeForSubject((string) $dto->learningOutcomeId, $subject);
                        $content = $this->contentManager->createDraft(
                            $this->requireActorUser(),
                            LearningContentScope::Platform,
                            null,
                            $subject,
                            $gradeLevel,
                            LearningContentType::Simulation,
                            (string) $dto->code,
                            (string) $dto->title,
                            $dto->summary,
                            LearningContentDocument::paragraph('Simülasyon taslağı.'),
                            [['learningOutcome' => $outcome, 'isPrimary' => true]],
                            'admin_simulation_draft_create',
                        );
                        $this->addFlash('success', 'Simülasyon taslağı oluşturuldu.');

                        return $this->redirectToRoute('app_admin_learning_content', [
                            'id' => $content->getId()->toRfc4122(),
                        ]);
                    }
                } catch (LearningContentException $e) {
                    $this->addFlash('error', $e->getMessage());
                }
            }
        }

        return $this->renderAdmin('admin/simulations/new.html.twig', [
            'form' => $form,
        ], $form->isSubmitted() && !$form->isValid() ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
    }

    /**
     * @return array<string, string>
     */
    private function subjectChoiceMap(): array
    {
        $choices = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            $label = \sprintf('%s (%s)', $subject->getName(), $subject->getCode());
            $choices[$label] = $subject->getId()->toRfc4122();
        }

        return $choices;
    }

    /**
     * @return array<string, string>
     */
    private function outcomeChoiceMap(): array
    {
        $choices = [];
        foreach ($this->subjects->findActiveOrdered() as $subject) {
            foreach ($this->outcomes->findActivePublishedOrderedForSubject($subject) as $outcome) {
                $label = \sprintf(
                    '[%s] %s — %s',
                    $subject->getCode(),
                    $outcome->getCode(),
                    mb_substr($outcome->getDescription(), 0, 80),
                );
                $choices[$label] = $outcome->getId()->toRfc4122();
            }
        }

        return $choices;
    }

    private function requireActiveSubject(string $id): Subject
    {
        if (!Uuid::isValid($id)) {
            throw LearningContentException::invalidInput('Konu alanı geçersiz.');
        }
        $subject = $this->subjects->find(Uuid::fromString($id));
        if (!$subject instanceof Subject || SubjectStatus::Active !== $subject->getStatus()) {
            throw LearningContentException::invalidInput('Konu alanı aktif değil.');
        }

        return $subject;
    }

    private function requireOutcomeForSubject(string $id, Subject $subject): CurriculumLearningOutcome
    {
        if (!Uuid::isValid($id)) {
            throw LearningContentException::invalidInput('Kazanım geçersiz.');
        }
        $outcome = $this->outcomes->find(Uuid::fromString($id));
        if (!$outcome instanceof CurriculumLearningOutcome) {
            throw LearningContentException::invalidInput('Kazanım bulunamadı.');
        }
        if (!$outcome->getCurriculumProgram()->getSubject()->getId()->equals($subject->getId())) {
            throw LearningContentException::invalidInput('Kazanım seçilen konu alanına ait değil.');
        }

        return $outcome;
    }
}
