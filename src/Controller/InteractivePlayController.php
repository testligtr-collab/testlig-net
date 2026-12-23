<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\LearningContent;
use App\Entity\LearningContentRevision;
use App\Entity\User;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\Interactive\InteractivePlayRenderer;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\LearningContentRepository;
use App\Service\ActiveVerifiedUserPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Serves a repo-owned engine page. The HTML is never taken from user input.
 */
final class InteractivePlayController extends AbstractController
{
    public const CSP = "sandbox allow-scripts; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; font-src data:";

    public function __construct(
        private readonly LearningContentRepository $contents,
        private readonly InteractivePlayRenderer $renderer,
        private readonly ActiveVerifiedUserPolicy $actors,
    ) {
    }

    #[Route('/etkinlik/{id}/oynat', name: 'app_interactive_play', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function play(string $id): Response
    {
        if (!Uuid::isValid($id)) {
            throw $this->createNotFoundException();
        }
        $content = $this->contents->findOneById(Uuid::fromString($id));
        if (!$content instanceof LearningContent || !$this->isInteractive($content)) {
            throw $this->createNotFoundException();
        }

        $revision = $this->revisionForViewer($content);
        if (!$revision instanceof LearningContentRevision) {
            throw $this->createNotFoundException();
        }

        try {
            $document = LearningContentDocument::fromArray($revision->getStructuredContent());
            $html = $this->renderer->render($document, $content->getGradeLevel()->value);
        } catch (\Throwable) {
            throw $this->createNotFoundException();
        }

        $response = new Response($html);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->headers->set('Content-Security-Policy', self::CSP);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function isInteractive(LearningContent $content): bool
    {
        return LearningContentType::EducationalGame === $content->getContentType()
            || LearningContentType::Simulation === $content->getContentType();
    }

    private function revisionForViewer(LearningContent $content): ?LearningContentRevision
    {
        if (LearningContentStatus::Published === $content->getStatus()) {
            return $content->getPublishedRevision();
        }
        $user = $this->getUser();
        if (!$user instanceof User || !$this->actors->isActiveVerifiedSuperAdmin($user)) {
            return null;
        }
        if (LearningContentStatus::Archived === $content->getStatus()) {
            return null;
        }

        return $content->getCurrentRevision();
    }
}
