<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Tests\AIEmailService\AskMail;

use HercegDoo\AIComposePlugin\AIEmailService\AskMail\SourceResolver;
use HercegDoo\AIComposePlugin\TestSupport\ReflectionHelper;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class SourceResolverTest extends TestCase
{
    use ReflectionHelper;

    public function testValidHitUsesLiveMessageDataInsteadOfIndexedContent(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $loaded = [];
        $resolver = $this->resolver($storage, function (string $uid, string $folder) use (&$loaded): \rcube_message {
            $loaded[] = [$uid, $folder];

            return $this->message('Live subject', 'Live body text from IMAP.');
        });

        $sources = $resolver->resolve([$this->hit(['excerpt' => 'Forged indexed text', 'subject' => 'Forged subject'])]);

        self::assertSame([['42', 'INBOX']], $loaded);
        self::assertSame([[
            'number' => 1,
            'subject' => 'Live subject',
            'from' => 'Mira Lindqvist <mira@example.com>',
            'date' => 'Mon, 1 Dec 2026 10:00:00 +0000',
            'mailbox' => 'INBOX',
            'uid' => '42',
            'filename' => '',
            'excerpt' => 'Live body text from IMAP.',
        ]], $sources);
    }

    public function testOfficeAttachmentIsSkippedWhenTikaUrlIsEmpty(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (): \rcube_message {
            $message = $this->message('Quote', 'Binary PDF bytes');
            $message->mime_parts['2'] = (object) ['mimetype' => 'application/pdf', 'filename' => 'quote.pdf'];

            return $message;
        });

        self::assertSame([], $resolver->resolve([$this->hit(['part_s' => '2'])]));
        self::assertCount(1, $resolver->resolve([$this->hit(['part_s' => '1'])]));
    }

    public function testResolveStopsAtTheGivenLimit(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (): \rcube_message {
            return $this->message('Subject', 'Body text.');
        });
        $hits = array_map(function (int $uid): array {
            return $this->hit(['uid_l' => $uid]);
        }, range(1, 10));

        self::assertCount(5, $resolver->resolve($hits));
        self::assertCount(8, $resolver->resolve($hits, '', 8));
    }

    public function testDigitOnlyStringUidIsAccepted(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (): \rcube_message {
            return $this->message('Subject', 'Body');
        });

        $sources = $resolver->resolve([$this->hit(['uid_l' => '42'])]);

        self::assertCount(1, $sources);
        self::assertSame('42', $sources[0]['uid']);
    }

    public function testUidValidityMismatchRejectsHitBeforeLoadingMessage(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 8]);
        $calls = 0;
        $resolver = $this->resolver($storage, function () use (&$calls): \rcube_message {
            ++$calls;

            return $this->message('Subject', 'Body');
        });

        self::assertSame([], $resolver->resolve([$this->hit()]));
        self::assertSame(0, $calls);
        self::assertSame(['INBOX'], $storage->folderDataCalls);
    }

    /**
     * @dataProvider provideInvalidUidIsRejectedBeforeTouchingStorageCases
     */
    public function testInvalidUidIsRejectedBeforeTouchingStorage($uid): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $calls = 0;
        $resolver = $this->resolver($storage, function () use (&$calls): \rcube_message {
            ++$calls;

            return $this->message('Subject', 'Body');
        });

        self::assertSame([], $resolver->resolve([$this->hit(['uid_l' => $uid])]));
        self::assertSame(0, $calls);
        self::assertSame([], $storage->folderDataCalls);
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function provideInvalidUidIsRejectedBeforeTouchingStorageCases(): iterable
    {
        return [
            'decimal string' => ['1.5'],
            'scientific notation' => ['1e3'],
            'leading space' => [' 5'],
            'trailing space' => ['5 '],
            'zero string' => ['0'],
            'zero integer' => [0],
            'negative integer' => [-3],
            'negative string' => ['-3'],
            'float' => [5.0],
            'above 32-bit range' => [4294967296],
            'above 32-bit range string' => ['4294967296'],
            'largest 10-digit string' => ['9999999999'],
            'eleven digits' => ['42949672950'],
            'zero padded beyond ten characters' => ['00000000042'],
            'all zeros' => ['0000000000'],
            'uid with folder suffix' => ['42-INBOX'],
            'uid with nested part' => ['42.1'],
            'empty string' => [''],
            'missing' => [null],
            'boolean' => [true],
            'array' => [[5]],
        ];
    }

    /**
     * @dataProvider provideLargestValidUidIsAcceptedCases
     *
     * @param int|string $uid
     */
    public function testLargestValidUidIsAccepted($uid): void
    {
        if (\PHP_INT_SIZE < 8) {
            self::markTestSkipped('UIDs above PHP_INT_MAX are rejected on 32-bit PHP.');
        }
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $loaded = [];
        $resolver = $this->resolver($storage, function (string $loadedUid, string $folder) use (&$loaded): \rcube_message {
            $loaded[] = [$loadedUid, $folder];

            return $this->message('Subject', 'Body');
        });

        $sources = $resolver->resolve([$this->hit(['uid_l' => $uid])]);

        self::assertSame([['4294967295', 'INBOX']], $loaded);
        self::assertCount(1, $sources);
        self::assertSame('4294967295', $sources[0]['uid']);
    }

    /** @return iterable<string, array{0: int|string}> */
    public static function provideLargestValidUidIsAcceptedCases(): iterable
    {
        return [
            'integer' => [4294967295],
            'string' => ['4294967295'],
        ];
    }

    public function testZeroPaddedUidIsNormalized(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $loaded = [];
        $resolver = $this->resolver($storage, function (string $uid, string $folder) use (&$loaded): \rcube_message {
            $loaded[] = [$uid, $folder];

            return $this->message('Subject', 'Body');
        });

        $sources = $resolver->resolve([$this->hit(['uid_l' => '00042'])]);

        self::assertSame([['42', 'INBOX']], $loaded);
        self::assertCount(1, $sources);
        self::assertSame('42', $sources[0]['uid']);
    }

    /**
     * Runs the same digit-string comparison with the 32-bit PHP_INT_MAX limit, which
     * cannot be reached through the public interface on 64-bit PHP.
     *
     * @dataProvider provideUidBoundIsComparedBeforeIntegerConversionCases
     *
     * @param int|string $value
     */
    public function testUidBoundIsComparedBeforeIntegerConversion($value, ?int $expected): void
    {
        $bounded = self::getPrivateMethodInvoker(SourceResolver::class, 'boundedPositiveInt');

        self::assertSame($expected, $bounded($value, 2147483647));
    }

    /** @return iterable<string, array{0: int|string, 1: null|int}> */
    public static function provideUidBoundIsComparedBeforeIntegerConversionCases(): iterable
    {
        return [
            'limit as string' => ['2147483647', 2147483647],
            'limit as integer' => [2147483647, 2147483647],
            'zero padded below limit' => ['0000000042', 42],
            'one above limit' => ['2147483648', null],
            'largest IMAP UID' => ['4294967295', null],
            'same length, larger digits' => ['9999999999', null],
            'zero padded limit beyond ten characters' => ['02147483647', null],
        ];
    }

    /**
     * @dataProvider provideInvalidHitUidValidityIsRejectedBeforeLoadingMessageCases
     *
     * @phpstan-param mixed $validity
     */
    public function testInvalidHitUidValidityIsRejectedBeforeLoadingMessage(bool $present, $validity): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $calls = 0;
        $resolver = $this->resolver($storage, function () use (&$calls): \rcube_message {
            ++$calls;

            return $this->message('Subject', 'Body');
        });
        $hit = $this->hit(['uidvalidity_l' => $validity]);
        if (!$present) {
            unset($hit['uidvalidity_l']);
        }

        self::assertSame([], $resolver->resolve([$hit]));
        self::assertSame(0, $calls);
    }

    /** @return iterable<string, array{0: bool, 1: mixed}> */
    public static function provideInvalidHitUidValidityIsRejectedBeforeLoadingMessageCases(): iterable
    {
        return [
            'missing' => [false, null],
            'null' => [true, null],
            'non-numeric string' => [true, 'abc'],
            'empty string' => [true, ''],
            'array' => [true, [7]],
            'boolean' => [true, true],
            'different value' => [true, '8'],
        ];
    }

    public function testNumericStringHitUidValidityIsAccepted(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (): \rcube_message {
            return $this->message('Subject', 'Body');
        });

        self::assertCount(1, $resolver->resolve([$this->hit(['uidvalidity_l' => '7'])]));
    }

    /**
     * @dataProvider provideInvalidServerUidValidityRejectsHitCases
     *
     * @param array<string, mixed> $validities
     * @param array<int, string>   $failedSelects
     */
    public function testInvalidServerUidValidityRejectsHit(array $validities, array $failedSelects): void
    {
        $storage = new SourceResolverStorage($validities, $failedSelects);
        $calls = 0;
        $resolver = $this->resolver($storage, function () use (&$calls): \rcube_message {
            ++$calls;

            return $this->message('Subject', 'Body');
        });

        self::assertSame([], $resolver->resolve([$this->hit()]));
        self::assertSame(0, $calls);
        self::assertSame(['INBOX'], $storage->folderDataCalls);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: array<int, string>}> */
    public static function provideInvalidServerUidValidityRejectsHitCases(): iterable
    {
        return [
            'missing folder data' => [[], []],
            'failed SELECT returns null' => [['INBOX' => 7], ['INBOX']],
            'zero' => [['INBOX' => 0], []],
            'negative' => [['INBOX' => -1], []],
            'non-numeric' => [['INBOX' => 'abc'], []],
            'null' => [['INBOX' => null], []],
        ];
    }

    public function testServerUidValidityIsLookedUpOncePerFolder(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (): \rcube_message {
            return $this->message('Subject', 'Body');
        });

        $sources = $resolver->resolve([$this->hit(['uid_l' => 1]), $this->hit(['id' => 'chunk-2', 'uid_l' => 2])]);

        self::assertCount(2, $sources);
        self::assertSame(['INBOX'], $storage->folderDataCalls);
    }

    public function testFolderDataExceptionSkipsOnlyThatFolder(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7], [], new \RuntimeException('NO [SERVERBUG]'));
        $loaded = [];
        $resolver = $this->resolver($storage, function (string $uid, string $folder) use (&$loaded): \rcube_message {
            $loaded[] = [$uid, $folder];

            return $this->message('Inbox message', 'Inbox body');
        });

        $sources = $resolver->resolve([
            $this->hit(['mailbox_s' => 'Broken']),
            $this->hit(['id' => 'chunk-2', 'uid_l' => 43]),
        ]);

        self::assertSame([['43', 'INBOX']], $loaded);
        self::assertCount(1, $sources);
        self::assertSame(1, $sources[0]['number']);
        self::assertSame('INBOX', $sources[0]['mailbox']);
        self::assertSame(['Broken', 'INBOX'], $storage->folderDataCalls);
    }

    public function testMissingMessageProducesNoSource(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (): \rcube_message {
            $message = $this->message('Subject', 'Body');
            $message->headers = null;

            return $message;
        });

        self::assertSame([], $resolver->resolve([$this->hit()]));
    }

    public function testFactoryReturningNonMessageProducesNoSource(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, static function () {
            return null;
        });

        self::assertSame([], $resolver->resolve([$this->hit()]));
    }

    public function testExceptionForOneHitDoesNotBlockNextValidHit(): void
    {
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $resolver = $this->resolver($storage, function (string $uid): \rcube_message {
            if ($uid === '1') {
                throw new \RuntimeException('Message was expunged');
            }

            return $this->message('Second message', 'Second body');
        });

        $sources = $resolver->resolve([$this->hit(['uid_l' => 1]), $this->hit(['id' => 'chunk-2', 'uid_l' => 2])]);

        self::assertCount(1, $sources);
        self::assertSame(1, $sources[0]['number']);
        self::assertSame('2', $sources[0]['uid']);
        self::assertSame('Second body', $sources[0]['excerpt']);
    }

    public function testDefaultFactoryLoadsRoundcubeMessageThroughSignedInStorage(): void
    {
        $instance = new \ReflectionProperty(\rcube::class, 'instance');
        $instance->setAccessible(true);
        $original = $instance->getValue();
        $storage = new SourceResolverStorage(['INBOX' => 7]);
        $rcmail = new SourceResolverRcmail();
        $rcmail->storage = $storage;
        $instance->setValue($rcmail);

        try {
            // Same four-argument call shape used by AskMailAction.
            $resolver = new SourceResolver($rcmail, '', 31457280, 20971520);

            self::assertSame([], $resolver->resolve([$this->hit()]));
            self::assertSame(['INBOX'], $storage->setFolderCalls);
            self::assertSame(['42'], $storage->getMessageCalls);
        } finally {
            $instance->setValue($original);
        }
    }

    private function resolver(SourceResolverStorage $storage, callable $factory): SourceResolver
    {
        $rcmail = new SourceResolverRcmail();
        $rcmail->storage = $storage;

        return new SourceResolver($rcmail, '', 31457280, 20971520, $factory);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function hit(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'chunk-1',
            'mailbox_s' => 'INBOX',
            'uid_l' => 42,
            'uidvalidity_l' => 7,
            'part_s' => '1',
            'offset_i' => 0,
        ];
    }

    private function message(string $subject, string $body): \rcube_message
    {
        $message = $this->getMockBuilder(\rcube_message::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get_part_body', 'get_header'])
            ->getMock()
        ;
        $message->headers = new \stdClass();
        $message->subject = $subject;
        $message->mime_parts = ['1' => (object) ['mimetype' => 'text/plain']];
        $message->method('get_part_body')->willReturn($body);
        $message->method('get_header')->willReturnCallback(static function (string $name): string {
            return $name === 'from' ? 'Mira Lindqvist <mira@example.com>' : 'Mon, 1 Dec 2026 10:00:00 +0000';
        });

        return $message;
    }
}

final class SourceResolverRcmail extends \rcmail
{
    public function __construct()
    {
    }
}

final class SourceResolverStorage
{
    /** @var array<int, string> */
    public array $folderDataCalls = [];

    /** @var array<int, string> */
    public array $setFolderCalls = [];

    /** @var array<int, string> */
    public array $getMessageCalls = [];

    /** @var array<string, mixed> Raw UIDVALIDITY per folder; folders not listed return no data */
    private array $validities;

    /** @var array<int, string> Folders whose SELECT fails, for which Roundcube returns null */
    private array $failedSelects;

    /** Thrown for the folder named "Broken". */
    private ?\Throwable $folderDataError;

    private string $folder = 'INBOX';

    /**
     * @param array<string, mixed> $validities
     * @param array<int, string>   $failedSelects
     */
    public function __construct(array $validities, array $failedSelects = [], ?\Throwable $folderDataError = null)
    {
        $this->validities = $validities;
        $this->failedSelects = $failedSelects;
        $this->folderDataError = $folderDataError;
    }

    /** @return null|array<string, mixed> */
    public function folder_data(string $folder): ?array
    {
        $this->folderDataCalls[] = $folder;
        if ($this->folderDataError !== null && $folder === 'Broken') {
            throw $this->folderDataError;
        }
        if (\in_array($folder, $this->failedSelects, true)) {
            return null;
        }

        return \array_key_exists($folder, $this->validities) ? ['UIDVALIDITY' => $this->validities[$folder]] : [];
    }

    public function get_folder(): string
    {
        return $this->folder;
    }

    public function set_folder(string $folder): void
    {
        $this->setFolderCalls[] = $folder;
        $this->folder = $folder;
    }

    /** @param array<string, mixed> $options */
    public function set_options(array $options): void
    {
    }

    /** @param int|string $uid */
    public function get_message($uid): ?object
    {
        $this->getMessageCalls[] = (string) $uid;

        return null;
    }
}
