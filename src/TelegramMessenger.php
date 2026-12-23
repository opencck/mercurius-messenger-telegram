<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Telegram;

use Amp\DeferredFuture;
use Amp\Sync\LocalKeyedMutex;
use Mercurius\Messenger\BotRights;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ContactMessenger;
use Mercurius\Messenger\ForumMessenger;
use Mercurius\Messenger\Formatting;
use Mercurius\Messenger\LocationMessenger;
use Mercurius\Messenger\PollMessenger;
use Mercurius\Messenger\ReactionMessenger;
use Mercurius\Messenger\RightsMessenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use Mercurius\Messenger\TextSplitter;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Amp\delay;

/**
 * Telegram Bot API channel.
 *
 * - Texts longer than 4096 UTF-16 units are split (paragraphs, lines, code fences kept where possible).
 * - Rejected formatting is retried once as plain text with the markup stripped.
 * - One "slot" per chat: API calls to the same chat are at least `$minSendInterval` apart and the parts of one
 *   message are never interleaved with another message.
 * - Edits waiting for the slot are coalesced: only the newest text is sent, every caller gets its result.
 * - After a 429 the chat is refused locally (no API call) until `retry_after` expires: Telegram extends the
 *   penalty while it is being hit.
 *
 * ref: docs/notes/hermes-agent-gateway-security.md, sections 3.6–3.7 — slot per chat, skipped intermediate edits,
 * plain-text fallback, local flood window, "message is not modified" as success.
 */
final class TelegramMessenger implements Messenger, ForumMessenger, PollMessenger, ContactMessenger, LocationMessenger, RightsMessenger, \Mercurius\Messenger\FileUploads, ReactionMessenger, \Mercurius\Messenger\ChatTypes, \Mercurius\Messenger\FileDownloads
{
    public const NAME = 'telegram';
    public const MAX_MESSAGE_LENGTH = 4096;

    /** The longest text under a photo or a file, UTF-16 units. */
    private const CAPTION_MAX = 1024;
    /** Bound of the per-chat timing tables; older expired entries are pruned past it. */
    private const MAX_TRACKED_CHATS = 10_000;
    /** Bound of the "last text" table used to skip unchanged edits. */
    private const MAX_TRACKED_MESSAGES = 1_000;

    private readonly TextSplitter $splitter;
    private readonly LocalKeyedMutex $chatLocks;

    /** @var array<string, float> chat id => monotonic time of the next free slot */
    private array $nextSlot = [];

    /** @var array<string, float> chat id => monotonic time when the flood penalty ends */
    private array $floodUntil = [];

    /** @var array<string, array{text: string, mode: ParseMode, buttons: list<list<Button>>, deferred: DeferredFuture<SendResult>}> */
    private array $pendingEdits = [];

    /** @var array<string, string> "chat:message" => fingerprint of the last text sent */
    private array $lastText = [];

    /** @var list<string> the beginnings of the addresses that get no preview card */
    private array $quietLinks = [];

    /**
     * @param float $minSendInterval minimum pause between API calls to one chat, seconds
     */
    public function __construct(
        private readonly TelegramApi $api,
        private readonly float $minSendInterval = 1.0,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly string $name = self::NAME,
    ) {
        $this->splitter = new TextSplitter(self::MAX_MESSAGE_LENGTH);
        $this->chatLocks = new LocalKeyedMutex();
    }

    public function name(): string
    {
        return $this->name;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            canEdit: true,
            maxMessageLength: self::MAX_MESSAGE_LENGTH,
            supportsButtons: true,
            formatting: Formatting::TelegramHtml,
            maxButtonDataBytes: self::MAX_BUTTON_DATA_BYTES,
            minSendInterval: $this->minSendInterval,
            topics: true,
            uploadLimitBytes: $this->uploadLimit(),
            downloadLimitBytes: $this->api->downloadLimit(),
        );
    }

    /** Telegram takes at most 64 bytes of callback data. */
    public const MAX_BUTTON_DATA_BYTES = 64;

    public function send(OutgoingMessage $message): SendResult
    {
        $tooLong = Button::overLimit($message->buttons, self::MAX_BUTTON_DATA_BYTES);
        if ($tooLong !== null) {
            return $tooLong;
        }
        $chunks = $this->splitter->split($message->text);
        if ($chunks === []) {
            return SendResult::failed(SendErrorKind::Unknown, 'Message text is empty');
        }
        $blocked = $this->floodBlocked($message->chatId);
        if ($blocked !== null) {
            return $blocked;
        }

        $ids = [];
        $lock = $this->chatLocks->acquire($message->chatId);
        try {
            $last = \count($chunks) - 1;
            foreach ($chunks as $index => $chunk) {
                $markup = $index === $last && $message->buttons !== [] ? self::markup($message->buttons) : null;
                $result = $this->sendChunk($message, $chunk, $index === 0 ? $message->replyToMessageId : null, $markup);
                if ($result instanceof SendResult) {
                    return SendResult::failed(
                        $result->errorKind ?? SendErrorKind::Unknown,
                        $result->error,
                        $result->retryAfter,
                        $ids[0] ?? null,
                        \array_slice($ids, 1),
                    );
                }
                $ids[] = $result;
            }
        } finally {
            $lock->release();
        }

        return SendResult::ok($ids[0], \array_slice($ids, 1));
    }

    public function edit(
        string $chatId,
        string $messageId,
        string $text,
        ParseMode $parseMode = ParseMode::Plain,
        array $buttons = [],
    ): SendResult {
        $tooLong = Button::overLimit($buttons, self::MAX_BUTTON_DATA_BYTES);
        if ($tooLong !== null) {
            return $tooLong;
        }
        // While streaming, a long text is truncated, not split: a continuation message would become a new edit
        // target and multiply on every update.
        $text = $this->splitter->truncate($text);
        if (\trim($text) === '') {
            return SendResult::failed(SendErrorKind::Unknown, 'Message text is empty');
        }
        $key = $chatId . ':' . $messageId;

        $pending = $this->pendingEdits[$key] ?? null;
        if ($pending !== null) {
            // An edit of this message is waiting for the slot: replace its text and share its result.
            $this->pendingEdits[$key]['text'] = $text;
            $this->pendingEdits[$key]['mode'] = $parseMode;
            $this->pendingEdits[$key]['buttons'] = $buttons;

            return $pending['deferred']->getFuture()->await();
        }
        if (($this->lastText[$key] ?? null) === self::fingerprint($text, $parseMode, $buttons)) {
            return SendResult::ok($messageId);
        }
        $blocked = $this->floodBlocked($chatId);
        if ($blocked !== null) {
            return $blocked;
        }

        /** @var DeferredFuture<SendResult> $deferred */
        $deferred = new DeferredFuture();
        $deferred->getFuture()->ignore();
        $this->pendingEdits[$key] = ['text' => $text, 'mode' => $parseMode, 'buttons' => $buttons, 'deferred' => $deferred];

        try {
            $lock = $this->chatLocks->acquire($chatId);
            try {
                $this->waitForSlot($chatId);
                // Take the newest text: edits that arrived while waiting have replaced it.
                $latest = $this->pendingEdits[$key];
                unset($this->pendingEdits[$key]);
                $result = $this->editNow($chatId, $messageId, $latest['text'], $latest['mode'], $latest['buttons']);
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            if (($this->pendingEdits[$key]['deferred'] ?? null) === $deferred) {
                unset($this->pendingEdits[$key]);
            }
            $deferred->error($e);

            throw $e;
        }

        $deferred->complete($result);

        return $result;
    }

    /**
     * Addresses of the application itself, by their beginning: a message whose links are all of these gets no preview
     * card under it, sent or edited; a link of any other address keeps the card as Telegram draws it.
     *
     * @param list<string> $beginnings
     */
    public function quietLinks(array $beginnings): void
    {
        $this->quietLinks = $beginnings;
    }

    private function quiet(string $text): bool
    {
        if ($this->quietLinks === [] || \preg_match_all('~https?://[^\s)\]>"]+~i', $text, $found) < 1) {
            return false;
        }
        foreach ($found[0] as $url) {
            if (\array_filter($this->quietLinks, static fn (string $own): bool => \str_starts_with($url, $own)) === []) {
                return false;
            }
        }

        return true;
    }

    public function typing(string $chatId): void
    {
        if ($this->floodBlocked($chatId) !== null) {
            return;
        }
        try {
            $this->api->sendChatAction($chatId);
        } catch (TelegramException $e) {
            $this->registerFlood($chatId, $e);
            $this->logger->debug('Telegram typing indicator failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Sends one part, retrying once as plain text if the formatting is rejected.
     * Must be called under the chat lock.
     *
     * @return string|SendResult the message id or a failed result
     */
    /** @param array<string, mixed>|null $markup */
    private function sendChunk(OutgoingMessage $message, string $chunk, ?string $replyTo, ?array $markup = null): string|SendResult
    {
        $mode = $message->parseMode;
        $text = $chunk;

        while (true) {
            $blocked = $this->floodBlocked($message->chatId);
            if ($blocked !== null) {
                return $blocked;
            }
            $this->waitForSlot($message->chatId);
            $this->reserveSlot($message->chatId);

            try {
                $sent = $this->api->sendMessage(
                    $message->chatId,
                    $text,
                    $mode,
                    $replyTo,
                    $message->threadId,
                    $message->disableLinkPreview || $this->quiet($message->text),
                    null,
                    $markup,
                );
            } catch (TelegramException $e) {
                if ($e->kind === SendErrorKind::BadFormat && $mode !== ParseMode::Plain) {
                    $this->logger->notice('Telegram rejected formatting, resending as plain text', [
                        'chat_id' => $message->chatId,
                        'parse_mode' => $mode->value,
                        'error' => $e->getMessage(),
                    ]);
                    $text = self::toPlain($text, $mode);
                    $mode = ParseMode::Plain;
                    continue;
                }

                return $this->failure($message->chatId, $e);
            }

            $id = $sent['message_id'] ?? null;
            if (!\is_int($id) && !\is_string($id)) {
                return SendResult::failed(SendErrorKind::Unknown, 'Telegram response has no message_id');
            }
            $id = (string) $id;
            $this->remember($message->chatId . ':' . $id, self::fingerprint($chunk, $message->parseMode));

            return $id;
        }
    }

    /**
     * Must be called under the chat lock, after the slot wait.
     */
    /** @param list<list<Button>> $buttons */
    private function editNow(string $chatId, string $messageId, string $text, ParseMode $parseMode, array $buttons = []): SendResult
    {
        $key = $chatId . ':' . $messageId;
        $fingerprint = self::fingerprint($text, $parseMode, $buttons);
        if (($this->lastText[$key] ?? null) === $fingerprint) {
            return SendResult::ok($messageId);
        }

        $mode = $parseMode;
        $body = $text;
        $caption = false;
        while (true) {
            $blocked = $this->floodBlocked($chatId) ?? ($caption ? self::overCaption($body, $mode) : null);
            if ($blocked !== null) {
                return $blocked;
            }
            $this->reserveSlot($chatId);
            try {
                // An explicit empty keyboard removes buttons the message had.
                if ($caption) {
                    $this->api->editMessageCaption($chatId, $messageId, $body, $mode, null, self::markup($buttons));
                } else {
                    $this->api->editMessageText($chatId, $messageId, $body, $mode, null, self::markup($buttons), $this->quiet($text));
                }
            } catch (TelegramException $e) {
                if ($e->isNotModified()) {
                    break;
                }
                if (!$caption && $e->hasNoText()) {
                    $caption = true;
                    $this->waitForSlot($chatId);
                    continue;
                }
                if ($e->kind === SendErrorKind::BadFormat && $mode !== ParseMode::Plain) {
                    $body = self::toPlain($body, $mode);
                    $mode = ParseMode::Plain;
                    $this->waitForSlot($chatId);
                    continue;
                }

                return $this->failure($chatId, $e);
            }
            break;
        }

        $this->remember($key, $fingerprint);

        return SendResult::ok($messageId);
    }

    private function failure(string $chatId, TelegramException $e): SendResult
    {
        $this->registerFlood($chatId, $e);
        $this->logger->warning('Telegram call failed', [
            'chat_id' => $chatId,
            'method' => $e->method,
            'kind' => $e->kind->value,
            'error' => $e->getMessage(),
        ]);

        return SendResult::failed($e->kind, $e->getMessage(), $e->retryAfter);
    }

    private function registerFlood(string $chatId, TelegramException $e): void
    {
        if ($e->kind === SendErrorKind::RateLimited) {
            $this->floodUntil[$chatId] = self::now() + (float) \max(1, $e->retryAfter ?? 1);
        }
    }

    private function floodBlocked(string $chatId): ?SendResult
    {
        $until = $this->floodUntil[$chatId] ?? null;
        if ($until === null) {
            return null;
        }
        $left = $until - self::now();
        if ($left <= 0) {
            unset($this->floodUntil[$chatId]);

            return null;
        }

        return SendResult::failed(
            SendErrorKind::RateLimited,
            'Chat is in a Telegram flood-control window',
            (int) \ceil($left),
        );
    }

    private function waitForSlot(string $chatId): void
    {
        $wait = ($this->nextSlot[$chatId] ?? 0.0) - self::now();
        if ($wait > 0) {
            delay($wait);
        }
    }

    private function reserveSlot(string $chatId): void
    {
        $now = self::now();
        $this->nextSlot[$chatId] = $now + $this->minSendInterval;

        if (\count($this->nextSlot) > self::MAX_TRACKED_CHATS) {
            $this->nextSlot = \array_filter($this->nextSlot, static fn (float $at): bool => $at > $now);
            $this->floodUntil = \array_filter($this->floodUntil, static fn (float $at): bool => $at > $now);
        }
    }

    private function remember(string $key, string $fingerprint): void
    {
        unset($this->lastText[$key]);
        $this->lastText[$key] = $fingerprint;
        if (\count($this->lastText) > self::MAX_TRACKED_MESSAGES) {
            unset($this->lastText[\array_key_first($this->lastText)]);
        }
    }

    /** @param list<list<Button>> $buttons */
    private static function fingerprint(string $text, ParseMode $mode, array $buttons = []): string
    {
        return \hash('xxh128', $mode->value . "\0" . $text . "\0" . \json_encode(self::markup($buttons), \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<list<Button>> $buttons
     * @return array{inline_keyboard: list<list<array{text: string, callback_data: string}>>}
     */
    private static function markup(array $buttons): array
    {
        return ['inline_keyboard' => \array_map(
            static fn(array $row): array => \array_map(static fn(Button $b): array => ['text' => $b->text, 'callback_data' => $b->data], $row),
            $buttons,
        )];
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void
    {
        try {
            $this->api->answerCallbackQuery($callbackId, $text, $alert);
        } catch (TelegramException $e) {
            $this->logger->notice('Telegram callback answer failed', ['error' => $e->getMessage()]);
        }
    }

    public function leave(string $chatId): bool
    {
        try {
            $this->api->leaveChat($chatId);

            return true;
        } catch (TelegramException $e) {
            $this->logger->notice('Telegram chat was not left', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function rights(string $chatId): ?BotRights
    {
        try {
            $me = $this->api->getMe();
            /** @var mixed $id */
            $id = $me['id'] ?? null;
            if (!\is_int($id)) {
                return null;
            }
            $member = $this->api->getChatMember($chatId, (string) $id);
        } catch (TelegramException $e) {
            $this->logger->notice('Telegram rights were not learned', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return null;
        }
        /** @var mixed $status */
        $status = $member['status'] ?? null;

        return new BotRights(
            \is_string($status) ? $status : 'member',
            ($me['can_read_all_group_messages'] ?? false) === true,
            $status === 'creator' || ($member['can_manage_topics'] ?? false) === true,
            $status === 'creator' || ($member['can_delete_messages'] ?? false) === true,
        );
    }

    /** Telegram allows 1 to 128 characters in a topic name. */
    public const TOPIC_NAME_MAX = 128;

    public function createTopic(string $chatId, string $name): ?string
    {
        try {
            return (string) $this->api->createForumTopic($chatId, \mb_substr(\trim($name), 0, self::TOPIC_NAME_MAX));
        } catch (TelegramException $e) {
            $this->logger->notice('Telegram topic was not created', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function editTopic(string $chatId, string $threadId, string $name): bool
    {
        return $this->topic('editForumTopic', $chatId, $threadId, ['name' => \mb_substr(\trim($name), 0, self::TOPIC_NAME_MAX)]);
    }

    public function closeTopic(string $chatId, string $threadId): bool
    {
        return $this->topic('closeForumTopic', $chatId, $threadId);
    }

    public function reopenTopic(string $chatId, string $threadId): bool
    {
        return $this->topic('reopenForumTopic', $chatId, $threadId);
    }

    public function deleteTopic(string $chatId, string $threadId): bool
    {
        return $this->topic('deleteForumTopic', $chatId, $threadId);
    }

    /** @param array<string, string> $extra */
    private function topic(string $method, string $chatId, string $threadId, array $extra = []): bool
    {
        try {
            $this->api->forumTopic($method, $chatId, $threadId, $extra);

            return true;
        } catch (TelegramException $e) {
            $this->logger->notice('Telegram topic was not changed', ['method' => $method, 'chat_id' => $chatId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Telegram gives groups, supergroups and channels negative ids and people positive ones. By the id alone a
     * channel cannot be told from a group: both are read by several people, so both are a group here.
     *
     * spec: brief/channels.md#место-и-вид-чата
     */
    public function kindOf(string $chatId): \Mercurius\Messenger\ChatType
    {
        return \str_starts_with($chatId, '-') ? \Mercurius\Messenger\ChatType::Group : \Mercurius\Messenger\ChatType::Private;
    }

    /**
     * The bot's reaction on a message. A bot sets one reaction; taking it back clears the bot's reactions.
     *
     * spec: brief/channels.md#возможности-мессенджера
     * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L6468-L6480 (_set_reaction) — one
     *      emoji by setMessageReaction, an empty reaction clears it, a failure is logged at debug level and gives false
     */
    public function react(string $chatId, string $messageId, string $emoji): bool
    {
        return $this->reaction($chatId, $messageId, [$emoji]);
    }

    public function unreact(string $chatId, string $messageId, string $emoji): bool
    {
        return $this->reaction($chatId, $messageId, []);
    }

    /** @param list<string> $emoji */
    private function reaction(string $chatId, string $messageId, array $emoji): bool
    {
        try {
            $this->api->setMessageReaction($chatId, $messageId, $emoji);

            return true;
        } catch (TelegramException $e) {
            $this->logger->debug('Telegram reaction failed', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function delete(string $chatId, string $messageId): bool
    {
        try {
            $this->api->deleteMessage($chatId, $messageId);
            unset($this->lastText[$chatId . ':' . $messageId]);

            return true;
        } catch (TelegramException $e) {
            $this->logger->notice('Telegram message was not deleted', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult
    {
        return $this->sendMedia($chatId, \Mercurius\Messenger\MediaKind::Document, $fileName, $content, $caption, $threadId, $captionMode);
    }

    public function sendMedia(string $chatId, \Mercurius\Messenger\MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult
    {
        return $this->captioned($chatId, $caption, $captionMode, fn(?string $text, ParseMode $mode): array => $this->api->sendMedia($kind, $chatId, $fileName, $content, $text, $threadId, null, $mode));
    }

    public function sendMediaFrom(string $chatId, \Mercurius\Messenger\MediaKind $kind, string $fileName, string $path, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult
    {
        return $this->captioned($chatId, $caption, $captionMode, fn(?string $text, ParseMode $mode): array => $this->api->sendMediaFrom($kind, $chatId, $fileName, $path, $text, $threadId, null, $mode));
    }

    /**
     * A caption over the limit is refused before the file goes; one whose markup Telegram refused goes once more as
     * plain text, as a message does.
     *
     * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L4767-L4785 (_send_voice_bubble) —
     *      the same two attempts; a caption over the limit is an error here, not a cut
     *
     * @param \Closure(?string, ParseMode): array<array-key, mixed> $send
     */
    private function captioned(string $chatId, ?string $caption, ParseMode $mode, \Closure $send): SendResult
    {
        $over = $caption === null ? null : self::overCaption($caption, $mode);
        if ($over !== null) {
            return $over;
        }
        $sent = $this->paced($chatId, static fn (): array => $send($caption, $mode));
        if ($caption === null || $mode === ParseMode::Plain || $sent->errorKind !== SendErrorKind::BadFormat) {
            return $sent;
        }
        $plain = self::toPlain($caption, $mode);

        return self::overCaption($plain, ParseMode::Plain) ?? $this->paced($chatId, static fn (): array => $send($plain, ParseMode::Plain));
    }

    /** Telegram counts what is left of a caption after its markup is read, in UTF-16 units; null — it fits. */
    private static function overCaption(string $caption, ParseMode $mode): ?SendResult
    {
        $seen = match ($mode) {
            ParseMode::Plain => $caption,
            ParseMode::Markdown => \html_entity_decode(\strip_tags(MarkdownToTelegramHtml::convert($caption)), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
            default => self::toPlain($caption, $mode),
        };
        $length = \intdiv(\strlen((string) \mb_convert_encoding($seen, 'UTF-16LE', 'UTF-8')), 2);

        return $length > self::CAPTION_MAX ? SendResult::failed(SendErrorKind::TooLong, \sprintf('the caption has %d characters, the limit is %d', $length, self::CAPTION_MAX)) : null;
    }

    public function uploadLimit(): int
    {
        return $this->api->uploadLimit();
    }

    public function sendLocation(string $chatId, float $latitude, float $longitude, ?string $threadId = null): SendResult
    {
        return $this->paced($chatId, fn(): array => $this->api->sendPlain('sendLocation', $chatId, ['latitude' => $latitude, 'longitude' => $longitude], $threadId));
    }

    public function sendContact(string $chatId, string $phone, string $firstName, ?string $lastName = null, ?string $threadId = null): SendResult
    {
        $params = ['phone_number' => $phone, 'first_name' => $firstName] + ($lastName === null || $lastName === '' ? [] : ['last_name' => $lastName]);
        return $this->paced($chatId, fn(): array => $this->api->sendPlain('sendContact', $chatId, $params, $threadId));
    }

    /**
     * A file that does not come is a warning with its reason: getFile refused (a file_id of another bot, a file gone),
     * no path, over the limit, or the bytes not fetched. The caller only tells the agent "not downloaded"; the reason
     * stays here, without the token.
     */
    public function download(string $fileId, int $maxBytes): ?string
    {
        return $this->taken($fileId, $maxBytes, fn(string $path): ?string => $this->api->downloadFile($path, $maxBytes));
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): bool
    {
        return $this->taken($fileId, $maxBytes, fn(string $from): ?bool => $this->api->downloadFileTo($from, $path, $maxBytes) ? true : null) === true;
    }

    /**
     * Finds where the file lies and takes it; null — it did not come, the reason is in the journal.
     *
     * @template T
     * @param \Closure(string): ?T $take
     * @return ?T
     */
    private function taken(string $fileId, int $maxBytes, \Closure $take): mixed
    {
        try {
            $file = $this->api->getFile($fileId);
        } catch (TelegramException $e) {
            $this->logger->warning('Telegram file was not downloaded', ['reason' => 'getFile', 'error' => $this->api->redact($e->getMessage())]);
            return null;
        }
        /** @var mixed $path */
        $path = $file['file_path'] ?? null;
        /** @var mixed $size */
        $size = $file['file_size'] ?? null;
        $path = \is_string($path) ? $path : null;
        $size = \is_int($size) ? $size : null;
        if ($path === null) {
            $this->logger->warning('Telegram file was not downloaded', ['reason' => 'no_path', 'size' => $size]);
            return null;
        }
        if ($size !== null && $size > $maxBytes) {
            $this->logger->warning('Telegram file was not downloaded', ['reason' => 'too_big', 'size' => $size, 'limit' => $maxBytes]);
            return null;
        }

        $got = $take($path);
        if ($got === null) {
            // the path of a local server holds the token: only whether it was one is said
            $this->logger->warning('Telegram file was not downloaded', ['reason' => 'fetch', 'size' => $size, 'limit' => $maxBytes, 'local' => \str_starts_with($path, '/')]);
        }

        return $got;
    }

    public function sendPoll(string $chatId, string $question, array $options, bool $anonymous = true, bool $multiple = false, ?string $threadId = null): SendResult
    {
        $params = [
            'question' => $question,
            'options' => \array_map(static fn(string $o): array => ['text' => $o], $options),
            'is_anonymous' => $anonymous,
            'allows_multiple_answers' => $multiple,
        ];
        return $this->paced($chatId, fn(): array => $this->api->sendPlain('sendPoll', $chatId, $params, $threadId));
    }

    /**
     * One message of any kind under the same rules as text: the flood block, one at a time per chat, the pace.
     *
     * @param \Closure(): array<array-key, mixed> $send
     */
    private function paced(string $chatId, \Closure $send): SendResult
    {
        $blocked = $this->floodBlocked($chatId);
        if ($blocked !== null) {
            return $blocked;
        }
        $lock = $this->chatLocks->acquire($chatId);
        try {
            $this->waitForSlot($chatId);
            $this->reserveSlot($chatId);
            $sent = $send();
        } catch (TelegramException $e) {
            return $this->failure($chatId, $e);
        } finally {
            $lock->release();
        }

        return isset($sent['message_id']) && \is_int($sent['message_id'])
            ? SendResult::ok((string) $sent['message_id'], [], UpdateParser::fileIdOf($sent))
            : SendResult::failed(SendErrorKind::Unknown, 'No message id in the response');
    }

    /**
     * Strips markup so that a rejected formatted text can be delivered as plain text.
     */
    private static function toPlain(string $text, ParseMode $mode): string
    {
        $plain = match ($mode) {
            ParseMode::Plain => $text,
            ParseMode::Markdown => MarkdownToTelegramHtml::toPlain($text),
            ParseMode::Html => \html_entity_decode(\strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
            ParseMode::MarkdownV2 => \preg_replace('/\\\\([_*\[\]()~`>#+\-=|{}.!\\\\])/', '$1', $text) ?? $text,
        };

        return \trim($plain) === '' ? $text : $plain;
    }

    private static function now(): float
    {
        return (float) \hrtime(true) / 1e9;
    }
}
