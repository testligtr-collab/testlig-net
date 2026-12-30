<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\PublicCatalogGradeCard;
use App\Enum\GradeLevel;
use App\FeatureFlag\FeatureFlag;
use App\FeatureFlag\FeatureFlags;
use App\Legal\LegalTextCatalog;
use App\Repository\BlogPostRepository;
use App\Repository\NewsArticleRepository;
use App\Repository\SitePageRepository;
use App\Seo\ContentSeoResolver;
use App\Service\PublicCatalogQuery;
use App\Service\PublicSitemapDocument;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Public published-catalog pages. HTML is identical for every visitor and does not read the session.
 */
final class PublicCatalogController extends AbstractController
{
    private const GRADE_PATTERN = '12|11|10|[1-9]';
    private const STAGE_LABELS = ['ilkokul' => 'İlkokul', 'ortaokul' => 'Ortaokul', 'lise' => 'Lise'];
    private const SLUG_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    /**
     * Giriş gerektiren alanlar ve herkese açık olmayan uçlar. Önekler debug:router çıktısındaki
     * rota kökleridir. Giriş, kayıt, şifre sıfırlama ve herkese açık katalog sayfaları açık kalır.
     *
     * @var list<string>
     */
    private const ROBOTS_DISALLOWED_PATHS = [
        '/yonetim',
        '/ogrenci',
        '/ogretmen',
        '/veli',
        '/kurum',
        '/calisma-alani',
        '/hesabim',
        '/bildirimler',
        '/destek',
        '/geri-bildirim',
        '/basvuru',
        '/davet',
        '/webhook',
        '/onizleme',
        '/api',
    ];

    /**
     * Eğitim ve içerik toplama yapan yapay zekâ tarayıcıları. Site içeriğinin tamamı bunlara kapalıdır.
     *
     * @var list<string>
     */
    private const AI_TRAINING_BOTS = [
        'GPTBot',
        'ClaudeBot',
        'anthropic-ai',
        'Claude-Web',
        'CCBot',
        'Google-Extended',
        'Applebot-Extended',
        'Bytespider',
        'meta-externalagent',
        'FacebookBot',
        'Amazonbot',
        'cohere-ai',
        'cohere-training-data-crawler',
        'Diffbot',
        'Omgilibot',
        'ImagesiftBot',
        'YouBot',
    ];

    /**
     * Yapay zekâ aramalarında ve alıntılarında siteyi gösteren tarayıcılar. Herkese açık sayfalar
     * bunlara açık kalır; genel bloktaki özel yollar bu bloklarda da kapalıdır.
     *
     * @var list<string>
     */
    private const AI_SEARCH_BOTS = [
        'OAI-SearchBot',
        'ChatGPT-User',
        'Claude-SearchBot',
        'Claude-User',
        'PerplexityBot',
        'Perplexity-User',
    ];

    public function __construct(
        private readonly PublicCatalogQuery $catalog,
        private readonly BlogPostRepository $blogPosts,
        private readonly NewsArticleRepository $newsArticles,
        private readonly SitePageRepository $sitePages,
        private readonly FeatureFlags $featureFlags,
        private readonly ContentSeoResolver $seo,
    ) {
    }

    /**
     * Optional `?kademe=ilkokul|ortaokul|lise` narrows the list to grades of that stage that already have published
     * content (a published subject with a published unit, as on the homepage). No parameter keeps the full list.
     * Any other value is a controlled 404 instead of silently showing the unfiltered catalog.
     */
    #[Route('/dersler', name: 'app_public_catalog', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $query = $request->query->all();
        if (!\array_key_exists('kademe', $query)) {
            return $this->page('public_catalog/index.html.twig', [
                'grades' => $this->visibleGrades($this->catalog->grades()),
                'sample_subjects' => $this->catalog->sampleSubjectNames(),
                'stage_label' => null,
            ], 'Dersleri keşfet', 'Yayımlanmış sınıf ve dersleri giriş yapmadan inceleyin.', 'app_public_catalog');
        }

        $stage = $query['kademe'];
        if (!\is_string($stage) || !isset(self::STAGE_LABELS[$stage])) {
            throw $this->createNotFoundException();
        }
        if ('lise' === $stage && !$this->highSchoolOpen()) {
            throw $this->createNotFoundException();
        }
        $withContent = $this->catalog->gradesWithContent();
        $grades = array_values(array_filter(
            $this->visibleGrades($this->catalog->grades()),
            static fn (PublicCatalogGradeCard $card): bool => GradeLevel::tryFrom($card->grade)?->stageKey() === $stage
                && isset($withContent[$card->grade]),
        ));
        $label = self::STAGE_LABELS[$stage];

        return $this->page('public_catalog/index.html.twig', [
            'grades' => $grades,
            'sample_subjects' => $this->catalog->sampleSubjectNames(),
            'stage_label' => $label,
        ], $label.' dersleri', $label.' kademesinde yayımlanmış sınıf ve dersleri giriş yapmadan inceleyin.', 'app_public_catalog');
    }

    #[Route('/dersler/{grade}', name: 'app_public_catalog_grade', methods: ['GET'], requirements: ['grade' => self::GRADE_PATTERN])]
    public function grade(string $grade): Response
    {
        $level = $this->level($grade);
        $subjects = $this->catalog->grade($level);
        if (null === $subjects) {
            throw $this->createNotFoundException();
        }

        return $this->page('public_catalog/grade.html.twig', [
            'grade' => $level->value,
            'grade_label' => $level->value.'. sınıf',
            'subjects' => $subjects,
            'grade_switcher' => array_keys($this->catalog->gradesWithContent()),
        ], $level->value.'. sınıf dersleri', $level->value.'. sınıf için yayımlanmış dersler.', 'app_public_catalog_grade', ['grade' => $level->value]);
    }

    #[Route('/dersler/{grade}/{subjectSlug}', name: 'app_public_catalog_subject', methods: ['GET'], requirements: ['grade' => self::GRADE_PATTERN, 'subjectSlug' => self::SLUG_PATTERN])]
    public function subject(string $grade, string $subjectSlug): Response
    {
        $level = $this->level($grade);
        $page = $this->catalog->subject($level, $subjectSlug);
        if (null === $page) {
            throw $this->createNotFoundException();
        }
        $description = $page->subject->description ?? $level->value.'. sınıf '.$page->subject->name.' dersinin yayımlanmış üniteleri.';
        $defaultTitle = $level->value.'. sınıf '.$page->subject->name;
        $resolved = $this->seo->resolve(
            $defaultTitle.' — Testlig',
            $this->summary($description),
            $defaultTitle,
            $this->summary($description),
            $page->subject->seoTitle,
            $page->subject->seoDescription,
            $page->subject->ogTitle,
            $page->subject->ogDescription,
        );

        return $this->render('public_catalog/subject.html.twig', [
            'grade' => $level->value,
            'grade_label' => $level->value.'. sınıf',
            'subject' => $page->subject,
            'units' => $page->units,
            'catalog_title' => $defaultTitle,
            'catalog_description' => $resolved->description,
            'meta_title' => $resolved->title,
            'og_title' => $resolved->ogTitle,
            'og_description' => $resolved->ogDescription,
            'canonical_url' => $this->generateUrl('app_public_catalog_subject', [
                'grade' => $level->value,
                'subjectSlug' => $page->subject->slug,
            ], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    #[Route('/dersler/{grade}/{subjectSlug}/{unitSlug}', name: 'app_public_catalog_unit', methods: ['GET'], requirements: ['grade' => self::GRADE_PATTERN, 'subjectSlug' => self::SLUG_PATTERN, 'unitSlug' => self::SLUG_PATTERN])]
    public function unit(string $grade, string $subjectSlug, string $unitSlug): Response
    {
        $level = $this->level($grade);
        $page = $this->catalog->unit($level, $subjectSlug, $unitSlug);
        if (null === $page) {
            throw $this->createNotFoundException();
        }
        $description = $page->unit->description ?? $page->subject->name.' dersinde '.$page->unit->name.' ünitesinin yayımlanmış konu adları.';

        return $this->page('public_catalog/unit.html.twig', [
            'grade' => $level->value,
            'grade_label' => $level->value.'. sınıf',
            'subject' => $page->subject,
            'unit' => $page->unit,
            'topics' => $page->topics,
        ], $page->subject->name.': '.$page->unit->name, $description, 'app_public_catalog_unit', [
            'grade' => $level->value,
            'subjectSlug' => $page->subject->slug,
            'unitSlug' => $page->unit->slug,
        ]);
    }

    #[Route('/sitemap.xml', name: 'app_public_sitemap', methods: ['GET'])]
    public function sitemap(): Response
    {
        $urls = [
            ['loc' => $this->generateUrl('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
            ['loc' => $this->generateUrl('app_legal_privacy', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
            ['loc' => $this->generateUrl('app_legal_terms', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
            ['loc' => $this->generateUrl('app_legal_cookies', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
            ['loc' => $this->generateUrl('app_legal_children', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
            ['loc' => $this->generateUrl('app_public_catalog', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
            ['loc' => $this->generateUrl('app_public_faq', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null],
        ];
        $blogOpen = $this->featureFlags->isEnabled(FeatureFlag::News);
        if ($blogOpen) {
            $urls[] = ['loc' => $this->generateUrl('app_news_index', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null];
            $urls[] = ['loc' => $this->generateUrl('app_blog_index', [], UrlGeneratorInterface::ABSOLUTE_URL), 'lastmod' => null];
        }
        foreach ($blogOpen ? $this->newsArticles->findPublishedSitemapEntries() : [] as $article) {
            $urls[] = [
                'loc' => $this->generateUrl('app_news_show', ['slug' => $article->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
                'lastmod' => $article->getPublishedAt()?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'),
            ];
        }
        foreach ($this->catalog->sitemapEntries() as $entry) {
            if (!$this->highSchoolOpen() && 1 === preg_match('#^/dersler/(9|10|11|12)(/|$)#', $entry->path)) {
                continue;
            }
            $urls[] = [
                'loc' => $this->absolute($entry->path),
                'lastmod' => $entry->lastModified?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'),
            ];
        }
        foreach ($blogOpen ? $this->blogPosts->findPublishedSitemapEntries() : [] as $post) {
            $urls[] = [
                'loc' => $this->generateUrl('app_blog_show', ['slug' => $post->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
                'lastmod' => ($post->getPublishedAt() ?? $post->getUpdatedAt())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'),
            ];
        }
        foreach ($this->sitePages->findPublishedSitemapEntries() as $sitePage) {
            $legalKey = LegalTextCatalog::keyForSlug($sitePage->getSlug());
            $legal = null !== $legalKey ? LegalTextCatalog::find($legalKey) : null;
            $urls[] = [
                'loc' => null !== $legal
                    ? $this->generateUrl($legal['route'], [], UrlGeneratorInterface::ABSOLUTE_URL)
                    : $this->generateUrl('app_public_page_show', ['slug' => $sitePage->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
                'lastmod' => ($sitePage->getPublishedAt() ?? $sitePage->getUpdatedAt())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'),
            ];
        }
        $response = new Response(PublicSitemapDocument::render($urls), Response::HTTP_OK, ['Content-Type' => 'application/xml; charset=UTF-8']);
        $this->discoveryHeaders($response);

        return $response;
    }

    #[Route('/robots.txt', name: 'app_robots', methods: ['GET'])]
    public function robots(): Response
    {
        $sitemap = $this->generateUrl('app_public_sitemap', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $generalRules = "Allow: /\n";
        foreach (self::ROBOTS_DISALLOWED_PATHS as $path) {
            $generalRules .= 'Disallow: '.$path."\n";
        }
        $body = "User-agent: *\n".$generalRules;
        foreach (self::AI_TRAINING_BOTS as $bot) {
            $body .= "\nUser-agent: ".$bot."\nDisallow: /\n";
        }
        foreach (self::AI_SEARCH_BOTS as $bot) {
            $body .= "\nUser-agent: ".$bot."\n".$generalRules;
        }
        $body .= "\nSitemap: ".$sitemap."\n";
        $response = new Response($body, Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $this->discoveryHeaders($response);

        return $response;
    }

    /**
     * @param array<string, mixed>      $parameters
     * @param array<string, string|int> $routeParameters
     */
    private function page(string $template, array $parameters, string $title, string $description, string $route, array $routeParameters = []): Response
    {
        $parameters['catalog_title'] = $title;
        $parameters['catalog_description'] = $this->summary($description);
        $parameters['canonical_url'] = $this->generateUrl($route, $routeParameters, UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->render($template, $parameters);
    }

    private function level(string $grade): GradeLevel
    {
        $level = GradeLevel::tryFrom((int) $grade);
        if (!$level instanceof GradeLevel || ($level->value >= 9 && !$this->highSchoolOpen())) {
            throw $this->createNotFoundException();
        }

        return $level;
    }

    private function highSchoolOpen(): bool
    {
        return $this->featureFlags->isEnabled(FeatureFlag::HighSchool);
    }

    /**
     * @param list<PublicCatalogGradeCard> $grades
     *
     * @return list<PublicCatalogGradeCard>
     */
    private function visibleGrades(array $grades): array
    {
        if ($this->highSchoolOpen()) {
            return $grades;
        }

        return array_values(array_filter($grades, static fn (PublicCatalogGradeCard $card): bool => $card->grade < 9));
    }

    private function summary(string $text): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($clean) <= 160) {
            return $clean;
        }

        return mb_substr($clean, 0, 157).'…';
    }

    private function absolute(string $path): string
    {
        $home = $this->generateUrl('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return rtrim($home, '/').$path;
    }

    private function discoveryHeaders(Response $response): void
    {
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
