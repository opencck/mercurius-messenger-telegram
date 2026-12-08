# mercurius-messenger-telegram

**English** | [Русский](README.ru.md) | [中文](README.cn.md)

The Telegram Bot API adapter for [mercurius-messenger](https://github.com/opencck/mercurius-messenger): a `Messenger` for Telegram, update parsing into the common message model, webhook and long polling.

Part of [Mercurius](https://github.com/opencck/mercurius) — an autonomous personal agent. The package does not depend on the Mercurius application and can be used on its own.

**Status:** early development.

**Stack:** PHP 8.2+, AMPHP v3, `amphp/http-client` 5.

## Installation

The package is not on Packagist yet; install it from GitHub:

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer config repositories.mercurius-messenger-telegram vcs https://github.com/opencck/mercurius-messenger-telegram
composer require opencck/mercurius-messenger-telegram:dev-master
```

Requires the `json` and `mbstring` extensions.

## Usage

### Long polling

```php
use Amp\Http\Client\HttpClientBuilder;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\MessageHandler;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Telegram\LongPolling;
use Mercurius\Messenger\Telegram\TelegramApi;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Telegram\UpdateParser;

$api = new TelegramApi(getenv('TELEGRAM_BOT_TOKEN'), HttpClientBuilder::buildDefault());
$messenger = new TelegramMessenger($api);

$handler = new class ($messenger) implements MessageHandler {
    public function __construct(private TelegramMessenger $messenger) {}

    public function handle(IncomingMessage $message): void
    {
        $this->messenger->typing($message->chatId);
        $result = $this->messenger->send(new OutgoingMessage($message->chatId, 'You said: ' . $message->text));
        if (!$result->success) {
            // $result->errorKind, $result->retryAfter, $result->error
        }
    }
};

$me = $api->getMe();
$polling = new LongPolling($api, new UpdateParser(botId: $me['id']), $handler);
$polling->run(); // until $polling->stop() or a cancellation passed to run()
```

### Webhook

The HTTP server is the application's; the package processes the request body:

```php
use Mercurius\Messenger\Telegram\WebhookProcessor;
use Mercurius\Messenger\Telegram\WebhookRequestValidator;

$api->setWebhook('https://example.com/telegram', $secret, ['message']);
$webhook = new WebhookProcessor($secret, new UpdateParser(), $handler);

// inside the request handler:
$accepted = $webhook->process($request->getHeader(WebhookRequestValidator::SECRET_HEADER), $body);
// false: answer 403; true: answer 200 (handlers run after the response)
```

## Main interfaces

| Type | Purpose |
|------|---------|
| `Telegram\MarkdownToTelegramHtml` | converts the common Markdown of language models (`ParseMode::Markdown`) to Telegram HTML; safe on unfinished streamed text |
| `Telegram\TelegramApi` | thin async Bot API client; errors become `TelegramException` with a `SendErrorKind`; the token never appears in errors; works with a local `telegram-bot-api` (`baseUrl`): in `--local` mode `getFile` gives a path on the server's disk, read by the `localFile` closure the application passes |
| `Telegram\TelegramMessenger` | `Messenger` for Telegram: splitting at 4096 UTF-16 units, plain-text retry when formatting is rejected, one send per second per chat, local flood window after a 429, unchanged edits are no-ops |
| `Telegram\UpdateParser` | Telegram `Update` → `?IncomingMessage` (text or caption, attachments; ignores bots, public channel posts, edits unless enabled); `parseCallback()` → `?IncomingCallback`; `parseMembership()` → `?IncomingMembership`; `parsePost()` → `?IncomingPost` |
| `Telegram\UpdateParser` (`allowBots`) | `allowBots: true` lets messages of other bots in groups through, flagged `IncomingMessage::$fromBot`; a bot's private message and the bot's own are always dropped |
| `Telegram\LongPolling` | `getUpdates` loop with offset tracking, deduplication, back-off and `stop()` |
| `Telegram\WebhookProcessor`, `Telegram\WebhookRequestValidator` | webhook body processing and constant-time secret check |

## Checks

```bash
composer install
composer check             # unit tests, PHPStan (max), Psalm (level 1)
composer test-integration  # calls the real Bot API; needs TELEGRAM_BOT_TOKEN
```

## License

[MIT](LICENSE)
