<?php

namespace Hipot\Services;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Data\TaggedCache;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Page\Asset;
use Bitrix\Main\Request;
use Bitrix\Main\Session\SessionInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\EventManager;
use Bitrix\Main\Data\LocalStorage\SessionLocalStorageManager;
use Bitrix\Main\SiteTable;
use Hipot\Types\Singleton;

/**
 * Final class representing the BitrixEngine.
 * This class serves as the core entry point for interacting with various Bitrix components,
 * such as requests, caching, and database connections.
 */
final class BitrixEngine
{
	use Singleton;

	public function __construct(
		public ?Application                $app = null,
		/**
		 * @var \Bitrix\Main\Request|\Bitrix\Main\HttpRequest
		 */
		public ?Request                    $request = null,
		public ?CurrentUser                $user = null,
		public ?Cache                      $cache = null,
		public ?TaggedCache                $taggedCache = null,
		public ?Asset                      $asset = null,
		public ?SessionInterface           $session = null,
		public ?ServiceLocator             $serviceLocator = null,
		public ?Connection                 $connection = null,
		public ?EventManager               $eventManager = null,
		public ?SessionLocalStorageManager $sessionLocalStorageManager = null,
	)
	{
	}

	public static function initInstance(): self
	{
		$app = Application::getInstance();

		return new self(
			app: $app,
			request: $app->getContext()?->getRequest(),
			user: self::getCurrentUser(),
			cache: Cache::createInstance(['actual_data' => false]), // locking mode
			taggedCache: $app->getTaggedCache(),
			asset: Asset::getInstance(),
			session: $app->getSession(),
			serviceLocator: ServiceLocator::getInstance(),
			connection: Application::getConnection(),
			eventManager: EventManager::getInstance(),
			sessionLocalStorageManager: $app->getSessionLocalStorageManager(),
		);
	}

	/**
	 * Обновляет запрос и пользователя без замены фасада и его сервисов.
	 * У экземпляра без приложения сохраняется явно переданный запрос.
	 */
	public function refreshContext(): void
	{
		$request = $this->app === null ? $this->request : $this->app->getContext()?->getRequest();
		$user = self::getCurrentUser();

		$this->request = $request;
		$this->user = $user;
	}

	/**
	 * До инициализации CUser возвращает null. Для гостя с объектом CUser доступен CurrentUser.
	 */
	public static function getCurrentUser(): ?CurrentUser
	{
		// global $USER создаёт отсутствующий ключ даже при чтении.
		/** @noinspection GlobalVariableUsageInspection */
		return ($GLOBALS['USER'] ?? null) instanceof \CUser ? CurrentUser::get() : null;
	}

	/**
	 * Retrieves the current user from the global $USER variable.
	 *
	 * @return \CUser The current user if found, an instance of \CUser otherwise.
	 */
	public static function getCurrentUserD0(): \CUser
	{
		global $USER;
		if (!($USER instanceof \CUser)) {
			$USER = new \CUser();
		}
		return $USER;
	}
	
	/**
	 * Retrieves the global user field manager instance.
	 * @return \CUserTypeManager The user field manager instance.
	 * @global \CUserTypeManager $USER_FIELD_MANAGER The global user field manager instance.
	 */
	public static function getUserFieldManager(): \CUserTypeManager
	{
		/** @noinspection GlobalVariableUsageInspection */
		return $GLOBALS['USER_FIELD_MANAGER'];
	}
	
	/**
	 * Retrieves the main application object on global $APPLICATION variable
	 *
	 * @return \CMain The main application object.
	 */
	public static function getAppD0(): \CMain
	{
		global $APPLICATION;
		if (!($APPLICATION instanceof \CMain)) {
			$APPLICATION = new \CMain();
		}
		return $APPLICATION;
	}

	/**
	 * Retrieves a service by its name from the service locator.
	 *
	 * @param string $serviceName The name of the service to retrieve
	 * @return mixed|null The retrieved service if found, null otherwise.
	 */
	public function getService(string $serviceName)
	{
		return $this->serviceLocator->has($serviceName) ? $this->serviceLocator->get($serviceName) : null;
	}

	/**
	 * Возвращает соединение из пула приложения. Пустое имя выбирает стандартное соединение.
	 * Внедрённое свойство $connection при этом не меняется.
	 * @return Connection|null
	 */
	public function getConnection(string $name = "")
	{
		return $this->app->getConnectionPool()->getConnection($name);
	}

	/**
	 * Retrieves the site identifier based on the current request context.
	 * @return string The site ID determined from the admin section or application context.
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	public function getSiteId(): string
	{
		if ($this->request->isAdminSection()) {
			$site = SiteTable::getByDomain($this->request->getHttpHost(), $this->request->getRequestedPageDirectory());
			if (is_array($site) && isset($site['LID'])) {
				return $site['LID'];
			}
			return SiteTable::wakeUpObject($site)->getLid();
		}
		return $this->app->getContext()->getSite();
	}
	
	/**
	 * Retrieves the managed cache instance.
	 *
	 * @return \Bitrix\Main\Data\ManagedCache The managed cache object.
	 */
	public function getManagedCache(): \Bitrix\Main\Data\ManagedCache
	{
		return ($this->app ?? self::getInstance()->app)->getManagedCache();
	}
}
