# Abstract Iblock Elements Layer

**Выборка цепочек связанных элементов поддерживается и не объявлена устаревшей (deprecated).**
Это относится к классу `Hipot\IbAbstractLayer\IblockElemLinkedChains` и параметру `SELECT_CHAINS` компонента [`hipot:iblock.list`](components/hipot_iblock_list.md).

Подсказки на выборки CIBlockElement::GetList() на базе компонента hipot:iblock.list и на выборки HL::getList() на базе компонента hipot:hiblock.list

### ЗАЧЕМ ЭТО НУЖНО?
* Написание шаблонов компонент, выбирающих данные из инфоблоков и HL-блоков
* Удобное использование классов в шаблонах компонент, все поля подсказываются
* Выборка цепочек связанных элементов до заданной глубины с подсказками по полям каждого элемента
* Просмотр символьных кодов свойств (схемы БД) при подключении компонент  hipot:iblock.list и hipot:hiblock.list для их парамтеров SELECT и FILTER

Статья с анонсом библиотеки ["Счастье при написании шаблонов компонента iblock.list"](https://www.hipot-studio.com/Codex/happy-iblock-list-templates-beta/)

Сразу рассмотрим пример кода:

```php
use Bitrix\Main\Loader;
use \Hipot\IbAbstractLayer\IblockElemLinkedChains as hiIblockElemLinkedChains;

Loader::includeModule('hipot.framework');

// example to select some linked elements by linked-chained-class
$resultChains = hiIblockElemLinkedChains::getList(
	['sort' => 'asc'],
	['iblock_id' => 3, 'ID' => 232],
	false, false,
	['ID', 'NAME', 'PROPERTY_CML2_LINK']
);
// see iblock 3 properties to use in getList:
// (new __IblockElementItem_HIPOT3_LAN_3())->PROPERTIES->CML2_LINK

foreach ($resultChains as $ibItem) {
	/** @var $ibItem __IblockElementItem_HIPOT3_LAN_3 */
	echo $ibItem->PROPERTIES->CML2_LINK->CHAIN->PROPERTIES->MANUFACTURER->NAME;
}

var_dump($resultChains);

/* hiIblockElemLinkedChains помимо рекурсивных выборок и объектной модели умеет все, 
 что умеет класс Hipot\BitrixUtils\Iblock */
```

Методы базового класса описаны в [документации Iblock](iblock.md).

рис. смотрим какие классы есть после индексации модели инфоблоков в файл для IDE подсказок <code>/bitrix/modules/generated_iblock_sxem.php</code>:

![layer example](img/2020-10-15_19-16-26.png)

рис. смотрим какие свойства есть в 3м инфоблоке и какие у них коды для выборки:

![layer example](img/2020-10-15_19-16-57.png)

рис. имеем code completion для всех типов свойств, в том числе для свойств связанных элементов инфоблоков:

![layer example](img/2020-10-15_19-17-28.png)

Также доступен и просмотр свойств HL-блоков (схема свойств HL-блоков), где для списочных свойств приведены их значения

![](img/2025-09-29_19-09-54.png)

#### Ниже описано старое использование библиотеки. Сейчас все подключение происходит автоматически.

### ИСПОЛЬЗОВАНИЕ:
1/ Выяснить соль, либо переопределить ее в dbconn.php

```define('ABSTRACT_LAYER_SAULT', 'MY_SITE_RU');```

Для удобства использования в нескольких проектах следует указать соль, используемая в имени генерированных классов, напр. подключить так

```php
  // напр. для сайта www.mysite.ru следует указать (разрешены только символы по маске: [0-9a-zA-Z_])
  define('ABSTRACT_LAYER_SAULT', 'MY_SITE_RU');
  /*
  * Если не установлена, по-умолчанию константа ABSTRACT_LAYER_SAULT принимает значение 
  * трансформированного имени домена:
  * Напр. www.good-site.wexpert.ru --> GOOD_SITE_WEXPERT_RU
  */
```

1.1/ **ВАЖНО!** После включения Abstract Iblock Elements Layer нужно проиндексировать файл <code>bitrix/modules/generated_iblock_sxem.php</code> в используемой IDE.
Это делается для подсказок (автокомплит кода), по аналогии как в битриксе с аннотациями файл <code>bitrix/modules/orm_annotations.php</code>

2/ Имя класса пишется следующим образом: ```__hiIblockElementItem_#ABSTRACT_LAYER_SAULT#_#IBLOCK_ID#```
```#ABSTRACT_LAYER_SAULT#``` - соль заданная либо по домену
```#IBLOCK_ID#``` - номер инфоблока, итерацию по которому мы в данный момент делаем, см. 4.1.

``` /** @var ____hiIblockElementItem_MY_SITE_RU_10 $oItem * / ```

3/ ВНИМАНИЕ!!! Естественно, чтобы вся эта система работала, у имен свойств нужно задавать корректные
символьные имена (шаблон [A-Za-z0-9_]+), т.к. символьные коды свойств превращаются в поля объектов

4.1/ В шаблоне компонента <code>hipot:iblock.list</code> можем писать:
```php 
 //template.php
 use Hipot\IbAbstractLayer\Types\IblockElementItem;
 
 foreach ($aResult['ITEMS'] as $arItem) {
    // имя класса пишется следующим образом: __WeIblockElementItem_#ABSTRACT_LAYER_SAULT#_#IBLOCK_ID#,
    // мы ведь знаем какого инфоблока список выводится, не так ли?
    // в примере заполняем абстрактный уровень 10го инфоблока
    // #ABSTRACT_LAYER_SAULT# - указанная нами соль, либо сгеренированная автоматически по имени домена

    // шаблон подсказки по типам можно смело закидывать в SNIPPETS (в шаблоны вашего IDE)

    /* @var $oItem __hiIblockElementItem_MY_SITE_RU_10 */
    /** @var __hiIblockElementItem_MY_SITE_RU_10 $oItem */

    $oItem = new IblockElementItem($arItem);

    echo $oItem->NAME; // подсказывает все стандартные поля инфоблока

    // предположим, что в 10м инфоблоке есть строковое свойство code1
    echo $oItem->PROPERTIES->code1->VALUE; // подсказывает все свойства инфоблока и их поля

    // code2 у нас множественное, давайте выведем первое значение:
    $arMultiple = $oItem->PROPERTIES->code2;
    echo $arMultiple[0]->VALUE;

    // предположим, что у нас есть свойство типа "HTML/Text" с кодом opis, выведем его значение
    echo $oItem->PROPERTIES->opis->VALUE['TEXT'];

    // вывод пути к файлу в свойстве
    echo $oItem->PROPERTIES->file->FILE_PARAMS->SRC;
 }
```

### 4.2. Пакетная загрузка цепочек

Для списка используйте `IblockElemLinkedChains::getList()`, если нужны объекты, или `Iblock::selectElementsByFilterArray()`, если нужны массивы. В компоненте `hipot:iblock.list` включите `GET_PROPERTY` и `SELECT_CHAINS`. Глубину задаёт `SELECT_CHAINS_DEPTH`.

Построитель собирает уникальные ID привязок типа `E` по уровням. На каждом уровне он выбирает поля группами до 100 ID и загружает свойства по инфоблокам. При сборке результата сохраняются порядок и повторы множественных привязок. Один экземпляр построителя повторно использует исходные данные общих узлов. После изменения элементов создайте новый экземпляр.

Каждая привязка исходного элемента начинает отдельную цепочку. При глубине 1 загружается только связанный элемент. При исчерпании глубины или возврате к корню этой цепочки `CHAIN` равен `null`. Другие циклы ограничены глубиной. Для отсутствующего элемента с положительным ID возвращается `false`.

Для одиночной цепочки по-прежнему вызывайте `init($depth)` перед `getChains_r($id, $arSelect)`. Дополнительные поля относятся только к корню и учитываются в ключе кеша. Вызов `init()` меняет глубину и сохраняет кеш исходных строк.

### Получение цепочек по массиву ID

Если идентификаторы уже известны, используйте `getChainsByIds(array $ids, array $arSelect = []): array`.
Глубину задаёт `init()`, по умолчанию она равна 3.

```php
$builder = new \Hipot\IbAbstractLayer\IblockElemLinkedChains();
$builder->init(2);
$chains = $builder->getChainsByIds([
    'offer'   => '123',
    'product' => 456,
    'repeat'  => 123,
], ['XML_ID']);
```

Результат сохраняет ключи, порядок и повторы входного массива.
В примере `$chains['offer']` и `$chains['repeat']` равны. Для списка
`[123, 456]` ключи результата равны `0` и `1`. Для индексации по ID
передайте массив вида `[123 => 123, 456 => 456]`.

Принимаются целые числа и десятичные строки в диапазоне PHP int, включая
строки с ведущими нулями. Некорректное значение вызывает
`InvalidArgumentException` до начала выборки. Нулевой ID даёт `null`,
отрицательный или отсутствующий ID даёт `false`. При неположительной
глубине все позиции содержат `null`. Пустой массив возвращается без SQL.

Корни загружаются по 100 уникальных ID. Если один корень входит в цепочку
другого, его вложенная копия получает базовые поля. Дополнительные поля
из `$arSelect` остаются на верхнем уровне. Для уже подготовленных свойств
с привязками используйте `attachChains()`, для потока элементов со свойствами
используйте `withElementProperties()`.

### Размер пакета и глубина

Размер пакета 100 ограничивает объём одного чтения, но не размер готового
дерева. Генератор загружает первый пакет до выдачи первой строки. При
обработке большого списка обходите его через `foreach`, если нет необходимости
сохранять все строки. Построитель при этом удерживает кеш посещённых узлов.

Выбирайте минимальную глубину, на которой есть нужные данные. Для одной
привязки достаточно глубины 1. При двух связях на каждом уровне глубина 12
может дать 4095 позиций на один корень. Общие узлы сокращают объём чтения
из БД, но при преобразовании в объекты каждая позиция получает свой экземпляр.
На синтетическом графе с 23 достижимыми узлами дополнительный пик при глубине
12 составил 37,7 КиБ для массива и 4,64 МиБ для сборки с преобразованием
в объекты. Реальный расход зависит от состава полей и свойств.

[Сравнение размеров пакета и измерения памяти](../tests/Benchmarks/LinkedChains.md#итерация-5-размер-пакета-и-глубина)

### Пример выборки свойств вместе с элементами

```php
use Hipot\BitrixUtils\Iblock;
use Hipot\IbAbstractLayer\Types\IblockElementItem;

$arResult['ITEMS'] = Iblock::selectElementsByFilterArray(
    $arOrder,
    $arFilter,
    arNavParams: $arNavParams,
    arSelect: $arSelect,
    SelectAllProps: true,
    bSelectChains: true,
    selectChainsDepth: 3,
    returnOneIfOnlyOneSelected: false,
);

foreach ($arResult['ITEMS'] as $arItem) {
     // имя класса пишется следующим образом: __hiIblockElementItem#IBLOCK_ID#,
     // мы ведь знаем какого инфоблока список выводится, не так ли?
     // в примере заполняем абстрактный уровень 10го инфоблока
     // (возникло предложение сделать по символьному коду инфоблока, думаю резонное, т.е. __hiIblockElementItem#IBLOCK_CODE#)
     $oItem = new IblockElementItem($arItem);
  
     // допуспим link2 у нас привязка к инфоблоку, у которого есть еще одна привязка link3
     // выводим имя привязанного элемента в привязанном
     // те. у нас связь: текущий инфоблок связан по link2 с еще одним инфоблоком, тот в свою очередь еще с одним.
     // задача вывести имя связанного элемента через один
     // ПО ЭТОМУ ВСЕМУ ЕСТЬ АВТОКОМПЛИТ!! )))
     echo $oItem->PROPERTIES->link2->CHAIN->PROPERTIES->link3->CHAIN->NAME;
  
     // покажем имя первого автора книги
     $arWriters = $oItem->PROPERTIES->writers;
     // выводим имя первого (в CHAIN все поля связанного элемента)
     echo $arWriters[0]->CHAIN->NAME;
 }
```

5/ За заполненностью полей, естественно, должен следить сам разработчик, т.к. схема предоставляет
просто удобный способ написания кода с автокомплитом. Т.е. класс - это абстрактный уровень
для результатов работы компонента iblock.list

6/ Для обновления файла с классами нужно просто удалить файл
```$_SERVER['DOCUMENT_ROOT'] . '/bitrix/cahce/generated_sxem.php'```
открыть сайт, чтобы файл сгенерировался и открыть его в eclipse, чтобы проиндексировались классы
При изменении структуры инфоблоков схема также обновляется.

7/ В случае свойств привязок к инфоблокам, обязательно должно быть указано, к какому инфоблоку
привязано свойство элемента, иначе как построить схему привязок?

8/ Более "прокачанный" пример использования:
```php
use Hipot\IbAbstractLayer\Types\IblockElementItemPropertyValue;
use Hipot\IbAbstractLayer\Types\IblockElementItemPropertyValueLinkElem;
use Hipot\IbAbstractLayer\Types\IblockElementItemPropertyValueFile;
use \Hipot\IbAbstractLayer\IblockElemLinkedChains as hiIblockElemLinkedChains;

d(\CFile::FormatSize(memory_get_usage(true)));

$resultChains = hiIblockElemLinkedChains::getList(
    ['ID' => 'ASC'],
    ['IBLOCK_ID' => 3, '>=ID' => 232],
    false, ['nTopCount' => 1],
    ['ID', 'NAME', 'TIMESTAMP_X', 'ACTIVE', 'PROPERTY_CML2_LINK', 'PROPERTY_CML2_LINK.PROPERTY_NEWPRODUCT']
);

// see iblock 3 properties to use in getList:
foreach ($resultChains as $ibItem) {
    /* @var $ibItem \__IblockElementItem_BX_LAST_ClothesOffers_3 */

    // link element params
    d($ibItem->PROPERTIES->CML2_LINK->CHAIN->PROPERTIES->MANUFACTURER->NAME);
    // link element params via getList
    d($ibItem->PROPERTY_CML2_LINK_PROPERTY_NEWPRODUCT_ENUM_ID);
    // file params
    $file = $ibItem->PROPERTIES->MORE_PHOTO[0]->FILE_PARAMS;
    $path = $file->getPath();
    $absolutePath = $file->getAbsolutePath();
    $mimeType = $file->getMimeType();
    $isImage = $file->isImage();
    // has functional of Container
    d($ibItem->PROPERTIES->count(), $ibItem->PROPERTIES->CML2_LINK->CHAIN->toArray());

    // standard element fields
    d($ibItem->ID . '::' . $ibItem->NAME . '::');

    // iterator to main good props
    foreach ($ibItem->PROPERTIES->CML2_LINK->CHAIN->PROPERTIES as $propCode => $prop) {

        $getPropValue = static function ($prop) {
            if ($prop->isFile()) {
                /** @var IblockElementItemPropertyValueFile $prop */
                $value = $prop->FILE_PARAMS->SRC;
            } else if ($prop->isLinkElem()) {
                /** @var IblockElementItemPropertyValueLinkElem $prop */
                $value = $prop->CHAIN->NAME;
            } else {
                $value = $prop->VALUE;
            }
            return $value;
        };

        /** @var IblockElementItemPropertyValue | IblockElementItemPropertyValue[] $prop */

        // multiple props - is array of objects
        if (is_array($prop)) {
            $values = [];
            foreach ($prop as $propValue) {
                /** @var IblockElementItemPropertyValue $propValue */
                $values[] = $getPropValue($propValue);
            }
            $value = implode(', ', $values);
        } else {
            $value = $getPropValue($prop);
        }
        d($propCode . ' --> ' . $value);
    }
}

dd(\CFile::FormatSize(memory_get_usage(true)));
```

[CHANGELOG](history.md)
