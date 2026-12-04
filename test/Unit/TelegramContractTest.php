<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Telegram\Test\Unit;

use Mercurius\Messenger\Channel;
use Mercurius\Messenger\Telegram\TelegramApi;
use Mercurius\Messenger\Telegram\TelegramChannel;
use Mercurius\Messenger\Telegram\Test\Support\FakeTelegramServer;
use Mercurius\Messenger\Testing\ChannelContract;

final class TelegramContractTest extends ChannelContract
{
    private ?FakeTelegramServer $server = null;

    protected function channel(): Channel
    {
        $this->server ??= new FakeTelegramServer();
        return new TelegramChannel(new TelegramApi(FakeTelegramServer::TOKEN, $this->server->client()), 0.0);
    }

    protected function chatId(): string
    {
        return '1001';
    }
}
