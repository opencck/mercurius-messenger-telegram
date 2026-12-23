<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Telegram\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\Telegram\TelegramApi;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Telegram\Test\Support\FakeTelegramServer;

/**
 * What the Bot API sends besides text: photos, audio, video, voice, animations, a location, a contact, a poll.
 */
final class RichContentTest extends AsyncTestCase
{
    private FakeTelegramServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new FakeTelegramServer();
    }

    private function messenger(): TelegramMessenger
    {
        return new TelegramMessenger(new TelegramApi(FakeTelegramServer::TOKEN, $this->server->client()), 0.0);
    }

    private function multipart(string $method): string
    {
        /** @var mixed $raw */
        $raw = $this->server->params($method)[0]['multipart'] ?? '';
        return \is_string($raw) ? $raw : '';
    }

    /**
     * A file is uploaded from the disk as a stream: a video of hundreds of megabytes never sits in memory whole. The
     * limit is that of the server: 50 MB of the cloud Bot API, 2000 MB of a local one.
     */
    public function testAFileGoesFromTheDiskUpToTheLimitOfTheServer(): void
    {
        $this->server->respondOk('sendVideo', ['message_id' => 9, 'video' => ['file_id' => 'BAACclip']]);
        $file = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'tg-' . \bin2hex(\random_bytes(6)) . '.mp4';
        \file_put_contents($file, 'VIDEO-BYTES');
        try {
            $result = $this->messenger()->sendMediaFrom('-1001', MediaKind::Video, 'clip.mp4', $file, 'Ролик', '119');
            self::assertSame('BAACclip', $result->fileId, 'the file is taken again by the id Telegram gave it');
        } finally {
            @\unlink($file);
        }

        self::assertTrue($result->success);
        self::assertStringContainsString('VIDEO-BYTES', $this->multipart('sendVideo'));
        self::assertStringContainsString('clip.mp4', $this->multipart('sendVideo'));
        self::assertSame(50_000_000, $this->messenger()->uploadLimit());
        $local = new TelegramMessenger(new TelegramApi(FakeTelegramServer::TOKEN, $this->server->client(), 'http://telegram-api:8081'), 0.0);
        self::assertSame(2_000_000_000, $local->uploadLimit());
    }

    public function testEachMediaKindGoesByItsOwnMethodAndField(): void
    {
        foreach (MediaKind::cases() as $kind) {
            $this->server->respondOk($kind->method(), ['message_id' => 5]);
        }

        foreach (MediaKind::cases() as $kind) {
            $result = $this->messenger()->sendMedia('-1001', $kind, 'file.bin', 'BYTES', 'Подпись', '119');
            self::assertTrue($result->success, $kind->value);
            $multipart = $this->multipart($kind->method());
            self::assertStringContainsString('name="' . $kind->value . '"; filename="file.bin"', $multipart, $kind->value);
            self::assertStringContainsString("name=\"message_thread_id\"\r\n\r\n119\r\n", $multipart);
            self::assertStringContainsString("name=\"caption\"\r\n\r\nПодпись\r\n", $multipart);
        }
        self::assertSame(['sendDocument', 'sendPhoto', 'sendAudio', 'sendVideo', 'sendVoice', 'sendAnimation'], array_map(static fn(MediaKind $k): string => $k->method(), MediaKind::cases()));
    }

    public function testACaptionTakesTheMarkupOfItsMode(): void
    {
        $this->server->respondOk('sendPhoto', ['message_id' => 5]);
        $this->server->respondOk('sendDocument', ['message_id' => 6]);
        $file = (string) \tempnam(\sys_get_temp_dir(), 'tg');
        try {
            self::assertTrue($this->messenger()->sendMedia('-1001', MediaKind::Photo, 'a.png', 'BYTES', '**Жирно** и `код`', '119', ParseMode::Markdown)->success);
            self::assertTrue($this->messenger()->sendMediaFrom('-1001', MediaKind::Document, 'a.txt', $file, '**Жирно**', null, ParseMode::Markdown)->success);
        } finally {
            @\unlink($file);
        }

        self::assertStringContainsString("name=\"parse_mode\"\r\n\r\nHTML\r\n", $this->multipart('sendPhoto'));
        self::assertStringContainsString('<b>Жирно</b> и <code>код</code>', $this->multipart('sendPhoto'));
        self::assertStringContainsString('<b>Жирно</b>', $this->multipart('sendDocument'));
    }

    public function testWithoutAModeACaptionIsPlain(): void
    {
        $this->server->respondOk('sendDocument', ['message_id' => 5]);
        self::assertTrue($this->messenger()->sendFile('-1001', 'a.txt', 'BYTES', '**как есть**')->success);

        self::assertStringContainsString('**как есть**', $this->multipart('sendDocument'));
        self::assertStringNotContainsString('parse_mode', $this->multipart('sendDocument'));
    }

    public function testACaptionWithRefusedMarkupGoesOnceMorePlain(): void
    {
        $this->server->respondError('sendPhoto', 400, "Bad Request: can't parse entities");
        $this->server->respondOk('sendPhoto', ['message_id' => 6]);
        $result = $this->messenger()->sendMedia('-1001', MediaKind::Photo, 'a.png', 'BYTES', '**Жирно**', null, ParseMode::Markdown);

        self::assertSame('6', $result->messageId);
        self::assertCount(2, $this->server->params('sendPhoto'));
        $second = $this->server->params('sendPhoto')[1]['multipart'] ?? '';
        self::assertIsString($second);
        self::assertStringNotContainsString('parse_mode', $second);
        self::assertStringNotContainsString('**', $second);
        self::assertStringContainsString('Жирно', $second);
    }

    /** Telegram counts the caption after its markup is read, in UTF-16 units: an emoji is two. */
    public function testACaptionOverTheLimitIsRefusedBeforeItIsSent(): void
    {
        $this->server->respondOk('sendPhoto', ['message_id' => 5]);
        $link = '[слово](https://example.com/' . \str_repeat('a', 200) . ') ';
        $fits = $link . '**' . \str_repeat('я', 1018) . '**';
        self::assertTrue($this->messenger()->sendMedia('-1001', MediaKind::Photo, 'a.png', 'B', $fits, null, ParseMode::Markdown)->success);

        $long = $this->messenger()->sendMedia('-1001', MediaKind::Photo, 'a.png', 'B', \str_repeat('я', 1023) . '👀', null, ParseMode::Markdown);
        self::assertSame(SendErrorKind::TooLong, $long->errorKind);
        self::assertStringContainsString('1025', (string) $long->error);
        self::assertStringContainsString('1024', (string) $long->error);
        self::assertCount(1, $this->server->params('sendPhoto'), 'nothing of the long one is sent');
    }

    public function testTheTextOfAPhotoIsEditedAsItsCaption(): void
    {
        $this->server->respondError('editMessageText', 400, 'Bad Request: there is no text in the message to edit');
        $this->server->respondOk('editMessageCaption');
        self::assertTrue($this->messenger()->edit('-1001', '7', '**Новое**', ParseMode::Markdown)->success);

        $params = $this->server->params('editMessageCaption')[0];
        self::assertSame('<b>Новое</b>', $params['caption'] ?? null);
        self::assertSame('HTML', $params['parse_mode'] ?? null);
    }

    public function testALongTextForAPhotoIsRefusedNotCut(): void
    {
        $this->server->respondError('editMessageText', 400, 'Bad Request: there is no text in the message to edit');
        $result = $this->messenger()->edit('-1001', '7', \str_repeat('я', 1025), ParseMode::Markdown);

        self::assertSame(SendErrorKind::TooLong, $result->errorKind);
        self::assertSame([], $this->server->params('editMessageCaption'));
    }

    public function testLocationContactAndPoll(): void
    {
        $this->server->respondOk('sendLocation', ['message_id' => 6]);
        $this->server->respondOk('sendContact', ['message_id' => 7]);
        $this->server->respondOk('sendPoll', ['message_id' => 8]);
        $messenger = $this->messenger();

        self::assertSame('6', $messenger->sendLocation('1001', 12.93, 100.88, '5')->messageId);
        self::assertSame('7', $messenger->sendContact('1001', '+66123456789', 'Сергей', 'Иванов')->messageId);
        self::assertSame('8', $messenger->sendPoll('1001', 'Куда идём?', ['Пляж', 'Горы'], false, true)->messageId);

        self::assertSame(['chat_id' => 1001, 'latitude' => 12.93, 'longitude' => 100.88, 'message_thread_id' => 5], $this->server->params('sendLocation')[0]);
        self::assertSame(['chat_id' => 1001, 'phone_number' => '+66123456789', 'first_name' => 'Сергей', 'last_name' => 'Иванов'], $this->server->params('sendContact')[0]);
        self::assertSame(['chat_id' => 1001, 'question' => 'Куда идём?', 'options' => [['text' => 'Пляж'], ['text' => 'Горы']], 'is_anonymous' => false, 'allows_multiple_answers' => true], $this->server->params('sendPoll')[0]);
    }

    public function testARefusedPollIsAFailure(): void
    {
        $this->server->respondError('sendPoll', 400, 'Bad Request: poll must have at least 2 options');

        $result = $this->messenger()->sendPoll('1001', 'Один?', ['Да'], true, false);

        self::assertFalse($result->success);
    }
}
