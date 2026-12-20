<?php

namespace Alcedo\Rml\McpServer\Contract;

use Alcedo\Rml\McpServer\Progress\ToolRun;

/**
 * A transport that can send notifications before the response to the same request, which tools
 * that report progress need. Separate from {@see Transport}, so that a transport that only
 * answers requests stays valid: there, the reports are dropped.
 */
interface ProgressTransport extends Transport
{
    /**
     * @return bool Whether the client can receive notifications before the response to the
     *              request that was read last.
     */
    public function acceptsProgress(): bool;

    /**
     * Takes over a tool that has reported progress: sends what {@see ToolRun::next()} returns,
     * in that order, until it has ended. The last message is the response, which is not passed
     * to {@see Transport::validatePostExecution()} or {@see Transport::write()} by the server.
     *
     * The tool only goes on while next() is called. The method may return before the end if it
     * arranges for the rest to be sent.
     *
     * @param ToolRun $run The tool, paused at its first report.
     *
     * @return void
     */
    public function sendProgress(ToolRun $run): void;
}
