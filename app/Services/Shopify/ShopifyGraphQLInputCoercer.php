<?php

namespace App\Services\Shopify;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Coerce mapped field-config values to GraphQL input scalar types (Boolean, Int, Float)
 * using Admin API introspection — no per-field hardcoding.
 */
class ShopifyGraphQLInputCoercer
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private static $memory = [];

    public function __construct(
        private readonly ShopifyGraphQLService $graphql,
    ) {}

    /**
     * Map config payload keys onto a GraphQL input type using Admin API introspection.
     * Relocates bare leaf fields (e.g. sku) into nested input objects (inventoryItem.sku).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeInput(string $inputTypeName, array $input): array
    {
        $schema = $this->loadInputTypeSchema($inputTypeName);
        if ($schema === []) {
            return $input;
        }

        $out = [];

        foreach ($input as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if (!is_string($key) || $key === '') {
                continue;
            }

            if (isset($schema[$key])) {
                $this->assignNestedValue($out, [$key], $value);

                continue;
            }

            $path = $this->findNestedFieldPath($inputTypeName, $key);
            if ($path !== null) {
                $this->assignNestedValue($out, $path, $value);
            }
        }

        return $this->coerce($inputTypeName, $out);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function coerce(string $inputTypeName, array $input): array
    {
        $schema = $this->loadInputTypeSchema($inputTypeName);
        if ($schema === []) {
            return $input;
        }

        return $this->coerceInputObject($input, $schema);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadInputTypeSchema(string $typeName): array
    {
        if (isset(self::$memory[$typeName])) {
            return self::$memory[$typeName];
        }

        $cacheKey = 'shopify_gql_input_schema:' . $typeName;
        $cached   = Cache::get($cacheKey);
        if (is_array($cached)) {
            self::$memory[$typeName] = $cached;

            return $cached;
        }

        try {
            $query = <<<'GQL'
            query IntrospectInput($name: String!) {
                __type(name: $name) {
                    inputFields {
                        name
                        type {
                            kind
                            name
                            ofType { kind name ofType { kind name ofType { kind name ofType { kind name } } } }
                        }
                    }
                }
            }
            GQL;

            $data   = $this->graphql->query($query, ['name' => $typeName]);
            $fields = $data['__type']['inputFields'] ?? [];
        } catch (\Throwable $e) {
            Log::warning("ShopifyGraphQLInputCoercer: introspect {$typeName} failed: " . $e->getMessage());

            return [];
        }

        $schema = [];
        foreach ($fields as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $schema[$name] = $field['type'] ?? [];
        }

        self::$memory[$typeName] = $schema;
        Cache::put($cacheKey, $schema, now()->addDay());

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, array<string, mixed>>  $schema
     * @return array<string, mixed>
     */
    private function coerceInputObject(array $input, array $schema): array
    {
        $out = [];

        foreach ($input as $key => $value) {
            if (!is_string($key) || !isset($schema[$key])) {
                continue;
            }

            $out[$key] = $this->coerceValue($value, $schema[$key]);
        }

        return $out;
    }

    /** @param  list<string>  $path */
    private function assignNestedValue(array &$target, array $path, mixed $value): void
    {
        if ($path === []) {
            return;
        }

        $current = &$target;

        foreach ($path as $i => $segment) {
            $isLast = ($i === count($path) - 1);

            if ($isLast) {
                if (isset($current[$segment]) && is_array($current[$segment]) && is_array($value)) {
                    $current[$segment] = array_replace($current[$segment], $value);
                } else {
                    $current[$segment] = $value;
                }

                return;
            }

            if (!isset($current[$segment]) || !is_array($current[$segment])) {
                $current[$segment] = [];
            }

            $current = &$current[$segment];
        }
    }

    /** @return list<string>|null */
    private function findNestedFieldPath(string $typeName, string $fieldName, array $prefix = []): ?array
    {
        $schema = $this->loadInputTypeSchema($typeName);

        foreach ($schema as $name => $fieldType) {
            $nestedTypeName = $this->resolveInputObjectTypeName($fieldType);
            if ($nestedTypeName === null) {
                continue;
            }

            $nestedSchema = $this->loadInputTypeSchema($nestedTypeName);
            if (isset($nestedSchema[$fieldName])) {
                return array_merge($prefix, [$name, $fieldName]);
            }

            $deeper = $this->findNestedFieldPath($nestedTypeName, $fieldName, array_merge($prefix, [$name]));
            if ($deeper !== null) {
                return $deeper;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $rawType */
    private function resolveInputObjectTypeName(array $rawType): ?string
    {
        $type = $rawType;

        while (($type['kind'] ?? '') === 'NON_NULL' && isset($type['ofType'])) {
            $type = $type['ofType'];
        }

        if (($type['kind'] ?? '') !== 'INPUT_OBJECT') {
            return null;
        }

        $name = trim((string) ($type['name'] ?? ''));

        return $name !== '' ? $name : null;
    }

    /** @param  array<string, mixed>  $rawType */
    private function coerceValue(mixed $value, array $rawType): mixed
    {
        if ($value === null) {
            return null;
        }

        $isList = ($rawType['kind'] ?? '') === 'LIST';
        $inner  = $isList ? ($rawType['ofType'] ?? []) : $rawType;

        while (($inner['kind'] ?? '') === 'NON_NULL' && isset($inner['ofType'])) {
            $inner = $inner['ofType'];
        }

        if ($isList) {
            if (!is_array($value)) {
                return $value;
            }

            return array_map(
                fn ($item) => $this->coerceSingleValue($item, $inner),
                array_values($value)
            );
        }

        return $this->coerceSingleValue($value, $inner);
    }

    /** @param  array<string, mixed>  $type */
    private function coerceSingleValue(mixed $value, array $type): mixed
    {
        $kind = $type['kind'] ?? '';
        $name = $type['name'] ?? '';

        if ($kind === 'INPUT_OBJECT' && is_array($value) && $name !== '') {
            $nestedSchema = $this->loadInputTypeSchema($name);
            if ($nestedSchema === []) {
                return $value;
            }

            return $this->coerceInputObject($value, $nestedSchema);
        }

        if ($kind !== 'SCALAR') {
            return $value;
        }

        return match ($name) {
            'Boolean' => $this->coerceBoolean($value),
            'Int'     => is_numeric($value) ? (int) round((float) $value) : $value,
            'Float'   => is_numeric($value) ? (float) $value : $value,
            default   => $value,
        };
    }

    private function coerceBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? (bool) $value;
    }
}
