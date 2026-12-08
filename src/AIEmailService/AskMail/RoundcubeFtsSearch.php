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

    /** @return array<int, array<string, mixed>> */
    public function search(string $question): array
    {
        $results = $this->searchFolders(self::criteria($question), 3, 'fts');
        if ($results === [] && \count(self::terms($question)) > 1) {
            // Two words must both appear; retry with the most specific one alone.
            $results = $this->searchFolders(self::criteria($question, 1), 3, 'fts');
        }

        return \array_slice($results, 0, 40);
    }

    /**
     * Adds the other mails of each hit's conversation (same subject without Re:/Fwd:)
     * right after it, so a short reply such as "That date works for us" reaches the
     * answer model together with the mail it answers.
     *
     * @param array<int, array<string, mixed>> $hits
     *
     * @return array<int, array<string, mixed>>
     */
    public function withConversations(array $hits, int $limit): array
    {
        $result = [];
        $seen = [];
        $searched = [];
        foreach ($hits as $hit) {
            if (\count($result) >= $limit) {
                break;
            }
            $folder = $hit['mailbox_s'] ?? null;
            $uid = $hit['uid_l'] ?? null;
            if (!\is_string($folder) || !\is_int($uid)) {
                continue;
            }
            $key = $folder . "\0" . $uid;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = $hit;
            try {
                $subject = self::baseSubject((string) $this->rcmail->storage->get_message_headers($uid, $folder)->get('subject'));
            } catch (\Throwable $error) {
                continue;
            }
            if (mb_strlen($subject, 'UTF-8') < 8 || isset($searched[$subject])) {
                continue;
            }
            $searched[$subject] = true;
            foreach ($this->searchFolders('HEADER SUBJECT "' . $subject . '"', 10, 'thread') as $sibling) {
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
        try {
            $folders = $this->rcmail->storage->list_folders_subscribed();
        } catch (\Throwable $error) {
            return [];
        }
        foreach ($folders as $folder) {
            if (microtime(true) - $started > 8 || \count($results) >= 60) {
                break;
            }
            if (!\is_string($folder) || self::excluded($folder)) {
                continue;
            }
            try {
                $found = $this->rcmail->storage->search_once($folder, $command);
                if ($found->is_error() || $found->is_empty() || $found->count() > 10000) {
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
                continue;
            }
        }

        return $results;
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
