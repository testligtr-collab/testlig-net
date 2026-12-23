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
}
