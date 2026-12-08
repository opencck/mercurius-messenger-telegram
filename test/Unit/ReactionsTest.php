<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Telegram\Test\Unit;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\ReactionMessenger;
use Mercurius\Messenger\Telegram\TelegramApi;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Telegram\Test\Support\FakeTelegramServer;

final class ReactionsTest extends AsyncTestCase
{
    public function testReactionGoesAsSetMessageReaction(): void
    {
        $server = new FakeTelegramServer();
        $messenger = new TelegramMessenger(new TelegramApi(FakeTelegramServer::TOKEN, $server->client()), 0.0);

        self::assertInstanceOf(ReactionMessenger::class, $messenger);
        self::assertTrue($messenger->react('-1005', '42', '👀'));
        self::assertTrue($messenger->unreact('-1005', '42', '👀'));

        $calls = $server->params('setMessageReaction');
        self::assertSame(['chat_id' => -1005, 'message_id' => 42, 'reaction' => [['type' => 'emoji', 'emoji' => '👀']]], $calls[0]);
        self::assertSame(['chat_id' => -1005, 'message_id' => 42, 'reaction' => []], $calls[1]);
    }

    public function testAFailedReactionIsFalse(): void
    {
        $server = new FakeTelegramServer();
        $server->respondError('setMessageReaction', 400, 'Bad Request: REACTION_INVALID');
        $messenger = new TelegramMessenger(new TelegramApi(FakeTelegramServer::TOKEN, $server->client()), 0.0);

        self::assertFalse($messenger->react('-1005', '42', '🦄'));
    }
}
