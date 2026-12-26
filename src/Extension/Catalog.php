<?php

namespace BracketSmith\Extension;

use BracketSmith\Import\StrictJson;
use BracketSmith\Preset\Presets;
use stdClass;

/** @internal Declarative catalog and deterministic resolution; no source or engine access. */
final class Catalog
{
    public const MAX_BUNDLE = 262144;
    public const MAX_SOURCE = 16777216;
    private const BASES = [ 'bracketsmith', 'bracketsmith-legacy' ];
    private array $presets = [];
    private array $rules = [];
    private array $namespaces = [];
    private array $engineRules;
    private array $heights = [];

    public function __construct(string $root, array $paths)
    {
        $this->engineRules = Presets::catalog()[ 'rules' ];
        if ($paths !== array_values($paths) || count($paths) > 16)
            throw new ExtensionFailure();
        if (!$paths)
            return;
        $root = SafePath::root($root);
        $seen = [];
        $total = 0;
        foreach ($paths as $path) {
            if (!is_string($path))
                throw new ExtensionFailure();
            $file = SafePath::file($root, $path, '.json', true);
            $key = DIRECTORY_SEPARATOR === '\\' ? strtolower($file) : $file;
            if (isset($seen[ $key ]))
                throw new ExtensionFailure();
            $seen[ $key ] = true;
            [ $bytes ] = SafePath::read($file, min(self::MAX_BUNDLE, 1048576 - $total), 'EXTENSION_INVALID');
            if ($file !== SafePath::file($root, $path, '.json', true))
                throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
            $total += strlen($bytes);
            try {
                $bundle = StrictJson::decode($bytes, 32, true);
            } catch (\Throwable $error) {
                throw new ExtensionFailure();
            }
            $this->add($bundle);
        }
        foreach ($this->presets as $name => $preset) {
            $this->customMap($preset[ 'customRules' ]);
            $this->height($name, [], 1);
            $this->lineage($name);
        }
    }

    public static function id(string $id): bool
    {
        return (bool) preg_match('/^[a-z][a-z0-9-]{0,63}:[a-z][a-z0-9-]{0,63}$/D', $id);
    }

    private static function local($name): bool
    {
        return is_string($name) && preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $name);
    }

    private static function object($value, array $keys): void
    {
        if (!$value instanceof stdClass || array_diff(array_keys((array) $value), $keys))
            throw new ExtensionFailure();
    }

    private function add($bundle): void
    {
        self::object($bundle, [ 'schemaVersion', 'namespace', 'presets', 'customRules' ]);
        if (($bundle->schemaVersion ?? null) !== 1 || !self::local($bundle->namespace ?? null) ||
            in_array($bundle->namespace, [ 'bracketsmith', 'php-cs-fixer' ], true) || isset($this->namespaces[ $bundle->namespace ]))
            throw new ExtensionFailure();
        $namespace = $bundle->namespace;
        $this->namespaces[ $namespace ] = true;
        $presets = property_exists($bundle, 'presets') ? $bundle->presets : new stdClass();
        $rules = property_exists($bundle, 'customRules') ? $bundle->customRules : new stdClass();
        if (!$presets instanceof stdClass || !$rules instanceof stdClass || (!(array) $presets && !(array) $rules) ||
            count($this->presets) + count((array) $presets) > 128 || count($this->rules) + count((array) $rules) > 128)
            throw new ExtensionFailure();
        foreach ($rules as $name => $rule) {
            self::object($rule, [ 'operation', 'spaces' ]);
            if (!self::local($name) || !in_array($rule->operation ?? null, [ 'space_after_comma', 'space_before_semicolon' ], true) ||
                !in_array($rule->spaces ?? null, [ 0, 1 ], true))
                throw new ExtensionFailure();
            $this->rules[ $namespace . ':' . $name ] = [ 'operation' => $rule->operation, 'spaces' => $rule->spaces ];
        }
        foreach ($presets as $name => $preset) {
            self::object($preset, [ 'extends', 'rules', 'customRules' ]);
            $parents = $preset->extends ?? null;
            if (!self::local($name) || !is_array($parents) || $parents !== array_values($parents) ||
                !$parents || count($parents) > 8)
                throw new ExtensionFailure();
            foreach ($parents as $parent)
                if (!is_string($parent) || (!in_array($parent, self::BASES, true) && !self::id($parent)))
                    throw new ExtensionFailure();
            if (count(array_unique($parents)) !== count($parents))
                throw new ExtensionFailure();
            $overrides = property_exists($preset, 'rules') ? $preset->rules : new stdClass();
            $custom = property_exists($preset, 'customRules') ? $preset->customRules : new stdClass();
            $this->engineMap($overrides);
            if (!$custom instanceof stdClass)
                throw new ExtensionFailure();
            $this->presets[ $namespace . ':' . $name ] = [ 'extends' => $parents, 'rules' => $overrides, 'customRules' => $custom ];
        }
    }

    private function engineMap($map): void
    {
        if (!$map instanceof stdClass)
            throw new ExtensionFailure();
        foreach ($map as $name => $value)
            if (!array_key_exists($name, $this->engineRules) || (!is_bool($value) && !$value instanceof stdClass))
                throw new ExtensionFailure();
    }

    private function customMap($map): void
    {
        if (!$map instanceof stdClass)
            throw new ExtensionFailure();
        foreach ($map as $name => $value)
            if (!isset($this->rules[ $name ]) || !is_bool($value))
                throw new ExtensionFailure();
    }

    private function height(string $name, array $active, int $level): int
    {
        if ($level > 16)
            throw new ExtensionFailure();
        if (isset($active[ $name ]))
            throw new ExtensionFailure('PRESET_CYCLE');
        if (in_array($name, self::BASES, true))
            return 1;
        if (!isset($this->presets[ $name ]))
            throw new ExtensionFailure();
        if (isset($this->heights[ $name ])) {
            if ($level + $this->heights[ $name ] - 1 > 16)
                throw new ExtensionFailure();
            return $this->heights[ $name ];
        }
        $active[ $name ] = true;
        $height = 1;
        foreach ($this->presets[ $name ][ 'extends' ] as $parent)
            $height = max($height, 1 + $this->height($parent, $active, $level + 1));
        return $this->heights[ $name ] = $height;
    }

    private function lineage(string $name): array
    {
        $order = $seen = $bases = [];
        $visit = function (string $id) use (&$visit, &$order, &$seen, &$bases): void {
            if (isset($seen[ $id ]))
                return;
            $seen[ $id ] = true;
            if (in_array($id, self::BASES, true)) {
                $bases[ $id ] = true;
                return;
            }
            if (!isset($this->presets[ $id ]))
                throw new ExtensionFailure();
            foreach ($this->presets[ $id ][ 'extends' ] as $parent)
                $visit($parent);
            $order[] = $id;
        };
        $visit($name);
        if (count($bases) !== 1)
            throw new ExtensionFailure('PRESET_CONFLICT');
        return [ array_key_first($bases), $order ];
    }

    private function inherited(string $name): array
    {
        [ $base, $order ] = $this->lineage($name);
        $rules = $custom = [];
        foreach ($order as $id) {
            $rules = array_replace($rules, (array) $this->presets[ $id ][ 'rules' ]);
            $custom = array_replace($custom, (array) $this->presets[ $id ][ 'customRules' ]);
        }
        return [ $base, $rules, $custom ];
    }

    public function validateReferences(array $format): void
    {
        $this->lineage($format[ 'preset' ]);
        $this->customMap($format[ 'customRules' ] ?? new stdClass());
        $this->engineMap($format[ 'rules' ]);
    }

    public function resolve(array $format): array
    {
        $this->validateReferences($format);
        $name = $format[ 'preset' ];
        [ $base, $rules, $custom ] = $this->inherited($name);
        $project = $format[ 'customRules' ] ?? new stdClass();
        $this->customMap($project);
        if ($format[ 'mode' ] === 'core')
            $custom = [];
        else
            $format[ 'rules' ] = (object) array_replace($rules, (array) $format[ 'rules' ]);
        $custom = array_replace($custom, (array) $project);
        $enabled = $operations = [];
        foreach ($custom as $id => $active) {
            if (!$active)
                continue;
            $enabled[] = $id;
            $rule = $this->rules[ $id ];
            if (isset($operations[ $rule[ 'operation' ] ]) && $operations[ $rule[ 'operation' ] ] !== $rule[ 'spaces' ])
                throw new ExtensionFailure('PRESET_CONFLICT');
            $operations[ $rule[ 'operation' ] ] = $rule[ 'spaces' ];
        }
        sort($enabled, SORT_STRING);
        $format[ 'preset' ] = $base;
        $format[ '_customOperations' ] = $operations;
        $format[ '_extensionMeta' ] = [ 'preset' => $format[ 'mode' ] === 'full' ? $name : null, 'customRules' => $enabled ];
        if ($format[ 'mode' ] === 'full')
            Presets::resolve($format);
        return $format;
    }

    public static function officialPresets(): array
    {
        return [
            [ 'name' => 'bracketsmith', 'default' => true, 'requiresRisk' => false, 'requiresTarget' => false ],
            [ 'name' => 'bracketsmith-legacy', 'default' => false, 'requiresRisk' => true, 'requiresTarget' => true ],
        ];
    }

    public function presets(): array
    {
        $result = [];
        $names = array_keys($this->presets);
        sort($names, SORT_STRING);
        $risky = Presets::catalog()[ 'risky' ];
        foreach ($names as $name) {
            [ $base, $rules ] = $this->inherited($name);
            $risk = $base === 'bracketsmith-legacy';
            foreach ($risky as $rule)
                $risk = $risk || (isset($rules[ $rule ]) && $rules[ $rule ] !== false);
            $result[] = [ 'name' => $name, 'extends' => $this->presets[ $name ][ 'extends' ], 'base' => $base,
                'requiresRisk' => $risk, 'requiresTarget' => $risk ];
        }
        return $result;
    }

    public function rules(): array
    {
        $names = array_keys($this->rules);
        sort($names, SORT_STRING);
        $result = [];
        foreach ($names as $name)
            $result[] = [ 'name' => $name ] + $this->rules[ $name ] + [ 'risky' => false, 'enabledByDefault' => false ];
        return $result;
    }
}
