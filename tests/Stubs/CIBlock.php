<?php

declare(strict_types=1);

class CIBlock
{
	public static array $disabledTags = [];
	public static array $clearedTags = [];

	public static function disableTagCache(int $id): void
	{
		self::$disabledTags[$id] = true;
	}

	public static function enableTagCache(int $id): void
	{
		unset(self::$disabledTags[$id]);
	}

	public static function clearIblockTagCache(int $id): void
	{
		self::$clearedTags[] = $id;
	}

	public static function GetPanelButtons(int $iblockId, int $elementId, int $sectionId, array $options): array
	{
		return [
			'edit' => [
				'edit_element' => ['ACTION_URL' => "/edit/{$elementId}"],
				'delete_element' => ['ACTION_URL' => "/delete/{$elementId}"],
				'edit_section' => ['ACTION_URL' => "/edit-section/{$sectionId}"],
				'delete_section' => ['ACTION_URL' => "/delete-section/{$sectionId}"],
			],
		];
	}

	public static function GetComponentMenu(string $mode, array $buttons): array
	{
		return compact('mode', 'buttons');
	}

	public static function GetArrayByID(int $iblockId, string $field): string
	{
		return "{$iblockId}:{$field}";
	}
}
