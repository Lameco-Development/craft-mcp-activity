<?php

namespace lameco\mcpactivity\tests\Support\Requests;

use ReflectionClass;
use ReflectionException;

/**
 * Craft Pest 3.2.2 calls setAccessible(), a no-op since PHP 8.1, deprecated in 8.5.
 * Keep its request initialization while using PHP's native private-property access.
 * Remove these request adapters when craft-pest releases an equivalent fix.
 */
trait SetsRequestProperties
{
    protected function setRaw(array $props)
    {
        foreach ($props as $name => $value) {
            $class = new ReflectionClass($this);
            while (!$class->hasProperty($name)) {
                $class = $class->getParentClass();
                if ($class === false) {
                    throw new ReflectionException("Unknown request property: $name");
                }
            }

            $class->getProperty($name)->setValue($this, $value);
        }

        return $this;
    }
}
