## Сервисный слой для коммуникации с внешними системами

## Окружение Bitrix и фасад `Hipot\Services\BitrixEngine`

`getCurrentUser()` возвращает `null` до инициализации `CUser`. Объект гостя тоже считается
инициализированным. Методы `getCurrentUserD0()` и `getAppD0()` сохраняют существующие
экземпляры `CUser` и `CMain`, включая наследников, а при отсутствии подходящего объекта
создают его и записывают в глобальное окружение.

В публичной части `getSiteId()` берёт сайт из контекста приложения. В административной части
метод передаёт хост и директорию запроса в `SiteTable::getByDomain()` и читает `LID` из строки
результата. Для других форматов ответа сохранён вызов `SiteTable::wakeUpObject()`.
Фасад не кеширует идентификатор сайта между обращениями.

```php
use Hipot\Services\BitrixEngine;

if (! BitrixEngine::getCurrentUser()?->isAdmin()) {
    die('Need admin access');
}

BitrixEngine::getAppD0()->setPageProperty('title', 'Hello world');
BitrixEngine::getCurrentUserD0()->IsAdmin();
BitrixEngine::getInstance()->app->addBackgroundJob();
BitrixEngine::getInstance()->request->isAjaxRequest();
BitrixEngine::getInstance()->eventManager->addEventHandler();
BitrixEngine::getInstance()->connection->query('SELECT * FROM some_table'); // or
BitrixEngine::getInstance()->getConnection()->query('SELECT * FROM some_table');
BitrixEngine::getInstance()->session->set('key', 'value');
BitrixEngine::getInstance()->asset->addCss('/file.css');
BitrixEngine::getInstance()->cache->startDataCache(3600);
BitrixEngine::getInstance()->taggedCache->registerTag('tag');
BitrixEngine::getInstance()->serviceLocator->get('someService'); // or
BitrixEngine::getInstance()->getService('someService');
BitrixEngine::getInstance()->sessionLocalStorageManager->get('key');
```

### Обновление контекста BitrixEngine

`BitrixEngine::getInstance()` возвращает общий экземпляр. Обработчик `OnBeforeProlog`
при необходимости создаёт `CUser` для агентов и вызывает `refreshContext()` перед подключением
`constants.php`. Ссылки на фасад, полученные в `OnPageStart`, остаются действительными.

```php
$engine = BitrixEngine::getInstance();
// После смены контекста приложения или замены $USER
$engine->refreshContext();
$userId = $engine->user?->getId();
```

Метод обновляет только `request` и `user`. Запрос берётся из приложения экземпляра.
Если приложение не передано, сохраняется явно заданный запрос. При отсутствии `CUser`
метод оставляет `user` равным `null` и сам пользователя не создаёт. Уже скопированные
в другие переменные ссылки на запрос и пользователя следует получить заново.

`BitrixEngine::initInstance()` создаёт самостоятельный экземпляр. Вызов `refreshContext()`
на нём затрагивает только этот экземпляр. Для полной переинициализации общего фасада
по-прежнему доступен `BitrixEngine::resetInstance()`. После сброса следующий вызов
`getInstance()` создаёт новый объект.

В отложенных обработчиках получайте `BitrixEngine::getInstance()->request` при выполнении
обработчика. Захват `use ($request)` сохранит запрос, действовавший при регистрации.
`Img` получает текущий запрос при загрузке изображения. Если запрос передан в конструктор
явно, этот экземпляр `Img` продолжает использовать его. `PhpCacher` проверяет `clear_cache`
и пользователя по состоянию фасада в момент проверки.

### Соединения

Свойство `$engine->connection` хранит соединение, полученное при создании фасада или
переданное в конструктор. Метод `$engine->getConnection()` каждый раз обращается к пулу
приложения. Пустое имя выбирает стандартное соединение, а `getConnection('reports')`
запрашивает именованное. Для неизвестного имени пул возвращает `null`.
В самостоятельном экземпляре для обращения к пулу требуется `app`.

Для всех операций транзакции используйте один объект соединения. `refreshContext()`
сохраняет его и не управляет транзакцией.

### Изоляция в тестах

Тестовая фабрика [BitrixEngineTestContext](../tests/Support/BitrixEngineTestContext.php)
подменяет общий экземпляр на время callback и восстанавливает предыдущий в `finally`,
в том числе при вложенных вызовах. Если Singleton отсутствовал, он останется неинициализированным.

```php
use Hipot\Services\BitrixEngine;
use Tests\Support\BitrixEngineTestContext;

$host = BitrixEngineTestContext::run(
    new BitrixEngine(request: $request),
    static fn() => BitrixEngine::getInstance()->request->getHttpHost()
);
```

Для пары `beforeEach` и `afterEach` сохраните объект, возвращённый `install()`,
и вызовите на нём `restore()` после теста. Глобальные переменные Bitrix и состояние
самого приложения тест восстанавливает отдельно.

### Производительность BitrixEngine

Локальный замер на PHP 8.5.12 CLI после загрузки Bitrix через `tests/bootstrap/bitrix.php`.
Использовались MySQLi и OPcache CLI, JIT и Xdebug выключены. В одном процессе сравнивались
три версии класса под разными именами. Исходная взята из `4e94b18`, третья итерация уже
включала `refreshContext()`, четвёртая добавила проверки `instanceof` и прямое чтение `LID`.

В таблице приведена медиана среднего времени операции в **микросекундах** за 24 серии.
Порядок версий циклически менялся. Время измерялось через `hrtime(true)` после прогрева.
Последний столбец показывает 95-й перцентиль средних значений по сериям для четвёртой итерации.

| Операция | Исходная | Итерация 3 | Итерация 4 | p95 |
|---|---:|---:|---:|---:|
| Повторный `getInstance()` | 0,128 | 0,132 | 0,127 | 0,130 |
| `initInstance()` | 4,040 | 3,598 | 3,622 | 3,786 |
| `resetInstance()` и `getInstance()` | 4,123 | 3,676 | 3,653 | 3,843 |
| Обновление окружения в прологе | 4,369 | 0,785 | 0,747 | 0,829 |
| `refreshContext()` | — | 0,486 | 0,483 | 0,573 |
| `getCurrentUser()` | 0,612 | 0,303 | 0,298 | 0,319 |
| `getCurrentUserD0()` | 0,207 | 0,211 | 0,188 | 0,202 |
| `getAppD0()` | 0,214 | 0,230 | 0,195 | 0,224 |
| `getManagedCache()` | 0,185 | 0,159 | 0,159 | 0,164 |
| `getService()` для зарегистрированной службы | 0,145 | 0,145 | 0,145 | 0,149 |
| `getConnection()` | 0,113 | 0,114 | 0,115 | 0,127 |
| `getSiteId()` в публичной части | 0,783 | 0,779 | 0,781 | 0,959 |
| `getSiteId()` для запроса к `/bitrix/admin/index.php` | 222,921 | 220,895 | 202,258 | 217,376 |

На серию приходилось 5 000 вызовов для инициализации, сброса и обновления окружения
в прологе, 150 для административного сайта и 50 000 для остальных операций.
В сценарии пролога измерялось только получение Legacy-пользователя и пересоздание
либо обновление фасада. Загрузка страницы и подключение констант в замер не входили.

По сравнению с третьей итерацией время получения существующих `CUser` и `CMain` сократилось
на 11,2% и 15,2%, определения сайта в административной части — на 8,4%.
SQL-трекер стандартного соединения после прогрева не зарегистрировал запросов.
В отдельном цикле из 20 000 обновлений окружения прирост занятой памяти по
`memory_get_usage()` составил 0 байт для всех версий. Эти результаты зависят от окружения
и не характеризуют первый запрос с холодным кешем.

2/ Итератор над результатами-выборками в битриксе
<code>\Hipot\Services\DbResultGenerator</code>

```php
use Hipot\BitrixUtils\Iblock;
use Hipot\Services\DbResultGenerator;
use Hipot\Types\ObjectArItem;

$rs = Iblock::selectElementsByFilter(
    ['ID' => 'ASC'], 
    ['IBLOCK_ID' => IBLOCK_ID_BLOG, 'PROPERTY_TYPE_EL' => false], 
    false, false,
    ['ID', 'IBLOCK_ID', 'PROPERTY_TYPE_EL']
);
foreach (new DbResultGenerator($rs, returnObjects: true) as $ar) {
    /** @var ObjectArItem $ar */
    CIBlockElement::SetPropertyValuesEx($ar['ID'], $ar['IBLOCK_ID'], ['TYPE_EL' => 209887]); // Articles
    d( $ar );
}

// old d0-CDBResult get all items like in new d7 way
$allList = (new DbResultGenerator($rs, returnObjects: true))->fetchAll();
```

3/ Класс для удобства взаимодействия с файловой системой 
<code>\Hipot\Services\FileSystem</code>

```php
use Bitrix\Main\Application;
use Hipot\Services\FileSystem;
use SplFileInfo;

foreach (FileSystem::getRecursiveDirIterator(Application::getDocumentRoot() . $dirToCheck) as $file) {
    /* @var SplFileInfo $file */
    if ($file->isDir() || !in_array(mb_strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'pdf', 'docx', 'pptx'])) {
        continue;
    }
}
```

4/ Класс для работы с memcached через интерфейс ArrayAccess
<code>\Hipot\Services\MemcacheWrapper</code>

```php
use Bitrix\Main\Application,
    Bitrix\Main\Data\MemcacheConnection,
    Hipot\Services\MemcacheWrapper,
    Hipot\Utils\UUtils;	
	
try {
    /** @var MemcacheConnection $mc */
    $mc = Application::getConnection('memcache');

    $registry = new MemcacheWrapper(
        'CACHE_ID',
        $mc->getResource()
    );
    
    // ...    
    $registry['key'] = 'value';
    d($registry['key']);
} catch (\Throwable $e) {
    UUtils::logException($e);
    d($e);
}
```

5/ Класс для переноса array-like глобальных справочников Bitrix во внешний кеш
<code>\Hipot\Services\GlobalsCacher</code>. Для каждого глобала передаются инициализатор
и фабрика его обёртки с интерфейсом <code>ArrayAccess</code>. Благодаря этому разные
глобалы могут использовать разные кеширующие движки.

Для вложенного глобального кеша `BX_IBLOCK_PROP_CACHE`, который используется
`CIBlockElement::SetPropertyValuesEx()`, применяется
`Hipot\Services\ApcuNestedArrayWrapper`, если APCu доступен. Между запросами сохраняется
готовая структура свойств каждого инфоблока; при отсутствии APCu используется
`MemcacheNestedArrayWrapper`.

Чтобы включить только этот кеш через APCu, до подключения фреймворка отключите
отдельный кеш `CIBlockProperty::GetPropertyArray()`:

```php
define('HIPOT_IBLOCK_CACHE_PROPERTY_ENABLED', false);
```

Сам `BX_IBLOCK_PROP_CACHE` можно отключить константой
`HIPOT_BX_IBLOCK_PROP_CACHE_ENABLED=false`. Оба кеша по умолчанию включены при
наличии подходящего движка.

Для статических array-like свойств классов используется отдельный помощник
<code>\Hipot\Services\StaticPropertiesCacher</code>. Обёртка
<code>\Hipot\Services\ManagedCacheArrayWrapper</code> хранит каждый ключ в Bitrix Managed Cache и корректно
отличает сохранённое значение <code>false</code> от отсутствующего ключа.

6/ Класс для хранения различных значений (реестр значений), чтобы не использовать $GLOBALS
<code>\Hipot\Services\Registry</code>

```php
use Hipot\Services\Registry;

Registry::set('key', 'value');
// ...
$value = Registry::get('key');
```

7/ Сервис для чтения xml-файлов через php_xmlreader
<code>\Hipot\Services\SimpleXMLReader</code>

8/ Сервис создания простого excel-файла <code>\Hipot\Services\SimpleXlsx</code> на основе PhpSpreadsheet

9/ Сервис для работы с сервисом Google Recaptcha3 и его внедрением в битрикс
<code>\Hipot\Services\Recaptcha3</code>

10/ Класс-обертка над запуском wkhtmltopdf для создания pdf из страницы:
<code>\Hipot\Services\PdfPageGenerator</code>

11/ Класс-обертка над пакетом ffmpeg для работы с видео
<code>\Hipot\Services\FfmpegExec</code>

12/ Класс для работы с календарем и рабочими (банковскими) днями
<code>\Hipot\Services\BankDayCalc</code>. Календарь принимает полные даты в формате
`Y-m-d`; явно заданный рабочий день имеет приоритет над выходным и праздником.

```php
use Hipot\Services\BankDayCalc;
use Hipot\Services\IblockWorkCalendarProvider;

$provider = new IblockWorkCalendarProvider(
	iblockId: 17,
	datePropertyCode: 'DATE',
	typePropertyCode: 'TYPE',
	holidayType: 'выходной',
	workdayType: 'рабочий',
	sourceDateFormat: 'd.m.Y',
);
$calendar = BankDayCalc::fromProvider($provider);

$deliveryDate = $calendar->getEndDate(new DateTimeImmutable('2026-09-11'), 2);
$isWorkingSaturday = $calendar->isWorkDay(new DateTimeImmutable('2026-09-19'));
```

`IblockWorkCalendarProvider` читает только активные элементы и один раз загружает
данные на экземпляр. Значения свойств типа сопоставляются без учёта регистра и
могут начинаться с переданной строки, например `выходной день`.

13/ Сервис для работы с AI <code>\Hipot\Services\OpenAI</code>
