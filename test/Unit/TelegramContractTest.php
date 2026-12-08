<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Telegram\Test\Unit;

use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\Telegram\TelegramApi;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Telegram\Test\Support\FakeTelegramServer;
use Mercurius\Messenger\Testing\MessengerContract;

final class TelegramContractTest extends MessengerContract
{
    private ?FakeTelegramServer $server = null;

    protected function messenger(): Messenger
    {
        $this->server ??= new FakeTelegramServer();
        return new TelegramMessenger(new TelegramApi(FakeTelegramServer::TOKEN, $this->server->client()), 0.0);
    }

    protected function chatId(): string
    {
        return '1001';
    }
}
