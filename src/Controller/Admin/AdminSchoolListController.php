<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Institution;
use App\Entity\Location;
use App\Entity\SchoolSuggestion;
use App\Enum\SchoolStage;
use App\Enum\SchoolType;
use App\Enum\UserRole;
use App\Http\LenientInt;
use App\School\AdminSchoolListService;
use App\School\SchoolInstitutionLinker;
use App\School\SchoolInstitutionLinkException;
use App\School\SchoolListException;
use App\School\SchoolSpreadsheet;
use App\Security\AdminPermission;
use App\Service\Admin\AdminNavBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Sistem → Okul listesi. Super admin only; every write requires a CSRF token.
 */
#[IsGranted(AdminPermission::ADMIN_SCHOOL_LIST_MANAGE)]
final class AdminSchoolListController extends AdminBaseController
{
    private const UUID = '[0-9a-fA-F-]{36}';

    public function __construct(
        AdminNavBuilder $adminNavBuilder,
        private readonly AdminSchoolListService $schools,
        private readonly SchoolSpreadsheet $spreadsheet,
        private readonly SchoolInstitutionLinker $linker,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct($adminNavBuilder);
    }

    #[Route('/yonetim/okul-listesi', name: 'app_admin_school_list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $filters = [
            'q' => trim($request->query->getString('q')),
            'type' => $request->query->getString('type'),
            'stage' => $request->query->getString('stage'),
            'status' => $request->query->getString('status'),
            'province' => $request->query->getString('province'),
            'district' => $request->query->getString('district'),
            'page' => max(1, LenientInt::get($request->query, 'page', 1)),
            'kurum' => \in_array($request->query->getString('kurum'), ['bagli', 'bagli-degil', 'oneri'], true) ? $request->query->getString('kurum') : '',
        ];

        $pending = [];
        $mergeChoices = [];
        foreach ($this->schools->pendingSuggestions() as $suggestion) {
            $user = $suggestion->getSuggestedBy();
            $pending[] = [
                'suggestion' => $suggestion,
                'suggester' => $user ? $this->suggesterLabel($user->getFirstName(), $user->getLastName(), $user->getRoles()) : 'Silinmiş kullanıcı',
            ];
            $mergeChoices[$suggestion->getId()->toRfc4122()] = $this->schools->schoolsInDistrict($suggestion->getDistrict());
        }

        $result = $this->schools->listSchools($filters);
        $response = $this->renderAdmin('admin/school_list/list.html.twig', [
            'result' => $result,
            'institution_states' => $this->linker->rowStates(array_map(static fn (array $row): string => $row['id'], $result['items'])),
            'filters' => $filters,
            'tree' => $this->schools->tree(),
            'pending' => $pending,
            'pending_count' => $this->schools->pendingSuggestionCount(),
            'merge_choices' => $mergeChoices,
            'types' => SchoolType::cases(),
            'stages' => SchoolStage::cases(),
            'import_result' => $request->getSession()->get('school_list_import_result'),
        ]);
        $request->getSession()->remove('school_list_import_result');

        return $response;
    }

    #[Route('/yonetim/okul-listesi/yeni', name: 'app_admin_school_new', methods: ['GET'])]
    public function newForm(Request $request): Response
    {
        return $this->renderForm(null, [
            'district' => $request->query->getString('district'),
            'name' => '',
            'type' => '',
            'meb_code' => '',
            'stages' => [],
            'active' => true,
        ]);
    }

    #[Route('/yonetim/okul-listesi/yeni', name: 'app_admin_school_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->requireToken($request, 'school_list_form');
        $input = $this->formInput($request);

        try {
            $school = $this->schools->createSchool(
                $this->requireActorUser(),
                $input['district'],
                $input['name'],
                SchoolType::tryFrom($input['type']),
                $input['meb_code'],
                $this->stageInput($input['stages']),
                $input['active'],
            );
        } catch (SchoolListException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->renderForm(null, $input, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->addFlash('success', \sprintf('"%s" okul listesine eklendi.', $school->getName()));

        return $this->redirectToRoute('app_admin_school_list', ['district' => $input['district']]);
    }

    #[Route('/yonetim/okul-listesi/{id}/duzenle', name: 'app_admin_school_edit', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function editForm(Uuid $id): Response
    {
        $school = $this->requireSchool($id);

        return $this->renderForm($school, [
            'district' => $school->getParent()?->getId()->toRfc4122() ?? '',
            'name' => $school->getName(),
            'type' => $school->getSchoolType()->value ?? '',
            'meb_code' => $school->getMebCode() ?? '',
            'stages' => array_map(static fn (SchoolStage $stage): string => $stage->value, $school->getStages()),
            'active' => $school->isActive(),
        ]);
    }

    #[Route('/yonetim/okul-listesi/{id}/duzenle', name: 'app_admin_school_update', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function update(Request $request, Uuid $id): Response
    {
        $this->requireToken($request, 'school_list_form');
        $school = $this->requireSchool($id);
        $input = $this->formInput($request);

        try {
            $this->schools->updateSchool(
                $this->requireActorUser(),
                $school,
                $input['district'],
                $input['name'],
                SchoolType::tryFrom($input['type']),
                $input['meb_code'],
                $this->stageInput($input['stages']),
                $input['active'],
            );
        } catch (SchoolListException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->renderForm($school, $input, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->addFlash('success', 'Okul kaydı güncellendi.');

        return $this->redirectToRoute('app_admin_school_list', ['district' => $input['district']]);
    }

    #[Route('/yonetim/okul-listesi/{id}/durum', name: 'app_admin_school_status', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function status(Request $request, Uuid $id): Response
    {
        $this->requireToken($request, 'school_list_status_'.$id->toRfc4122());
        $school = $this->requireSchool($id);
        $active = '1' === $request->request->getString('active');
        $this->schools->setSchoolActive($this->requireActorUser(), $school, $active);
        $this->addFlash('success', $active ? 'Okul yeniden etkinleştirildi.' : 'Okul pasif yapıldı. Yeni seçimlerde görünmez.');

        return $this->backToList($request);
    }

    #[Route('/yonetim/okul-listesi/oneriler/{id}/karar', name: 'app_admin_school_suggestion_decide', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function decideSuggestion(Request $request, Uuid $id): Response
    {
        $this->requireToken($request, 'school_suggestion_'.$id->toRfc4122());
        $suggestion = $this->schools->findSuggestion($id);
        if (!$suggestion instanceof SchoolSuggestion) {
            throw $this->createNotFoundException('Öneri bulunamadı.');
        }

        $actor = $this->requireActorUser();
        $decision = $request->request->getString('decision');
        try {
            if ('approve' === $decision) {
                $school = $this->schools->approveSuggestion($actor, $suggestion);
                $this->addFlash('success', \sprintf('Öneri onaylandı; "%s" okul listesine bağlandı.', $school->getName()));
            } elseif ('merge' === $decision) {
                $school = $this->schools->mergeSuggestion($actor, $suggestion, $request->request->getString('school'));
                $this->addFlash('success', \sprintf('Öneri "%s" ile birleştirildi.', $school->getName()));
            } elseif ('reject' === $decision) {
                $this->schools->rejectSuggestion($actor, $suggestion);
                $this->addFlash('success', 'Öneri reddedildi.');
            } else {
                throw new SchoolListException('Geçersiz karar.');
            }
        } catch (SchoolListException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_admin_school_list');
    }

    #[Route('/yonetim/okul-listesi/{id}/kurum-eslestir', name: 'app_admin_school_institution_pick', methods: ['GET'], requirements: ['id' => self::UUID])]
    public function pickInstitution(Request $request, Uuid $id): Response
    {
        $school = $this->requireSchool($id);
        $query = trim($request->query->getString('q'));
        $states = $this->linker->rowStates([$school->getId()->toRfc4122()]);

        return $this->renderAdmin('admin/school_list/institution_pick.html.twig', [
            'school' => $school,
            'state' => $states[$school->getId()->toRfc4122()],
            'q' => '' !== $query ? $query : $school->getName(),
            'results' => $this->linker->searchInstitutions('' !== $query ? $query : $school->getName()),
        ]);
    }

    #[Route('/yonetim/okul-listesi/{id}/kurum', name: 'app_admin_school_institution_link', methods: ['POST'], requirements: ['id' => self::UUID])]
    public function linkInstitution(Request $request, Uuid $id): Response
    {
        $this->requireToken($request, 'school_institution_link_'.$id->toRfc4122());
        $school = $this->requireSchool($id);
        $institution = $this->requireInstitution($request->request->getString('institution'));
        try {
            $this->linker->link($this->requireActorUser(), $school, $institution);
            $this->addFlash('success', \sprintf('“%s” okulu “%s” kurumuna bağlandı.', $school->getName(), $institution->getName()));
        } catch (SchoolInstitutionLinkException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->afterLink($request, $institution);
    }

    #[Route('/yonetim/okul-listesi/kurum/{institutionId}/okul-sec', name: 'app_admin_institution_school_pick', methods: ['GET'], requirements: ['institutionId' => self::UUID])]
    public function pickSchool(Request $request, string $institutionId): Response
    {
        $institution = $this->requireInstitution($institutionId);
        $query = trim($request->query->getString('q'));

        return $this->renderAdmin('admin/school_list/school_pick.html.twig', [
            'institution' => $institution,
            'suggestions' => $this->linker->schoolSuggestionsFor($institution),
            'q' => $query,
            'results' => $this->linker->searchSchools($query),
        ]);
    }

    #[Route('/yonetim/okul-listesi/kurum/{institutionId}/kaldir', name: 'app_admin_institution_school_unlink', methods: ['POST'], requirements: ['institutionId' => self::UUID])]
    public function unlinkInstitution(Request $request, string $institutionId): Response
    {
        $this->requireToken($request, 'school_institution_unlink_'.$institutionId);
        $institution = $this->requireInstitution($institutionId);
        $this->linker->unlink($this->requireActorUser(), $institution);
        $this->addFlash('success', 'Okul bağlantısı kaldırıldı. Üyelikler değişmedi.');

        return $this->afterLink($request, $institution);
    }

    #[Route('/yonetim/okul-listesi/sablon', name: 'app_admin_school_template', methods: ['GET'])]
    public function template(Request $request): Response
    {
        if ('xlsx' === $request->query->getString('format') && class_exists(\ZipArchive::class)) {
            $response = new Response($this->spreadsheet->xlsxTemplate());
            $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'okul-listesi-sablonu.xlsx'));
        } else {
            $response = new Response($this->spreadsheet->csvTemplate());
            $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'okul-listesi-sablonu.csv'));
        }
        $this->applyNoStore($response);

        return $response;
    }

    #[Route('/yonetim/okul-listesi/yukle', name: 'app_admin_school_import', methods: ['GET', 'POST'])]
    public function import(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $this->requireToken($request, 'school_list_import');
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $this->addFlash('error', 'Yüklenecek bir CSV veya Excel dosyası seçin.');
            } elseif (($file->getSize() ?: 0) > SchoolSpreadsheet::MAX_UPLOAD_BYTES) {
                $this->addFlash('error', 'Dosya en fazla 10 MB olabilir.');
            } else {
                try {
                    $result = $this->schools->import($this->requireActorUser(), $file->getPathname(), $file->getClientOriginalName());
                    $request->getSession()->set('school_list_import_result', [
                        'inserted' => $result['inserted'],
                        'updated' => $result['updated'],
                        'error_count' => \count($result['errors']),
                        'errors' => \array_slice($result['errors'], 0, 200),
                        'file' => mb_substr($file->getClientOriginalName(), 0, 120),
                    ]);
                    $this->addFlash('success', \sprintf('Yükleme tamamlandı: %d okul eklendi, %d okul güncellendi, %d satır hatalı.', $result['inserted'], $result['updated'], \count($result['errors'])));

                    return $this->redirectToRoute('app_admin_school_list');
                } catch (SchoolListException $e) {
                    $this->addFlash('error', $e->getMessage());
                }
            }

            return $this->renderAdmin('admin/school_list/import.html.twig', ['headers' => SchoolSpreadsheet::HEADERS], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->renderAdmin('admin/school_list/import.html.twig', ['headers' => SchoolSpreadsheet::HEADERS]);
    }

    /**
     * @param array{district: string, name: string, type: string, meb_code: string, stages: list<string>, active: bool} $input
     */
    private function renderForm(?Location $school, array $input, int $status = Response::HTTP_OK): Response
    {
        return $this->renderAdmin('admin/school_list/form.html.twig', [
            'school' => $school,
            'input' => $input,
            'districts' => $this->schools->districts(),
            'types' => SchoolType::cases(),
            'stages' => SchoolStage::cases(),
        ], new Response(status: $status));
    }

    /**
     * @return array{district: string, name: string, type: string, meb_code: string, stages: list<string>, active: bool}
     */
    private function formInput(Request $request): array
    {
        $stages = $request->request->all()['stages'] ?? [];

        return [
            'district' => $request->request->getString('district'),
            'name' => trim($request->request->getString('name')),
            'type' => $request->request->getString('type'),
            'meb_code' => trim($request->request->getString('meb_code')),
            'stages' => \is_array($stages) ? array_values(array_filter($stages, 'is_string')) : [],
            'active' => $request->request->has('active'),
        ];
    }

    /**
     * @param list<string> $values
     *
     * @return list<SchoolStage>
     */
    private function stageInput(array $values): array
    {
        $stages = [];
        foreach ($values as $value) {
            $stage = SchoolStage::tryFrom($value);
            if ($stage instanceof SchoolStage) {
                $stages[] = $stage;
            }
        }

        return $stages;
    }

    private function requireSchool(Uuid $id): Location
    {
        $school = $this->schools->findSchool($id);
        if (!$school instanceof Location) {
            throw $this->createNotFoundException('Okul bulunamadı.');
        }

        return $school;
    }

    private function requireInstitution(string $id): Institution
    {
        $institution = Uuid::isValid($id) ? $this->em->find(Institution::class, Uuid::fromString($id)) : null;
        if (!$institution instanceof Institution) {
            throw $this->createNotFoundException('Kurum bulunamadı.');
        }

        return $institution;
    }

    private function afterLink(Request $request, Institution $institution): Response
    {
        if ('institution' === $request->request->getString('return_to')) {
            return $this->redirectToRoute('app_admin_institution_detail', ['id' => $institution->getId()]);
        }

        return $this->backToList($request);
    }

    private function requireToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('CSRF doğrulaması başarısız.');
        }
    }

    private function backToList(Request $request): Response
    {
        $query = [];
        foreach (['q', 'type', 'stage', 'status', 'province', 'district', 'page', 'kurum'] as $key) {
            $value = $request->request->getString('return_'.$key);
            if ('' !== $value) {
                $query[$key] = $value;
            }
        }

        return $this->redirectToRoute('app_admin_school_list', $query);
    }

    /**
     * @param list<string> $roles
     */
    private function suggesterLabel(string $firstName, string $lastName, array $roles): string
    {
        $name = trim($firstName.' '.('' !== $lastName ? mb_substr($lastName, 0, 1).'.' : ''));
        $role = match (true) {
            \in_array(UserRole::Student->value, $roles, true) => 'öğrenci',
            \in_array(UserRole::Teacher->value, $roles, true) => 'öğretmen',
            \in_array(UserRole::Parent->value, $roles, true) => 'veli',
            default => null,
        };

        return null === $role ? $name : $name.' ('.$role.')';
    }
}
