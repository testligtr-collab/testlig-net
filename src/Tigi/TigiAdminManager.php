<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Dto\SecurityAuditContext;
use App\Entity\TigiAnswer;
use App\Entity\TigiChip;
use App\Entity\TigiSetting;
use App\Entity\User;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\TigiChannel;
use App\Enum\TigiSection;
use App\Repository\TigiAnswerRepository;
use App\Repository\TigiChipRepository;
use App\Repository\TigiSettingRepository;
use App\Security\AdminAuthorization;
use App\Service\FreshUserLoader;
use App\Service\SecurityAuditRecorder;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

final class TigiAdminManager
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FreshUserLoader $freshUsers,
        private readonly AdminAuthorization $authorization,
        private readonly TigiAnswerRepository $answers,
        private readonly TigiChipRepository $chips,
        private readonly TigiSettingRepository $settings,
        private readonly TigiRouteAllowlist $routes,
        private readonly TigiMatcher $matcher,
        private readonly TigiSeedService $seed,
        private readonly SecurityAuditRecorder $audit,
        private readonly TigiWidgetCache $widgetCache,
    ) {
    }

    public function requireManager(Uuid $actorId): User
    {
        $actor = $this->freshUsers->findFreshLockedUser($actorId, LockMode::PESSIMISTIC_READ);
        if (!$actor instanceof User || !$this->authorization->canManageTigi($actor)) {
            throw new AccessDeniedHttpException();
        }

        return $actor;
    }

    /**
     * @return list<TigiAnswer>
     */
    public function listAnswers(TigiSection $section, string $query, ?bool $active, ?bool $needsReview): array
    {
        return $this->answers->search($section, $query, $active, $needsReview);
    }

    /**
     * @return list<TigiChip>
     */
    public function listChips(TigiSection $section): array
    {
        return $this->chips->findBySectionOrdered($section);
    }

    public function settings(): ?TigiSetting
    {
        return $this->settings->findCurrent();
    }

    public function answer(Uuid $id): TigiAnswer
    {
        $answer = $this->answers->find($id);
        if (!$answer instanceof TigiAnswer) {
            throw new NotFoundHttpException('Yanıt bulunamadı.');
        }

        return $answer;
    }

    /**
     * @param list<string>                               $keywords
     * @param list<array{etiket: string, route: string}> $buttons
     */
    public function createAnswer(
        Uuid $actorId,
        TigiSection $section,
        TigiChannel $channel,
        string $question,
        array $keywords,
        string $answerText,
        array $buttons,
        int $position,
        bool $active,
        bool $needsReview,
    ): TigiAnswer {
        $created = $this->em->wrapInTransaction(function () use ($actorId, $section, $channel, $question, $keywords, $answerText, $buttons, $position, $active, $needsReview): TigiAnswer {
            $actor = $this->requireManager($actorId);
            $this->assertButtons($buttons);
            $sourceId = 'manual-'.bin2hex(random_bytes(6));
            $answer = TigiAnswer::create(
                $sourceId,
                $section,
                $channel,
                $question,
                $keywords,
                $answerText,
                $buttons,
                $position,
                $needsReview,
                $actor,
                new \DateTimeImmutable('now'),
            );
            if (!$active) {
                $answer->revise($channel, $question, $keywords, $answerText, $buttons, $position, false, $needsReview, $actor, new \DateTimeImmutable('now'));
            }
            $this->em->persist($answer);
            $this->auditChange($actor, SecurityAuditAction::TigiAnswerCreated, 'tigi_answer', $answer->getId()->toRfc4122(), $section->value);
            $this->em->flush();

            return $answer;
        });
        $this->widgetCache->invalidate();

        return $created;
    }

    /**
     * @param list<string>                               $keywords
     * @param list<array{etiket: string, route: string}> $buttons
     */
    public function updateAnswer(
        Uuid $actorId,
        Uuid $answerId,
        TigiChannel $channel,
        string $question,
        array $keywords,
        string $answerText,
        array $buttons,
        int $position,
        bool $active,
        bool $needsReview,
    ): void {
        $this->em->wrapInTransaction(function () use ($actorId, $answerId, $channel, $question, $keywords, $answerText, $buttons, $position, $active, $needsReview): void {
            $actor = $this->requireManager($actorId);
            $this->assertButtons($buttons);
            $answer = $this->answer($answerId);
            $answer->revise($channel, $question, $keywords, $answerText, $buttons, $position, $active, $needsReview, $actor, new \DateTimeImmutable('now'));
            $this->auditChange($actor, SecurityAuditAction::TigiAnswerUpdated, 'tigi_answer', $answer->getId()->toRfc4122(), $answer->getSection()->value);
            $this->em->flush();
        });
        $this->widgetCache->invalidate();
    }

    /**
     * @param list<string> $labels
     */
    public function replaceChips(Uuid $actorId, TigiSection $section, array $labels): void
    {
        $clean = [];
        foreach ($labels as $label) {
            $label = trim($label);
            if ('' === $label) {
                continue;
            }
            $clean[] = $label;
        }
        $this->em->wrapInTransaction(function () use ($actorId, $section, $clean): void {
            $actor = $this->requireManager($actorId);
            $this->chips->deleteBySection($section);
            $this->em->flush();
            $now = new \DateTimeImmutable('now');
            $position = 1;
            foreach ($clean as $label) {
                $this->em->persist(TigiChip::create($section, $label, $position, $now));
                ++$position;
            }
            $this->auditChange($actor, SecurityAuditAction::TigiChipsUpdated, 'tigi_chip', $section->value, $section->value);
            $this->em->flush();
        });
        $this->widgetCache->invalidate();
    }

    public function saveSettings(
        Uuid $actorId,
        bool $enabled,
        string $greeting,
        string $unknown,
        string $offTopic,
        string $personalWarning,
        bool $allowUserHide = true,
        bool $mobileHiddenDefault = false,
    ): void {
        $this->em->wrapInTransaction(function () use ($actorId, $enabled, $greeting, $unknown, $offTopic, $personalWarning, $allowUserHide, $mobileHiddenDefault): void {
            $actor = $this->requireManager($actorId);
            $setting = $this->settings->findCurrent();
            if (!$setting instanceof TigiSetting) {
                throw new NotFoundHttpException('Tigi ayarları yok. Önce app:tigi:seed çalıştırın.');
            }
            $setting->revise($enabled, $greeting, $unknown, $offTopic, $personalWarning, $actor, new \DateTimeImmutable('now'), $allowUserHide, $mobileHiddenDefault);
            $this->auditChange($actor, SecurityAuditAction::TigiSettingsUpdated, 'tigi_setting', $setting->getId()->toRfc4122(), 'settings');
            $this->em->flush();
        });
        $this->widgetCache->invalidate();
    }

    public function saveWhatsapp(Uuid $actorId, string $number, bool $buttonEnabled): void
    {
        $this->em->wrapInTransaction(function () use ($actorId, $number, $buttonEnabled): void {
            $actor = $this->requireManager($actorId);
            $setting = $this->settings->findCurrent();
            if (!$setting instanceof TigiSetting) {
                throw new NotFoundHttpException('Tigi ayarları yok. Önce app:tigi:seed çalıştırın.');
            }
            $setting->reviseWhatsapp($number, $buttonEnabled, $actor, new \DateTimeImmutable('now'));
            $this->auditChange($actor, SecurityAuditAction::TigiWhatsappUpdated, 'tigi_setting', $setting->getId()->toRfc4122(), 'whatsapp');
            $this->em->flush();
        });
        $this->widgetCache->invalidate();
    }

    /**
     * @return array{kind: string, source_id: string|null, question: string|null, answer: string|null}
     */
    public function preview(TigiSection $section, string $question): array
    {
        $setting = $this->settings->findCurrent();
        if (TigiText::containsPersonalData($question)) {
            return [
                'kind' => 'personal',
                'source_id' => null,
                'question' => null,
                'answer' => $setting?->getPersonalWarningText(),
            ];
        }
        if (TigiText::isOffTopic($question)) {
            return [
                'kind' => 'off_topic',
                'source_id' => null,
                'question' => null,
                'answer' => $setting?->getOffTopicText(),
            ];
        }

        $sections = [TigiSection::Genel];
        if (TigiSection::Genel !== $section) {
            $sections[] = $section;
        }
        $candidates = [];
        foreach ($this->answers->findActiveForSections(...$sections) as $answer) {
            $candidates[] = new TigiMatchCandidate(
                $answer->getSourceId(),
                $answer->getSection(),
                $answer->getQuestion(),
                $answer->getKeywords(),
                $answer->getAnswer(),
            );
        }
        $role = TigiSection::Genel === $section ? null : $section;
        $match = $this->matcher->match($question, $candidates, $role);
        if (!$match instanceof TigiMatchCandidate) {
            return [
                'kind' => 'unknown',
                'source_id' => null,
                'question' => null,
                'answer' => $setting?->getUnknownText(),
            ];
        }

        return [
            'kind' => 'match',
            'source_id' => $match->sourceId,
            'question' => $match->question,
            'answer' => $match->answer,
        ];
    }

    public function seedIfEmpty(User $actor): void
    {
        if ($this->answers->countAll() > 0) {
            return;
        }
        $this->seed->run($this->seed->defaultFile(), true, $actor);
    }

    /**
     * @param list<array{etiket: string, route: string}> $buttons
     */
    private function assertButtons(array $buttons): void
    {
        foreach ($buttons as $button) {
            if (!$this->routes->allows($button['route'])) {
                throw new \InvalidArgumentException('Düğme route adı izin listesinde değil.');
            }
        }
    }

    private function auditChange(User $actor, SecurityAuditAction $action, string $resourceType, string $resourceId, string $section): void
    {
        $this->audit->record(new SecurityAuditContext(
            $action,
            SecurityAuditActorType::User,
            SecurityAuditOutcome::Success,
            $actor,
            null,
            [
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'code' => $section,
            ],
        ), false);
    }
}
