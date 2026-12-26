<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\CatalogTopic;
use App\Entity\VideoLibraryItem;
use App\Enum\GradeLevel;
use App\Presentation\AdminVideosInventoryLabels;
use App\Repository\CatalogTopicRepository;
use App\Repository\VideoLibraryItemRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Read models for the independent video catalog. Student rows never include ids or raw URLs.
 */
final class VideoLibraryQuery
{
    public function __construct(
        private readonly VideoLibraryItemRepository $items,
        private readonly CatalogTopicRepository $topics,
        private readonly InvitationCodeDigestHasher $hasher,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return list<array{id: string, title: string, description: string, provider_label: string, status: string, status_label: string, topic_label: string}>
     */
    public function adminRows(): array
    {
        $rows = [];
        foreach ($this->items->listAdmin() as $item) {
            $topic = $item->getTopic();
            $unit = $topic->getUnit();
            $subject = $unit->getSubject();
            $rows[] = [
                'id' => $item->getId()->toRfc4122(),
                'title' => $item->getTitle(),
                'description' => $item->getDescription(),
                'provider_label' => AdminVideosInventoryLabels::provider($item->getProvider()),
                'status' => $item->getStatus()->value,
                'status_label' => $item->getStatus()->labelTr(),
                'topic_label' => $subject->getGradeLevel()->value.'. sınıf · '.$subject->getName().' · '.$unit->getName().' · '.$topic->getName(),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    public function topicChoices(): array
    {
        $choices = [];
        foreach ($this->topics->findBindablePublished() as $topic) {
            $unit = $topic->getUnit();
            $subject = $unit->getSubject();
            $choices[] = [
                'id' => $topic->getId()->toRfc4122(),
                'label' => $subject->getGradeLevel()->value.'. sınıf · '.$subject->getName().' · '.$unit->getName().' · '.$topic->getName(),
            ];
        }

        return $choices;
    }

    /**
     * @return list<array{reference: string, title: string, description: string, embed_src: string, watch_key: string}>
     */
    public function publishedForTopic(CatalogTopic $topic): array
    {
        $rows = [];
        foreach ($this->items->findPublishedByTopic($topic) as $item) {
            $rows[] = $this->studentRow($item);
        }

        return $rows;
    }

    /**
     * @return list<array{type: string, title: string, description: string, subject: string, topic: string, lesson: string, open: string, topic_url: string, meta: string, subject_slug: string}>
     */
    public function libraryItems(GradeLevel $grade): array
    {
        $rows = [];
        foreach ($this->items->findPublishedForGrade($grade) as $item) {
            $topic = $item->getTopic();
            $unit = $topic->getUnit();
            $subject = $unit->getSubject();
            $topicUrl = $this->urls->generate('app_student_course_topic', [
                'subjectSlug' => $subject->getSlug(),
                'unitSlug' => $unit->getSlug(),
                'topicSlug' => $topic->getSlug(),
            ]);
            $rows[] = [
                'type' => 'video',
                'title' => $item->getTitle(),
                'description' => $item->getDescription(),
                'subject' => $subject->getName(),
                'topic' => $topic->getName(),
                'lesson' => 'Video kataloğu',
                'open' => $topicUrl.'#konu-videolari',
                'topic_url' => $topicUrl,
                'meta' => AdminVideosInventoryLabels::provider($item->getProvider()),
                'subject_slug' => $subject->getSlug(),
            ];
        }

        return $rows;
    }

    public function reference(VideoLibraryItem $item): string
    {
        return $this->hasher->workspaceReference('video_library', $item->getId());
    }

    public function lessonWatchKey(string $topicId, string $lessonSlug, string $embedSrc): string
    {
        $id = Uuid::v5(Uuid::fromString(Uuid::NAMESPACE_URL), 'lesson_video_v1:'.$topicId.':'.$lessonSlug.':'.$embedSrc);

        return $this->hasher->workspaceReference('lesson_video', $id);
    }

    /**
     * @return array{reference: string, title: string, description: string, embed_src: string, watch_key: string}
     */
    private function studentRow(VideoLibraryItem $item): array
    {
        $reference = $this->reference($item);

        return [
            'reference' => $reference,
            'title' => $item->getTitle(),
            'description' => $item->getDescription(),
            'embed_src' => $item->embed()->playerUrl(),
            'watch_key' => $reference,
        ];
    }
}
