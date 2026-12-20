<?php

/**
 * Ends while a tool is paused at a report, without cancelling it, and prints what happened.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Alcedo\Rml\McpServer\Progress\ToolRun;
use Alcedo\Rml\McpServer\Result\Tool\Tool;

$run = new ToolRun('abc', static function () use (&$run): Tool {
    try {
        $run->progress->report(1);
    } finally {
        // PHP is destroying the fiber here, so it cannot be paused.
        $run->progress->report(2);
        echo 'cleaned up';
    }

    return new Tool('complete', []);
});
$run->start();

echo 'end, ';
