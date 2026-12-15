<?php

namespace Hipot\BitrixUtils;

/** Разделение кеша списков по фактическому режиму навигации Bitrix. */
trait ComponentPaginationCache
{
	private string $paginationCacheKey = '';

	private function preparePaginationCache(array $params, bool $enabled, int|false $page = false): void
	{
		$this->paginationCacheKey = '';
		if (!$enabled) {
			return;
		}

		// Сохраняем номер до NavQuery/InitNavStartVars, которые увеличивают NavNum.
		$number = (int)($GLOBALS['NavNum'] ?? 0) + 1;
		$this->paginationCacheKey = '|nav:' . $number . \CDBResult::NavStringForCache(
			(int)($params['PAGESIZE'] ?? 0),
			($params['NAV_SHOW_ALL'] ?? 'N') === 'Y',
			$page,
		);
	}

	public function getCacheID($additionalCacheID = false)
	{
		// Родитель сериализует все параметры. Сохраняем исходные значения для шаблонов.
		$params = $this->arParams;
		try {
			unset($this->arParams['PAGEN_1'], $this->arParams['SHOWALL_1']);
			return parent::getCacheID($additionalCacheID) . $this->paginationCacheKey;
		} finally {
			$this->arParams = $params;
		}
	}
}
