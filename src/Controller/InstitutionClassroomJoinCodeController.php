<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Classroom;
use App\Entity\User;
use App\Service\InstitutionWorkspaceGate;
use App\Service\InvitationCodeDigestHasher;
use App\Service\PersonalWorkspace\ClassroomJoinCodeManager;
use App\Service\PersonalWorkspace\PersonalWorkspaceException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Görev 83 PR T2: the teacher shows and rotates a personal classroom's join code.
 */
#[Route('/kurum/siniflar/{reference}/katilim-kodu', requirements: ['reference' => '[0-9a-f]{20}'])]
#[IsGranted('ROLE_USER')]
final class InstitutionClassroomJoinCodeController extends AbstractController
{
    public function __construct(
        private readonly InstitutionWorkspaceGate $gate,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly ClassroomJoinCodeManager $codes,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'app_institution_classroom_join_code', methods: ['GET'])]
    public function show(string $reference): Response
    {
        [$user, $classroom, $frame] = $this->scope($reference);
        try {
            $code = $this->codes->codeFor($user, $classroom);
        } catch (PersonalWorkspaceException) {
            throw new NotFoundHttpException('Not Found');
        }
        $display = ClassroomJoinCodeManager::display($code->getCode());

        return $this->render('institution/classroom_join_code.html.twig', $frame + [
            'nav' => 'classrooms',
            'classroom' => $classroom,
            'reference' => strtolower($reference),
            'code' => $display,
            'link' => $this->generateUrl('app_student_classroom_join', ['kod' => $display], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    #[Route('/yenile', name: 'app_institution_classroom_join_code_rotate', methods: ['POST'])]
    public function rotate(Request $request, string $reference): Response
    {
        [$user, $classroom] = $this->scope($reference);
        if (!$this->isCsrfTokenValid('institution_classroom_join_code_rotate', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Geçersiz istek.');
        }
        try {
            $this->codes->rotate($user, $classroom);
        } catch (PersonalWorkspaceException) {
            throw new NotFoundHttpException('Not Found');
        }
        $this->addFlash('success', 'Yeni katılım kodu hazır. Eski kod artık çalışmaz.');

        return $this->redirectToRoute('app_institution_classroom_join_code', ['reference' => strtolower($reference)]);
    }

    /**
     * @return array{0: User, 1: Classroom, 2: array<string, mixed>}
     */
    private function scope(string $reference): array
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $decision = $this->gate->resolve($user);
        $selected = $decision->selected;
        if (InstitutionWorkspaceGate::PANEL !== $decision->outcome || null === $selected) {
            throw new AccessDeniedHttpException('Bu sayfaya erişilemiyor.');
        }
        $institution = $selected->getInstitution();
        /** @var list<Classroom> $classrooms */
        $classrooms = $this->entityManager->getRepository(Classroom::class)->findBy(['institution' => $institution]);
        foreach ($classrooms as $classroom) {
            if (hash_equals($this->hasher->workspaceReference('classroom', $classroom->getId()), strtolower($reference))) {
                return [$user, $classroom, [
                    'institution_name' => $institution->getName(),
                    'role_label' => InstitutionWorkspaceGate::roleLabel($selected->getRole()->value),
                    'can_switch' => \count($decision->options) > 1,
                    'options' => $decision->options,
                ]];
            }
        }
        throw new NotFoundHttpException('Not Found');
    }
}
