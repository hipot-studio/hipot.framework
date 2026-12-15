<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Data\TaggedCache;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\EventManager;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Request;
use Bitrix\Main\Session\SessionInterface;
use Bitrix\Main\SiteTable;
use Hipot\Services\BitrixEngine;

beforeEach(function (): void {
	BitrixEngine::resetInstance();
});

it('initializes dependencies from the running Bitrix kernel', function (): void {
	$app = Application::getInstance();
	$engine = BitrixEngine::getInstance();

	expect($engine->app)->toBe($app)
		->and($engine->request)->toBe($app->getContext()->getRequest())
		->and($engine->request)->toBeInstanceOf(Request::class)
		->and($engine->user)->toBeInstanceOf(CurrentUser::class)
		->and($engine->user->getId())->toBe(BitrixEngine::getCurrentUser()?->getId())
		->and($engine->cache)->toBeInstanceOf(Cache::class)
		->and($engine->taggedCache)->toBe($app->getTaggedCache())
		->and($engine->taggedCache)->toBeInstanceOf(TaggedCache::class)
		->and($engine->asset)->toBe(Asset::getInstance())
		->and($engine->session)->toBe($app->getSession())
		->and($engine->session)->toBeInstanceOf(SessionInterface::class)
		->and($engine->serviceLocator)->toBe(ServiceLocator::getInstance())
		->and($engine->connection)->toBe(Application::getConnection())
		->and($engine->connection)->toBeInstanceOf(Connection::class)
		->and($engine->eventManager)->toBe(EventManager::getInstance())
		->and($engine->sessionLocalStorageManager)->toBe($app->getSessionLocalStorageManager());
});

it('uses the real connection pool and request context', function (): void {
	$engine = BitrixEngine::getInstance();
	$expectedSiteId = $engine->request->isAdminSection()
		? SiteTable::wakeUpObject(SiteTable::getByDomain(
			$engine->request->getHttpHost(),
			$engine->request->getRequestedPageDirectory(),
		))->getLid()
		: $engine->app->getContext()->getSite();

	expect($engine->getConnection())->toBe($engine->app->getConnectionPool()->getConnection())
		->and($engine->getSiteId())->toBe($expectedSiteId);
});

it('matches the ORM site identifier for an administrative request', function (): void {
	$server = new \Bitrix\Main\Server([
		'HTTP_HOST'      => 'example.test',
		'SCRIPT_NAME'    => '/bitrix/admin/index.php',
		'REQUEST_URI'    => '/bitrix/admin/index.php',
		'REQUEST_METHOD' => 'GET',
	]);
	$request = new \Bitrix\Main\HttpRequest($server, [], [], [], []);
	$engine = new BitrixEngine(request: $request);
	$row = SiteTable::getByDomain($request->getHttpHost(), $request->getRequestedPageDirectory());

	expect($request->isAdminSection())->toBeTrue()
		->and($engine->getSiteId())->toBe(SiteTable::wakeUpObject($row)->getLid());
});

it('exposes the legacy Bitrix globals initialized by the prolog', function (): void {
	expect(BitrixEngine::getCurrentUserD0())->toBe($GLOBALS['USER'])
		->and(BitrixEngine::getAppD0())->toBe($GLOBALS['APPLICATION'])
		->and(BitrixEngine::getUserFieldManager())->toBe($GLOBALS['USER_FIELD_MANAGER']);
});

it('reads the current kernel user without creating a missing legacy user', function (): void {
	$original = $GLOBALS['USER'];
	try {
		unset($GLOBALS['USER']);
		expect(BitrixEngine::getCurrentUser())->toBeNull()
			->and(isset($GLOBALS['USER']))->toBeFalse();
	} finally {
		$GLOBALS['USER'] = $original;
	}
	expect(BitrixEngine::getCurrentUser())->toBeInstanceOf(CurrentUser::class)
		->and(BitrixEngine::getCurrentUser()->getId())->toBe($original->GetID());
});

it('shares kernel managed cache across the singleton and standalone facades', function (): void {
	$app = Application::getInstance();
	$cache = $app->getManagedCache();
	expect(BitrixEngine::getInstance()->getManagedCache())->toBe($cache)
		->and((new BitrixEngine(app: $app))->getManagedCache())->toBe($cache)
		->and((new BitrixEngine())->getManagedCache())->toBe($cache);
});

it('refreshes the prolog user in place while keeping kernel services and the active cache', function (): void {
	$engine = BitrixEngine::getInstance();
	$user = $GLOBALS['USER'];
	$request = $engine->app->getContext()->getRequest();
	$cache = $engine->cache;
	$taggedCache = $engine->taggedCache;
	$connection = $engine->connection;
	$dir = '/php/hipot_tests/engine_' . bin2hex(random_bytes(10));
	$cache->noOutput();
	try {
		expect($cache->startDataCache(60, 'refresh', $dir))->toBeTrue();
		unset($GLOBALS['USER']);
		$engine->request = null;
		$engine->refreshContext();
		expect($engine->user)->toBeNull()
			->and($engine->request)->toBe($request);
		$GLOBALS['USER'] = $user;
		BitrixEngine::getInstance()->refreshContext();
		expect(BitrixEngine::getInstance())->toBe($engine)
			->and($engine->user->getId())->toBe($user->GetID())
			->and($engine->cache)->toBe($cache)
			->and($cache->isStarted())->toBeTrue()
			->and($engine->taggedCache)->toBe($taggedCache)
			->and($engine->connection)->toBe($connection);
	} finally {
		$GLOBALS['USER'] = $user;
		$cache->abortDataCache();
		$cache->cleanDir($dir);
		BitrixEngine::resetInstance();
	}
});

it('preserves an active transaction without issuing SQL on refresh or connection lookup', function (): void {
	$engine = BitrixEngine::getInstance();
	$connection = $engine->connection;
	$connection->startTransaction();
	try {
		$tracker = $connection->startTracker();
		try {
			$count = count($tracker->getQueries());
			$engine->refreshContext();
			expect($engine->connection)->toBe($connection)
				->and($engine->getConnection())->toBe($connection)
				->and($engine->getConnection('default'))->toBe($connection)
				->and($engine->getConnection('hipot_missing_connection'))->toBeNull()
				->and(count($tracker->getQueries()))->toBe($count);
			if (method_exists($connection, 'isTransactionActive')) {
				expect($connection->isTransactionActive())->toBeTrue();
			}
		} finally {
			$connection->stopTracker();
		}
	} finally {
		$connection->rollbackTransaction();
	}
});
