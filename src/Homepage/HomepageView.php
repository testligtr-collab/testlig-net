<?php

declare(strict_types=1);

namespace App\Homepage;

use App\Dto\PublicCatalogGradeSummary;
use App\Enum\GradeLevel;

/**
 * Immutable presentation payload for the approved public homepage (no DB).
 * Shared by live `/` and the dev/test preview route.
 */
final class HomepageView
{
    /**
     * @param list<array{id: string, panelId: string, grade: int, label: string, color: string, selected: bool, subjectCount: int, unitCount: int, topicCount: int, stats: list<array{icon: string, count: int, label: string}>, ready: bool}> $gradeBooks
     * @param list<array{id: string, title: string, body: string, image: string, accent: string, tint: string, actionLabel: string, actionHref: string|null, status?: string, note?: string}>                                                  $levelCards
     * @param list<array{id: string, title: string, body: string, image: string, accent: string, tint: string, label: string, actionLabel?: string, actionHref?: string|null, feature?: string}>                                               $showcaseCards
     * @param list<array{title: string, body: string, image: string, imageWidth: int, imageHeight: int, imageAlt: string, linkLabel: string, linkHref: string, imageCaption?: string}>                                                         $learningPath
     * @param list<array{title: string, items: list<string>, image: string, imageWidth: int, imageHeight: int, imageAlt: string, variant: string, registerFlow: string, actionLabel: string}>                                                  $audiences
     * @param list<string>                                                                                                                                                                                                                     $heroBenefits
     * @param list<string>                                                                                                                                                                                                                     $deviceTags
     * @param list<string>                                                                                                                                                                                                                     $trustItems
     */
    public function __construct(
        public readonly string $heroTitleHtml,
        public readonly string $heroLead,
        public readonly string $heroImage,
        public readonly string $heroImageAlt,
        public readonly array $heroBenefits,
        public readonly array $gradeBooks,
        public readonly array $levelCards,
        public readonly array $showcaseCards,
        public readonly array $learningPath,
        public readonly array $audiences,
        public readonly string $institutionTitle,
        public readonly string $institutionBody,
        public readonly string $institutionImage,
        public readonly string $institutionImageAlt,
        public readonly string $devicesTitle,
        public readonly string $devicesBody,
        public readonly string $devicesImage,
        public readonly string $devicesImageAlt,
        public readonly array $deviceTags,
        public readonly array $trustItems,
        public readonly string $closingTitle,
        public readonly string $closingLead,
        public readonly string $newsTitle,
        public readonly string $newsBody,
        public readonly string $gradeSelectionNote,
        public readonly string $showcaseStatus,
        public readonly string $newsStatus,
        public readonly string $devicesRoadmapNote,
    ) {
    }

    /**
     * @param array<int, PublicCatalogGradeSummary> $gradeSummaries published catalog totals keyed by grade (1-12);
     *                                                              empty when nothing is published or for the static preview
     */
    public static function demo(array $gradeSummaries = [], bool $highSchool = false): self
    {
        $gradeBooks = self::gradeBooks($gradeSummaries, $highSchool);
        $anyReady = [] !== array_filter($gradeBooks, static fn (array $book): bool => $book['ready']);

        return new self(
            heroTitleHtml: 'Her gün<br><span class="hp-hero__accent">biraz daha iyi.</span>',
            heroLead: 'İlkokul ve ortaokul öğrencileri için MEB müfredatıyla uyumlu, eğlenceli ve akıllı eğitim platformu. Konu anlatımları, testler ve gelişim analizleriyle öğrenmeyi kalıcı hale getir.',
            heroImage: '/images/homepage/v3/hero-ekip.webp',
            heroImageAlt: 'Öğrenciler, veliler, öğretmenler, okul yöneticisi ve yardım asistanı Tigi bir arada',
            heroBenefits: [
                'Zengin içerik',
                'Kişiye özel öneriler',
                'Her ekranda',
                'Güvenli öğrenme',
            ],
            gradeBooks: $gradeBooks,
            levelCards: self::levelCards($gradeSummaries, $highSchool),
            showcaseCards: [
                [
                    'id' => 'dokumanlar',
                    'title' => 'Dokümanlar',
                    'body' => 'Konu özetleri, çalışma kâğıtları ve tekrar kaynakları.',
                    'image' => '/images/homepage/category-3.webp',
                    'accent' => '#b8770a',
                    'tint' => '#fff0ce',
                    'label' => 'KEŞFET',
                ],
                [
                    'id' => 'videolar',
                    'title' => 'Videolar',
                    'body' => 'Anlaşılır anlatımlarla konuları izle, kendi hızında öğren.',
                    'image' => '/images/homepage/category-4.webp',
                    'accent' => '#d3526c',
                    'tint' => '#ffe9ee',
                    'label' => 'KEŞFET',
                ],
                [
                    'id' => 'simulasyonlar',
                    'title' => 'Simülasyonlar',
                    'body' => 'Deneyerek keşfet, soyut kavramları görünür hâle getir.',
                    'image' => '/images/homepage/category-5.webp',
                    'accent' => '#7850c9',
                    'tint' => '#efe8ff',
                    'label' => 'KEŞFET',
                    'actionLabel' => 'Simülasyonları aç',
                    'actionHref' => '/simulasyonlar',
                    'feature' => 'interactive_catalog',
                ],
                [
                    'id' => 'testler',
                    'title' => 'Testler',
                    'body' => 'Öğrendiklerini pekiştir, güçlü ve eksik konularını fark et.',
                    'image' => '/images/homepage/category-6.webp',
                    'accent' => '#0878e1',
                    'tint' => '#e4f2ff',
                    'label' => 'KEŞFET',
                    'actionLabel' => 'Sınıfını seç',
                    'actionHref' => '/dersler',
                ],
                [
                    'id' => 'soru-cevap',
                    'title' => 'Soru-Cevap',
                    'body' => 'Merak ettiğini sor, farklı çözüm yollarını birlikte keşfet.',
                    'image' => '/images/homepage/category-7.webp',
                    'accent' => '#138e80',
                    'tint' => '#def6ed',
                    'label' => 'KEŞFET',
                    'actionLabel' => 'Soruları incele',
                    'actionHref' => '/soru-cevap',
                    'feature' => 'public_qna',
                ],
                [
                    'id' => 'oyunlar',
                    'title' => 'Eğitici Oyunlar',
                    'body' => 'Düşün, çöz ve keşfet. Öğrenmeye eğlenceli bir mola ver.',
                    'image' => '/images/homepage/category-8.webp',
                    'accent' => '#c36d19',
                    'tint' => '#ffeddc',
                    'label' => 'KEŞFET',
                    'actionLabel' => 'Oyunları aç',
                    'actionHref' => '/oyunlar',
                    'feature' => 'interactive_catalog',
                ],
            ],
            learningPath: [
                [
                    'title' => 'Keşfet',
                    'body' => 'Merak uyandıran, etkileşimli içeriklerle konuları keşfet.',
                    'image' => '/images/homepage/path-discover.png',
                    'imageWidth' => 258,
                    'imageHeight' => 158,
                    'imageAlt' => 'Deney yaparak öğrenen öğrenci illüstrasyonu',
                    'linkLabel' => 'Sınıfları incele',
                    'linkHref' => '/dersler',
                ],
                [
                    'title' => 'Uygula',
                    'body' => 'Sorularla öğrendiklerini pekiştir. Geri bildirimlerle hatalarından öğren.',
                    'image' => '/images/homepage/path-practice.png',
                    'imageWidth' => 250,
                    'imageHeight' => 158,
                    'imageAlt' => 'Etkileşimli soru çözme ekranı tasarım örneği',
                    'linkLabel' => 'Öğrenme alanlarını gör',
                    'linkHref' => '#vitrin',
                ],
                [
                    'title' => 'Güçlen',
                    'body' => 'Gelişimini takip et, ihtiyaç duyduğun konulara odaklan.',
                    'image' => '/images/homepage/path-progress.png',
                    'imageWidth' => 256,
                    'imageHeight' => 158,
                    'imageAlt' => 'Örnek öğrenci ilerleme raporu illüstrasyonu; yüzde ve ders değerleri temsilidir',
                    'imageCaption' => 'Örnek arayüz — veriler temsilidir.',
                    'linkLabel' => 'Kimler için olduğunu gör',
                    'linkHref' => '#ogretmenler',
                ],
            ],
            audiences: [
                [
                    'title' => 'Öğretmenler için',
                    'items' => [
                        'Sınıfa etkinlik atama',
                        'Öğrenci ilerlemesini takip etme',
                        'Anlaşılır gelişim raporları',
                    ],
                    'image' => '/images/homepage/audience-teacher.png',
                    'imageWidth' => 265,
                    'imageHeight' => 185,
                    'imageAlt' => 'Öğretmen sınıf raporu tasarım örneği',
                    'variant' => 'teacher',
                    'registerFlow' => 'ogretmen',
                    'actionLabel' => 'Öğretmen başvurusu yap',
                ],
                [
                    'title' => 'Veliler için',
                    'items' => [
                        'Haftalık öğrenme özeti',
                        'Net öneriler ve yönlendirmeler',
                        'Çocuğun gelişimine destek',
                    ],
                    'image' => '/images/homepage/audience-parent.png',
                    'imageWidth' => 230,
                    'imageHeight' => 188,
                    'imageAlt' => 'Örnek veli haftalık özet ekranı',
                    'variant' => 'parent',
                    'registerFlow' => 'veli',
                    'actionLabel' => 'Veli hesabı oluştur',
                ],
            ],
            institutionTitle: 'Okullar için güçlü ve kolay yönetim.',
            institutionBody: 'Sınıflar, öğrenciler ve raporlar tek bir ekranda. Eğitim sürecini birlikte yönetin.',
            institutionImage: '/images/homepage/institution-panel.png',
            institutionImageAlt: 'Temsili kurum yönetim paneli; paneldeki sayılar gerçek veri değildir',
            devicesTitle: 'Evde, okulda, her ekranda.',
            devicesBody: 'Testlig deneyimini bilgisayar, tablet ve telefon ekranlarında keşfet.',
            devicesImage: '/images/homepage/devices-trio.png',
            devicesImageAlt: 'Telefon, tablet ve bilgisayar için Testlig tasarım örnekleri',
            deviceTags: ['Telefon', 'Tablet', 'Bilgisayar'],
            trustItems: [
                'Öğrenme odaklı',
                'Öğrenci, öğretmen ve veli',
                'Her ekrana uygun tasarım',
            ],
            closingTitle: 'Öğrenme yolculuğuna bugün başla.',
            closingLead: 'Konu anlatımı, test ve gelişim takibiyle her gün biraz daha iyiye git.',
            newsTitle: 'Haberler ve öğrenme rehberleri',
            newsBody: 'Platform duyuruları ve eğitim rehberleri burada yer alacak.',
            gradeSelectionNote: $anyReady
                ? 'Yayımlanmış dersi olan sınıflar ders kataloğuna bağlanır; diğer sınıflar hazırlanıyor olarak görünür. Ders içeriği öğrenci hesabıyla açılır.'
                : 'Henüz yayımlanmış ders yok. İçerikler hazır oldukça sınıflar ders kataloğuna bağlanacak.',
            showcaseStatus: 'Yakında yazan kartlar içerikleri hazır olunca açılır.',
            newsStatus: 'Hazırlanıyor',
            devicesRoadmapNote: 'iOS ve Android uygulamaları yol haritamızda.',
        );
    }

    /**
     * Education-level cards (İlkokul / Ortaokul / Lise). Unpublished levels stay visible with a Yakında
     * badge and no link. Stage mapping is {@see GradeLevel::stageKey()}.
     *
     * @param array<int, PublicCatalogGradeSummary> $gradeSummaries
     *
     * @return list<array{id: string, title: string, body: string, image: string, accent: string, tint: string, actionLabel: string, actionHref: string|null, status?: string, note?: string}>
     */
    private static function levelCards(array $gradeSummaries, bool $highSchool): array
    {
        $definitions = [
            ['id' => 'ilkokul', 'stage' => 'ilkokul', 'title' => 'İlkokul', 'body' => '1–4. sınıflar · Merak ederek öğren, temel becerilerini geliştir.', 'image' => '/images/homepage/category-0.webp', 'accent' => '#b8770a', 'tint' => '#fff0ce', 'label' => 'Sınıfları keşfet'],
            ['id' => 'ortaokul', 'stage' => 'ortaokul', 'title' => 'Ortaokul', 'body' => '5–8. sınıflar · Konuları pekiştir, sınavlara adım adım hazırlan.', 'image' => '/images/homepage/category-1.webp', 'accent' => '#0878e1', 'tint' => '#e4f2ff', 'label' => 'Sınıfları keşfet'],
            ['id' => 'lise', 'stage' => 'lise', 'title' => 'Lise', 'body' => '9–12. sınıflar · Bilgini derinleştir, hedeflerine güvenle ilerle.', 'image' => '/images/homepage/category-2.webp', 'accent' => '#7850c9', 'tint' => '#efe8ff', 'label' => 'Alanı incele'],
        ];

        $cards = [];
        foreach ($definitions as $definition) {
            $closedHighSchool = 'lise' === $definition['stage'] && !$highSchool;
            $ready = [];
            foreach (GradeLevel::forStage($definition['stage']) as $grade) {
                if (!$closedHighSchool && ($gradeSummaries[$grade->value]->subjectCount ?? 0) > 0) {
                    $ready[] = $grade->value;
                }
            }
            $card = [
                'id' => $definition['id'],
                'title' => $definition['title'],
                'body' => $definition['body'],
                'image' => $definition['image'],
                'accent' => $definition['accent'],
                'tint' => $definition['tint'],
                'actionLabel' => $definition['label'],
                'actionHref' => null,
            ];
            if ([] === $ready) {
                $card['status'] = 'İçerikler hazırlanıyor';
            } elseif (1 === \count($ready)) {
                $card['actionLabel'] = $ready[0].'. sınıf derslerini gör';
                $card['actionHref'] = '/dersler/'.$ready[0];
                $card['note'] = 'Şu an yayımlanmış sınıf: '.$ready[0].'.';
            } else {
                $card['actionHref'] = '/dersler?kademe='.$definition['stage'];
                $card['note'] = 'Şu an yayımlanmış sınıflar: '.implode(', ', $ready).'.';
            }
            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * Grades 1-8 keep the existing book colours and labels; whether a book links to the
     * catalog comes only from the published catalog totals passed in.
     *
     * @param array<int, PublicCatalogGradeSummary> $gradeSummaries
     *
     * @return list<array{id: string, panelId: string, grade: int, label: string, color: string, selected: bool, subjectCount: int, unitCount: int, topicCount: int, stats: list<array{icon: string, count: int, label: string}>, ready: bool}>
     */
    private static function gradeBooks(array $gradeSummaries, bool $highSchool): array
    {
        $colors = [1 => '#ef77b5', 2 => '#edba2d', 3 => '#22bfa5', 4 => '#2595ff', 5 => '#9870e7', 6 => '#ff9147', 7 => '#21aaa3', 8 => '#7553d5'];
        if ($highSchool) {
            $colors += [9 => '#7850c9', 10 => '#5b6ee1', 11 => '#3f8fd2', 12 => '#2f6f9f'];
        }
        $selectedGrade = 1;
        foreach (array_keys($colors) as $grade) {
            if (isset($gradeSummaries[$grade]) && $gradeSummaries[$grade]->subjectCount > 0) {
                $selectedGrade = $grade;
                break;
            }
        }

        $books = [];
        foreach ($colors as $grade => $color) {
            $summary = $gradeSummaries[$grade] ?? null;
            $subjects = $summary->subjectCount ?? 0;
            $units = $summary->unitCount ?? 0;
            $topics = $summary->topicCount ?? 0;
            $books[] = [
                'id' => 'tab-'.$grade,
                'panelId' => 'grade-panel-'.$grade,
                'grade' => $grade,
                'label' => 8 === $grade ? '8 · LGS' : (string) $grade,
                'color' => $color,
                'selected' => $grade === $selectedGrade,
                'subjectCount' => $subjects,
                'unitCount' => $units,
                'topicCount' => $topics,
                'stats' => self::gradeStats($subjects, $units, $topics),
                'ready' => $subjects > 0,
            ];
        }

        return $books;
    }

    /**
     * Published content types of one grade for the selector detail card; a type with no published rows is left out.
     *
     * @return list<array{icon: string, count: int, label: string}>
     */
    private static function gradeStats(int $subjects, int $units, int $topics): array
    {
        $stats = [];
        foreach ([['catalog', $subjects, 'ders'], ['learning_contents', $units, 'ünite'], ['nodes', $topics, 'konu']] as [$icon, $count, $label]) {
            if ($count > 0) {
                $stats[] = ['icon' => $icon, 'count' => $count, 'label' => $label];
            }
        }

        return $stats;
    }
}
