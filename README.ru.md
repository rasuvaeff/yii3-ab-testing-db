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
- `rasuvaeff/ab-testing` ^0.2
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.1 и драйвер: SQLite, PostgreSQL,
  MySQL или MariaDB
- в приложении — `rasuvaeff/yii3-ab-testing` ^3.1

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
./yii ab-testing:update checkout '{"control":50,"green":50}' control 6 --run --by=anna
./yii ab-testing:history checkout
```

| Команда | Что делает |
|---|---|
| `ab-testing:create <имя> <веса> <запасной вариант>` | Создаёт черновик. `--run` запускает сразу, `--targeting` и `--salt` — как в ядре |
| `ab-testing:enable <имя> [ревизия]` | Запускает тест |
| `ab-testing:disable <имя> [ревизия]` | Все видят запасной вариант |
| `ab-testing:reweight <имя> <веса> [ревизия]` | Новые веса. Кто уже получил вариант, сохраняет его, пока вес варианта больше нуля |
| `ab-testing:target <имя> <правило> [ревизия]` | Кто участвует; `everyone` убирает правило |
| `ab-testing:update <имя> <веса> <запасной вариант> <ревизия>` | Записывает описание целиком заново, как `create`: не указанные `--targeting` и `--salt` получают значения по умолчанию, а не те, что в строке, и без `--run` тест остановлен. Чинит строку, которая не является экспериментом |
| `ab-testing:list` | Все строки с состоянием, ревизией и солью. Строка, которая не является экспериментом, показана с причиной, и команда завершается с ошибкой. Предупреждает, если правила `share` работающих тестов с одной солью пересекаются |
| `ab-testing:history <имя>` | Последние 50 изменений или `--limit`: когда, кем и какой стала строка. Удалённого теста тоже |
| `ab-testing:delete <имя> [ревизия]` | Удаляет неработающий тест и закреплённые варианты его участников — всё или ничего |
| `ab-testing:cleanup <дни>` | Удаляет закреплённые варианты тестов, остановленных не меньше стольких дней назад. Сами тесты остаются |

Каждая команда, которая что-то меняет, принимает для истории `--by=<кто>`. Пакет не
угадывает: без этого параметра в истории никто не назван.

Каждое изменение увеличивает ревизию. Передайте ту, которую видели, и команда откажет,
если эксперимент с тех пор изменили. Без ревизии `enable` и `disable` не отказывают
никогда: выключатель — один запрос, который ничего не читает. `reweight` и `target`
берут ревизию, которую прочитали сами; если в этот момент эксперимент изменил кто-то
ещё, команда получает отказ, как при старой ревизии, ничего не затирается, и её можно
повторить.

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
| `create($experiment)` | `ExperimentRecord`. Бросает `ExperimentAlreadyExistsException`, когда строка с таким именем есть; любой другой сбой базы приходит как есть |
| `update($experiment, $expectedRevision)` | Заменяет описание целиком, что бы ни лежало в строке: так чинится строка, которая не является экспериментом |
| `enable()`, `disable()` | Выключатель: один запрос, который не читает описание. Без `expectedRevision` не отказывает никогда. Для строки, которая не является экспериментом, ответ — `InvalidExperimentRecord`, и строка всё равно переключена |
| `reweight()`, `target()` | Меняют что-то одно. Без `expectedRevision` берут ревизию, которую прочитали, и изменение, сделанное в этот момент кем-то ещё, даёт конфликт |
| `get($name)` | Запись, всегда мимо кэша. Бросает `InvalidExperimentException` с причиной, когда строка не является экспериментом |
| `list()` | Все строки, всегда мимо кэша: `ExperimentRecord` или, для строки, которая не является экспериментом, `InvalidExperimentRecord` |
| `delete($name)` | Удаляет строку, история остаётся. Для работающего теста бросает `ExperimentRunningException`. Закреплённые варианты удаляет `DbAssignmentStore::deleteExperiment()` |
| `history($name, $limit)` | Объекты `ExperimentChange`, последнее изменение первым |
| `getDefinitions()` | То, что читает приложение, через кэш: строка разбирается, когда спрашивают её тест |
| `getExperiments()` | Все эксперименты, без строк, которые ими не являются |

Каждый метод, который что-то меняет, последним параметром принимает `?string $actor`.

Изменение несуществующего эксперимента бросает `ExperimentNotFoundException`, старая
ревизия — `RevisionConflictException`. В `ExperimentRecord` лежат `experiment`,
`state` (`draft`, `running`, `stopped`) и `revision`; в `InvalidExperimentRecord` —
`name`, `reason`, `state` в том виде, в каком он записан, `revision` и `definition` —
тексты четырёх колонок, по которым строку можно восстановить.

### Кто и что изменил

Каждое изменение добавляет строку в `ab_experiment_changes`: действие, кто его сделал,
когда, и какими после него стали состояние, веса, соль и таргетинг. Со страницы админки
передавайте оператора:

```php
$experiments->disable('checkout', actor: $user->login);

foreach ($experiments->history('checkout') as $change) {
    printf("%s %s %s\n", $change->changedAt->format('c'), $change->actor ?? '?', $change->action->value);
}
```

Имя обрезается до 64 символов, управляющие символы и неверный UTF-8 убираются. История
пишется после изменения и никогда ему не мешает: если записать её не удалось, изменение
сделано, а логгер получает ошибку. Такая же ошибка сообщает об изменении, строку которого
не удалось прочитать снова: вызывающий получает исключение, но изменение сделано. Логгер,
который сам бросает исключение, ничего не ломает. Ошибка в логе будет и до тех пор, пока
не выполнена миграция версии 4.1. Строка, изменённая через SQL, следа не оставляет. Сама история не удаляется,
в том числе вместе с тестом.

### Конец теста

```bash
./yii ab-testing:disable checkout --by=anna
./yii ab-testing:delete checkout --by=anna
```

Сначала уберите тест из кода: для удалённого `assign()` бросает
`UnknownExperimentException`, а `tryAssign()` отвечает null. После `disable` подождите
`cacheTtl` и только потом удаляйте: процесс с прежним описанием ещё может закрепить вариант.

Новый тест с именем, весами, солью и таргетингом удалённого — то же распределение, и
старые события попадут в его отчёт. Возьмите другое имя или другую соль.

Чтобы оставить описания и удалить только строки участников, запускайте по расписанию
`./yii ab-testing:cleanup 30`. Команда не трогает работающие тесты, черновики, строки,
которые не являются экспериментами, и имена, которых нет в таблице.

После такой чистки не включайте тест снова: участников, которые сохраняли вариант при
смене весов, разыграют заново внутри того же распределения. Заведите новый — с другим
именем или солью.

### Строка, которая не является экспериментом

Строка, исправленная руками или записанная версией библиотеки, которая разрешала
больше, может не быть допустимым экспериментом. Остальные от этого не страдают:
приложение получает все эксперименты, кроме этого. Для него `assign()` ядра бросает
`UnknownExperimentException`, а `tryAssign()` отвечает null. Причину сообщают в других
местах:

- `./yii ab-testing:list` показывает строку с причиной и завершается с ошибкой;
- PSR-3-логгер приложения, если он связан, получает ошибку, когда запрос
  спрашивает этот эксперимент;
- `get($name)` бросает `InvalidExperimentException`, а в `list()` на месте строки
  стоит `InvalidExperimentRecord`.

`disable` и `enable` на такой строке работают. `reweight` и `target` нужно описание,
и они отказывают; `enable` завершается с ошибкой, потому что эксперимент по-прежнему
никому не виден.

Чтобы починить строку, возьмите то, что показывает `ab-testing:list`, и запишите описание
целиком:

```bash
./yii ab-testing:update checkout '{"control":50,"green":50}' control 7 \
    --salt=spring-2026 --targeting='{"type":"attribute","attribute":"country","value":"DE"}' --run
```

`update()` в коде делает то же самое, и ни то, ни другое не разбирает содержимое строки.
**Что не указано, то потеряно:** без `--salt` все субъекты разыгрываются заново, без
`--targeting` участвуют все, без `--run` тест остановлен. Строку,
имя которой не годится в имена экспериментов, починить нельзя: удалите её через
`ab-testing:delete`.

### Один вариант на всех устройствах

По умолчанию вариант хранится в подписанной cookie браузера. Чтобы хранить его за
пользователем, свяжите хранилище и скажите middleware, кто вошёл:

```php
// config/common/di/ab-testing.php
use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\AbTesting\Web\UserIdProvider;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;

return [
    AssignmentStore::class => DbAssignmentStore::class,
    UserIdProvider::class => CurrentUserId::class, // ваш класс
];
```

Цена — запрос на каждый эксперимент страницы и строка на каждого участника, включая
гостей. Сами строки не удаляются: см. [Конец теста](#конец-теста).

С параметром `transferOnSignIn` пакета `rasuvaeff/yii3-ab-testing` посетитель, который
вошёл, сохраняет варианты, увиденные гостем: middleware вызывает
`DbAssignmentStore::transfer($guest, $user)`. Строки гостя становятся строками
пользователя и удаляются; в эксперименте, где у пользователя вариант уже есть, остаётся
он. Строка, записанная гостю, пока идёт перенос, из другой вкладки, остаётся у гостя:
middleware о нём уже забыло, и в этом эксперименте пользователь разыгрывается сам.
Удалит её `forget($guest)`.

На MariaDB 11.6.2 и новее не запрашивайте вариант впервые внутри своей транзакции: если
два запроса одного субъекта делают это одновременно, один получит ошибку 1020, как
получила бы любая запись там.

### Параметры

| Параметр | По умолчанию | Что значит |
|---|---|---|
| `tablePrefix` | `''` | Ставится перед именами |
| `table` | `ab_experiments` | Описания экспериментов |
| `assignmentsTable` | `ab_assignments` | Закреплённые варианты |
| `changesTable` | `ab_experiment_changes` | История изменений |
| `cacheTtl` | `60` | Секунды в PSR-16-кэше приложения. `0` — читать таблицу на каждый запрос |
| `cacheKey` | `null` | Задайте, если две базы делят один кэш. Не пустой и без символов `{}()/\@:` |

Миграции берут имена отсюда же. Параметр с опечаткой в имени или другого типа — ошибка,
которая его называет; `null` означает «не задано». В MySQL и MariaDB `variants` и
`targeting` лежат в `TEXT` на 64 КиБ: правило с тысячами значений сервер не примет.

Изменение через репозиторий или команду сразу сбрасывает кэш на всех серверах, которые
его делят; строка, исправленная руками, видна через `cacheTtl`. Если кэш не отвечает,
это не ошибка: читается таблица.

Изменение внутри вашей транзакции (`$db->transaction()`, `beginTransaction()`) устроено
иначе: когда она будет зафиксирована, знаете только вы, а просмотр страницы до фиксации
записал бы в кэш то, что было верно до изменения. Поэтому такое изменение отключает кэш
на `cacheTtl` секунд: каждый запрос читает таблицу, и изменение видно с момента
фиксации. Цена — эти чтения мимо кэша, в том числе когда транзакция отменена.
Транзакция, которая остаётся открытой дольше `cacheTtl` после изменения, не покрыта:
прежнее состояние может попасть в кэш ещё раз.

### Таблицы

`ab_experiments`: `name`, `state`, `variants` и `targeting` (JSON текстом),
`fallback_variant`, `salt`, `revision`, `created_at`, `updated_at`.
`ab_assignments`: `experiment`, `subject_id`, `variant`, `salt_fingerprint`,
`allocation_id`, `stored_at`.
`ab_experiment_changes`: `id`, `experiment`, `action`, `actor`, `changed_at`, `revision`,
`state`, `variants`, `fallback_variant`, `salt`, `targeting`. Время — текст в UTC, одинаковый на всех серверах.
Первичные ключи — `name`, (`experiment`, `subject_id`) с индексом по `subject_id` рядом и
`id` с индексом по `experiment`. Миграции — `M261229000000CreateAbExperiments`,
`M261229000001CreateAbAssignments` и `M261231000000CreateAbExperimentChanges`.

## Безопасность

- Консольные команды и `DbExperimentRepository` не проверяют права: поставьте перед
  ними свой контроль доступа.
- В `ab_assignments` лежат идентификаторы пользователей.
  `DbAssignmentStore::forget($subjectId)` удаляет строки одного человека.
- `actor` в `ab_experiment_changes` — то, что вы передали, и никто этого не проверяет.
  Если это имя человека, это персональные данные.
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
