# BRIEF — mercurius-messenger-telegram

Адаптер Telegram Bot API для общей модели мессенджера `opencck/mercurius-messenger`: `Messenger` для Telegram, разбор
`Update` в нормализованные входящие, long polling и обработка тела webhook, перевод Markdown моделей в HTML Telegram.
Компонент — часть Меркуриуса (`opencck/mercurius`), подключается сабмодулем в `packages/messenger-telegram/` и не зависит от
приложения; пространство имён — `Mercurius\Messenger\Telegram`.

## Назначение и границы

В компоненте:

- клиент Bot API (`TelegramApi`) и ошибки с видом `SendErrorKind`;
- `TelegramMessenger`: отправка частями, правки, кнопки (данные до 64 байт), файлы и медиа, темы форума, опросы,
  контакты, геоточки, права бота, реакции;
- разбор `Update` (`UpdateParser`) в сообщения, нажатия, посты и членство, с нормализованными полями общей модели;
- long polling и обработка тела webhook с проверкой секрета;
- перевод Markdown моделей в HTML Telegram.

В компоненте общей модели (`messenger`): интерфейсы, типы сообщений, возможности, маршрутизация, очередь по чатам, тест
договора мессенджера.

В приложении остаётся:

- HTTP-сервер, маршрут webhook и регистрация вебхука (`APP_URL`, `TELEGRAM_MODE`); компонент обрабатывает только тело;
- путь к Telegram (прокси, VLESS — компонент `connectors`) и чтение файлов локального сервера Bot API (замыкание `localFile`);
- что делать с сообщением: доступ, участники, агентский цикл.

## Как устроено

| Класс | Что делает |
|-------|------------|
| `TelegramApi`, `TelegramException` | Тонкий клиент Bot API: таймаут 30 с, `baseUrl` для локального сервера, ошибки с `SendErrorKind`, токен не попадает в ошибки |
| `TelegramMessenger` | `Messenger` для Telegram: части по 4096, повтор плоским текстом при отказе разметки, не чаще раза в секунду на чат, окно flood после 429, правка без изменений — пустая операция |
| `UpdateParser` | `Update` → входящее сообщение, нажатие, пост или членство; боты, посты и правки — только если включены |
| `LongPolling` | Цикл `getUpdates`: offset, дедупликация, снятие вебхука, паузы 1–60 с при ошибках, `stop()` |
| `WebhookProcessor`, `WebhookRequestValidator` | Тело webhook и проверка секретного заголовка за постоянное время; обработчики работают после ответа 200 |
| `MarkdownToTelegramHtml` | Обычный Markdown моделей в HTML Telegram, в том числе недописанный текст потока |

## Решения

- **Тот же `Messenger`, что у других мессенджеров:** компонент реализует интерфейсы `messenger` и проходит его
  `Testing\MessengerContract`.
- **Пространство имён не меняется при выносе** (`Mercurius\Messenger\Telegram`): код приложения остался прежним.
- **Предел данных кнопки — 64 байта — у мессенджера:** длиннее — неудачный `SendResult` (`bad_format`) без вызова API.
- **Разметка с отступлением:** при отказе Telegram разобрать HTML текст уходит без маркеров, ответ не теряется.
- **Темп отправки в мессенджере:** не чаще раза в секунду на чат, правки склеиваются, после 429 — окно ожидания.
- **Long polling переживает любую ошибку:** пишет её в журнал и опрашивает снова с растущей паузой.
- **Секреты:** токен бота и секрет webhook — `#[\SensitiveParameter]`, в ошибки не попадают.
- **Файл, который не скачался, — предупреждение в журнале** `Telegram file was not downloaded` с причиной (`getFile`,
  `no_path`, `too_big`, `fetch`); `download()` по-прежнему возвращает null, токен и путь локального сервера в журнал
  не попадают.
- **Образец — адаптер Telegram hermes;** взятое отмечено ссылками `ref:` в коде (`MarkdownToTelegramHtml`,
  `LongPolling`, `TelegramMessenger`).

## Проверки

- `composer check` — PHPUnit, PHPStan (уровень `max`), Psalm (`errorLevel="1"`); юнит-тестам сеть не нужна —
  поддельный сервер Bot API (`test/Support/FakeTelegramServer`).
- `composer test-integration` — группа `integration`: настоящий Bot API с `TELEGRAM_BOT_TOKEN`; запускается на сервере
  проекта, не в CI.
- CI (`.github/workflows/ci.yml`): одна задача, PHP 8.2, push и pull request в `master`, изменения только в `*.md` не
  запускают, `cancel-in-progress`, кеш Composer и анализаторов, 10 минут; без сети и секретов.

## Связь с Меркуриусом

- [Мессенджеры: общая модель](../../brief/channels.md#мессенджеры-общая-модель) — компоненты мессенджеров и как добавить мессенджер.
- [Telegram: группы, каналы и темы](../../brief/channels.md#telegram-группы-каналы-и-темы) — группы, посты, форум.
- [Telegram: прокси и локальный сервер Bot API](../../brief/channels.md#telegram-прокси-и-локальный-сервер-bot-api) — `baseUrl`, `localFile`, прокси.
- [Как сделано: мессенджер, модель и участники](../../brief/architecture.md#как-сделано-мессенджер-модель-и-участники) — поток ответа правками, разметка, webhook и long polling.
- [Качество кода и CI](../../brief/requirements.md#качество-кода-и-ci) — общие правила проверок.
