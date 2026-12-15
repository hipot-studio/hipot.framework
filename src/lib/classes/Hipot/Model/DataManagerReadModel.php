<?php
/**
 * hipot studio source file <info AT hipot-studio DOT com>
 * Created 08.06.2023 22:29
 * @version pre 1.0
 */
namespace Hipot\Model;

use Bitrix\Main\ORM\Data\DataManager;

class DataManagerReadModel
{
	private array $entityObject;

	public function __construct(array $entityObject)
	{
		$this->entityObject = $entityObject;
	}

	/**
	 * @return array
	 */
	public function getEntityObject(): array
	{
		return $this->entityObject;
	}

	/**
	 * @param class-string<DataManager>|DataManager $className
	 * @param int         $entityId
	 *
	 * @return self
	 * @throws \OutOfBoundsException Если запись отсутствует или исключена фильтром модели.
	 * @throws \Bitrix\Main\ArgumentException
	 * @throws \Bitrix\Main\ObjectPropertyException
	 * @throws \Bitrix\Main\SystemException
	 */
	public static function buildById($className, int $entityId): self
	{
		return self::findById($className, $entityId)
			?? throw new \OutOfBoundsException('Запись не найдена.');
	}

	/** @param class-string<DataManager>|DataManager $className */
	public static function findById($className, int $entityId): ?self
	{
		if ($className instanceof DataManager) {
			$className = $className::class;
		}
		$classModelName = HiBaseModel::getModelClass($className);
		$obj = $className::getByPrimary($entityId, ['filter' => self::getDefaultFilter($classModelName)])->fetch();
		if ($obj === false) {
			return null;
		}
		if (class_exists($classModelName) && method_exists($classModelName, 'toReadModel')) {
			$obj = $classModelName::toReadModel($obj);
		}
		return new self($obj);
	}

	/**
	 * Default filter used in actions
	 *
	 * @param class-string<HiBaseModelInterface>|HiBaseModelInterface $classModelName
	 *
	 * @return array
	 */
	public static function getDefaultFilter($classModelName): array
	{
		$filter = [];
		if (class_exists($classModelName) && method_exists($classModelName, 'getDefaultFilter')) {
			return $classModelName::getDefaultFilter();
		}
		return $filter;
	}

}
