<?php

namespace Alcedo\Rml\McpServer\Repository;

use Psr\Container\ContainerInterface;

/**
 * Interface for looking up MCP definitions.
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
     * Returns one page of tools. "tools/list" calls this twice per request: for the
     * requested page, and for the one after it to learn whether there is one. An empty
     * page, or the same page again, means there is not, so an implementation that does
     * not page can ignore the cursor and always return all of its tools.
     *
     * An empty page always ends the list, even if later pages hold tools. An
     * implementation that filters its tools (e.g. by permission) must therefore filter
     * them before slicing a page, or a page filtered to empty hides the ones after it.
     *
     * @param string $cursor An opaque cursor identifying the page of tools to return.
     *
     * @return array Tool descriptions
     */
    public function list(string $cursor): array;
}
