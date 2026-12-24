<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Enum\TigiChannel;
use App\Enum\TigiSection;
use App\Repository\TigiAnswerRepository;
use App\Repository\TigiChipRepository;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Per-section knowledge cache. Admin writes drop every section key.
 */
final class TigiWidgetCache
{
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly TigiAnswerRepository $answers,
        private readonly TigiChipRepository $chips,
    ) {
    }

    /**
     * @return array{answers: list<array{source_id: string, section: string, question: string, keywords: list<string>, answer: string, buttons: list<array{etiket: string, route: string}>}>, chips: list<string>}
     */
    public function section(TigiSection $section): array
    {
        return $this->cache->get($this->key($section), function (ItemInterface $item) use ($section): array {
            $item->expiresAfter(3600);
            $answers = [];
            foreach ($this->answers->findActiveForSections($section) as $answer) {
                if ($answer->needsReview()) {
                    continue;
                }
                if (TigiChannel::Whatsapp === $answer->getChannel()) {
                    continue;
                }
                $answers[] = [
                    'source_id' => $answer->getSourceId(),
                    'section' => $answer->getSection()->value,
                    'question' => $answer->getQuestion(),
                    'keywords' => $answer->getKeywords(),
                    'answer' => $answer->getAnswer(),
                    'buttons' => $answer->getButtons(),
                ];
            }
            $chips = [];
            foreach ($this->chips->findBySectionOrdered($section) as $chip) {
                $chips[] = $chip->getLabel();
            }

            return ['answers' => $answers, 'chips' => $chips];
        });
    }

    public function invalidate(): void
    {
        foreach (TigiSection::cases() as $section) {
            $this->cache->delete($this->key($section));
        }
    }

    private function key(TigiSection $section): string
    {
        return 'tigi.widget.section.'.$section->value;
    }
}
