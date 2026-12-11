<?php

declare(strict_types=1);

namespace HercegDoo\AIComposePlugin\Actions\Mail;

use HercegDoo\AIComposePlugin\Actions\AbstractAction;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\AnswerService;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\RoundcubeFtsSearch;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\SearchGateway;
use HercegDoo\AIComposePlugin\AIEmailService\AskMail\SourceResolver;
use HercegDoo\AIComposePlugin\AIEmailService\Request;
use HercegDoo\AIComposePlugin\AIEmailService\Summary\SummaryProviderFactory;

final class AskMailAction extends AbstractAction
{
    /** Mails given to the answer model: room for several conversations. */
    private const MAX_SOURCES = 20;

    /** Ollama runs models with a 4096-token context by default, which fits about 8 mails. */
    private const MAX_SOURCES_OLLAMA = 8;

    /** @phpstan-param mixed $provider the aiSummaryProvider setting */
    public static function sourceLimit($provider): int
    {
        return $provider === 'Ollama' ? self::MAX_SOURCES_OLLAMA : self::MAX_SOURCES;
    }

    protected function handler(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        try {
            if ($this->rcmail->config->get('aiAskMailEnabled', false) !== true
                || ($this->rcmail->user->get_prefs()['aicDefaults']['pluginVisibility'] ?? 'show') !== 'show') {
                throw new \RuntimeException('Ask Mail is disabled');
            }
            $question = trim(Request::postString('question') ?? '');
            if ($question === '' || \strlen($question) > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $question)) {
                throw new \InvalidArgumentException('Invalid question');
            }
            $config = $this->rcmail->config->get('aiAskMailConfig', []);
            if (!\is_array($config)) {
                throw new \RuntimeException('Invalid Ask Mail configuration');
            }
            $search = new SearchGateway($config);
            $owner = (int) $this->rcmail->user->ID;
            $fullText = new RoundcubeFtsSearch($this->rcmail);
            $matches = $search->search($owner, $question, static fn (): array => $fullText->search($question));
            if ($matches['mode'] === 'unavailable') {
                error_log('AIComposePlugin Ask Mail search unavailable: keyword and vector search both failed');
                echo json_encode(['status' => 'error', 'reason' => 'search_unavailable']);

                return;
            }
            try {
                $progress = $search->progress($owner);
            } catch (\Throwable $error) {
                // null tells the browser the index status is unknown, not that nothing is indexed.
                $progress = null;
            }
            $limit = self::sourceLimit($this->rcmail->config->get('aiSummaryProvider', 'OpenAI'));
            $sources = (new SourceResolver(
                $this->rcmail,
                \is_string($config['tikaUrl'] ?? null) ? $config['tikaUrl'] : '',
                \is_int($config['maxMessageBytes'] ?? null) ? $config['maxMessageBytes'] : 31457280,
                \is_int($config['maxAttachmentBytes'] ?? null) ? $config['maxAttachmentBytes'] : 20971520
            ))->resolve($fullText->withConversations($matches['hits'], $limit), $question, $limit);
            if ($sources === []) {
                echo json_encode(['status' => 'empty', 'reason' => 'no_mail', 'sources' => [], 'progress' => $progress, 'mode' => $matches['mode']]);

                return;
            }
            $ownAddresses = array_values(array_filter(
                array_column($this->rcmail->user->list_emails(), 'email'),
                static fn ($email): bool => \is_string($email) && $email !== ''
            ));
            $sentFolder = $this->rcmail->config->get('sent_mbox', '');
            $ordered = AnswerService::markConversations(
                AnswerService::chronological($sources),
                $ownAddresses,
                \is_string($sentFolder) ? $sentFolder : ''
            );
            $names = AnswerService::questionNames($question, $ordered);
            if ($names['names'] !== [] && \count($names['missing']) === \count($names['names'])) {
                // Every name the question asks about is absent from the mails: an answer could only be a guess.
                echo json_encode(['status' => 'empty', 'reason' => 'no_evidence', 'sources' => [], 'progress' => $progress, 'mode' => $matches['mode']]);

                return;
            }
            try {
                [$provider, $providerConfig] = (new SummaryProviderFactory())->create($this->rcmail->config);
                $answer = (new AnswerService($provider, $providerConfig))->answer($question, $ordered, $names['missing']);
                if ($answer['unverified']) {
                    // The model answered but cited no supplied mail: show the verified mails without the answer.
                    echo json_encode(['status' => 'sources', 'sources' => $sources, 'progress' => $progress, 'mode' => $matches['mode']]);

                    return;
                }
                if ($answer['answer'] === '') {
                    echo json_encode(['status' => 'empty', 'reason' => 'no_evidence', 'sources' => [], 'progress' => $progress, 'mode' => $matches['mode']]);

                    return;
                }
                $cited = AnswerService::citedSources($ordered, $answer['citations']);
                echo json_encode([
                    'status' => 'success',
                    'answer' => $answer['answer'],
                    'citations' => $cited['citations'],
                    'sources' => $cited['sources'],
                    'progress' => $progress,
                    'mode' => $matches['mode'],
                ]);
            } catch (\Throwable $error) {
                error_log('AIComposePlugin Ask Mail answer failed: ' . \get_class($error));
                echo json_encode(['status' => 'sources', 'sources' => $sources, 'progress' => $progress, 'mode' => $matches['mode']]);
            }
        } catch (\Throwable $error) {
            error_log('AIComposePlugin Ask Mail failed: ' . \get_class($error));
            echo json_encode(['status' => 'error']);
        }
    }
}
