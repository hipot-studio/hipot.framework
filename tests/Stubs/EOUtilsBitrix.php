<?php
declare(strict_types=1);

namespace Bitrix\Main {
	class Result
	{
		public function __construct(private bool $success = true)
		{
		}

		public function isSuccess(): bool
		{
			return $this->success;
		}
	}
}

namespace Bitrix\Main\Entity {
	class Query
	{
		public static function buildFilterSql(object $entity, array $filter): string
		{
			return '';
		}
	}
}
