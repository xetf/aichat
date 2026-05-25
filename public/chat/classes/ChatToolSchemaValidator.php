<?php

class ChatToolSchemaValidator {
    public static function validate(array $schema, $arguments): array {
        $schema = self::normalizeSchema($schema);
        return self::validateValue($schema, $arguments, '$');
    }

    public static function normalizeArguments(array $arguments): array {
        ksort($arguments);
        foreach ($arguments as $key => $value) {
            if (is_array($value) && self::isListArray($value)) {
                $arguments[$key] = array_map(function ($item) {
                    return is_array($item) ? self::normalizeArguments($item) : $item;
                }, $value);
            } elseif (is_array($value)) {
                $arguments[$key] = self::normalizeArguments($value);
            }
        }
        return $arguments;
    }

    public static function toolDefinitions(array $tools, bool $responsesApi): array {
        $definitions = [];
        foreach ($tools as $tool) {
            $name = trim((string)($tool['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $schema = is_array($tool['parameters_schema'] ?? null) ? $tool['parameters_schema'] : [];
            $function = [
                'name' => $name,
                'description' => trim((string)($tool['description'] ?? '')),
                'parameters' => self::normalizeSchema($schema),
            ];
            $definition = $responsesApi
                ? array_merge(['type' => 'function'], $function)
                : ['type' => 'function', 'function' => $function];
            $definitions[] = $definition;
        }
        return $definitions;
    }

    public static function hashArguments(array $arguments): string {
        return hash('sha256', json_encode(self::normalizeArguments($arguments), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '');
    }

    private static function normalizeSchema(array $schema): array {
        if (!isset($schema['type'])) {
            $schema['type'] = 'object';
        }
        if (!isset($schema['additionalProperties'])) {
            $schema['additionalProperties'] = false;
        }
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $key => $property) {
                if (is_array($property)) {
                    $schema['properties'][$key] = self::normalizeSchema($property);
                }
            }
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::normalizeSchema($schema['items']);
        }
        return $schema;
    }

    private static function validateValue(array $schema, $value, string $path): array {
        $type = strtolower((string)($schema['type'] ?? 'object'));
        if ($type === 'object') {
            return self::validateObject($schema, $value, $path);
        }
        if ($type === 'array') {
            return self::validateArray($schema, $value, $path);
        }
        if ($type === 'string') {
            return self::validateString($schema, $value, $path);
        }
        if ($type === 'integer') {
            return self::validateInteger($schema, $value, $path);
        }
        if ($type === 'number') {
            return self::validateNumber($schema, $value, $path);
        }
        if ($type === 'boolean') {
            return self::validateBoolean($schema, $value, $path);
        }
        return self::ok($value);
    }

    private static function validateObject(array $schema, $value, string $path): array {
        if (!is_array($value) || self::isListArray($value)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是对象');
        }
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = array_values(array_filter((array)($schema['required'] ?? []), 'is_string'));
        foreach ($required as $key) {
            if (!array_key_exists($key, $value)) {
                return self::fail('TOOL_ARGUMENTS_INVALID', $path . '.' . $key . ' 缺少必填字段');
            }
        }
        if (($schema['additionalProperties'] ?? false) === false) {
            foreach ($value as $key => $unused) {
                if (!array_key_exists($key, $properties)) {
                    return self::fail('TOOL_ARGUMENTS_INVALID', $path . '.' . $key . ' 不允许出现');
                }
            }
        }
        $normalized = [];
        foreach ($value as $key => $item) {
            if (!array_key_exists($key, $properties)) {
                continue;
            }
            $result = self::validateValue(is_array($properties[$key]) ? $properties[$key] : [], $item, $path . '.' . $key);
            if (($result['status'] ?? '') !== 'ok') {
                return $result;
            }
            $normalized[$key] = $result['value'];
        }
        return self::ok($normalized);
    }

    private static function validateArray(array $schema, $value, string $path): array {
        if (!is_array($value)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是数组');
        }
        if (!self::isListArray($value)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是顺序数组');
        }
        $minItems = isset($schema['minItems']) ? max(0, (int)$schema['minItems']) : 0;
        $maxItems = isset($schema['maxItems']) ? max(0, (int)$schema['maxItems']) : 0;
        if ($minItems > 0 && count($value) < $minItems) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 项目数量过少');
        }
        if ($maxItems > 0 && count($value) > $maxItems) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 项目数量过多');
        }
        $itemSchema = is_array($schema['items'] ?? null) ? $schema['items'] : [];
        $normalized = [];
        foreach ($value as $index => $item) {
            $result = self::validateValue($itemSchema, $item, $path . '[' . $index . ']');
            if (($result['status'] ?? '') !== 'ok') {
                return $result;
            }
            $normalized[] = $result['value'];
        }
        return self::ok($normalized);
    }

    private static function validateString(array $schema, $value, string $path): array {
        if (is_bool($value) || is_array($value) || is_object($value)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是字符串');
        }
        $text = trim((string)$value);
        if (isset($schema['minLength']) && function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') < (int)$schema['minLength']) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 太短');
        }
        if (isset($schema['maxLength']) && function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > (int)$schema['maxLength']) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 太长');
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($text, $schema['enum'], true)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 不在允许范围内');
        }
        if (isset($schema['pattern']) && is_string($schema['pattern']) && $schema['pattern'] !== '' && @preg_match($schema['pattern'], '') !== false) {
            if (@preg_match($schema['pattern'], $text) !== 1) {
                return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 格式不正确');
            }
        }
        return self::ok($text);
    }

    private static function validateInteger(array $schema, $value, string $path): array {
        if (is_bool($value) || is_array($value) || is_object($value) || $value === '') {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是整数');
        }
        if (is_string($value) && !is_numeric($value)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是整数');
        }
        $intValue = (int)$value;
        if ((string)$intValue !== (string)floor((float)$value) && !is_int($value)) {
            // 对 1.0 这类输入保持宽容，对 1.2 拒绝
            if ((float)$value != (float)$intValue) {
                return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是整数');
            }
        }
        if (isset($schema['minimum']) && $intValue < (int)$schema['minimum']) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 过小');
        }
        if (isset($schema['maximum']) && $intValue > (int)$schema['maximum']) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 过大');
        }
        return self::ok($intValue);
    }

    private static function validateNumber(array $schema, $value, string $path): array {
        if (is_bool($value) || is_array($value) || is_object($value) || $value === '') {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是数字');
        }
        if (is_string($value) && !is_numeric($value)) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是数字');
        }
        $numberValue = (float)$value;
        if (isset($schema['minimum']) && $numberValue < (float)$schema['minimum']) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 过小');
        }
        if (isset($schema['maximum']) && $numberValue > (float)$schema['maximum']) {
            return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 过大');
        }
        return self::ok($numberValue);
    }

    private static function validateBoolean(array $schema, $value, string $path): array {
        if (is_bool($value)) {
            return self::ok($value);
        }
        if (is_int($value)) {
            return self::ok($value !== 0);
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['true', '1', 'yes', 'on'], true)) {
                return self::ok(true);
            }
            if (in_array($lower, ['false', '0', 'no', 'off'], true)) {
                return self::ok(false);
            }
        }
        return self::fail('TOOL_ARGUMENTS_INVALID', $path . ' 必须是布尔值');
    }

    private static function ok($value): array {
        return ['status' => 'ok', 'value' => $value];
    }

    private static function fail(string $code, string $message): array {
        return ['status' => 'failed', 'error_code' => $code, 'error' => $message];
    }

    private static function isListArray(array $value): bool {
        if (function_exists('array_is_list')) {
            return array_is_list($value);
        }
        $index = 0;
        foreach (array_keys($value) as $key) {
            if ($key !== $index++) {
                return false;
            }
        }
        return true;
    }
}
