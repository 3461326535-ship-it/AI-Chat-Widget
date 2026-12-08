<?php
/**
 * 访问私有/受保护成员的统一入口（不依赖任何扩展，可被任意用例引用）。
 *
 * 版本差异：
 *   · PHP ≤ 8.0：必须调用 setAccessible(true)，否则 invoke()/getValue() 抛
 *     "Trying to invoke private method ..."。CI 门禁跑 8.0，卡的就是这个。
 *   · PHP ≥ 8.1：setAccessible() 变成空操作；8.5 起还会报 Deprecated。
 * 所以只在 8.0 及更早调用。用例里不要再手写 `new Reflection*`。
 */

function lisun_method(string $class, string $method): ReflectionMethod {
    $ref = new ReflectionMethod($class, $method);
    if (PHP_VERSION_ID < 80100) {
        $ref->setAccessible(true);
    }
    return $ref;
}

function lisun_property(string $class, string $property): ReflectionProperty {
    $ref = new ReflectionProperty($class, $property);
    if (PHP_VERSION_ID < 80100) {
        $ref->setAccessible(true);
    }
    return $ref;
}
