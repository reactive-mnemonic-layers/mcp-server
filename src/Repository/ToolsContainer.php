<?php

namespace Alcedo\Rml\McpServer\Repository;

use Alcedo\Rml\McpServer\Attribute\McpTool;
use Psr\Container\ContainerInterface;

/**
 * Interface for looking up MCP {@see McpTool} definitions.
 *
 * What `get()` returns for a tool decides how `tools/call` treats it: a `Closure`,
 * an invokable object, or an `[$objectOrClass, 'method']` callable array is RUN with
 * the call's arguments; anything else -- including every string, even one that
 * names a function or a `Class::method` -- is returned as the tool's content. To
 * have a function or static method run, return it as a first-class callable
 * (`search(...)`, `Tool::run(...)`) or an array pair, never as a string. Content
 * that is itself an array or object must therefore not be callable.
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
