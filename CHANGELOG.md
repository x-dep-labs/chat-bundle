# Журнал изменений

Формат — [Keep a Changelog](https://keepachangelog.com/ru/1.1.0/), версии — [Semantic Versioning](https://semver.org/lang/ru/). Что входит в публичный контракт и как обновляться — [UPGRADE.md](UPGRADE.md).

## [1.0.1] — 2026-12-03

### Документация

- Добавлено [руководство разработчика](docs/development.md) об авторизации, режимах хранения, работе с фото и проверках миграций.
- Уточнены правила отсчёта срока хранения, поведение при сбое удаления фото и условия пробного запуска очистки.

## [1.0.0] — 2026-12-02

Первая версия пакета `x-dep/chat-bundle`: локальное хранение чатов для [`x-dep/ai-bundle`](https://github.com/x-dep-labs/ai-bundle). Требует `x-dep/ai-bundle` ^2.1.

### Добавлено

- `Chat`: диалоги с владельцем (`start`, `claim`, `exists`, `conversationsOf`), ход с фото (`reply`), реплика сотрудника (`staffSaid`), переписка (`messages`), принятые осмотром фото (`acceptedPhotos`), удаление (`forget`, `forgetOwner`).
- `PhotoStore`: приём фото с приведением к JPEG без метаданных (`accept`), фото для хода (`images`), чтение (`read`), удаление (`delete`). Отказ — `PhotoRejected` с кодом и текстом для человека.
- Настройка `xdep_chat`: `retention_days`, `storage_dir`, `messages`, `photos.*`.
- Таблицы `xdep_chat_conversation`, `xdep_chat_message`, `xdep_chat_photo`; миграция переноса из `xdep_ai_message`.
- Команды `xdep:chat:purge` и `xdep:chat:import-ai-messages`.
