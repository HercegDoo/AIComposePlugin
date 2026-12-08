<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\AIEmailService\AskMail;

final class SourceResolver
{
    private \rcmail $rcmail;
    private string $tikaUrl;
    private int $maxMessageBytes;
    private int $maxAttachmentBytes;
    private \Closure $messageFactory;

    /**
     * @param null|callable(string, string): mixed $messageFactory Loads a message by UID and folder; defaults to rcube_message
     */
    public function __construct(
        \rcmail $rcmail,
        string $tikaUrl,
        int $maxMessageBytes = 31457280,
        int $maxAttachmentBytes = 20971520,
        ?callable $messageFactory = null
    ) {
        $this->rcmail = $rcmail;
        $this->tikaUrl = rtrim($tikaUrl, '/');
        $this->maxMessageBytes = max(1, $maxMessageBytes);
        $this->maxAttachmentBytes = max(1, $maxAttachmentBytes);
        $this->messageFactory = $messageFactory !== null
            ? \Closure::fromCallable($messageFactory)
            : static function (string $uid, string $folder): \rcube_message {
                return new \rcube_message($uid, $folder);
            };
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolve(array $hits, string $question = '', int $limit = 5): array
    {
        $sources = [];
        $perMessage = [];
        $validities = [];
        $messages = [];
        $texts = [];
        foreach ($hits as $hit) {
            if (\count($sources) >= $limit) {
                break;
            }
            $folder = $hit['mailbox_s'] ?? null;
            $uid = self::uidValue($hit['uid_l'] ?? null);
            $partId = $hit['part_s'] ?? null;
            $offset = $hit['offset_i'] ?? null;
            if (!\is_string($folder) || $folder === '' || \strlen($folder) > 1024
                || preg_match('/[\x00-\x1F\x7F]/', $folder)
                || $uid === null
                || !\is_string($partId) || !preg_match('/^[0-9]+(?:\.[0-9]+)*$/', $partId)
                || !is_numeric($offset) || (int) $offset < 0) {
                continue;
            }
            $identity = $folder . "\0" . $uid;
            if (($perMessage[$identity] ?? 0) >= 2) {
                continue;
            }
            try {
                if (!\array_key_exists($folder, $validities)) {
                    $data = $this->rcmail->storage->folder_data($folder);
                    $rawValidity = $data['UIDVALIDITY'] ?? null;
                    $validities[$folder] = is_numeric($rawValidity) ? (int) $rawValidity : 0;
                }
                $hitValidity = $hit['uidvalidity_l'] ?? null;
                if ($validities[$folder] < 1 || !is_numeric($hitValidity) || $validities[$folder] !== (int) $hitValidity) {
                    continue;
                }
                if (!\array_key_exists($identity, $messages)) {
                    $messages[$identity] = ($this->messageFactory)((string) $uid, $folder);
                }
                $message = $messages[$identity];
                if (!$message instanceof \rcube_message || !$message->headers) {
                    continue;
                }
                $isFullText = ($hit['fts'] ?? false) === true;
                $part = $message->mime_parts[$partId] ?? null;
                $filename = !$isFullText && \is_string($part->filename ?? null) ? $part->filename : '';
                $textKey = $identity . "\0" . ($isFullText ? 'body' : $partId);
                if (\array_key_exists($textKey, $texts)) {
                    $text = $texts[$textKey];
                } else {
                    $text = $isFullText ? $this->bodyText($message) : $this->partText($message, $partId, $filename);
                    if (\strlen($text) <= 2097152) {
                        $texts[$textKey] = $text;
                    }
                }
                if ($text === '') {
                    continue;
                }
                $start = $isFullText ? self::findQuestionOffset($text, $question) : (int) $offset;
                $excerpt = trim((string) mb_substr($text, $start, 1800, 'UTF-8'));
                if ($excerpt === '') {
                    continue;
                }
                $perMessage[$identity] = ($perMessage[$identity] ?? 0) + 1;
                $sources[] = [
                    'number' => \count($sources) + 1,
                    'subject' => trim($message->subject) ?: '(no subject)',
                    'from' => trim((string) $message->get_header('from')),
                    'date' => (string) $message->get_header('date'),
                    'mailbox' => $folder,
                    'uid' => (string) $uid,
                    'filename' => $filename,
                    'excerpt' => $excerpt,
                ];
            } catch (\Throwable $error) {
                // A deleted message or unreadable part cannot support an answer.
                continue;
            }
        }

        return $sources;
    }

    private function partText(\rcube_message $message, string $partId, string $filename): string
    {
        $part = $message->mime_parts[$partId] ?? null;
        if ($part === null && $filename === '' && $partId === '1' && \is_string($message->body)) {
            return self::fallbackBody($message);
        }
        if ($part === null) {
            return '';
        }
        $mime = strtolower((string) ($part->mimetype ?? ''));
        if ($filename === '' || str_starts_with($mime, 'text/')) {
            $limit = $filename === '' ? $this->maxMessageBytes : $this->maxAttachmentBytes;
            $raw = $message->get_part_body($partId, true, $limit + 1);
            if (!\is_string($raw) || \strlen($raw) > $limit) {
                return '';
            }
            if ($mime === 'text/html') {
                $raw = (string) preg_replace('/<\s*(script|style)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', ' ', $raw);
                $raw = (string) preg_replace('/<\s*\/?(?:p|div|br|li|tr)\b[^>]*>/i', ' ', $raw);
                $raw = html_entity_decode(strip_tags($raw), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
            }

            return self::normalize($raw);
        }
        if ($this->tikaUrl === '' || !\in_array(parse_url($this->tikaUrl, \PHP_URL_SCHEME), ['http', 'https'], true)) {
            return '';
        }
        $raw = $message->get_part_body($partId, false, $this->maxAttachmentBytes + 1);
        if (!\is_string($raw) || \strlen($raw) > $this->maxAttachmentBytes) {
            return '';
        }
        $handle = curl_init($this->tikaUrl . '/tika');
        if ($handle === false) {
            return '';
        }
        curl_setopt_array($handle, [
            \CURLOPT_CUSTOMREQUEST => 'PUT',
            \CURLOPT_POSTFIELDS => $raw,
            \CURLOPT_HTTPHEADER => ['Accept: text/plain', 'Content-Type: ' . $mime],
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_CONNECTTIMEOUT => 5,
            \CURLOPT_TIMEOUT => 60,
            \CURLOPT_SSL_VERIFYPEER => true,
            \CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        try {
            $result = curl_exec($handle);
            $status = curl_getinfo($handle, \CURLINFO_HTTP_CODE);
        } finally {
            curl_close($handle);
        }

        return \is_string($result) && $status >= 200 && $status < 300 ? self::normalize($result) : '';
    }

    private function bodyText(\rcube_message $message): string
    {
        $plain = null;
        $html = null;
        foreach ($message->parts as $part) {
            if (($part->type ?? null) !== 'content' || ($part->ctype_primary ?? null) !== 'text') {
                continue;
            }
            if (($part->ctype_secondary ?? null) === 'plain' && $plain === null) {
                $plain = $part;
            } elseif (($part->ctype_secondary ?? null) === 'html' && $html === null) {
                $html = $part;
            }
        }
        $selected = $plain ?? $html;
        if ($selected === null) {
            return self::fallbackBody($message);
        }

        return $this->partText($message, (string) $selected->mime_id, '');
    }

    /**
     * Accepts positive IMAP UIDs (RFC 3501 nz-number, at most 4294967295) given as
     * integers or digit-only strings of at most 10 characters. On 32-bit PHP the range
     * stops at PHP_INT_MAX: Roundcube parses UIDs with intval(), so a larger UID could
     * not be resolved exactly and must not be converted into a different message.
     *
     * @phpstan-param mixed $value
     */
    private static function uidValue($value): ?int
    {
        return self::boundedPositiveInt($value, min(\PHP_INT_MAX, 4294967295));
    }

    /**
     * Compares digit strings textually before casting, so values above $max never overflow.
     *
     * @phpstan-param mixed $value
     */
    private static function boundedPositiveInt($value, int $max): ?int
    {
        if (\is_string($value)) {
            if (\strlen($value) > 10 || !ctype_digit($value)) {
                return null;
            }
            $digits = ltrim($value, '0');
            $limit = (string) $max;
            if ($digits === ''
                || \strlen($digits) > \strlen($limit)
                || (\strlen($digits) === \strlen($limit) && strcmp($digits, $limit) > 0)) {
                return null;
            }
            $value = (int) $digits;
        }

        return \is_int($value) && $value >= 1 && $value <= $max ? $value : null;
    }

    private static function findQuestionOffset(string $text, string $question): int
    {
        preg_match_all('/TEXT "([^"]+)"/u', RoundcubeFtsSearch::criteria($question), $matches);
        foreach ($matches[1] as $term) {
            $position = mb_stripos($text, $term, 0, 'UTF-8');
            if ($position !== false) {
                return max(0, $position - 300);
            }
        }

        return 0;
    }

    private static function fallbackBody(\rcube_message $message): string
    {
        if (!\is_string($message->body)) {
            return '';
        }
        $body = $message->body;
        if (!empty($message->headers->charset)) {
            $body = \rcube_charset::convert($body, $message->headers->charset);
        }

        return self::normalize($body);
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
