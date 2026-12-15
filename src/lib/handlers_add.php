<?php
defined('B_PROLOG_INCLUDED') || die();
/**
 * Точка подключения обработчиков событий.
 * Регистрацию событий группируем по функциональности в отдельных файлах lib/handlers/.
 * Реализацию переиспользуемых обработчиков размещаем в классах lib/classes/Hipot/.
 */

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use Hipot\Utils\UUtils;

$eventManager = EventManager::getInstance();
$request      = Application::getInstance()->getContext()->getRequest();

require __DIR__ . '/handlers/engine_context.php';

require __DIR__ . '/handlers/admin_ui.php';

require __DIR__ . '/handlers/js_and_seo.php';

require __DIR__ . '/handlers/catalog_sale.php';

require __DIR__ . '/handlers/hi_block.php';

require __DIR__ . '/handlers/property_types.php';

require __DIR__ . '/handlers/iblock_properties.php';

// disable basic auth in bitrix admin
UUtils::disableHttpAuth();
