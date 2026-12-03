# Аудит совместимости с 3x-ui 3.12.0

Проверены исходники и OpenAPI официального тега `v3.12.0`. [Тег](https://github.com/MHSanaei/3x-ui/releases/tag/v3.12.0) · [OpenAPI тега](https://github.com/MHSanaei/3x-ui/blob/v3.12.0/docs/public/openapi.json)

| Возможность | Подтверждённый контракт | Состояние в CMS |
| --- | --- | --- |
| Возможности API | `GET /panel/api/openapi.json` | Чтение списка известных методов с кешем, проверкой формата и привязкой к настройкам соединения |
| Инвентаризация | `GET /clients/export`, `GET /clients/get/{email}`, `GET /clients/list/paged` | Подключён export для совпадающих записей с одним inbound, иначе точечная проверка. Paged возвращает сокращённые записи без UUID и паролей |
| Пакетное создание | `POST /clients/bulkCreate` принимает массив записей `{client, inboundIds}` | Возможность определяется по OpenAPI. Пакетная запись ещё не подключена |
| Пакетное прикрепление | `POST /clients/bulkAttach`, `GET /clients/bulkAttach/{id}` | Возможность определяется по OpenAPI. Пакетная запись ещё не подключена |
| REALITY Watch | `GET /realityWatch/list`, `GET /realityWatch/status/{id}` и отдельные POST для save, switch и test | Возможность определяется. Генерация SNI и short ID исправлена. Управление Target и Watch ещё не подключено |
| Резервные копии | `GET /server/getDb`, `POST /server/importDB` с файлом `db` | Подключены ручное чтение через HTTPS, шифрованное хранение и проверка целостности. Восстановление ещё не подключено |
| Метрики и логи | `GET /server/xrayMetricsState`, history и observatory. Логи доступны отдельными штатными методами | Текущая диагностика панели и портов CMS сохраняется. История и туннельный мониторинг в админке ещё не подключены |
| HWID, группы, устройства | POST блокировки HWID, GET групп, GET и методы записи WireGuard Devices | Обнаружение по OpenAPI. Текущая работа HWID сохраняется. Новые операции ещё не подключены |
| Удалённый перезапуск | `POST /server/restartXrayService` | Обнаружение по OpenAPI. Новый интерфейс перезапуска ещё не подключён |
| MCP | `POST /panel/api/mcp`, доступ зависит от настройки панели | API проверен по исходникам. Интеграция помощника ещё не подключена |

Маршруты в таблице приведены относительно `/panel/api`, кроме строк с полным путём. Наличие операции в OpenAPI не подтверждает доступ по конкретному токену. Ограниченные токены могут получить 403 даже при рабочем API. Пакетные операции могут пометить ядро для перезапуска. [Контроллер API](https://github.com/MHSanaei/3x-ui/blob/v3.12.0/internal/web/controller/api.go) · [Контроллер клиентов](https://github.com/MHSanaei/3x-ui/blob/v3.12.0/internal/web/controller/client.go)

## Компоненты плагина

- `ServerClientFactory` выбирает 3x-ui или существующий адаптер Native Xray. Запрос OpenAPI выполняется только для клиента 3x-ui.
- `ConfigurationSyncService` индексирует входящие записи по клиентскому идентификатору и имени, сохраняет подтверждённые снимки и обновляет ревизии затронутых подписок.
- `ServerRecoveryController` сохраняет проверку целевого сервера и очередь операций. Восстановление подтверждает снимки только в затронутой подписке.
- `TrafficSyncService` получает удалённые счётчики. `AutomationRepository` под блокировкой строки принимает показания текущего поколения. Действующий путь явного сброса трафика очищает накопленную базу.
- `VpnSubscriptionEndpointService` сохраняет проверки доступа. Формирование профиля использует общую нормализацию REALITY и подтверждённый снимок.

## Пакетное восстановление

Проверено по исходникам тега 3x-ui v3.12.0. `POST /panel/api/clients/bulkCreate` принимает список объектов с `client` и `inboundIds`. `POST /panel/api/clients/bulkAttach` принимает списки `emails` и `inboundIds`. CMS использует массовое прикрепление для записей с совпадающими ключом, subId и политикой доступа. Данные из пакетного ответа считаются предварительными до чтения inbound и клиентского инвентаря.

[Контроллер API](https://github.com/MHSanaei/3x-ui/blob/v3.12.0/internal/web/controller/client.go)
[Реализация массовых операций](https://github.com/MHSanaei/3x-ui/blob/v3.12.0/internal/web/service/client_bulk.go)
