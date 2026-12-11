<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\AIEmailService\AskMail\SearchGateway;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class SearchGatewayTest extends TestCase
{
    public function testMessageFoundByBothSearchesRanksFirst(): void
    {
        $semantic = [self::chunk('INBOX', 3), self::chunk('INBOX', 5), self::chunk('INBOX', 7, 1800)];
        $fullText = [self::fullText('INBOX', 7)];

        $hits = SearchGateway::fuse($semantic, $fullText);

        self::assertSame([7, 3, 5], array_column($hits, 'uid_l'));
    }

    public function testFusedMessageKeepsItsSemanticChunk(): void
    {
        $hits = SearchGateway::fuse([self::chunk('Sent', 1, 1800)], [self::fullText('Sent', 1)]);

        self::assertCount(1, $hits);
        self::assertSame(1800, $hits[0]['offset_i']);
        self::assertArrayNotHasKey('fts', $hits[0]);
    }

    public function testFullTextOnlyHitKeepsFullTextMarker(): void
    {
        $hits = SearchGateway::fuse([], [self::fullText('INBOX', 6)]);

        self::assertCount(1, $hits);
        self::assertTrue($hits[0]['fts']);
    }

    public function testSameUidInDifferentFoldersStaysSeparate(): void
    {
        $hits = SearchGateway::fuse([self::chunk('INBOX', 1)], [self::fullText('Sent', 1)]);

        self::assertSame(['INBOX', 'Sent'], array_column($hits, 'mailbox_s'));
    }

    public function testSecondChunkOfSameMessageAddsToItsRank(): void
    {
        $hits = SearchGateway::fuse([self::chunk('INBOX', 2), self::chunk('INBOX', 9), self::chunk('INBOX', 9, 1620)], []);

        self::assertSame([9, 2], array_column($hits, 'uid_l'));
        self::assertSame(0, $hits[0]['offset_i']);
    }

    public function testIncompleteHitsAreIgnored(): void
    {
        $broken = self::chunk('INBOX', 4);
        unset($broken['uidvalidity_l']);

        self::assertSame([], SearchGateway::fuse([$broken], []));
    }

    public function testResultIsLimitedToThirtyMessages(): void
    {
        $semantic = array_map(static function (int $uid): array {
            return self::chunk('INBOX', $uid);
        }, range(1, 40));

        self::assertCount(30, SearchGateway::fuse($semantic, []));
    }

    public function testOnlySemanticHitsReachingMinimumScoreAreRelevant(): void
    {
        $hits = [
            ['uid_l' => 1, 'score' => 0.76],
            ['uid_l' => 2, 'score' => 0.7],
            ['uid_l' => 3, 'score' => 0.69],
            ['uid_l' => 4],
            ['uid_l' => 5, 'score' => '0.9'],
        ];

        self::assertSame([1, 2, 3], array_column(SearchGateway::relevant($hits, 0.7), 'uid_l'));
    }

    public function testCloseHitsCountOnlyWithinTheMarginBelowTheMinimumScore(): void
    {
        $hits = [
            ['uid_l' => 1, 'score' => 0.718],
            ['uid_l' => 2, 'score' => 0.67],
            ['uid_l' => 3, 'score' => 0.669],
        ];

        self::assertSame([1, 2], array_column(SearchGateway::relevant($hits, SearchGateway::DEFAULT_MIN_SCORE), 'uid_l'));
    }

    public function testCloseHitsDoNotCountWithoutAHitReachingTheMinimumScore(): void
    {
        self::assertSame([], SearchGateway::relevant([['uid_l' => 1, 'score' => 0.69], ['uid_l' => 2, 'score' => 0.68]], 0.7));
    }

    public function testNoSemanticHitIsRelevantWhenAllScoresAreLow(): void
    {
        self::assertSame([], SearchGateway::relevant([['uid_l' => 1, 'score' => 0.69]], SearchGateway::DEFAULT_MIN_SCORE));
    }

    /**
     * @dataProvider provideIsConfiguredCases
     *
     * @param array<string, mixed> $config
     */
    public function testIsConfigured(array $config, bool $expected): void
    {
        self::assertSame($expected, SearchGateway::isConfigured($config));
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function provideIsConfiguredCases(): iterable
    {
        $valid = ['solrUrl' => 'http://solr:8983/solr/mail', 'ollamaUrl' => 'http://ollama:11434'];

        yield 'valid with default model' => [$valid, true];

        yield 'empty Solr URL' => [['solrUrl' => ''] + $valid, false];

        yield 'missing Ollama URL' => [['solrUrl' => $valid['solrUrl']], false];

        yield 'unsupported scheme' => [['ollamaUrl' => 'file:///tmp/ollama'] + $valid, false];

        yield 'empty embedding model' => [$valid + ['embeddingModel' => ''], false];

        yield 'non-string URL' => [['solrUrl' => ['http://solr']] + $valid, false];

        yield 'empty configuration' => [[], false];
    }

    public function testKeywordHitsAreUsedWhenVectorSearchIsDown(): void
    {
        $result = self::offlineGateway()->search(1, 'Lindqvist price', static fn (): array => [self::fullText('INBOX', 6)]);

        self::assertSame('lexical', $result['mode']);
        self::assertSame([6], array_column($result['hits'], 'uid_l'));
    }

    public function testSearchIsUnavailableWhenBothSearchesFail(): void
    {
        $result = self::offlineGateway()->search(1, 'Lindqvist price', static function (): array {
            throw new \RuntimeException('Mail search failed');
        });

        self::assertSame(['hits' => [], 'mode' => 'unavailable'], $result);
    }

    public function testNoKeywordHitsWithVectorSearchDownIsStillEmpty(): void
    {
        $result = self::offlineGateway()->search(1, 'Lindqvist price', static fn (): array => []);

        self::assertSame(['hits' => [], 'mode' => 'empty'], $result);
    }

    public function testConstructorRejectsMissingConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SearchGateway(['solrUrl' => '']);
    }

    /** Solr and Ollama on a closed local port: every vector search request fails at once. */
    private static function offlineGateway(): SearchGateway
    {
        return new SearchGateway(['solrUrl' => 'http://127.0.0.1:9/solr/core', 'ollamaUrl' => 'http://127.0.0.1:9']);
    }

    /** @return array<string, mixed> */
    private static function chunk(string $mailbox, int $uid, int $offset = 0): array
    {
        return [
            'id' => $mailbox . '-' . $uid . '-' . $offset,
            'mailbox_s' => $mailbox,
            'uid_l' => $uid,
            'uidvalidity_l' => 1796102852,
            'part_s' => '1',
            'offset_i' => $offset,
        ];
    }

    /** @return array<string, mixed> */
    private static function fullText(string $mailbox, int $uid): array
    {
        return [
            'id' => 'fts:' . $mailbox . $uid,
            'mailbox_s' => $mailbox,
            'uid_l' => $uid,
            'uidvalidity_l' => 1796102852,
            'part_s' => '1',
            'offset_i' => 0,
            'fts' => true,
        ];
    }
}
