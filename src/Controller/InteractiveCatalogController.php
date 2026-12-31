<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\LearningContent;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\Enum\UserRole;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\RequiresFeature;
use App\Interactive\InteractiveAttemptException;
use App\Interactive\InteractiveAttemptRecorder;
use App\Interactive\InteractiveCatalogQuery;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\InteractiveAttemptRepository;
use App\Repository\LearningContentRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\StudentProfileManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[RequiresFeature(FeatureFlag::InteractiveCatalog)]
final class InteractiveCatalogController extends AbstractController
{
    public const CSRF_RESULT = 'interactive_result';

    public function __construct(
        private readonly InteractiveCatalogQuery $catalog,
        private readonly StudentProfileManager $profiles,
        private readonly InteractiveAttemptRepository $attempts,
        private readonly LearningContentRepository $contents,
        private readonly InteractiveAttemptRecorder $recorder,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/ogrenci/oyunlar', name: 'app_student_games', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function studentGames(Request $request): Response
    {
        return $this->studentCatalog($request, LearningContentType::EducationalGame, 'Oyunlar');
    }

    #[Route('/ogrenci/simulasyonlar', name: 'app_student_simulations', methods: ['GET'])]
    #[IsGranted('ROLE_STUDENT')]
    public function studentSimulations(Request $request): Response
    {
        return $this->studentCatalog($request, LearningContentType::Simulation, 'Simülasyonlar');
    }

    #[Route('/oyunlar', name: 'app_public_games', methods: ['GET'])]
    public function publicGames(Request $request): Response
    {
        return $this->publicCatalog($request, LearningContentType::EducationalGame, 'Oyunlar');
    }

    #[Route('/simulasyonlar', name: 'app_public_simulations', methods: ['GET'])]
    public function publicSimulations(Request $request): Response
    {
        return $this->publicCatalog($request, LearningContentType::Simulation, 'Simülasyonlar');
    }

    #[Route('/etkinlik/{id}', name: 'app_interactive_player', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function player(string $id): Response
    {
        $content = $this->visibleContent($id);
        if (!$content instanceof LearningContent) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        $student = $user instanceof User && \in_array(UserRole::Student->value, $user->getRoles(), true);
        $back = $student
            ? (LearningContentType::Simulation === $content->getContentType() ? 'app_student_simulations' : 'app_student_games')
            : (LearningContentType::Simulation === $content->getContentType() ? 'app_public_simulations' : 'app_public_games');

        $response = $this->render($student ? 'student/interactive/player.html.twig' : 'interactive/player.html.twig', [
            'title' => $content->getTitle(),
            'play_url' => $this->generateUrl('app_interactive_play', ['id' => $content->getId()->toRfc4122()]),
            'back_url' => $this->generateUrl($back),
            'save_url' => $student ? $this->generateUrl('app_interactive_result', ['id' => $content->getId()->toRfc4122()]) : null,
            'csrf_token' => $student ? $this->csrf->getToken(self::CSRF_RESULT)->getValue() : null,
            'guest' => !$student,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/etkinlik/{id}/sonuc', name: 'app_interactive_result', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    #[IsGranted('ROLE_STUDENT')]
    public function result(string $id, Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['saved' => false], 403);
        }
        if (!$this->isCsrfTokenValid(self::CSRF_RESULT, (string) $request->request->get('_token', $request->headers->get('X-CSRF-Token')))) {
            return new JsonResponse(['saved' => false, 'error' => 'csrf'], 403);
        }
        $content = $this->contents->findOneById(Uuid::fromString($id));
        if (!$content instanceof LearningContent) {
            return new JsonResponse(['saved' => false], 404);
        }
        $payload = $request->request->all();
        if ([] === $payload || (1 === \count($payload) && isset($payload['_token']))) {
            $decoded = json_decode($request->getContent(), true);
            $payload = \is_array($decoded) ? $decoded : [];
        }
        $session = $request->getSession();
        $sessionKey = hash('sha256', $session->getId().'|'.$user->getId()->toRfc4122());

        try {
            $this->recorder->record($user, $content, $payload, $sessionKey);
        } catch (InteractiveAttemptException $exception) {
            return new JsonResponse(['saved' => false, 'error' => $exception->getMessage()], $exception->getStatus());
        }

        return new JsonResponse(['saved' => true]);
    }

    private function studentCatalog(Request $request, LearningContentType $type, string $title): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $profile = $this->profiles->findForUser($user);
        if (null === $profile || $this->profiles->needsSchoolSelection($user)) {
            return $this->redirectToRoute('app_student_onboarding');
        }
        $grade = $this->gradeFromRequest($request) ?? $profile->getGradeLevel();
        $subject = $request->query->getString('ders');
        $recent = [];
        foreach ($this->attempts->recentForUser($user) as $attempt) {
            $recent[] = [
                'title' => $attempt->getContent()->getTitle(),
                'score' => $attempt->getScore(),
            ];
        }

        $cards = $this->catalog->list($type, $grade, '' !== $subject ? $subject : null, false);

        return $this->render('student/interactive/catalog.html.twig', [
            'title' => $title,
            'is_sim' => LearningContentType::Simulation === $type,
            'cards' => $cards,
            'grades_with_content' => [] === $cards ? $this->catalog->gradesWithContent($type) : [],
            'grade' => $grade,
            'subject' => $subject,
            'filters' => $this->catalog->filterOptions($type, $grade, fn (GradeLevel $level): bool => $this->profiles->isGradeSelectable($level, $profile->getGradeLevel())),
            'recent' => $recent,
            'best_score' => $this->attempts->bestScoreForUser($user),
            'filter_action' => $this->generateUrl(LearningContentType::Simulation === $type ? 'app_student_simulations' : 'app_student_games'),
        ]);
    }

    private function publicCatalog(Request $request, LearningContentType $type, string $title): Response
    {
        $grade = $this->gradeFromRequest($request);
        $subject = $request->query->getString('ders');
        $response = $this->render('interactive/catalog.html.twig', [
            'title' => $title,
            'cards' => $this->catalog->list($type, $grade, '' !== $subject ? $subject : null, true),
            'grade' => $grade,
            'subject' => $subject,
            'filters' => $this->catalog->filterOptions($type, $grade, $this->profiles->isGradeSelectable(...)),
            'filter_action' => $this->generateUrl(LearningContentType::Simulation === $type ? 'app_public_simulations' : 'app_public_games'),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function visibleContent(string $id): ?LearningContent
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $content = $this->contents->findOneById(Uuid::fromString($id));
        if (!$content instanceof LearningContent) {
            return null;
        }
        if (LearningContentType::EducationalGame !== $content->getContentType() && LearningContentType::Simulation !== $content->getContentType()) {
            return null;
        }
        $user = $this->getUser();
        if (LearningContentStatus::Published === $content->getStatus()) {
            $revision = $content->getPublishedRevision();
            if (null === $revision) {
                return null;
            }
            try {
                $document = LearningContentDocument::fromArray($revision->getStructuredContent());
            } catch (\InvalidArgumentException) {
                return null;
            }
            if (!$document->isInteractive()) {
                return null;
            }
            $student = $user instanceof User && \in_array(UserRole::Student->value, $user->getRoles(), true);
            if ($student || $this->catalog->guestAllowed($content->getContentType(), $document)) {
                return $content;
            }

            return null;
        }
        if ($user instanceof User && $this->actors->isActiveVerifiedSuperAdmin($user) && LearningContentStatus::Archived !== $content->getStatus()) {
            return $content;
        }

        return null;
    }

    private function gradeFromRequest(Request $request): ?GradeLevel
    {
        $raw = $request->query->get('sinif');
        if (!\is_string($raw) || '' === $raw) {
            return null;
        }
        if (1 !== preg_match('/^\d{1,2}$/', $raw)) {
            return null;
        }

        return GradeLevel::tryFrom((int) $raw);
    }
}
