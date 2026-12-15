<?php
declare(strict_types=1);

namespace Bitrix\Main {
	class Error
	{
		public function __construct(public string $message, private string $code) {}

		public function getCode(): string
		{
			return $this->code;
		}
	}
}

namespace Bitrix\Main\Engine {
	class Controller
	{
		private array $errors = [];

		protected function addError(\Bitrix\Main\Error $error): void
		{
			$this->errors[] = $error;
		}

		public function getErrors(): array
		{
			return $this->errors;
		}
	}
}

namespace Bitrix\Main\Engine\AutoWire {
	class ExactParameter
	{
		public function __construct(string $className, string $parameterName, public \Closure $constructor) {}
	}
}

namespace Bitrix\Main\ORM\Fields {
	class ExpressionField
	{
		public function __construct(string $name, string $expression) {}
	}
}

namespace Bitrix\Main\Web {
	class Json
	{
		public static function encode(mixed $value): string
		{
			return json_encode($value, JSON_THROW_ON_ERROR);
		}
	}
}
