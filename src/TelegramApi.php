<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Telegram;

use Amp\ByteStream\StreamException;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendErrorKind;
use SensitiveParameter;

/**
 * Thin asynchronous Telegram Bot API client.
 *
 * Every method throws `TelegramException` on an API or network error; `CancelledException` passes through.
 * The bot token is part of each request URL, so it is never put into exceptions: error texts are redacted and
 * the original HTTP exception is not chained.
 */
final class TelegramApi
{
    public const DEFAULT_BASE_URL = 'https://api.telegram.org';

    /** Extra time on top of the long-poll timeout before the HTTP request is considered hung. */
    private const POLL_GRACE_SECONDS = 15.0;

    /** A `getUpdates` batch of 100 updates is far below this; anything larger is not a Bot API response. */
    private const BODY_SIZE_LIMIT = 8 * 1024 * 1024;

    private readonly string $token;
    private readonly string $baseUrl;

    /**
     * @param string $token bot token from @BotFather
     * @param HttpClient $httpClient the application may route it through a proxy/connector
     * @param string $baseUrl Bot API server, e.g. a local `telegram-bot-api` instance
     * @param float $timeout timeout of an ordinary call, seconds
     * @param (\Closure(string, int): ?string)|null $localFile reads a file a local Bot API server (`--local`) keeps on
     *        its disk: `getFile` gives its absolute path there; null — such files are not read
     */
    public function __construct(
        #[SensitiveParameter] string $token,
        private readonly HttpClient $httpClient,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly float $timeout = 30.0,
        private readonly ?\Closure $localFile = null,
        /** @var (\Closure(string, string, int): bool)|null copies such a file to a path, up to a limit, without reading it whole */
        private readonly ?\Closure $localCopy = null,
    ) {
        if (\preg_match('/^\d+:[A-Za-z0-9_-]+$/', $token) !== 1) {
            throw new \InvalidArgumentException('Invalid Telegram bot token format');
        }
        if (\preg_match('#^https?://[^\s/]+(/[^\s]*)?$#', $baseUrl) !== 1) {
            throw new \InvalidArgumentException('Invalid Bot API base URL');
        }
        $this->token = $token;
        $this->baseUrl = \rtrim($baseUrl, '/');
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'token' => '***'];
    }

    /**
     * @return array<array-key, mixed> the bot's `User` object (`id`, `username`, ...)
     */
    public function getMe(?Cancellation $cancellation = null): array
    {
        return self::expectArray('getMe', $this->call('getMe', [], $cancellation));
    }

    /**
     * @param list<string> $allowedUpdates
     */
    public function setWebhook(
        string $url,
        #[SensitiveParameter] string $secretToken,
        array $allowedUpdates = ['message'],
        bool $dropPendingUpdates = false,
        ?Cancellation $cancellation = null,
    ): void {
        $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
            'drop_pending_updates' => $dropPendingUpdates,
        ], $cancellation);
    }

    public function deleteWebhook(bool $dropPendingUpdates = false, ?Cancellation $cancellation = null): void
    {
        $this->call('deleteWebhook', ['drop_pending_updates' => $dropPendingUpdates], $cancellation);
    }

    /**
     * Long-polls for updates.
     *
     * @param int $offset id of the first update to return (last seen `update_id` + 1)
     * @param int $timeout long-poll timeout, seconds
     * @param list<string> $allowedUpdates
     * @return list<array<array-key, mixed>> raw updates; non-array entries are dropped
     */
    public function getUpdates(
        int $offset,
        int $timeout,
        ?Cancellation $cancellation = null,
        array $allowedUpdates = ['message'],
        int $limit = 100,
    ): array {
        $result = self::expectArray('getUpdates', $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => \max(0, $timeout),
            'limit' => \max(1, \min(100, $limit)),
            'allowed_updates' => $allowedUpdates,
        ], $cancellation, (float) \max(0, $timeout) + self::POLL_GRACE_SECONDS));

        return \array_values(\array_filter($result, 'is_array'));
    }

    /**
     * @param array<string, mixed>|null $replyMarkup
     * @return array<array-key, mixed> the sent `Message` object
     */
    public function sendMessage(
        string $chatId,
        string $text,
        ParseMode $parseMode = ParseMode::Plain,
        ?string $replyToMessageId = null,
        ?string $threadId = null,
        bool $disableLinkPreview = false,
        ?Cancellation $cancellation = null,
        ?array $replyMarkup = null,
    ): array {
        $params = ['chat_id' => self::chatId($chatId)] + self::formatted($text, $parseMode);
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        if ($replyToMessageId !== null) {
            $params['reply_parameters'] = [
                'message_id' => (int) $replyToMessageId,
                'allow_sending_without_reply' => true,
            ];
        }
        if ($threadId !== null) {
            $params['message_thread_id'] = (int) $threadId;
        }
        if ($disableLinkPreview) {
            $params['link_preview_options'] = ['is_disabled' => true];
        }

        return self::expectArray('sendMessage', $this->call('sendMessage', $params, $cancellation));
    }

    /** @param array<string, mixed>|null $replyMarkup */
    public function editMessageText(
        string $chatId,
        string $messageId,
        string $text,
        ParseMode $parseMode = ParseMode::Plain,
        ?Cancellation $cancellation = null,
        ?array $replyMarkup = null,
        bool $disableLinkPreview = false,
    ): void {
        $params = ['chat_id' => self::chatId($chatId), 'message_id' => (int) $messageId]
            + self::formatted($text, $parseMode);
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        if ($disableLinkPreview) {
            $params['link_preview_options'] = ['is_disabled' => true];
        }
        $this->call('editMessageText', $params, $cancellation);
    }

    /**
     * The text under a photo, a video or a file: such a message has no text, and `editMessageText` refuses it.
     *
     * @param array<string, mixed>|null $replyMarkup
     */
    public function editMessageCaption(string $chatId, string $messageId, string $caption, ParseMode $parseMode = ParseMode::Plain, ?Cancellation $cancellation = null, ?array $replyMarkup = null): void
    {
        $params = ['chat_id' => self::chatId($chatId), 'message_id' => (int) $messageId] + self::captionFields($caption, $parseMode);
        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }
        $this->call('editMessageCaption', $params, $cancellation);
    }

    public function deleteMessage(string $chatId, string $messageId, ?Cancellation $cancellation = null): void
    {
        $this->call('deleteMessage', ['chat_id' => self::chatId($chatId), 'message_id' => (int) $messageId], $cancellation);
    }

    /**
     * Sets the reactions of the bot on a message; an empty list takes them back.
     *
     * @param list<string> $emoji
     */
    public function setMessageReaction(string $chatId, string $messageId, array $emoji, ?Cancellation $cancellation = null): void
    {
        $this->call('setMessageReaction', [
            'chat_id' => self::chatId($chatId),
            'message_id' => (int) $messageId,
            'reaction' => \array_map(static fn (string $one): array => ['type' => 'emoji', 'emoji' => $one], $emoji),
        ], $cancellation);
    }

    /**
     * @return array<array-key, mixed> the `ChatMember` object
     */
    public function getChatMember(string $chatId, string $userId, ?Cancellation $cancellation = null): array
    {
        return self::expectArray('getChatMember', $this->call('getChatMember', ['chat_id' => self::chatId($chatId), 'user_id' => (int) $userId], $cancellation));
    }

    public function leaveChat(string $chatId, ?Cancellation $cancellation = null): void
    {
        $this->call('leaveChat', ['chat_id' => self::chatId($chatId)], $cancellation);
    }

    /**
     * Creates a forum topic and returns its `message_thread_id`.
     *
     * @throws TelegramException also when the answer has no thread id
     */
    public function createForumTopic(string $chatId, string $name, ?Cancellation $cancellation = null): int
    {
        /** @var mixed $topic */
        $topic = $this->call('createForumTopic', ['chat_id' => self::chatId($chatId), 'name' => $name], $cancellation);
        /** @var mixed $thread */
        $thread = \is_array($topic) ? ($topic['message_thread_id'] ?? null) : null;
        if (!\is_int($thread)) {
            throw new TelegramException('createForumTopic', SendErrorKind::Unknown, 0, 'no message_thread_id in the answer');
        }

        return $thread;
    }

    /**
     * editForumTopic, closeForumTopic, reopenForumTopic or deleteForumTopic.
     *
     * @param array<string, string> $extra
     */
    public function forumTopic(string $method, string $chatId, string $threadId, array $extra = [], ?Cancellation $cancellation = null): void
    {
        $this->call($method, ['chat_id' => self::chatId($chatId), 'message_thread_id' => (int) $threadId] + $extra, $cancellation);
    }

    public function answerCallbackQuery(string $callbackId, ?string $text = null, bool $alert = false, ?Cancellation $cancellation = null): void
    {
        $params = ['callback_query_id' => $callbackId];
        if ($text !== null) {
            $params['text'] = $text;
            $params['show_alert'] = $alert;
        }
        $this->call('answerCallbackQuery', $params, $cancellation);
    }

    /**
     * Sends a document; the body is multipart, the rest of the API is JSON.
     *
     * @return array<array-key, mixed> the sent `Message` object
     */
    public function sendDocument(string $chatId, string $fileName, string $content, ?string $caption = null, ?Cancellation $cancellation = null, ?string $threadId = null): array
    {
        return $this->sendMedia(\Mercurius\Messenger\MediaKind::Document, $chatId, $fileName, $content, $caption, $threadId, $cancellation);
    }

    /**
     * Uploads a file by the method of its kind (sendPhoto, sendAudio…), the file in the field of the same name.
     *
     * @return array<array-key, mixed> the message
     */
    public function sendMedia(\Mercurius\Messenger\MediaKind $kind, string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ?Cancellation $cancellation = null, ParseMode $captionMode = ParseMode::Plain): array
    {
        $form = new \Amp\Http\Client\Form();
        $form->addField('chat_id', $chatId);
        if ($threadId !== null && $threadId !== '') {
            $form->addField('message_thread_id', $threadId);
        }
        if ($caption !== null) {
            foreach (self::captionFields($caption, $captionMode) as $field => $value) {
                $form->addField($field, $value);
            }
        }
        $form->addStream($kind->value, \Amp\Http\Client\BufferedContent::fromString($content, 'application/octet-stream'), $fileName);

        return self::expectArray($kind->method(), $this->call($kind->method(), [], $cancellation, null, $form));
    }

    /** the largest file the cloud Bot API takes from a bot; a local server (--local) takes up to 2000 MB */
    public const CLOUD_UPLOAD_MAX = 50_000_000;
    public const LOCAL_UPLOAD_MAX = 2_000_000_000;
    /** getFile of the cloud Bot API gives files up to 20 MB; a local server reads any file it has */
    public const CLOUD_DOWNLOAD_MAX = 20_000_000;
    public const LOCAL_DOWNLOAD_MAX = 2_000_000_000;

    /** The largest file this server takes from a bot: a local server is any but the cloud one. */
    public function uploadLimit(): int
    {
        return $this->baseUrl === self::DEFAULT_BASE_URL ? self::CLOUD_UPLOAD_MAX : self::LOCAL_UPLOAD_MAX;
    }

    /** The largest incoming file the server gives: 20 MB from the cloud, 2000 MB from a local server. */
    public function downloadLimit(): int
    {
        return $this->baseUrl === self::DEFAULT_BASE_URL ? self::CLOUD_DOWNLOAD_MAX : self::LOCAL_DOWNLOAD_MAX;
    }

    /**
     * Uploads a file from the disk as a stream by the method of its kind; the time grows with its size (a minute per
     * 20 MB on top of the usual), so a large video is not cut by the timeout of a message.
     *
     * @return array<array-key, mixed> the message
     */
    public function sendMediaFrom(\Mercurius\Messenger\MediaKind $kind, string $chatId, string $fileName, string $path, ?string $caption = null, ?string $threadId = null, ?Cancellation $cancellation = null, ParseMode $captionMode = ParseMode::Plain): array
    {
        $size = @\filesize($path);
        if ($size === false) {
            throw new TelegramException($kind->method(), \Mercurius\Messenger\SendErrorKind::NotFound, 0, 'the file to upload is not readable');
        }
        $form = new \Amp\Http\Client\Form();
        $form->addField('chat_id', $chatId);
        if ($threadId !== null && $threadId !== '') {
            $form->addField('message_thread_id', $threadId);
        }
        if ($caption !== null) {
            foreach (self::captionFields($caption, $captionMode) as $field => $value) {
                $form->addField($field, $value);
            }
        }
        $form->addStream($kind->value, \Amp\Http\Client\StreamedContent::fromFile($path, 'application/octet-stream'), $fileName);

        return self::expectArray($kind->method(), $this->call($kind->method(), [], $cancellation, $this->timeout + 60.0 * \ceil($size / 20_000_000), $form));
    }

    /**
     * A message of the Bot API without a file: sendLocation, sendContact, sendPoll; the topic is added when given.
     *
     * @param array<string, mixed> $params
     * @return array<array-key, mixed> the message
     */
    public function sendPlain(string $method, string $chatId, array $params, ?string $threadId = null, ?Cancellation $cancellation = null): array
    {
        $params = ['chat_id' => self::chatId($chatId)] + $params;
        if ($threadId !== null && $threadId !== '') {
            $params['message_thread_id'] = (int) $threadId;
        }

        return self::expectArray($method, $this->call($method, $params, $cancellation));
    }

    public function sendChatAction(
        string $chatId,
        string $action = 'typing',
        ?string $threadId = null,
        ?Cancellation $cancellation = null,
    ): void {
        $params = ['chat_id' => self::chatId($chatId), 'action' => $action];
        if ($threadId !== null) {
            $params['message_thread_id'] = (int) $threadId;
        }
        $this->call('sendChatAction', $params, $cancellation);
    }

    /**
     * Calls any Bot API method and returns its `result`.
     *
     * @param array<string, mixed> $params
     * @param float|null $timeout overrides the default timeout, seconds
     * @throws TelegramException
     */
    public function call(
        string $method,
        array $params = [],
        ?Cancellation $cancellation = null,
        ?float $timeout = null,
        ?\Amp\Http\Client\Form $form = null,
    ): mixed {
        if (\preg_match('/^[A-Za-z]+$/', $method) !== 1) {
            throw new \InvalidArgumentException('Invalid Bot API method name');
        }

        $request = new Request($this->baseUrl . '/bot' . $this->token . '/' . $method, 'POST');
        if ($form !== null) {
            $request->setBody($form);
        } else {
            $request->setHeader('content-type', 'application/json');
            $request->setBody(\json_encode($params === [] ? new \stdClass() : $params, \JSON_THROW_ON_ERROR));
        }
        $request->setTransferTimeout($timeout ?? $this->timeout);
        $request->setInactivityTimeout($timeout ?? $this->timeout);
        $request->setBodySizeLimit(self::BODY_SIZE_LIMIT);

        try {
            $response = $this->httpClient->request($request, $cancellation);
            $body = $response->getBody()->buffer($cancellation);
        } catch (CancelledException $e) {
            throw $e;
        } catch (HttpException|StreamException $e) {
            // Not chained: the original exception may reference the request URL with the token.
            throw new TelegramException(
                $method,
                SendErrorKind::Transient,
                0,
                $this->redact(\get_class($e) . ': ' . $e->getMessage()),
            );
        }

        $status = $response->getStatus();
        try {
            $data = \json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!\is_array($data)) {
            throw new TelegramException(
                $method,
                $status >= 500 ? SendErrorKind::Transient : SendErrorKind::Unknown,
                $status,
                "Unexpected non-JSON response (HTTP {$status})",
            );
        }

        if (($data['ok'] ?? false) === true) {
            return $data['result'] ?? null;
        }

        $parameters = self::arrayOrEmpty($data['parameters'] ?? null);

        throw TelegramException::fromApiError(
            $method,
            self::intOrNull($data['error_code'] ?? null) ?? $status,
            $this->redact(self::stringOrNull($data['description'] ?? null) ?? 'Unknown error'),
            self::intOrNull($parameters['retry_after'] ?? null),
        );
    }

    /**
     * Replaces every occurrence of the token (plain or URL-encoded) with `***`.
     */
    /**
     * The path of a file to download (`file_path`) and its size; a bot gets files up to 20 MB.
     *
     * @return array<array-key, mixed>
     * @throws TelegramException
     */
    public function getFile(string $fileId, ?Cancellation $cancellation = null): array
    {
        return self::expectArray('getFile', $this->call('getFile', ['file_id' => $fileId], $cancellation));
    }

    /**
     * The bytes of a file by its `file_path`, read up to `$maxBytes`: a longer body gives null. Errors are swallowed
     * into null: the URL carries the token and must not reach a message.
     */
    public function downloadFile(string $path, int $maxBytes, ?Cancellation $cancellation = null): ?string
    {
        if (!self::isFilePath($path)) {
            return null;
        }
        if (\str_starts_with($path, '/')) {
            // a local server (--local) does not serve files over HTTP: the path is on its disk
            return $this->localFile === null ? null : ($this->localFile)($path, $maxBytes);
        }
        $request = new Request($this->baseUrl . '/file/bot' . $this->token . '/' . $path);
        $request->setTransferTimeout(120);
        $request->setInactivityTimeout(60);
        $request->setBodySizeLimit($maxBytes + 1);
        try {
            $response = $this->httpClient->request($request, $cancellation);
            if ($response->getStatus() !== 200) {
                return null;
            }
            $body = $response->getBody()->buffer($cancellation, $maxBytes + 1);
        } catch (CancelledException $e) {
            throw $e;
        } catch (\Throwable) {
            return null;
        }

        return \strlen($body) > $maxBytes ? null : $body;
    }

    /**
     * The file of `getFile` written onto the disk as it comes: a local server gives files of gigabytes. False — it did
     * not come whole; nothing is left at $to.
     */
    public function downloadFileTo(string $path, string $to, int $maxBytes, ?Cancellation $cancellation = null): bool
    {
        if (!self::isFilePath($path)) {
            return false;
        }
        if (\str_starts_with($path, '/')) {
            return $this->localCopy !== null && ($this->localCopy)($path, $to, $maxBytes);
        }
        $request = new Request($this->baseUrl . '/file/bot' . $this->token . '/' . $path);
        $request->setTransferTimeout(3600);
        $request->setInactivityTimeout(60);
        $request->setBodySizeLimit($maxBytes + 1);
        $done = false;
        try {
            $response = $this->httpClient->request($request, $cancellation);
            if ($response->getStatus() === 200) {
                $file = \Amp\File\openFile($to, 'w');
                try {
                    $done = \Amp\ByteStream\pipe($response->getBody(), $file, $cancellation) <= $maxBytes;
                } finally {
                    $file->close();
                }
            }
        } catch (CancelledException $e) {
            @\unlink($to);
            throw $e;
        } catch (\Throwable) {
            $done = false;
        }
        if (!$done) {
            @\unlink($to);
        }

        return $done;
    }

    /** A local server's path names the bot's own directory "<id>:<token>/…": a colon is allowed there only. */
    private static function isFilePath(string $path): bool
    {
        $pattern = \str_starts_with($path, '/') ? '#^/[A-Za-z0-9_./:-]+$#' : '#^[A-Za-z0-9_./-]+$#';
        return \preg_match($pattern, $path) === 1 && !\str_contains($path, '..');
    }

    public function redact(string $text): string
    {
        return \str_replace([$this->token, \rawurlencode($this->token)], '***', $text);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function expectArray(string $method, mixed $result): array
    {
        if (!\is_array($result)) {
            throw new TelegramException($method, SendErrorKind::Unknown, 0, 'Unexpected result type');
        }

        return $result;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return \is_int($value) ? $value : null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arrayOrEmpty(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    private static function chatId(string $chatId): int|string
    {
        return \preg_match('/^-?\d{1,19}$/', $chatId) === 1 ? (int) $chatId : $chatId;
    }

    /** @return array{caption: string, parse_mode?: string} */
    private static function captionFields(string $caption, ParseMode $mode): array
    {
        $formatted = self::formatted($caption, $mode);
        return ['caption' => $formatted['text']] + (isset($formatted['parse_mode']) ? ['parse_mode' => $formatted['parse_mode']] : []);
    }

    /**
     * The `text` and `parse_mode` parameters; common Markdown is converted to Telegram HTML.
     *
     * @return array{text: string, parse_mode?: string}
     */
    private static function formatted(string $text, ParseMode $parseMode): array
    {
        return match ($parseMode) {
            ParseMode::Plain => ['text' => $text],
            ParseMode::Markdown => ['text' => MarkdownToTelegramHtml::convert($text), 'parse_mode' => 'HTML'],
            ParseMode::Html => ['text' => $text, 'parse_mode' => 'HTML'],
            ParseMode::MarkdownV2 => ['text' => $text, 'parse_mode' => 'MarkdownV2'],
        };
    }
}
