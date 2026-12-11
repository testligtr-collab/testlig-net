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
     * @param list<array{id: string, title: string, body: string, image: string, accent: string, tint: string, label: string, actionLabel?: string, actionHref?: string|null}>                                                                 $showcaseCards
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
    public static function demo(array $gradeSummaries = []): self
    {
        $gradeBooks = self::gradeBooks($gradeSummaries);
        $anyReady = [] !== array_filter($gradeBooks, static fn (array $book): bool => $book['ready']);

        return new self(
            heroTitleHtml: 'Öğrenmek için<br>ihtiyacın olan<br>her şey burada.',
            heroLead: 'Dersler, etkinlikler, testler ve sana özel öneriler tek bir öğrenme alanında.',
            heroImage: '/images/homepage/hero-world.png',
            heroImageAlt: 'Fen, matematik, Türkçe ve atölye alanlarından oluşan renkli öğrenme dünyası',
            heroBenefits: [
                'Zengin içerik',
                'Kişiye özel öneriler',
                'Her ekranda',
                'Güvenli öğrenme',
            ],
            gradeBooks: $gradeBooks,
            levelCards: self::levelCards($gradeSummaries),
            showcaseCards: [
                [
                    'id' => 'dokumanlar',
                    'title' => 'Dokümanlar',
                    'body' => 'Konu özetleri, çalışma kâğıtları ve tekrar kaynakları.',
                    'image' => '/images/homepage-preview/content-dokumanlar.png',
                    'accent' => '#b8770a',
                    'tint' => '#fff0ce',
                    'label' => 'VİTRİN',
                ],
                [
                    'id' => 'videolar',
                    'title' => 'Videolar',
                    'body' => 'Anlaşılır anlatımlarla konuları izle, kendi hızında öğren.',
                    'image' => '/images/homepage-preview/content-videolar.png',
                    'accent' => '#d3526c',
                    'tint' => '#ffe9ee',
                    'label' => 'VİTRİN',
                ],
                [
                    'id' => 'simulasyonlar',
                    'title' => 'Simülasyonlar',
                    'body' => 'Deneyerek keşfet, soyut kavramları görünür hâle getir.',
                    'image' => '/images/homepage-preview/content-simulasyonlar.png',
                    'accent' => '#7850c9',
                    'tint' => '#efe8ff',
                    'label' => 'VİTRİN',
                ],
                [
                    'id' => 'testler',
                    'title' => 'Testler',
                    'body' => 'Öğrendiklerini pekiştir, güçlü ve eksik konularını fark et.',
                    'image' => '/images/homepage-preview/content-testler.png',
                    'accent' => '#0878e1',
                    'tint' => '#e4f2ff',
                    'label' => 'VİTRİN',
                ],
                [
                    'id' => 'soru-cevap',
                    'title' => 'Soru-Cevap',
                    'body' => 'Merak ettiğini sor, farklı çözüm yollarını birlikte keşfet.',
                    'image' => '/images/homepage-preview/content-soru-cevap.png',
                    'accent' => '#138e80',
                    'tint' => '#def6ed',
                    'label' => 'VİTRİN',
                    'actionLabel' => 'Soruları incele',
                    'actionHref' => '/soru-cevap',
                ],
                [
                    'id' => 'oyunlar',
                    'title' => 'Eğitici Oyunlar',
                    'body' => 'Düşün, çöz ve keşfet. Öğrenmeye eğlenceli bir mola ver.',
                    'image' => '/images/homepage-preview/content-oyunlar.png',
                    'accent' => '#c36d19',
                    'tint' => '#ffeddc',
                    'label' => 'VİTRİN',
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
                    'linkLabel' => 'Rehberliği keşfet',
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
            closingTitle: 'Testlig’le öğrenmeye bugün başla.',
            closingLead: 'Daha parlak bir gelecek, seninle mümkün.',
            newsTitle: 'Haberler ve öğrenme rehberleri',
            newsBody: 'Platform duyuruları ve eğitim rehberleri burada yer alacak.',
            gradeSelectionNote: $anyReady
                ? 'Yayımlanmış dersi olan sınıflar ders kataloğuna bağlanır; diğer sınıflar hazırlanıyor olarak görünür. Ders içeriği öğrenci hesabıyla açılır.'
                : 'Henüz yayımlanmış ders yok. İçerikler hazır oldukça sınıflar ders kataloğuna bağlanacak.',
            showcaseStatus: 'Yakında listesindeki alanlar içerik servisleri bağlandığında açılır.',
            newsStatus: 'Hazırlanıyor',
            devicesRoadmapNote: 'iOS ve Android uygulamaları yol haritamızda.',
        );
    }

    /**
     * Education-level cards. A level links to the public catalog only for grades that already have published
     * content (same summaries as the grade selector). The stage-to-grade mapping is {@see GradeLevel::stageKey()}.
     * "Üniversite Hazırlık" has no catalog mapping, so it stays in preparation.
     *
     * @param array<int, PublicCatalogGradeSummary> $gradeSummaries
     *
     * @return list<array{id: string, title: string, body: string, image: string, accent: string, tint: string, actionLabel: string, actionHref: string|null, status?: string, note?: string}>
     */
    private static function levelCards(array $gradeSummaries): array
    {
        $definitions = [
            ['id' => 'ilkokul', 'stage' => 'ilkokul', 'title' => 'İlkokul', 'body' => '1–4. sınıflar · Merak ederek öğren, temel becerilerini geliştir.', 'image' => '/images/homepage-preview/level-ilkokul.png', 'accent' => '#b8770a', 'tint' => '#fff0ce', 'label' => 'Sınıfları keşfet'],
            ['id' => 'ortaokul', 'stage' => 'ortaokul', 'title' => 'Ortaokul', 'body' => '5–8. sınıflar · Konuları pekiştir, sınavlara adım adım hazırlan.', 'image' => '/images/homepage-preview/level-ortaokul.png', 'accent' => '#0878e1', 'tint' => '#e4f2ff', 'label' => 'Sınıfları keşfet'],
            ['id' => 'lise', 'stage' => 'lise', 'title' => 'Lise', 'body' => '9–12. sınıflar · Bilgini derinleştir, hedeflerine güvenle ilerle.', 'image' => '/images/homepage-preview/level-lise.png', 'accent' => '#7850c9', 'tint' => '#efe8ff', 'label' => 'Alanı incele'],
            ['id' => 'universite-hazirlik', 'stage' => null, 'title' => 'Üniversite Hazırlık', 'body' => 'TYT · AYT · YDT · Hedefine güvenle ilerlemek için hazırlık alanı.', 'image' => '/images/homepage-preview/level-universite.png', 'accent' => '#3f3d9e', 'tint' => '#e8e7ff', 'label' => 'Alanı incele'],
        ];

        $cards = [];
        foreach ($definitions as $definition) {
            $ready = [];
            if (null !== $definition['stage']) {
                foreach (GradeLevel::forStage($definition['stage']) as $grade) {
                    if (($gradeSummaries[$grade->value]->subjectCount ?? 0) > 0) {
                        $ready[] = $grade->value;
                    }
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
            if ([] === $ready || null === $definition['stage']) {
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
    private static function gradeBooks(array $gradeSummaries): array
    {
        $colors = [1 => '#ef77b5', 2 => '#edba2d', 3 => '#22bfa5', 4 => '#2595ff', 5 => '#9870e7', 6 => '#ff9147', 7 => '#21aaa3', 8 => '#7553d5'];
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
