<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Institution;
use App\Entity\User;
use App\Exception\ManagedStudentException;
use App\Service\InstitutionWorkspaceGate;
use App\Service\ManagedStudent\ManagedStudentAccountManager;
use App\Service\ManagedStudent\ManagedStudentRowError;
use App\Service\ManagedStudent\StudentImportPlanner;
use App\Service\ManagedStudent\StudentImportRow;
use App\Service\ManagedStudent\StudentImportSheet;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 82 PR C: bulk student accounts from an Excel/CSV file.
 * Upload → preview (nothing created) → confirm → one-time credentials and cards.
 */
#[Route('/kurum/ogrenciler/toplu-ekle')]
#[IsGranted('ROLE_USER')]
final class InstitutionStudentImportController extends AbstractController
{
    public function __construct(
        private readonly InstitutionWorkspaceGate $gate,
        private readonly ManagedStudentAccountManager $students,
        private readonly StudentImportSheet $sheet,
        private readonly StudentImportPlanner $planner,
    ) {
    }

    #[Route('', name: 'app_institution_student_import', methods: ['GET', 'POST'])]
    public function upload(Request $request): Response
    {
        [$user, $institution, $frame] = $this->context();
        $this->guardTargets($user, $institution);
        $error = null;
        if ($request->isMethod('POST')) {
            $this->csrf($request, 'institution_student_import');
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $error = 'Bir dosya seç.';
            } elseif (($file->getSize() ?: 0) > StudentImportSheet::MAX_UPLOAD_BYTES) {
                $error = 'Dosya en çok 2 MB olabilir.';
            } else {
                try {
                    $rows = $this->sheet->read($file->getPathname(), $file->getClientOriginalName());
                    $plan = $this->planner->plan($user, $institution, $rows);

                    return $this->render('institution/student_import_preview.html.twig', $frame + [
                        'nav' => 'students',
                        'plan' => $plan,
                        'groups' => $plan->byClassroom(),
                    ]);
                } catch (\InvalidArgumentException $exception) {
                    $error = $exception->getMessage();
                }
            }
        }

        return $this->render('institution/student_import.html.twig', $frame + [
            'nav' => 'students',
            'error' => $error,
            'headers' => StudentImportSheet::HEADERS,
            'max_rows' => ManagedStudentAccountManager::MAX_ROWS,
        ], new Response(status: null === $error ? 200 : 422));
    }

    #[Route('/sablon.{format}', name: 'app_institution_student_import_template', methods: ['GET'], requirements: ['format' => 'xlsx|csv'])]
    public function template(string $format): Response
    {
        [$user, $institution] = $this->context();
        $this->guardTargets($user, $institution);
        $xlsx = 'xlsx' === $format;
        $response = new Response($xlsx ? $this->sheet->xlsxTemplate() : $this->sheet->csvTemplate());
        $response->headers->set('Content-Type', $xlsx ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'ogrenci-listesi-sablonu.'.$format));

        return $response;
    }

    #[Route('/onayla', name: 'app_institution_student_import_confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        [$user, $institution, $frame] = $this->context();
        $this->csrf($request, 'institution_student_import_confirm');
        $rows = $this->postedRows($request);
        $notice = '1' === $request->request->get('parent_notice');

        try {
            $plan = $this->planner->plan($user, $institution, $rows);
            if (!$notice) {
                throw ManagedStudentException::noticeRequired();
            }
            $credentials = [];
            $errors = $plan->errors;
            foreach ($plan->byClassroom() as $group) {
                $result = $this->students->createForImport($user, $institution, $group['classroom'], $group['inputs'], true);
                array_push($credentials, ...$result->credentials);
                array_push($errors, ...$result->errors);
            }
        } catch (ManagedStudentException $exception) {
            if (\in_array($exception->reason, [ManagedStudentException::NOT_FOUND, ManagedStudentException::UNAUTHORIZED], true)) {
                throw new NotFoundHttpException('Not Found');
            }

            return $this->render('institution/student_import_preview.html.twig', $frame + [
                'nav' => 'students',
                'plan' => $plan ?? null,
                'groups' => isset($plan) ? $plan->byClassroom() : [],
                'error' => $exception->getMessage(),
            ], new Response(status: 422));
        }
        usort($errors, static fn (ManagedStudentRowError $a, ManagedStudentRowError $b): int => $a->row <=> $b->row);

        return $this->render('institution/managed_student_result.html.twig', $frame + [
            'nav' => 'students',
            'classroom_reference' => null,
            'classroom_name' => 'Öğrenciler',
            'credentials' => $credentials,
            'errors' => $errors,
            'is_import' => true,
            'site_host' => $request->getHttpHost(),
        ]);
    }

    #[Route('/hata-raporu', name: 'app_institution_student_import_errors', methods: ['POST'])]
    public function errorReport(Request $request): Response
    {
        [$user, $institution] = $this->context();
        $this->guardTargets($user, $institution);
        $this->csrf($request, 'institution_student_import_errors');
        $lines = [['satir', 'ad_soyad', 'okul_no', 'sorun']];
        $posted = $request->request->all('errors');
        foreach (\array_slice($posted, 0, ManagedStudentAccountManager::MAX_ROWS) as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $lines[] = [
                self::text($item['row'] ?? '', 10),
                self::text($item['name'] ?? '', 200),
                self::text($item['number'] ?? '', 20),
                self::text($item['message'] ?? '', 300),
            ];
        }
        $response = new Response($this->sheet->csv($lines));
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'eklenemeyen-ogrenciler.csv'));

        return $response;
    }

    /**
     * @return list<StudentImportRow>
     */
    private function postedRows(Request $request): array
    {
        $rows = [];
        foreach (\array_slice($request->request->all('rows'), 0, ManagedStudentAccountManager::MAX_ROWS + 1) as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $rows[] = new StudentImportRow(
                (int) self::text($item['row'] ?? '0', 10),
                self::text($item['ad'] ?? '', 100),
                self::text($item['soyad'] ?? '', 100),
                self::text($item['okul_no'] ?? '', 40),
                self::text($item['sinif'] ?? '', 10),
                self::text($item['sube'] ?? '', 20),
            );
        }
        if (\count($rows) > ManagedStudentAccountManager::MAX_ROWS) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }

        return $rows;
    }

    private static function text(mixed $value, int $max): string
    {
        $value = \is_scalar($value) ? (string) $value : '';
        // Neutralize spreadsheet formulas in the downloaded report.
        $value = ltrim($value, "=+@\t\r");

        return mb_substr(trim($value), 0, $max);
    }

    private function guardTargets(User $user, Institution $institution): void
    {
        try {
            $this->students->importTargets($user, $institution);
        } catch (ManagedStudentException) {
            throw new NotFoundHttpException('Not Found');
        }
    }

    private function csrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
    }

    /**
     * @return array{0: User, 1: Institution, 2: array<string, mixed>}
     */
    private function context(): array
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $decision = $this->gate->resolve($user);
        $selected = $decision->selected;
        if (InstitutionWorkspaceGate::DENIED === $decision->outcome || null === $selected) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }

        return [$user, $selected->getInstitution(), [
            'institution_name' => $selected->getInstitution()->getName(),
            'role_label' => InstitutionWorkspaceGate::roleLabel($selected->getRole()->value),
            'can_switch' => \count($decision->options) > 1,
            'options' => $decision->options,
        ]];
    }
}
