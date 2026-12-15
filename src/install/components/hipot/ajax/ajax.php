<?php /** @noinspection AutoloadingIssuesInspection */
/**
 * hipot studio source file <info AT hipot-studio DOT com>
 * Created 08.06.2023 23:38
 * @version pre 1.0
 */
defined('B_PROLOG_INCLUDED') || die();

use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Web\Json;

use Hipot\BitrixUtils\HiBlock;
use Hipot\Model\DataManagerReadModel;
use Hipot\Model\HiBaseModel;

/**
 * universal ajax controller component
 * @copyright <info@hipot-studio.com>
 */
class HipotAjaxController extends Controller
{
	public function configureActions(): array
	{
		// Предустановленные фильтры находятся в папке main/lib/engine/actionfilter
		return [
			'getEntity' => [
				'prefilters' => [
					new ActionFilter\HttpMethod(
						[ActionFilter\HttpMethod::METHOD_POST]
					),
					new ActionFilter\Csrf(),
				],
				'postfilters' => []
			],
			'getEntityStat' => [
				'prefilters' => [
					new ActionFilter\HttpMethod(
						[ActionFilter\HttpMethod::METHOD_POST]
					),
					new ActionFilter\Csrf(),
				],
				'postfilters' => []
			],
		];
	}

	/**
	 * @return Parameter[]
	 */
	public function getAutoWiredParameters(): array
	{
		return [
			new ExactParameter(
				DataManagerReadModel::class,
				'entity',
				function ($className, $entityType, $entityId) {
					$entityClass = HiBlock::getDataManager((string)$entityType);
					$entity = $entityClass === null ? null : DataManagerReadModel::findById($entityClass, $entityId);
					if ($entity === null) {
						$this->addError(new Error('Запись не найдена.', 'ENTITY_NOT_FOUND'));
						return new DataManagerReadModel([]);
					}
					return $entity;
				}
			)
		];
	}

	///// region ajax-actions

	public function getEntityStatAction(string $entityType, array $entityOrder, array $filter = []): string
	{
		$entityClass = HiBlock::getDataManager($entityType);
		if ($entityClass === null) {
			$this->addError(new Error('HL-блок не найден.', 'ENTITY_TYPE_NOT_FOUND'));
			return Json::encode([]);
		}
		$classModelName = HiBaseModel::getModelClass($entityClass);

		$filter = array_merge($filter, DataManagerReadModel::getDefaultFilter($classModelName));

		$entityOrder = $entityOrder ?: ['ID' => 'ASC'];
		$orderBy = array_key_first($entityOrder);
		$orderOrder = $entityOrder[$orderBy];
		if (
			!is_string($orderBy) || trim($orderBy) === ''
			|| !is_string($orderOrder) || !in_array(strtoupper($orderOrder), ['ASC', 'DESC'], true)
		) {
			$this->addError(new Error('Некорректная сортировка.', 'INVALID_ENTITY_ORDER'));
			return Json::encode([]);
		}
		$cacheTtl = 3600 * 24 * 7;

		[$resultStart, $resultEnd, $resultTotal] = HiBaseModel::getStatistic($orderBy, $orderOrder, $filter, $cacheTtl, $entityClass);

		$total = $resultTotal['CNT'] ?? 0;
		return Json::encode([
			'START_ID'   => $total ? ($resultStart['ID'] ?? null) : null,
			'END_ID'     => $total ? ($resultEnd['ID'] ?? null) : null,
			'TOTAL_ROWS' => $total ?: 0
		]);
	}

	public function getEntityAction(DataManagerReadModel $entity): string
	{
		return Json::encode($entity->getEntityObject());
	}

	///// endregion
}
