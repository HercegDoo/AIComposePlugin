<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\Actions\Mail\AskMailAction;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class AskMailActionTest extends TestCase
{
    public function testOllamaGetsFewerSourcesThanHostedProviders(): void
    {
        self::assertSame(8, AskMailAction::sourceLimit('Ollama'));
        self::assertSame(20, AskMailAction::sourceLimit('OpenAI'));
        self::assertSame(20, AskMailAction::sourceLimit('Gemini'));
        self::assertSame(20, AskMailAction::sourceLimit(null));
    }
}
