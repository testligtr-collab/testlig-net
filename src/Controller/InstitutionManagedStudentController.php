<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Institution;
use App\Entity\User;
use App\Exception\ManagedStudentException;
use App\Service\InstitutionWorkspaceGate;
use App\Service\ManagedStudent\ManagedStudentAccountManager;
use App\Service\ManagedStudent\ManagedStudentInput;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 82 PR B: institution leaders add username-based student accounts to a
 * classroom and reset their passwords. Credentials are rendered once, never stored.
 */
#[Route('/kurum/siniflar/{reference}', requirements: ['reference' => '[0-9a-f]{20}'])]
#[IsGranted('ROLE_USER')]
final class InstitutionManagedStudentController extends AbstractController
{
    public const FORM_ROWS = 10;

    public function __construct(
        private readonly InstitutionWorkspaceGate $gate,
        private readonly ManagedStudentAccountManager $students,
    ) {
    }

    #[Route('/ogrenci-ekle', name: 'app_institution_managed_student_new', methods: ['GET', 'POST'])]
    public function create(Request $request, string $reference): Response
    {
        $reference = strtolower($reference);
        [$user, $institution, $frame] = $this->context();
        $classroom = $this->guard(fn () => $this->students->assertCanManage($user, $institution, $reference));

        $rows = [];
        $error = null;
        $notice = false;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('institution_managed_student_new', (string) $request->request->get('_token'))) {
                throw new AccessDeniedHttpException('Geçersiz istek.');
            }
            $notice = '1' === $request->request->get('parent_notice');
            $rows = $this->postedRows($request);
            try {
                $result = $this->students->create($user, $institution, $reference, $rows, $notice);
                if ([] !== $result->credentials || [] !== $result->errors) {
                    return $this->render('institution/managed_student_result.html.twig', $frame + [
                        'nav' => 'classrooms',
                        'classroom_reference' => $reference,
                        'classroom_name' => $classroom->getName(),
                        'credentials' => $result->credentials,
                        'errors' => $result->errors,
                        'site_host' => $request->getHttpHost(),
                    ]);
                }
            } catch (ManagedStudentException $exception) {
                if (\in_array($exception->reason, [ManagedStudentException::NOT_FOUND, ManagedStudentException::UNAUTHORIZED], true)) {
                    throw new NotFoundHttpException('Not Found');
                }
                $error = $exception->getMessage();
            }
        }

        return $this->render('institution/managed_student_new.html.twig', $frame + [
            'nav' => 'classrooms',
            'classroom_reference' => $reference,
            'classroom_name' => $classroom->getName(),
            'rows' => $this->formRows($rows),
            'parent_notice' => $notice,
            'error' => $error,
        ]);
    }

    #[Route('/ogrenci/{enrollment}/sifre-yenile', name: 'app_institution_managed_student_reset', methods: ['POST'], requirements: ['enrollment' => '[0-9a-f]{20}'])]
    public function reset(Request $request, string $reference, string $enrollment): Response
    {
        $reference = strtolower($reference);
        [$user, $institution, $frame] = $this->context();
        if (!$this->isCsrfTokenValid('institution_managed_student_reset', (string) $request->request->get('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        try {
            $credential = $this->students->resetPassword($user, $institution, $reference, strtolower($enrollment));
        } catch (ManagedStudentException $exception) {
            if (\in_array($exception->reason, [ManagedStudentException::NOT_FOUND, ManagedStudentException::UNAUTHORIZED], true)) {
                throw new NotFoundHttpException('Not Found');
            }
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_institution_classroom', ['reference' => $reference]);
        }

        return $this->render('institution/managed_student_result.html.twig', $frame + [
            'nav' => 'classrooms',
            'classroom_reference' => $reference,
            'classroom_name' => $credential->classroomName,
            'credentials' => [$credential],
            'errors' => [],
            'is_reset' => true,
            'site_host' => $request->getHttpHost(),
        ]);
    }

    /**
     * @return list<ManagedStudentInput>
     */
    private function postedRows(Request $request): array
    {
        $first = $request->request->all('first_name');
        $last = $request->request->all('last_name');
        $numbers = $request->request->all('school_number');
        $rows = [];
        for ($i = 0; $i < self::FORM_ROWS; ++$i) {
            $rows[] = new ManagedStudentInput(
                \is_string($first[$i] ?? null) ? $first[$i] : '',
                \is_string($last[$i] ?? null) ? $last[$i] : '',
                \is_string($numbers[$i] ?? null) ? $numbers[$i] : '',
                $i + 1,
            );
        }

        return $rows;
    }

    /**
     * @param list<ManagedStudentInput> $rows
     *
     * @return list<array{first: string, last: string, number: string}>
     */
    private function formRows(array $rows): array
    {
        $out = [];
        for ($i = 0; $i < self::FORM_ROWS; ++$i) {
            $row = $rows[$i] ?? null;
            $out[] = [
                'first' => $row->firstName ?? '',
                'last' => $row->lastName ?? '',
                'number' => $row->schoolNumber ?? '',
            ];
        }

        return $out;
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ManagedStudentException) {
            throw new NotFoundHttpException('Not Found');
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
