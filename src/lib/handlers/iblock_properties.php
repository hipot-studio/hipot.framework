<?php

defined('B_PROLOG_INCLUDED') || die();

/**
 * @var $eventManager EventManager
 * @var $request \Bitrix\Main\HttpRequest
 */

use Hipot\Services\ReferenceDataCache;

// ORM cache is invalidated by Bitrix; discard request-local maps as well.
foreach (['OnAfterIBlockPropertyAdd', 'OnAfterIBlockPropertyUpdate', 'OnAfterIBlockPropertyDelete'] as $eventName) {
	$eventManager->addEventHandlerCompatible('iblock', $eventName, static function ($fields) {
		$id = (int)($fields['IBLOCK_ID'] ?? 0);
		ReferenceDataCache::clearProperties($id > 0 ? $id : null);
	});
}

foreach (['OnAfterIBlockElementUpdate', 'OnAfterIBlockElementDelete'] as $eventName) {
	$eventManager->addEventHandlerCompatible('iblock', $eventName, static function ($fields) {
		ReferenceDataCache::forgetElement((int)($fields['ID'] ?? 0));
	});
}
