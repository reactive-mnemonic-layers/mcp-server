<?php

// A real stdio server process for SubscriptionTest. The argument is the maximum duration of
// a subscription in milliseconds, if any.

ini_set('display_errors', 'stderr');

require __DIR__ . '/../../vendor/autoload.php';

use Alcedo\Rml\McpServer\Model\Server;
use Alcedo\Rml\McpServer\Notification\InMemoryNotificationEmitter;
use Alcedo\Rml\McpServer\Tests\Fixtures\SubscriptionServer;
use Alcedo\Rml\McpServer\Transport\StdioTransport;

SubscriptionServer::create(new InMemoryNotificationEmitter(), isset($argv[1]) ? (int) $argv[1] : null)
    ->withTransport(new StdioTransport(STDIN, STDOUT))
    ->serve(new Server('test', '1.0.0'));
