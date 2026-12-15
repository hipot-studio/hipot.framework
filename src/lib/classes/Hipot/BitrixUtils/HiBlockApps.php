<?php
/**
 * hipot studio source file
 * User: <hipot AT ya DOT ru>
 * Date: 14.04.2021 12:19
 * @version pre 1.0
 */

namespace Hipot\BitrixUtils;

use Bitrix\Main\Entity\Event;
use Bitrix\Main\Composite\Data\MemcachedStorage;
use Bitrix\Main\Composite\Page as CompositePage;
use Bitrix\Main\EventResult;
use Bitrix\Main\SiteTable;
use Hipot\Services\BitrixEngine;
use Hipot\Types\Enums\UserFieldTypes;
use RuntimeException;
use Bitrix\Highloadblock\HighloadBlockLangTable;


/**
 * Реализованный различный функционал и интерфейсы (визуалки) на hi-блоках
 */
final class HiBlockApps extends HiBlock
{
	/**
	 * тег сохранения настроек через PhpCacher
	 */
	public const string CS_CACHE_TAG = 'hi_custom_settings';
	public const string CS_HIBLOCK_NAME = 'CustomSettings';
	public const string CS_TABLE_NAME = 'hi_custom_settings';

	public const string SUPPORT_POSTER_HIBLOCK_NAME = 'SupportPoster';

	private static array|false|null $defaultSettings = null;

	/** @var array<string, \Closure(): iterable<CompositePage>> */
	private static array $compositePages = [];

	/**
	 * Создать HL-блок и его пользовательские поля.
	 *
	 * @param string $hiBlockName Системное имя HL-блока.
	 * @param string $tableName Имя таблицы HL-блока.
	 * @param array<int, array{
	 *     CODE: string,
	 *     TYPE?: UserFieldTypes|string,
	 *     SORT?: int,
	 *     REQUIRED?: string,
	 *     MULTIPLE?: string,
	 *     SHOW_FILTER?: string,
	 *     SHOW_IN_LIST?: string,
	 *     EDIT_IN_LIST?: string,
	 *     IS_SEARCHABLE?: string,
	 *     XML_ID?: string,
	 *     SETTINGS?: array,
	 *     NAME?: string,
	 *     HELP?: string
	 * }> $fields
	 * @param string|null $displayName Отображаемое имя для текущего языка.
	 *
	 * @return array<string, int> Идентификаторы созданных полей по их кодам.
	 * @throws RuntimeException
	 */
	public static function installHiBlock(
		string $hiBlockName,
		string $tableName,
		array $fields,
		?string $displayName = null,
	): array
	{
		$hiBlockName = trim($hiBlockName);
		$tableName = trim($tableName);

		if ($hiBlockName === '') {
			throw new RuntimeException('ERROR - VOID hiBlockName');
		}

		if ($tableName === '') {
			throw new RuntimeException('ERROR - VOID tableName');
		}

		$result = self::addHiBlock($hiBlockName, $tableName);
		$hiBlockId = (int)$result->getId();

		if ($hiBlockId <= 0) {
			throw new RuntimeException('ERROR - CREATE hiBlockName');
		}

		HighloadBlockLangTable::add([
			'ID' => $hiBlockId,
			'LID' => self::getLanguageId(),
			'NAME' => trim((string)$displayName) ?: $hiBlockName,
		]);

		$fieldIds = [];
		foreach ($fields as $field) {
			$fieldCode = trim((string)($field['CODE'] ?? ''));
			if ($fieldCode === '') {
				throw new RuntimeException('ERROR - VOID field CODE');
			}

			$field['HLBLOCK_ID'] = $hiBlockId;
			$field['CODE'] = $fieldCode;
			$fieldId = self::addHiBlockField($field);

			if ((int)$fieldId <= 0) {
				throw new RuntimeException('ERROR - CREATE field ' . $fieldCode);
			}

			$fieldIds[$fieldCode] = (int)$fieldId;
		}

		return $fieldIds;
	}

	/**
	 * Установить таблицу и HL-блок с произвольными настройками сайта
	 *
	 * @param string $tableName = 'hi_custom_settings'
	 * @param string $hiBlockName = 'CustomSettings'
	 *
	 * @return array<string, int> ID созданных полей по их кодам.
	 * @throws \RuntimeException При ошибке установки. Созданные части схемы сохраняются.
	 */
	public static function installCustomSettingsHiBlock(string $tableName = self::CS_TABLE_NAME, string $hiBlockName = self::CS_HIBLOCK_NAME): array
	{
		$arUfFields = [
			[
				'CODE'     => 'NAME', 'TYPE' => UserFieldTypes::STRING, 'SORT' => 100, 'NAME' => 'Имя параметра', 'HELP' => '',
				'SETTINGS' => ["SIZE" => 60, "ROWS" => 1], 'REQUIRED' => 'Y'
			],
			[
				'CODE'     => 'CODE', 'TYPE' => UserFieldTypes::STRING, 'SORT' => 200,
				'NAME'     => 'Код параметра (не менять!)', 'HELP' => 'Используется для идентификации параметра',
				'SETTINGS' => ["SIZE" => 60, "ROWS" => 1], 'REQUIRED' => 'Y'
			],
			[
				'CODE'     => 'VALUE', 'TYPE' => UserFieldTypes::STRING, 'SORT' => 300, 'NAME' => 'Значение параметра', 'HELP' => '',
				'SETTINGS' => ["SIZE" => 60, "ROWS" => 3], 'REQUIRED' => 'N'
			],
		];

		return self::installHiBlock(
			$hiBlockName,
			$tableName,
			$arUfFields,
			'Различные настройки сайта',
		);
	}

	/**
	 * Получить список произвольных настроек
	 *
	 * @param string $hiBlockName = 'CustomSettings'
	 * @param int $cacheTtl = self::CACHE_TTL
	 * @return array<string, mixed>|false Значения по коду или false при пустом имени, отсутствии блока или ошибке кеширования.
	 * @uses \Hipot\BitrixUtils\PhpCacher
	 */
	public static function getCustomSettingsList(string $hiBlockName = self::CS_HIBLOCK_NAME, int $cacheTtl = self::CACHE_TTL): bool|array
	{
		$hiBlockName = trim($hiBlockName);
		if ($hiBlockName === '') {
			return false;
		}

		self::registerSettingsDependency($hiBlockName);
		return PhpCacher::cache(self::CS_CACHE_TAG, $cacheTtl, static function () use ($hiBlockName): ?array {
			$dm = self::getDataManager($hiBlockName);
			if ($dm === null) {
				// PhpCacher отменяет запись только для null, а false сохраняет.
				return null;
			}

			$arParams = [];
			$settingsQueryResult = $dm::getList([
				'select' => ['UF_CODE', 'UF_VALUE'],
				'order'  => ['UF_CODE' => 'ASC']
			]);

			while ($settingRow = $settingsQueryResult->fetch()) {
				$arParams[$settingRow['UF_CODE']] = $settingRow['UF_VALUE'];
			}
			return $arParams;
		}, params: ['hiBlockName' => $hiBlockName]);
	}

	/** Локальная карта для __hiCs(). */
	public static function getDefaultSettings(): array|false
	{
		if (self::$defaultSettings === null) {
			self::$defaultSettings = self::getCustomSettingsList();
		} else {
			self::registerSettingsDependency(self::CS_HIBLOCK_NAME);
		}
		return self::$defaultSettings;
	}

	public static function registerSettingsDependency(string $name): void
	{
		if (defined('BX_COMP_MANAGED_CACHE')) {
			BitrixEngine::getInstance()->taggedCache->registerTag(self::CS_CACHE_TAG . ':' . trim($name));
		}
	}

	/** Отдельный каталог компонента для каждого ID или символьного имени. */
	public static function listCacheDirectory(int|string $identifier): string
	{
		return '/hipot/hiblock.list/' . (is_int($identifier) ? 'id_' . $identifier : 'name_' . md5(strtolower(trim($identifier))));
	}

	/** @param (\Closure(): iterable<CompositePage>)|null $resolver */
	public static function setSettingsCompositePages(string $name, ?\Closure $resolver): void
	{
		$name = trim($name);
		if ($resolver === null) {
			unset(self::$compositePages[$name]);
		} else {
			self::$compositePages[$name] = $resolver;
		}
	}

	/**
	 * событие очистки, нужен обработчик на CustomSettingsOnAfterUpdate, CustomSettingsOnAfterAdd, CustomSettingsOnAfterDelete
	 *
	 * @param \Bitrix\Main\Entity\Event $event
	 */
	public static function clearCustomSettingsCacheHandler(Event $event): void
	{
		foreach ($event->getResults() as $eventResult) {
			if ($eventResult->getType() !== EventResult::SUCCESS) {
				return;
			}
		}

		$entity = $event->getEntity();
		$name = $entity->getName();
		if ($name === self::CS_HIBLOCK_NAME) {
			self::$defaultSettings = null;
		}
		PhpCacher::clearEntry(self::CS_CACHE_TAG, ['hiBlockName' => $name]);

		if (defined('BX_COMP_MANAGED_CACHE')) {
			PhpCacher::clearByManagedTags(self::CS_CACHE_TAG . ':' . $name);
		} else {
			$dataClass = $entity->getDataClass();
			$block = $dataClass::getHighloadBlock();
			$cache = BitrixEngine::getInstance()->cache;
			$sites = SiteTable::query()->setSelect(['LID'])->exec();
			while ($site = $sites->fetch()) {
				$cache->cleanDir('/' . $site['LID'] . self::listCacheDirectory($name));
				$cache->cleanDir('/' . $site['LID'] . self::listCacheDirectory((int)$block['ID']));
			}
		}

		// HL DataManager уже очистил ORM-кеш до отправки OnAfter*.
		if (isset(self::$compositePages[$name])) {
			foreach (self::$compositePages[$name]() as $page) {
				$page->delete();
			}
		} elseif (CompositePage::getInstance()->getStorage() instanceof MemcachedStorage) {
			// Старые проекты могут выводить глобальные настройки на любой странице.
			CompositePage::getInstance()->deleteAll();
		}
	}

	/**
	 * Clears the ORM cache for the associated entity.
	 *
	 * @param Event $event The event object containing the entity to clean the cache for.
	 * @return void
	 */
	public static function clearEntityOrmCacheHandler(Event $event): void
	{
		if (method_exists($event->getEntity(), 'cleanCache')) {
			$event->getEntity()->cleanCache();
		}
	}

	/**
	 * Показать постер по активной дате UF_DATE_FROM до UF_DATE_TO
	 *
	 * @param string $hlBlockname = 'SupportPoster'
	 *
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function showPostersHtml(string $hlBlockname = self::SUPPORT_POSTER_HIBLOCK_NAME): void
	{
		$dm        = self::getDataManagerByHiCode($hlBlockname);
		$arPosters = $dm::getList([
			'select' => ['*'],
			'filter' => [
				">=UF_DATE_TO"   => [date('d.m.Y H:i:s'), false],
				"<=UF_DATE_FROM" => [date('d.m.Y H:i:s'), false]
			],
			'order'  => ['ID' => 'DESC'],
			'limit'  => 1
		])->fetchAll();

		if (count($arPosters) > 0) {
			echo '<div class="global_alert_message">';
		}
		foreach ($arPosters as $poster) {
			echo $poster['UF_MESSAGE'];
		}
		if (count($arPosters) > 0) {
			echo '</div>';
		}
	}

} // end class
