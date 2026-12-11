<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\AIEmailService\AskMail;

final class RoundcubeFtsSearch
{
    private \rcmail $rcmail;

    public function __construct(\rcmail $rcmail)
    {
        $this->rcmail = $rcmail;
    }

    /**
     * @throws \RuntimeException when the IMAP server could not be searched
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $question): array
    {
        $results = $this->searchFolders(self::criteria($question), 10, 'fts');
        if ($results === [] && \count(self::terms($question)) > 1) {
            // Two words must both appear; retry with the most specific one alone.
            $results = $this->searchFolders(self::criteria($question, 1), 10, 'fts');
        }

        return \array_slice($results, 0, 40);
    }

    /**
     * Adds the other mails of each hit's conversation (same subject without Re:/Fwd:)
     * after it, so a short reply such as "That date works for us" reaches the answer
     * model together with the mail it answers. First, up to half of the slots go to the
     * best hit of each separate conversation, so one long conversation cannot take every
     * slot from a question about several customers or deals.
     *
     * @param array<int, array<string, mixed>> $hits
     *
     * @return array<int, array<string, mixed>>
     */
    public function withConversations(array $hits, int $limit): array
    {
        $started = microtime(true);
        $result = [];
        $seen = [];
        $subjects = [];
        $covered = [];
        $coverage = max(1, intdiv($limit, 2));
        foreach ($hits as $hit) {
            if (\count($result) >= $coverage) {
                break;
            }
            $key = self::hitKey($hit);
            if ($key === null || isset($seen[$key])) {
                continue;
            }
            $subject = $this->hitSubject($hit, $key, $subjects);
            // Mails with a short or unreadable subject each count as their own conversation.
            $conversation = mb_strlen($subject, 'UTF-8') < 8 ? $key : mb_strtolower($subject, 'UTF-8');
            if (isset($covered[$conversation])) {
                continue;
            }
            $covered[$conversation] = true;
            $seen[$key] = true;
            $result[] = $hit;
        }
        $searched = [];
        foreach ($hits as $hit) {
            if (\count($result) >= $limit || microtime(true) - $started > 10) {
                break;
            }
            $key = self::hitKey($hit);
            if ($key === null) {
                continue;
            }
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $hit;
            }
            $subject = $this->hitSubject($hit, $key, $subjects);
            if (mb_strlen($subject, 'UTF-8') < 8 || isset($searched[$subject])) {
                continue;
            }
            $searched[$subject] = true;
            try {
                $siblings = $this->searchFolders('HEADER SUBJECT "' . $subject . '"', 10, 'thread');
            } catch (\RuntimeException $error) {
                // The hits found so far still reach the answer model.
                $siblings = [];
            }
            foreach ($siblings as $sibling) {
                $siblingKey = $sibling['mailbox_s'] . "\0" . $sibling['uid_l'];
                if (\count($result) >= $limit) {
                    break;
                }
                if (!isset($seen[$siblingKey])) {
                    $seen[$siblingKey] = true;
                    $result[] = $sibling;
                }
            }
        }

        return $result;
    }

    /**
     * Removes reply and forward prefixes and characters that cannot appear inside an
     * IMAP quoted string, so the result can be used in a HEADER SUBJECT search.
     */
    public static function baseSubject(string $subject): string
    {
        $subject = (string) preg_replace('/["\\\\\x00-\x1F\x7F]+/u', ' ', $subject);
        $subject = (string) preg_replace('/^(?:\s*(?:re|fwd?|aw|wg|sv|odg|odgovor)\s*(?:\[\d+\])?\s*:\s*)+/iu', '', $subject);

        return trim((string) preg_replace('/\s+/u', ' ', $subject));
    }

    public static function criteria(string $question, int $limit = 2): string
    {
        $terms = \array_slice(self::terms($question), 0, $limit);
        if ($terms === []) {
            return '';
        }

        return implode(' ', array_map(static function (string $term): string {
            return 'TEXT "' . $term . '"';
        }, $terms));
    }

    /**
     * Search words from the question, most specific first: names (capitalized words
     * after the first word) before other words, then longer words before shorter ones.
     *
     * @return array<int, string>
     */
    public static function terms(string $question): array
    {
        preg_match_all('/[\pL\pN]{3,}/u', $question, $matches);
        $stopwords = ['what', 'when', 'where', 'which', 'does', 'did', 'have', 'with', 'about',
            'koji', 'koja', 'kada', 'gdje', 'koliko', 'imam', 'samo', 'bilo', 'poruka', 'mail'];
        $terms = [];
        foreach ($matches[0] as $index => $term) {
            $lower = mb_strtolower($term, 'UTF-8');
            if (!\in_array($lower, $stopwords, true) && !isset($terms[$lower])) {
                $isName = $index > 0 && preg_match('/^\p{Lu}\p{Ll}/u', $term) === 1;
                $terms[$lower] = ['term' => $term, 'name' => $isName, 'length' => mb_strlen($term, 'UTF-8')];
            }
        }
        uasort($terms, static function (array $left, array $right): int {
            return [$right['name'], $right['length']] <=> [$left['name'], $left['length']];
        });

        return array_values(array_column($terms, 'term'));
    }

    /**
     * Runs one IMAP search in every subscribed folder that may hold evidence.
     *
     * @throws \RuntimeException when no folder list is available or every folder search failed,
     *                           so a broken IMAP connection is not mistaken for "no results"
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchFolders(string $criteria, int $perFolder, string $prefix): array
    {
        if ($criteria === '') {
            return [];
        }
        $command = preg_match('/[^\x00-\x7F]/', $criteria) ? 'CHARSET UTF-8 ' . $criteria : $criteria;
        $results = [];
        $started = microtime(true);
        $searched = 0;
        $failed = 0;
        try {
            $folders = $this->rcmail->storage->list_folders_subscribed();
        } catch (\Throwable $error) {
            $folders = [];
        }
        // Roundcube returns an empty list when the IMAP connection is down; every mailbox has an INBOX.
        if ($folders === []) {
            throw new \RuntimeException('Mail folders unavailable');
        }
        foreach ($folders as $folder) {
            if (microtime(true) - $started > 8 || \count($results) >= 60) {
                break;
            }
            if (!\is_string($folder) || self::excluded($folder)) {
                continue;
            }
            ++$searched;
            try {
                $found = $this->rcmail->storage->search_once($folder, $command);
                if ($found->is_error()) {
                    ++$failed;

                    continue;
                }
                if ($found->is_empty() || $found->count() > 10000) {
                    continue;
                }
                $data = $this->rcmail->storage->folder_data($folder);
                $validity = $data['UIDVALIDITY'] ?? null;
                if (!is_numeric($validity) || (int) $validity < 1) {
                    continue;
                }
                $uids = $found->get();
                foreach (array_reverse(\array_slice($uids, -$perFolder)) as $uid) {
                    if (!is_numeric($uid) || (int) $uid < 1) {
                        continue;
                    }
                    $results[] = [
                        'id' => $prefix . ':' . hash('sha256', $folder . "\0" . $uid),
                        'mailbox_s' => $folder,
                        'uid_l' => (int) $uid,
                        'uidvalidity_l' => (int) $validity,
                        'part_s' => '1',
                        'offset_i' => 0,
                        'fts' => true,
                    ];
                }
            } catch (\Throwable $error) {
                // Other folders and vector search remain available.
                ++$failed;
            }
        }
        if ($searched > 0 && $failed === $searched) {
            throw new \RuntimeException('Mail search failed');
        }

        return $results;
    }

    /** @param array<string, mixed> $hit */
    private static function hitKey(array $hit): ?string
    {
        $folder = $hit['mailbox_s'] ?? null;
        $uid = $hit['uid_l'] ?? null;

        return \is_string($folder) && \is_int($uid) ? $folder . "\0" . $uid : null;
    }

    /**
     * The hit's subject without reply prefixes, read once per mail; '' when it cannot be read.
     *
     * @param array<string, mixed>  $hit
     * @param array<string, string> $subjects
     */
    private function hitSubject(array $hit, string $key, array &$subjects): string
    {
        if (!\array_key_exists($key, $subjects)) {
            $folder = $hit['mailbox_s'] ?? null;
            $uid = $hit['uid_l'] ?? null;
            try {
                $subjects[$key] = \is_string($folder) && \is_int($uid)
                    ? self::baseSubject((string) $this->rcmail->storage->get_message_headers($uid, $folder)->get('subject'))
                    : '';
            } catch (\Throwable $error) {
                $subjects[$key] = '';
            }
        }

        return $subjects[$key];
    }

    private static function excluded(string $folder): bool
    {
        $parts = preg_split('/[\/.]/u', mb_strtolower($folder, 'UTF-8'));
        foreach ($parts ?: [] as $part) {
            if (\in_array($part, ['spam', 'junk', 'trash', 'drafts', 'skice', 'smece', 'smeće'], true)) {
                return true;
            }
        }

        return false;
    }
}
