<?php

declare(strict_types=1);

namespace App\Tests\Interactive;

use App\Exception\LearningContentException;
use App\Interactive\InteractiveEngineCatalog;
use App\Interactive\InteractivePlayRenderer;
use App\LearningContent\Content\LearningContentDocument;
use App\LearningContent\Content\LearningContentDocumentValidator;
use PHPUnit\Framework\TestCase;

final class InteractiveDocumentTest extends TestCase
{
    private LearningContentDocumentValidator $validator;
    private InteractivePlayRenderer $renderer;

    protected function setUp(): void
    {
        $catalog = new InteractiveEngineCatalog(\dirname(__DIR__, 2));
        $this->validator = new LearningContentDocumentValidator($catalog);
        $this->renderer = new InteractivePlayRenderer($catalog);
    }

    public function testValidGameAndSimulationDocumentsPass(): void
    {
        $this->validator->validate(LearningContentDocument::fromArray([
            'engine' => 'game:balon',
            'data' => ['title' => 'Balon', 'rounds' => 3],
        ]));
        $this->validator->validate(LearningContentDocument::fromArray([
            'engine' => 'sim:kesir-pizza',
            'task' => null,
        ]));
        $this->validator->validate(LearningContentDocument::fromArray([
            'engine' => 'sim:kesir-pizza',
            'task' => ['key' => 's3-kesir-0', 'q' => 'Hangisi büyük?', 'a' => ['1/2']],
        ]));
        $this->addToAssertionCount(1);
    }

    public function testUnknownEngineAndOversizedPayloadAreRejected(): void
    {
        try {
            $this->validator->validate(LearningContentDocument::fromArray([
                'engine' => 'game:olmayan',
                'data' => ['title' => 'Yok'],
            ]));
            self::fail('unknown engine');
        } catch (LearningContentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        $big = str_repeat('a', 70000);
        try {
            $this->validator->validate(LearningContentDocument::fromArray([
                'engine' => 'game:balon',
                'data' => ['title' => $big],
            ]));
            self::fail('oversized payload');
        } catch (LearningContentException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
    }

    public function testGameInjectionEscapesClosingScriptAndKeepsPayload(): void
    {
        $html = $this->renderer->render(LearningContentDocument::fromArray([
            'engine' => 'game:balon',
            'data' => ['title' => 'Kapanış </script><script>alert(1)</script>'],
        ]));

        self::assertStringContainsString('id="testlig-game-data"', $html);
        self::assertStringContainsString('Kapanış <\/script>', $html);
        self::assertStringNotContainsString('</script><script>alert(1)</script>', $html);
    }

    public function testMultiStepSimulationTaskIsInjectedWithAllSteps(): void
    {
        $file = \dirname(__DIR__, 2).'/resources/interactive/catalog/icerik/simgorev/sinif-1/m1-saat.json';
        $payload = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['gorev']['steps']);
        self::assertCount(3, $payload['gorev']['steps']);

        $document = LearningContentDocument::fromArray([
            'engine' => 'sim:'.$payload['simulasyon'],
            'task' => $payload['gorev'],
        ]);
        $this->validator->validate($document);
        $html = $this->renderer->render($document, 1);

        self::assertStringContainsString('"steps":[', $html);
        self::assertStringContainsString('Saati yarım saat ilerlet', $html);
        self::assertStringContainsString('var S=list(c.steps)', $html);
        self::assertSame(1, substr_count($html, 'class="tl-task"') + substr_count($html, "b.className='tl-task'"));
    }

    public function testEveryCatalogTaskHasAnAnswerForEachStep(): void
    {
        $root = \dirname(__DIR__, 2).'/resources/interactive/catalog/icerik/simgorev';
        $files = glob($root.'/sinif-*/*.json') ?: [];
        self::assertCount(369, $files);
        $multi = 0;
        foreach ($files as $file) {
            $payload = json_decode((string) file_get_contents($file), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($payload, basename($file));
            $task = $payload['gorev'];
            $steps = \is_array($task['steps'] ?? null) ? $task['steps'] : [];
            if ([] === $steps) {
                self::assertNotEmpty($task['a'] ?? [], basename($file));
                continue;
            }
            ++$multi;
            foreach ($steps as $i => $step) {
                self::assertNotSame('', (string) ($step['q'] ?? ''), basename($file).' adım '.$i);
                self::assertNotEmpty($step['a'] ?? [], basename($file).' adım '.$i);
            }
        }
        self::assertSame(44, $multi);
    }
}
