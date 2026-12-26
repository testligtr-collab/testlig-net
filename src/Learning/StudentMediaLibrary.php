<?php

declare(strict_types=1);

namespace App\Learning;

use App\Dto\StudentContent\StudentContentBlockView;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Repository\CatalogSubjectRepository;
use App\Repository\CatalogTopicRepository;
use App\Repository\CatalogUnitRepository;
use App\Service\DocumentLibraryQuery;
use App\Service\StudentTopicContentQuery;
use App\Service\VideoLibraryQuery;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * M19/M20 öğrenci kütüphanesi: lesson documents and videos the student can already open, plus
 * published independent library PDFs and catalog videos for the same grade. Lesson rows stay on
 * {@see StudentTopicContentQuery::getPublishedTopicDetail()}; document library rows use
 * {@see DocumentLibraryQuery}; catalog videos use {@see VideoLibraryQuery}.
 */
final class StudentMediaLibrary
{
    public const ITEM_LIMIT = 300;
    public const TOPIC_LIMIT = 400;
    public const TYPE_DOCUMENT = 'dokuman';
    public const TYPE_VIDEO = 'video';

    public function __construct(
        private readonly CatalogSubjectRepository $subjects,
        private readonly CatalogUnitRepository $units,
        private readonly CatalogTopicRepository $topics,
        private readonly StudentTopicContentQuery $content,
        private readonly UrlGeneratorInterface $urls,
        private readonly DocumentLibraryQuery $libraryDocuments,
        private readonly VideoLibraryQuery $videos,
    ) {
    }

    /**
     * @return array{
     *     items: list<array{type: string, title: string, description: string, subject: string, topic: string, lesson: string, open: string, topic_url: string, meta: string}>,
     *     subjects: list<array{slug: string, name: string}>,
     *     documents: int,
     *     videos: int,
     *     capped: bool
     * }
     */
    public function forStudent(User $student, GradeLevel $grade, ?string $subjectSlug, ?string $type): array
    {
        $items = [];
        $subjectsWithMedia = [];
        $documents = 0;
        $videos = 0;
        $capped = false;
        $topicBudget = self::TOPIC_LIMIT;
        foreach ($this->subjects->findPublishedByGrade($grade) as $subject) {
            foreach ($this->units->findPublishedBySubject($subject) as $unit) {
                foreach ($this->topics->findPublishedByUnit($unit) as $topic) {
                    if (--$topicBudget < 0) {
                        $capped = true;
                        break 3;
                    }
                    $detail = $this->content->getPublishedTopicDetail($grade, $subject->getSlug(), $unit->getSlug(), $topic->getSlug(), $student, false);
                    if (null === $detail) {
                        continue;
                    }
                    $topicUrl = $this->urls->generate('app_student_course_topic', ['subjectSlug' => $subject->getSlug(), 'unitSlug' => $unit->getSlug(), 'topicSlug' => $topic->getSlug()]);
                    foreach ($detail->lessons as $lesson) {
                        foreach ($this->mediaBlocks($lesson->blocks) as $block) {
                            $isDocument = StudentContentBlockView::TYPE_DOCUMENT === $block->type;
                            $subjectsWithMedia[$subject->getSlug()] = $subject->getName();
                            $isDocument ? ++$documents : ++$videos;
                            if (null !== $subjectSlug && $subjectSlug !== $subject->getSlug()) {
                                continue;
                            }
                            if (null !== $type && $type !== ($isDocument ? self::TYPE_DOCUMENT : self::TYPE_VIDEO)) {
                                continue;
                            }
                            if (\count($items) >= self::ITEM_LIMIT) {
                                $capped = true;
                                continue;
                            }
                            $items[] = [
                                'type' => $isDocument ? self::TYPE_DOCUMENT : self::TYPE_VIDEO,
                                'title' => (string) $block->text,
                                'description' => (string) $block->description,
                                'subject' => $subject->getName(),
                                'topic' => $topic->getName(),
                                'lesson' => $lesson->title,
                                'open' => $isDocument ? (string) $block->openPath : $topicUrl.'#adim-'.$lesson->slug,
                                'topic_url' => $topicUrl,
                                'meta' => $isDocument ? trim($block->fileName.' · '.$block->fileSizeLabel, ' ·') : '',
                            ];
                        }
                    }
                }
            }
        }
        foreach ($this->libraryDocuments->studentItems($student, $grade, $subjectSlug) as $libraryItem) {
            $subjectsWithMedia[$libraryItem['subject_slug']] = $libraryItem['subject'];
            ++$documents;
            if (null !== $type && self::TYPE_DOCUMENT !== $type) {
                continue;
            }
            if (\count($items) >= self::ITEM_LIMIT) {
                $capped = true;
                continue;
            }
            unset($libraryItem['subject_slug']);
            $items[] = $libraryItem;
        }
        foreach ($this->videos->libraryItems($grade) as $catalogVideo) {
            $subjectsWithMedia[$catalogVideo['subject_slug']] = $catalogVideo['subject'];
            ++$videos;
            if (null !== $subjectSlug && $subjectSlug !== $catalogVideo['subject_slug']) {
                continue;
            }
            if (null !== $type && self::TYPE_VIDEO !== $type) {
                continue;
            }
            if (\count($items) >= self::ITEM_LIMIT) {
                $capped = true;
                continue;
            }
            unset($catalogVideo['subject_slug']);
            $items[] = $catalogVideo;
        }
        $subjectRows = [];
        foreach ($subjectsWithMedia as $slug => $name) {
            $subjectRows[] = ['slug' => (string) $slug, 'name' => $name];
        }

        return ['items' => $items, 'subjects' => $subjectRows, 'documents' => $documents, 'videos' => $videos, 'capped' => $capped];
    }

    /**
     * Document and video blocks, including those inside callouts.
     *
     * @param array<mixed> $blocks
     *
     * @return list<StudentContentBlockView>
     */
    private function mediaBlocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!$block instanceof StudentContentBlockView) {
                continue;
            }
            if (\in_array($block->type, [StudentContentBlockView::TYPE_DOCUMENT, StudentContentBlockView::TYPE_VIDEO], true)) {
                $out[] = $block;
            } elseif (null !== $block->children) {
                array_push($out, ...$this->mediaBlocks($block->children));
            }
        }

        return $out;
    }
}
