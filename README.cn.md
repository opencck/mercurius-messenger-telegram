# mercurius-messenger-telegram

[English](README.md) | [Русский](README.ru.md) | **中文**

> 本文由模型翻译，尚未经人工审校；如有出入，以英文版为准。

[mercurius-messenger](https://github.com/opencck/mercurius-messenger) 的 Telegram Bot API 适配器：Telegram 的 `Messenger`、把更新解析为通用消息模型、webhook 和长轮询。

[Mercurius](https://github.com/opencck/mercurius) 的一部分——一个自主的个人智能体。该包不依赖 Mercurius 应用，可以单独使用。

**状态：** 早期开发。

**技术栈：** PHP 8.2+、AMPHP v3、`amphp/http-client` 5。

## 安装

该包尚未发布到 Packagist；请从 GitHub 安装：

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer config repositories.mercurius-messenger-telegram vcs https://github.com/opencck/mercurius-messenger-telegram
composer require opencck/mercurius-messenger-telegram:dev-master
```

需要 `json` 和 `mbstring` 扩展。

## 用法

### 长轮询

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

HTTP 服务器由应用提供；该包处理请求体：

```php
use Mercurius\Messenger\Telegram\WebhookProcessor;
use Mercurius\Messenger\Telegram\WebhookRequestValidator;

$api->setWebhook('https://example.com/telegram', $secret, ['message']);
$webhook = new WebhookProcessor($secret, new UpdateParser(), $handler);

// inside the request handler:
$accepted = $webhook->process($request->getHeader(WebhookRequestValidator::SECRET_HEADER), $body);
// false: answer 403; true: answer 200 (handlers run after the response)
```

## 主要接口

| 类型 | 用途 |
|------|---------|
| `Telegram\MarkdownToTelegramHtml` | 把语言模型常用的 Markdown（`ParseMode::Markdown`）转换为 Telegram HTML；对未完成的流式文本也安全 |
| `Telegram\TelegramApi` | 轻量的异步 Bot API 客户端；错误变为带 `SendErrorKind` 的 `TelegramException`；令牌绝不会出现在错误中；可配合本地 `telegram-bot-api`（`baseUrl`）使用：在 `--local` 模式下，`getFile` 给出服务器磁盘上的路径，由应用传入的 `localFile` 闭包读取 |
| `Telegram\TelegramMessenger` | Telegram 的 `Messenger`：按 4096 个 UTF-16 单元拆分、格式被拒绝时以纯文本重试、每个聊天每秒一次发送、收到 429 后的本地洪水窗口、未改变的编辑不执行任何操作 |
| `Telegram\UpdateParser` | Telegram `Update` → `?IncomingMessage`（文本或说明文字、附件；忽略机器人、频道帖子，除非启用否则忽略编辑）；`parseCallback()` → `?IncomingCallback`；`parseMembership()` → `?IncomingMembership`；`parsePost()` → `?IncomingPost` |
| `Telegram\UpdateParser` (`allowBots`) | `allowBots: true` 让群组中其他机器人的消息通过，并标记为 `IncomingMessage::$fromBot`；机器人的私聊消息和机器人自己的消息始终被丢弃 |
| `Telegram\LongPolling` | 带偏移量跟踪、去重、退避和 `stop()` 的 `getUpdates` 循环 |
| `Telegram\WebhookProcessor`、`Telegram\WebhookRequestValidator` | webhook 请求体处理和常数时间的密钥检查 |

## 检查

```bash
composer install
composer check             # unit tests, PHPStan (max), Psalm (level 1)
composer test-integration  # calls the real Bot API; needs TELEGRAM_BOT_TOKEN
```

## 许可证

[MIT](LICENSE)
