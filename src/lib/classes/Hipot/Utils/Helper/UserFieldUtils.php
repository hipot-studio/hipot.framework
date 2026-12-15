<?php
/**
 * hipot studio source file <info AT hipot-studio DOT com>
 * Created 16.11.2023 23:07
 * @version pre 1.0
 */

namespace Hipot\Utils\Helper;

use Hipot\Types\Enums\UserFieldTypes;

/**
 * Trait UserFieldUtils
 *
 * This trait provides utility functions for manipulating user fields in Bitrix.
 */
trait UserFieldUtils
{
	/**
	 * @param array $filter = []
	 * @param array $getList = []
	 * @return array{array{'ID':int, 'FIELD_NAME':string, 'ENTITY_ID':string, 'USER_TYPE_ID':string, 'MULTIPLE':string, 'MAIN_USER_FIELD_TITLE_EDIT_FORM_LABEL':string}}
	 */
	public static function getUserFieldList(array $filter = [], array $getList = []): array
	{
		$list = [];
		$userFields = \Bitrix\Main\UserFieldTable::getList(array_merge([
			'select'   =>   ['ID', 'FIELD_NAME', 'ENTITY_ID', 'USER_TYPE_ID', 'MULTIPLE', 'SETTINGS', 'TITLE'],
			'filter'   =>   array_merge([
				'=MAIN_USER_FIELD_TITLE_LANGUAGE_ID'   =>   LANGUAGE_ID
			], $filter),
			'runtime'   =>   [
				'TITLE'         =>   [
					'data_type'      =>   \Bitrix\Main\UserFieldLangTable::getEntity(),
					'reference'      =>   [
						'=this.ID'      =>   'ref.USER_FIELD_ID',
					],
				],
			],
		], $getList));

		while ($arUserField = $userFields->fetch()) {
			$list[] = $arUserField;
		}
		return $list;
	}

	/**
	 * @param string $entityId
	 * @param string $fieldName
	 * @param mixed $value
	 * @return mixed Converted value or the original value for unknown fields and types.
	 * Enumeration values can be added when the supplied label is missing.
	 */
	public static function normalizeUfFieldValue(string $entityId, string $fieldName, $value)
	{
		// select structure of uf-props
		$entityIdPropList =& \Hipot\Services\ReferenceDataCache::userFields();
		if (!isset($entityIdPropList[$entityId])) {
			$list = self::getUserFieldList([
				'=ENTITY_ID' => $entityId,
			]);
			$entityIdPropList[$entityId] = [];
			foreach ($list as $prop) {
				if ($prop['USER_TYPE_ID'] === UserFieldTypes::ENUMERATION->value) {
					$prop['VALUES'] = [];
					$enumQueryResult = \CUserFieldEnum::GetList(['VALUE' => 'ASC'], ['USER_FIELD_ID' => $prop['ID']]);
					while ($enum = $enumQueryResult->Fetch()) {
						$prop['VALUES'][ $enum['ID'] ] = $enum['VALUE'];
					}
				}
				$entityIdPropList[ $prop['ENTITY_ID'] ][ $prop['FIELD_NAME'] ] = $prop;
			}
		}

		$propSettings = $entityIdPropList[$entityId][$fieldName] ?? null;
		if ($propSettings === null) {
			return $value;
		}

		// modification raw-value relay to prop type
		$modificator = null;
		switch ($propSettings['USER_TYPE_ID']) {
			case UserFieldTypes::INTEGER->value:
				$modificator = static function ($val) {
					return (int)str_replace([' '], [''], (string)$val);
				};
				break;
			case UserFieldTypes::DOUBLE->value:
				$modificator = static function ($val) {
					return (float)str_replace([' ', ','], ['', '.'], (string)$val);
				};
				break;
			case UserFieldTypes::FILE->value:
				$modificator = static function ($val) {
					return \CFile::MakeFileArray($val);
				};
				break;
			case UserFieldTypes::ENUMERATION->value:
				$modificator = static function ($val) use ($propSettings, &$entityIdPropList) {
					$values =& $entityIdPropList[$propSettings['ENTITY_ID']][$propSettings['FIELD_NAME']]['VALUES'];
					if (!in_array($val, $values, false)) {
						$obEnum = new \CUserFieldEnum();
						$obEnum->SetEnumValues($propSettings['ID'], [
							'n0' => [
								'VALUE' => $val,
								'SORT'  => count($values) * 100 + 100
							]
						]);

						// reselect enum items
						$values = [];
						$enumQueryResult = \CUserFieldEnum::GetList(['VALUE' => 'ASC'], ['USER_FIELD_ID' => $propSettings['ID']]);
						while ($enum = $enumQueryResult->Fetch()) {
							$values[$enum['ID']] = $enum['VALUE'];
						}
					}
					return array_search($val, $values, false);
				};
				break;
			default:            // @todo in this case has more field-types
				break;
		}

		if (is_callable($modificator)) {
			if (is_array($value)) {
				foreach ($value as &$fieldValue) {
					$fieldValue = $modificator($fieldValue);
				}
				unset($fieldValue);
			} else {
				$value = $modificator($value);
			}
		}

		return $value;
	}
}
