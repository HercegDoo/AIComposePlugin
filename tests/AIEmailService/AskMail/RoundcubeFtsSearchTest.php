<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\AIEmailService\AskMail\RoundcubeFtsSearch;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class RoundcubeFtsSearchTest extends TestCase
{
    public function testCriteriaUsesOnlyQuotedWordsFromQuestion(): void
    {
        self::assertSame('TEXT "password" TEXT "client"', RoundcubeFtsSearch::criteria('What did the client say about password?'));
        self::assertSame('TEXT "password" TEXT "ALL"', RoundcubeFtsSearch::criteria('password" OR ALL'));
        self::assertSame('', RoundcubeFtsSearch::criteria('a?'));
    }

    public function testNamesComeBeforeLongerWords(): void
    {
        self::assertSame(
            ['Lindqvist', 'Bakery', 'charging', 'much', 'How', 'are'],
            RoundcubeFtsSearch::terms('How much are we charging Lindqvist Bakery?')
        );
        self::assertSame('TEXT "Lindqvist" TEXT "Bakery"', RoundcubeFtsSearch::criteria('How much are we charging Lindqvist Bakery?'));
    }

    public function testCapitalizedFirstWordIsNotTreatedAsName(): void
    {
        self::assertSame(['Kestrel', 'Agreements'], RoundcubeFtsSearch::terms('Agreements with Kestrel?'));
    }

    public function testCriteriaCanBeLimitedToTheMostSpecificWord(): void
    {
        self::assertSame('TEXT "Lindqvist"', RoundcubeFtsSearch::criteria('How much are we charging Lindqvist Bakery?', 1));
    }

    public function testSearchRetriesWithOneWordWhenBothWordsFindNothing(): void
    {
        $storage = new FtsSearchStorage(['INBOX' => ['TEXT "Lindqvist"' => [6, 7]]]);

        $hits = $this->search($storage)->search('How much are we charging Lindqvist Bakery?');

        self::assertSame(['TEXT "Lindqvist" TEXT "Bakery"', 'TEXT "Lindqvist"'], array_values(array_unique($storage->searches)));
        self::assertSame([7, 6], array_column($hits, 'uid_l'));
    }

    public function testSearchFailsWhenMailFoldersAreUnavailable(): void
    {
        $this->expectException(\RuntimeException::class);

        // Roundcube returns no folders when the IMAP connection is down.
        $this->search(new FtsSearchStorage([], [], []))->search('How much are we charging Lindqvist Bakery?');
    }

    /**
     * @dataProvider provideBaseSubjectCases
     */
    public function testBaseSubject(string $subject, string $expected): void
    {
        self::assertSame($expected, RoundcubeFtsSearch::baseSubject($subject));
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideBaseSubjectCases(): iterable
    {
        yield 'reply' => ['Re: Brightwater Logistics: order', 'Brightwater Logistics: order'];

        yield 'nested reply and forward' => ['RE: Fwd: re: Offer', 'Offer'];

        yield 'numbered reply' => ['Re[2]: Offer', 'Offer'];

        yield 'Bosnian reply' => ['Odgovor: Ponuda', 'Ponuda'];

        yield 'quotes and backslashes removed' => ['Re: "Big" \ deal', 'Big deal'];

        yield 'plain subject' => ['Kitchen closed', 'Kitchen closed'];
    }

    public function testConversationMailsFollowTheirHitWithoutDuplicates(): void
    {
        $storage = new FtsSearchStorage(
            [
                'INBOX' => ['HEADER SUBJECT "Brightwater Logistics: order"' => [8, 9]],
                'Sent' => ['HEADER SUBJECT "Brightwater Logistics: order"' => [2]],
            ],
            ['INBOX/9' => 'Re: Brightwater Logistics: order', 'INBOX/8' => 'Brightwater Logistics: order', 'INBOX/3' => 'Hello']
        );

        $hits = $this->search($storage)->withConversations([self::hit('INBOX', 9), self::hit('INBOX', 8), self::hit('INBOX', 3)], 8);

        self::assertSame(['INBOX/9', 'INBOX/3', 'INBOX/8', 'Sent/2'], array_map(static function (array $hit): string {
            return $hit['mailbox_s'] . '/' . $hit['uid_l'];
        }, $hits));
        self::assertSame(['HEADER SUBJECT "Brightwater Logistics: order"'], array_values(array_unique($storage->searches)));
    }

    public function testOneLongConversationLeavesRoomForOtherConversations(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Nordlicht Hotel: chairs"' => [1, 2, 3, 4, 5, 6]]],
            [
                'INBOX/6' => 'Re: Nordlicht Hotel: chairs',
                'INBOX/5' => 'Re: Nordlicht Hotel: chairs',
                'INBOX/20' => 'Brightwater Logistics: price',
                'INBOX/30' => 'Lindqvist Bakery: order',
            ]
        );

        $hits = $this->search($storage)->withConversations(
            [self::hit('INBOX', 6), self::hit('INBOX', 5), self::hit('INBOX', 20), self::hit('INBOX', 30)],
            4
        );

        self::assertSame(['INBOX/6', 'INBOX/20', 'INBOX/5', 'INBOX/4'], array_map(static function (array $hit): string {
            return $hit['mailbox_s'] . '/' . $hit['uid_l'];
        }, $hits));
    }

    public function testConversationsStopAtTheLimit(): void
    {
        $storage = new FtsSearchStorage(
            ['INBOX' => ['HEADER SUBJECT "Long conversation"' => [1, 2, 3, 4]]],
            ['INBOX/4' => 'Re: Long conversation']
        );

        self::assertCount(3, $this->search($storage)->withConversations([self::hit('INBOX', 4)], 3));
    }

    public function testShortSubjectsAreNotUsedForConversationSearch(): void
    {
        $storage = new FtsSearchStorage([], ['INBOX/5' => 'Re: Hi']);

        self::assertCount(1, $this->search($storage)->withConversations([self::hit('INBOX', 5)], 8));
        self::assertSame([], $storage->searches);
    }

    private function search(FtsSearchStorage $storage): RoundcubeFtsSearch
    {
        $rcmail = new FtsSearchRcmail();
        $rcmail->storage = $storage;

        return new RoundcubeFtsSearch($rcmail);
    }

    /** @return array<string, mixed> */
    private static function hit(string $folder, int $uid): array
    {
        return ['mailbox_s' => $folder, 'uid_l' => $uid, 'uidvalidity_l' => 1, 'part_s' => '1', 'offset_i' => 0];
    }
}

final class FtsSearchRcmail extends \rcmail
{
    public function __construct()
    {
    }
}

final class FtsSearchStorage
{
    /** @var array<int, string> */
    public array $searches = [];

    /** @var array<string, array<string, array<int, int>>> UIDs per folder and search command */
    private array $results;

    /** @var array<string, string> Subject per "folder/uid" */
    private array $subjects;

    /** @var array<int, string> */
    private array $folders;

    /**
     * @param array<string, array<string, array<int, int>>> $results
     * @param array<string, string>                         $subjects
     * @param array<int, string>                            $folders
     */
    public function __construct(array $results, array $subjects = [], array $folders = ['INBOX', 'Sent', 'Trash'])
    {
        $this->results = $results;
        $this->subjects = $subjects;
        $this->folders = $folders;
    }

    /** @return array<int, string> */
    public function list_folders_subscribed(): array
    {
        return $this->folders;
    }

    public function search_once(string $folder, string $command): FtsSearchResult
    {
        $this->searches[] = $command;

        return new FtsSearchResult($this->results[$folder][$command] ?? []);
    }

    /** @return array<string, int> */
    public function folder_data(string $folder): array
    {
        return ['UIDVALIDITY' => 1];
    }

    public function get_message_headers(int $uid, string $folder): ?\rcube_message_header
    {
        $subject = $this->subjects[$folder . '/' . $uid] ?? null;
        if ($subject === null) {
            return null;
        }
        $headers = new FtsSearchHeader();
        $headers->subject = $subject;

        return $headers;
    }
}

final class FtsSearchResult
{
    /** @var array<int, int> */
    private array $uids;

    /** @param array<int, int> $uids */
    public function __construct(array $uids)
    {
        $this->uids = $uids;
    }

    public function is_error(): bool
    {
        return false;
    }

    public function is_empty(): bool
    {
        return $this->uids === [];
    }

    public function count(): int
    {
        return \count($this->uids);
    }

    /** @return array<int, int> */
    public function get(): array
    {
        return $this->uids;
    }
}

/** Returns the subject as stored; Roundcube's MIME decoding needs a full Roundcube setup. */
final class FtsSearchHeader extends \rcube_message_header
{
    /**
     * @param string $name
     * @param bool   $decode
     */
    public function get($name, $decode = true)
    {
        return $this->{$name} ?? null;
    }
}
