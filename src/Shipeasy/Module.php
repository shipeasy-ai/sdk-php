<?php

declare(strict_types=1);

namespace Shipeasy;

/**
 * One of the SDK's six feature modules. The module classes are the per-module
 * entry points, listed in {@see configure()}'s `modules` option:
 *
 * ```php
 * Shipeasy\configure($key, null, ['modules' => [
 *     Shipeasy\Flags\FlagsModule::class,
 *     Shipeasy\Errors\ErrorsModule::class,
 * ]]);
 * ```
 *
 * The engine constructs one instance per configured module and delegates the
 * module's reads to it by name ({@see Modules}). Core never names a module
 * class outside {@see Modules::CLASSES} (strings — `::class` does not
 * autoload), so composer loads a module's code only when it is configured.
 *
 * @internal Implement it only to stand in for a built-in module in tests.
 */
interface Module
{
    /** The canonical module name — one of {@see Modules::NAMES}. */
    public static function moduleName(): string;

    public function __construct(Engine $engine);
}
