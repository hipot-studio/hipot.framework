<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\ConnectionPool;
use Bitrix\Main\Context;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Data\LocalStorage\SessionLocalStorageManager;
use Bitrix\Main\Data\TaggedCache;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\EventManager;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Request;
use Bitrix\Main\Session\ArraySession;
use Bitrix\Main\SiteTable;
use Hipot\Services\BitrixEngine;
use Tests\Support\BitrixEngineTestContext;

beforeEach(function (): void {
	BitrixEngine::resetInstance();
	$this->savedGlobals = array_intersect_key($GLOBALS, array_flip(['USER', 'APPLICATION', 'USER_FIELD_MANAGER']));
	unset($GLOBALS['USER']);
	$this->app = new Application(
		new Context(new Request(), 's1'),
		new TaggedCache(),
		new ArraySession(),
		new SessionLocalStorageManager(),
		new ConnectionPool(),
	);
	Application::setInstance($this->app);
	Application::setConnection(new Connection('default'));
});

afterEach(function (): void {
	BitrixEngine::resetInstance();
	unset($GLOBALS['USER'], $GLOBALS['APPLICATION'], $GLOBALS['USER_FIELD_MANAGER']);
	foreach ($this->savedGlobals as $name => $value) {
		$GLOBALS[$name] = $value;
	}
});

it('initializes the facade with services from Bitrix', function (): void {
	$app = $this->app;
	$GLOBALS['USER'] = new CUser(42);
	$engine = BitrixEngine::getInstance();

	expect($engine->app)->toBe($app)
		->and($engine->request)->toBe($app->getContext()->getRequest())
		->and($engine->user)->toBeInstanceOf(CurrentUser::class)
		->and($engine->user->getId())->toBe(42)
		->and($engine->cache)->toBeInstanceOf(Cache::class)
		->and($engine->cache->options)->toBe(['actual_data' => false])
		->and($engine->taggedCache)->toBe($app->getTaggedCache())
		->and($engine->asset)->toBe(Asset::getInstance())
		->and($engine->session)->toBe($app->getSession())
		->and($engine->serviceLocator)->toBe(ServiceLocator::getInstance())
		->and($engine->connection)->toBe(Application::getConnection())
		->and($engine->eventManager)->toBe(EventManager::getInstance())
		->and($engine->sessionLocalStorageManager)->toBe($app->getSessionLocalStorageManager());
});

it('reads the current user without creating or replacing a legacy user', function (): void {
	expect(BitrixEngine::getCurrentUser())->toBeNull()
		->and(array_key_exists('USER', $GLOBALS))->toBeFalse();

	foreach ([null, new stdClass()] as $invalid) {
		$GLOBALS['USER'] = $invalid;
		expect(BitrixEngine::getCurrentUser())->toBeNull()
			->and($GLOBALS['USER'])->toBe($invalid);
	}

	$guest = BitrixEngine::getCurrentUserD0();
	expect(BitrixEngine::getCurrentUser())->toBeInstanceOf(CurrentUser::class)
		->and(BitrixEngine::getCurrentUser()->getId())->toBeNull()
		->and($GLOBALS['USER'])->toBe($guest);

	$GLOBALS['USER'] = new CUser(12);
	expect(BitrixEngine::getCurrentUser()->getId())->toBe(12)
		->and(BitrixEngine::getCurrentUser()->isAdmin())->toBeFalse();
	$GLOBALS['USER'] = new CUser(34, true);
	expect(BitrixEngine::getCurrentUser()->getId())->toBe(34)
		->and(BitrixEngine::getCurrentUser()->isAdmin())->toBeTrue();
	unset($GLOBALS['USER']);
	expect(BitrixEngine::getCurrentUser())->toBeNull();
});

it('keeps independent instances separate and replaces the singleton only after reset', function (): void {
	$first = BitrixEngine::getInstance();
	$standalone = BitrixEngine::initInstance();
	$partial = new BitrixEngine(request: new Request());

	expect($first->user)->toBeNull()
		->and($partial->app)->toBeNull()
		->and($partial->cache)->toBeNull()
		->and($standalone)->not->toBe($first)
		->and($standalone)->not->toBe(BitrixEngine::initInstance())
		->and(BitrixEngine::getInstance())->toBe($first);

	$GLOBALS['USER'] = new CUser(7);
	BitrixEngine::resetInstance();
	BitrixEngine::resetInstance();
	$next = BitrixEngine::getInstance();
	expect($next)->not->toBe($first)
		->and($next->user->getId())->toBe(7)
		->and($first->user)->toBeNull()
		->and($next->cache)->not->toBe($first->cache)
		->and($next->taggedCache)->toBe($first->taggedCache);
});

it('keeps constructor arguments positional, optional and writable', function (): void {
	$source = BitrixEngine::getInstance();
	$copy = new BitrixEngine(
		$source->app, $source->request, $source->user, $source->cache, $source->taggedCache,
		$source->asset, $source->session, $source->serviceLocator, $source->connection,
		$source->eventManager, $source->sessionLocalStorageManager,
	);
	expect(get_object_vars($copy))->toBe(get_object_vars($source));
	$copy->request = null;
	expect($copy->request)->toBeNull()->and($source->request)->toBeInstanceOf(Request::class);
});

it('uses the singleton application for managed cache when no application was injected', function (): void {
	$expected = $this->app->getManagedCache();
	expect(BitrixEngine::getInstance()->getManagedCache())->toBe($expected)
		->and((new BitrixEngine())->getManagedCache())->toBe($expected);
});

it('resolves managed cache from the injected application independently of the singleton', function (): void {
	$other = clone $this->app;
	$local = new BitrixEngine(app: $other);
	expect($other->getManagedCache())->not->toBe($this->app->getManagedCache())
		->and($local->getManagedCache())->toBe($other->getManagedCache())
		->and(BitrixEngineTestContext::current())->toBeNull();
});

it('returns a registered service and null for an unknown service', function (): void {
	$serviceLocator = new ServiceLocator();
	$service = new stdClass();
	$serviceLocator->set('example', $service);
	$engine = new BitrixEngine(serviceLocator: $serviceLocator);

	expect($engine->getService('example'))->toBe($service)
		->and($engine->getService('missing'))->toBeNull();
});

it('returns a named connection from the application pool', function (): void {
	$connection = new Connection('analytics');
	$connectionPool = new ConnectionPool();
	$connectionPool->addConnection('analytics', $connection);
	$app = new Application(
		new Context(new Request(), 's1'),
		new TaggedCache(),
		new ArraySession(),
		new SessionLocalStorageManager(),
		$connectionPool,
	);
	$engine = new BitrixEngine(app: $app);

	expect($engine->getConnection('analytics'))->toBe($connection);
});

it('uses the context site outside the admin section', function (): void {
	$request = new Request();
	$app = new Application(
		new Context($request, 'public-site'),
		new TaggedCache(),
		new ArraySession(),
		new SessionLocalStorageManager(),
		new ConnectionPool(),
	);
	$engine = new BitrixEngine(app: $app, request: $request);

	expect($engine->getSiteId())->toBe('public-site');
});

it('resolves the site by host and directory in the admin section', function (): void {
	$request = new Request(true, 'admin.example.test', '/catalog/');
	$app = new Application(
		new Context($request, 'context-site'),
		new TaggedCache(),
		new ArraySession(),
		new SessionLocalStorageManager(),
		new ConnectionPool(),
	);
	$engine = new BitrixEngine(app: $app, request: $request);
	$previous = [SiteTable::$site, SiteTable::$wakeUpCalls, SiteTable::$lastLookup];
	try {
		SiteTable::$site = ['LID' => 'admin-site'];
		expect($engine->getSiteId())->toBe('admin-site')
			->and(SiteTable::$lastLookup)->toBe([
				'host'      => 'admin.example.test',
				'directory' => '/catalog/',
			])
			->and(SiteTable::$wakeUpCalls)->toBe(0);

		SiteTable::$site = 'legacy-site';
		expect($engine->getSiteId())->toBe('legacy-site')
			->and(SiteTable::$wakeUpCalls)->toBe(1);
	} finally {
		[SiteTable::$site, SiteTable::$wakeUpCalls, SiteTable::$lastLookup] = $previous;
	}
});

it('preserves legacy subclasses and replaces invalid global objects', function (): void {
	$user = new class extends CUser {};
	$app = new class extends CMain {};
	$GLOBALS['USER'] = $user;
	$GLOBALS['APPLICATION'] = $app;
	expect(BitrixEngine::getCurrentUserD0())->toBe($user)
		->and(BitrixEngine::getAppD0())->toBe($app);

	$GLOBALS['USER'] = new stdClass();
	$GLOBALS['APPLICATION'] = CMain::class;
	expect(BitrixEngine::getCurrentUserD0())->toBeInstanceOf(CUser::class)
		->and(BitrixEngine::getAppD0())->toBeInstanceOf(CMain::class);
});

it('initializes and reuses legacy global objects', function (): void {
	$user = BitrixEngine::getCurrentUserD0();
	$app = BitrixEngine::getAppD0();

	expect($user)->toBeInstanceOf(CUser::class)
		->and(BitrixEngine::getCurrentUserD0())->toBe($user)
		->and($app)->toBeInstanceOf(CMain::class)
		->and(BitrixEngine::getAppD0())->toBe($app);
});

it('returns the global user field manager', function (): void {
	$manager = new CUserTypeManager();
	$GLOBALS['USER_FIELD_MANAGER'] = $manager;

	expect(BitrixEngine::getUserFieldManager())->toBe($manager);
});

it('refreshes the shared request and user without replacing other dependencies', function (): void {
	$engine = BitrixEngine::getInstance();
	$expected = get_object_vars($engine);
	$engine->refreshContext();
	expect($engine->user)->toBeNull()->and(isset($GLOBALS['USER']))->toBeFalse();

	$request = new Request();
	$this->app->setContext(new Context($request, 's2'));
	$GLOBALS['USER'] = new CUser(18);
	BitrixEngine::getInstance()->refreshContext();
	$expected['request'] = $request;
	$expected['user'] = $engine->user;

	expect(BitrixEngine::getInstance())->toBe($engine)
		->and($engine->user->getId())->toBe(18)
		->and(get_object_vars($engine))->toBe($expected);

	$GLOBALS['USER'] = new CUser(19);
	$engine->refreshContext();
	expect($engine->user->getId())->toBe(19);
	unset($GLOBALS['USER']);
	$engine->refreshContext();
	expect($engine->user)->toBeNull()->and($engine->request)->toBe($request);
});

it('refreshes the injected application independently and keeps explicit requests without an app', function (): void {
	$shared = BitrixEngine::getInstance();
	$app = clone $this->app;
	$request = new Request();
	$app->setContext(new Context($request, 'other'));
	$local = new BitrixEngine(app: $app);
	$partial = new BitrixEngine(request: $request);
	$GLOBALS['USER'] = new CUser(8);

	$local->refreshContext();
	$partial->refreshContext();

	expect($local->app)->toBe($app)
		->and($local->request)->toBe($request)
		->and($local->user->getId())->toBe(8)
		->and($partial->request)->toBe($request)
		->and($partial->user->getId())->toBe(8)
		->and($shared->user)->toBeNull()
		->and($shared->request)->not->toBe($request);
});

it('keeps the previous context when the application cannot supply the new request', function (): void {
	$app = new class(new Context(new Request(), 's1'), new TaggedCache(), new ArraySession(), new SessionLocalStorageManager(), new ConnectionPool()) extends Application {
		public function getContext(): Context
		{
			throw new RuntimeException('Context unavailable');
		}
	};
	$request = new Request();
	$engine = new BitrixEngine(app: $app, request: $request);
	$GLOBALS['USER'] = new CUser(8);
	expect(fn() => $engine->refreshContext())->toThrow(RuntimeException::class, 'Context unavailable');
	expect($engine->request)->toBe($request)->and($engine->user)->toBeNull();
});

it('refreshes the existing facade before including project constants on OnBeforeProlog', function (bool $agent): void {
	defined('B_PROLOG_INCLUDED') || define('B_PROLOG_INCLUDED', true);
	$eventManager = new EventManager();
	$request = $this->app->getContext()->getRequest();
	$engine = BitrixEngine::getInstance();
	$GLOBALS['APPLICATION'] = new stdClass();

	// Отдельная копия обработчика позволяет подключить тестовые константы без настроек сайта.
	$root = dirname(__DIR__, 3);
	$lib = $root . '/.phpunit.cache/engine_' . bin2hex(random_bytes(8));
	$handler = $lib . '/handlers/engine_context.php';
	mkdir(dirname($handler), 0777, true);
	try {
		copy($root . '/src/lib/handlers/engine_context.php', $handler);
		file_put_contents($lib . '/constants.php', '<?php $APPLICATION->observed = [$USER, $request, \Hipot\Services\BitrixEngine::getInstance()->user];');
		require $handler;

		$nextRequest = new Request();
		$this->app->setContext(new Context($nextRequest, 's2'));
		if (!$agent) {
			$GLOBALS['USER'] = new CUser(42);
		}
		$eventManager->send('main', 'OnBeforeProlog');
		expect(BitrixEngine::getInstance())->toBe($engine)
			->and($GLOBALS['USER'])->toBeInstanceOf(CUser::class)
			->and($engine->user)->toBeInstanceOf(CurrentUser::class)
			->and($engine->user->getId())->toBe($agent ? null : 42)
			->and($GLOBALS['APPLICATION']->observed)->toBe([$GLOBALS['USER'], $nextRequest, $engine->user]);
	} finally {
		foreach ([$handler, $lib . '/constants.php'] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
		rmdir(dirname($handler));
		rmdir($lib);
	}
})->with([true, false]);

it('restores nested engine overrides on return and exceptions without creating a singleton', function (): void {
	$outer = new BitrixEngine();
	$inner = new BitrixEngine();
	expect(BitrixEngineTestContext::current())->toBeNull();
	$result = BitrixEngineTestContext::run($outer, static function (BitrixEngine $engine) use ($inner) {
		expect(BitrixEngine::getInstance())->toBe($engine);
		expect(fn() => BitrixEngineTestContext::run($inner, static function () use ($inner) {
			expect(BitrixEngine::getInstance())->toBe($inner);
			BitrixEngine::resetInstance();
			throw new RuntimeException('inner');
		}))->toThrow(RuntimeException::class, 'inner');
		return BitrixEngine::getInstance();
	});
	expect($result)->toBe($outer)->and(BitrixEngineTestContext::current())->toBeNull();
});

it('keeps an injected connection separate from default and named pool lookups', function (): void {
	$pool = $this->app->getConnectionPool();
	$default = new Connection('default');
	$named = new Connection('reports');
	$injected = new Connection('injected');
	$pool->addConnection('', $default);
	$pool->addConnection('reports', $named);
	$engine = new BitrixEngine(app: $this->app, connection: $injected);
	$engine->refreshContext();

	expect($engine->connection)->toBe($injected)
		->and($engine->getConnection())->toBe($default)
		->and($engine->getConnection('reports'))->toBe($named)
		->and($engine->getConnection('absent'))->toBeNull();

	$replacement = new Connection('replacement');
	$pool->addConnection('reports', $replacement);
	expect($engine->getConnection('reports'))->toBe($replacement)
		->and($engine->connection)->toBe($injected);
});

it('uses the refreshed request in deferred admin and page handlers', function (): void {
	defined('B_PROLOG_INCLUDED') || define('B_PROLOG_INCLUDED', true);
	$eventManager = new EventManager();
	$request = new class extends Request {
		public function isPost(): bool
		{
			throw new LogicException('Stale request');
		}
	};
	$engine = BitrixEngine::getInstance();
	$engine->request = $request;
	$handlers = dirname(__DIR__, 3) . '/src/lib/handlers/';
	require $handlers . 'admin_ui.php';
	require $handlers . 'js_and_seo.php';

	$current = new class(true) extends Request {
		public int $checks = 0;

		public function isPost(): bool
		{
			$this->checks++;
			return false;
		}
	};
	$this->app->setContext(new Context($current, 'admin'));
	$engine->refreshContext();
	$eventManager->send('main', 'OnBeforeEndBufferContent');
	$content = '<br/>';
	$eventManager->send('main', 'OnEndBufferContent', $content);
	expect($current->checks)->toBe(1)->and($content)->toBe('<br/>');
});
