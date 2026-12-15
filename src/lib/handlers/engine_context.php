<?php
defined('B_PROLOG_INCLUDED') || die();

use Bitrix\Main\EventManager;
use Bitrix\Main\Loader;
use Hipot\Services\BitrixEngine;
use Hipot\Utils\UUtils;

/**
 * @var EventManager $eventManager
 */

// optimize turn off all page-process-handlers when it's an ajax request:
$eventManager->addEventHandler('main', 'OnPageStart', static function () {
	$be = BitrixEngine::getInstance();

	/**
	 * На сайт пришел аякс-запрос
	 */
	define('IS_AJAX', UUtils::isAjaxRequest($be));

	/**
	 * Текущий процесс запущен из командной строки
	 */
	define('IS_CLI', PHP_SAPI === 'cli');

	if (IS_AJAX || IS_CLI || (defined('DISABLE_PAGE_EVENTS') && DISABLE_PAGE_EVENTS === true)) {
		UUtils::disableAllPageProcessEvents($be);
	}

	if (! empty($be->request->get('sources'))) {
		UUtils::disableAssetMinifying();
	}
});

$eventManager->addEventHandler('main', 'OnBeforeProlog', static function () {
	global $APPLICATION, $USER;

	// В агентах CUser может отсутствовать. Константы зависят от текущего пользователя.
	BitrixEngine::getCurrentUserD0();
	$be = BitrixEngine::getInstance();
	$be->refreshContext();
	$request = $be->request;

	$libDir = dirname(__DIR__);
	$root = Loader::getDocumentRoot();
	foreach ([
		$libDir . '/constants.php',
		$libDir . '/lib/constants.php',
		$root . '/local/php_interface/include/constants.php',
		$root . '/local/php_interface/include/lib/constants.php',
		$root . '/bitrix/php_interface/include/constants.php',
		$root . '/bitrix/php_interface/include/lib/constants.php',
	] as $constFile) {
		if (is_file($constFile)) {
			include $constFile;
			break;
		}
	}
});
