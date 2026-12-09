# mercurius-messenger-telegram

[English](README.md) | **Русский** | [中文](README.cn.md)

Адаптер Telegram Bot API для [mercurius-messenger](https://github.com/opencck/mercurius-messenger): `Messenger` для Telegram, разбор обновлений в общую модель сообщения, webhook и long polling.

Часть проекта [Меркуриус (Меркурий, Mercurius)](https://github.com/opencck/mercurius) — автономного персонального агента. Компонент не зависит от приложения Меркуриуса и может использоваться отдельно.

**Статус:** ранняя разработка.

**Стек:** PHP 8.2+, AMPHP v3, `amphp/http-client` 5.

## Установка

Пакета пока нет на Packagist, он ставится из GitHub:

```bash
composer config repositories.mercurius-messenger vcs https://github.com/opencck/mercurius-messenger
composer config repositories.mercurius-messenger-telegram vcs https://github.com/opencck/mercurius-messenger-telegram
composer require opencck/mercurius-messenger-telegram:dev-master
```

Нужны расширения `json` и `mbstring`.

## Использование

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
        $result = $this->messenger->send(new OutgoingMessage($message->chatId, 'Вы написали: ' . $message->text));
        if (!$result->success) {
            // $result->errorKind, $result->retryAfter, $result->error
        }
    }
};

$me = $api->getMe();
$polling = new LongPolling($api, new UpdateParser(botId: $me['id']), $handler);
$polling->run(); // до $polling->stop() или отмены, переданной в run()
```

### Webhook

HTTP-сервер — забота приложения; компонент обрабатывает тело запроса:

```php
use Mercurius\Messenger\Telegram\WebhookProcessor;
use Mercurius\Messenger\Telegram\WebhookRequestValidator;

$api->setWebhook('https://example.com/telegram', $secret, ['message']);
$webhook = new WebhookProcessor($secret, new UpdateParser(), $handler);

// в обработчике запроса:
$accepted = $webhook->process($request->getHeader(WebhookRequestValidator::SECRET_HEADER), $body);
// false — ответить 403; true — ответить 200 (обработчики работают уже после ответа)
```

## Основные интерфейсы

| Тип | Назначение |
|-----|------------|
| `Telegram\MarkdownToTelegramHtml` | переводит обычный Markdown языковых моделей (`ParseMode::Markdown`) в HTML Telegram; работает и с недописанным текстом потока |
| `Telegram\TelegramApi` | тонкий асинхронный клиент Bot API; ошибки — `TelegramException` с `SendErrorKind`; токен не попадает в ошибки; работает с локальным `telegram-bot-api` (`baseUrl`): в режиме `--local` `getFile` отдаёт путь на диске сервера, его читает замыкание `localFile`, которое передаёт приложение |
| `Telegram\TelegramMessenger` | `Messenger` для Telegram: разбиение по 4096 единиц UTF-16, повтор плоским текстом при отказе разметки, не чаще раза в секунду на чат, локальное окно flood после 429, правка без изменений — пустая операция |
| `Telegram\UpdateParser` | Telegram `Update` → `?IncomingMessage` (текст или подпись, вложения; боты, посты пабликов и правки, если не включены, отбрасываются); `parseCallback()` → `?IncomingCallback`; `parseMembership()` → `?IncomingMembership`; `parsePost()` → `?IncomingPost` |
| `Telegram\UpdateParser` (`allowBots`) | с `allowBots: true` сообщения других ботов в группах приходят с флагом `IncomingMessage::$fromBot`; личное сообщение бота и свои — никогда |
| `Telegram\LongPolling` | цикл `getUpdates` с учётом offset, дедупликацией, паузами при ошибках и `stop()` |
| `Telegram\WebhookProcessor`, `Telegram\WebhookRequestValidator` | обработка тела webhook и проверка секрета за постоянное время |

## Проверки

```bash
composer install
composer check             # юнит-тесты, PHPStan (max), Psalm (уровень 1)
composer test-integration  # вызывает настоящий Bot API; нужен TELEGRAM_BOT_TOKEN
```

## Лицензия

[MIT](LICENSE)
