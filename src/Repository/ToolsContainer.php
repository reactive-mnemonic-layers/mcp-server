<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Attribute\McpTool;
use Psr\Container\ContainerInterface;

/**
 * Interface for looking up MCP {@see McpTool} definitions.
 *
 * What `get()` returns for a tool decides how `tools/call` treats it. RUN with the
 * call's arguments: a `Closure`, an invokable object, an `[$object, 'method']` pair
 * naming a declared public method, or a `[ClassName::class, 'method']` pair naming
 * a declared public static method. Everything else is returned as the tool's
 * content -- including every string (even one naming a function or a
 * `Class::method`), a pair that only resolves through `__call()`/`__callStatic()`,
 * and a relative name like `'parent::run'`. To have a function or static method
 * run, return a first-class callable (`search(...)`, `Tool::run(...)`) or an array
 * pair, never a string. Array or object content must therefore not be one of the
 * runnable shapes above.
 */
interface ToolsContainer extends ContainerInterface
{
    /**
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return McpTool[]
     */
    public function list(string $cursor): array;
}
