# rasuvaeff/yii3-ab-testing-db

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/yii3-ab-testing-db.svg?label=stable)](https://packagist.org/packages/rasuvaeff/yii3-ab-testing-db)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/yii3-ab-testing-db.svg)](https://packagist.org/packages/rasuvaeff/yii3-ab-testing-db)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/yii3-ab-testing-db/build.yml?branch=master)](https://github.com/rasuvaeff/yii3-ab-testing-db/actions)
[![Static Analysis](https://img.shields.io/github/actions/workflow/status/rasuvaeff/yii3-ab-testing-db/static-analysis.yml?branch=master&label=static%20analysis)](https://github.com/rasuvaeff/yii3-ab-testing-db/actions)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/yii3-ab-testing-db/php)](https://packagist.org/packages/rasuvaeff/yii3-ab-testing-db)
[![License](https://img.shields.io/packagist/l/rasuvaeff/yii3-ab-testing-db.svg)](LICENSE.md)
[English version](README.md)

Эксперименты в таблице базы данных для
[`rasuvaeff/yii3-ab-testing`](https://github.com/rasuvaeff/yii3-ab-testing): запуск,
смена весов, таргетинг и остановка теста из консоли или из вашей админки, без выкладки.
Вторая таблица может хранить вариант каждого вошедшего пользователя на всех его
устройствах.

> Используете ИИ-ассистента? В [llms.txt](llms.txt) — краткий справочник по API, который можно передать модели.
> В проектах с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) при установке в `.agents/skills/` появляется и скилл пакета.

## Требования

- PHP 8.3 – 8.6, 64-битный
- `rasuvaeff/ab-testing` ^0.1
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.1 и драйвер: SQLite, PostgreSQL,
  MySQL или MariaDB
- в приложении — `rasuvaeff/yii3-ab-testing` ^3.0

## Установка

```bash
composer require rasuvaeff/yii3-ab-testing-db
```

Подключите миграции и создайте таблицы:

```php
// config/common/params.php
return [
    'yiisoft/db-migration' => [
        'sourceNamespaces' => ['Rasuvaeff\\Yii3AbTestingDb\\Migration'],
    ],
];
```

```bash
./yii migrate:up
```

Пакет связывает `ExperimentProvider`. Если вы связывали его сами, уберите эту строку.

## Использование

### Из консоли

```bash
./yii ab-testing:create checkout '{"control":50,"green":50}' control
./yii ab-testing:enable checkout
./yii ab-testing:reweight checkout '{"control":20,"green":80}'
./yii ab-testing:target checkout '{"type":"attribute","attribute":"device","value":"phone"}'
./yii ab-testing:target checkout everyone
./yii ab-testing:list
./yii ab-testing:disable checkout
```

| Команда | Что делает |
|---|---|
| `ab-testing:create <имя> <веса> <запасной вариант>` | Создаёт черновик. `--run` запускает сразу, `--targeting` и `--salt` — как в ядре |
| `ab-testing:enable <имя> [ревизия]` | Запускает тест |
| `ab-testing:disable <имя> [ревизия]` | Все видят запасной вариант |
| `ab-testing:reweight <имя> <веса> [ревизия]` | Новые веса. Кто уже получил вариант, сохраняет его, пока вес варианта больше нуля |
| `ab-testing:target <имя> <правило> [ревизия]` | Кто участвует; `everyone` убирает правило |
| `ab-testing:list` | Все эксперименты |

Каждое изменение увеличивает ревизию. Передайте ту, которую видели, и команда откажет,
если эксперимент с тех пор изменили.

Новые веса начинают в отчёте новый счёт: посетителей, распределённых при разных весах,
сравнивать нельзя.

### Из кода

```php
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;

$record = $experiments->create(new Experiment(
    name: 'checkout',
    variants: ['control' => 50, 'green' => 50],
    fallbackVariant: 'control',
    enabled: false, // черновик
));

$record = $experiments->enable('checkout', expectedRevision: $record->revision);
```

| Метод `DbExperimentRepository` | Ответ |
|---|---|
| `create($experiment)` | `ExperimentRecord`. Бросает `ExperimentAlreadyExistsException` |
| `update($experiment, $expectedRevision)` | Заменяет описание целиком |
| `enable()`, `disable()`, `reweight()`, `target()` | Меняют что-то одно. Без `expectedRevision` изменение применяется к тому, что есть |
| `get($name)`, `list()` | Записи, всегда мимо кэша |
| `getExperiments()` | То, что читает приложение, через кэш |

Изменение несуществующего эксперимента бросает `ExperimentNotFoundException`, старая
ревизия — `RevisionConflictException`. В `ExperimentRecord` лежат `experiment`,
`state` (`draft`, `running`, `stopped`) и `revision`.

### Один вариант на всех устройствах

По умолчанию вариант хранится в подписанной cookie браузера. Чтобы хранить его за
пользователем, свяжите хранилище и скажите middleware, кто вошёл:

```php
// config/common/di/ab-testing.php
use Rasuvaeff\AbTesting\Storage\AssignmentStore;
use Rasuvaeff\AbTesting\Web\UserIdProvider;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;

return [
    AssignmentStore::class => DbAssignmentStore::class,
    UserIdProvider::class => CurrentUserId::class, // ваш класс
];
```

Цена — запрос на каждый эксперимент страницы и строка на каждого участника, включая
гостей. Сами строки не удаляются: когда тест закончен, вызовите
`deleteExperiment($name)`.

### Параметры

| Параметр | По умолчанию | Что значит |
|---|---|---|
| `table_prefix` | `''` | Ставится перед обоими именами |
| `table` | `ab_experiments` | Описания экспериментов |
| `assignments_table` | `ab_assignments` | Закреплённые варианты |
| `cache_ttl` | `60` | Секунды в PSR-16-кэше приложения. `0` — читать таблицу на каждый запрос |
| `cache_key` | `null` | Задайте, если две базы делят один кэш |

Миграции берут имена отсюда же. Изменение через репозиторий или команду сразу
сбрасывает кэш на всех серверах, которые его делят; строка, исправленная руками, видна
через `cache_ttl`. Если кэш не отвечает, это не ошибка: читается таблица.

### Таблицы

`ab_experiments`: `name`, `state`, `variants` и `targeting` (JSON текстом),
`fallback_variant`, `salt`, `revision`, `created_at`, `updated_at`.
`ab_assignments`: `experiment`, `subject_id`, `variant`, `salt_fingerprint`,
`allocation_id`, `stored_at`. Время — текст в UTC, одинаковый на всех серверах.
Миграции — `M261229000000CreateAbExperiments` и `M261229000001CreateAbAssignments`.

Строка, исправленная руками с ошибкой, бросает `InvalidExperimentException`: тест,
который незаметно идёт с другими весами, хуже.

## Безопасность

- Консольные команды и `DbExperimentRepository` не проверяют права: поставьте перед
  ними свой контроль доступа.
- В `ab_assignments` лежат идентификаторы пользователей.
  `DbAssignmentStore::forget($subjectId)` удаляет строки одного человека.
- Значения передаются связанными параметрами; имена таблиц проверяются при чтении
  параметров.

## Примеры

См. [examples/](examples/README.md).

## Разработка

```bash
make install
make build
make cs-fix
make psalm
make test
make mutation
make release-check
```

Тесты идут на SQLite. Задайте `AB_TESTING_DB_DSN`, `AB_TESTING_DB_USER` и
`AB_TESTING_DB_PASSWORD`, чтобы прогнать их на сервере; там они удаляют и создают свои
таблицы.

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
