<?php

namespace Alcedo\Rml\McpServer\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Runs the examples as a user would, each in a PHP process of its own.
 */
#[CoversNothing]
class ExamplesTest extends TestCase
{
    private const string EXAMPLES = __DIR__ . '/../examples';

    private const array METHODS = ['server/discover', 'tools/list', 'prompts/list', 'resources/list'];

    /** @var resource|null The web server of the HTTP example, while it runs. */
    private $webServer = null;

    /** @var resource|null What the started process writes to stderr. */
    private $errors = null;

    protected function tearDown(): void
    {
        if ($this->webServer !== null) {
            proc_terminate($this->webServer);
            proc_close($this->webServer);
            $this->webServer = null;
        }
    }

    public function testTheStdioExampleAnswers(): void
    {
        $process = $this->start(['stdio.php'], $pipes);
        foreach (self::METHODS as $id => $method) {
            fwrite($pipes[0], $this->message($id, $method) . "\n");
        }
        fclose($pipes[0]);
        $lines = explode("\n", trim(stream_get_contents($pipes[1])));

        self::assertSame(0, proc_close($process), $this->errorOutput());
        self::assertCount(count(self::METHODS), $lines);
        foreach ($lines as $id => $line) {
            $this->assertIsResult($id, $line);
        }
    }

    public function testTheHttpExampleAnswers(): void
    {
        $address = $this->startWebServer();

        foreach (self::METHODS as $id => $method) {
            $body = file_get_contents("http://$address/", false, stream_context_create(['http' => [
                'method' => 'POST',
                'timeout' => 10,
                'ignore_errors' => true,
                'header' => [
                    'Content-Type: application/json',
                    'Accept: application/json, text/event-stream',
                    'MCP-Protocol-Version: 2026-07-28',
                    "Mcp-Method: $method",
                ],
                'content' => $this->message($id, $method),
            ]]));

            self::assertIsString($body, $this->errorOutput());
            $this->assertIsResult($id, $body);
        }
    }

    /**
     * Starts the HTTP example on a free port, and waits until it accepts connections.
     */
    private function startWebServer(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->webServer = $this->start(['-S', $address, 'http.php'], $pipes);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $connection = @stream_socket_client("tcp://$address", $code, $message, 1);
            if ($connection !== false) {
                fclose($connection);

                return $address;
            }
            usleep(20_000);
        }

        self::fail('The web server did not start: ' . $this->errorOutput());
    }

    /**
     * Starts PHP in the folder of the examples.
     *
     * @param string[] $arguments
     * @param array<int, resource>|null $pipes Set to the pipes of stdin and stdout.
     *
     * @return resource
     */
    private function start(array $arguments, ?array &$pipes)
    {
        // A file and not a pipe: nobody reads it while the process runs, and a full pipe blocks.
        $this->errors = tmpfile();
        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', ...$arguments],
            [['pipe', 'r'], ['pipe', 'w'], $this->errors],
            $pipes,
            self::EXAMPLES
        );
        self::assertIsResource($process);

        return $process;
    }

    private function errorOutput(): string
    {
        rewind($this->errors);

        return stream_get_contents($this->errors);
    }

    private function message(int $id, string $method): string
    {
        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ]]]);
    }

    private function assertIsResult(int $id, string $json): void
    {
        $response = json_decode($json, true);

        self::assertIsArray($response, $json . $this->errorOutput());
        self::assertSame($id, $response['id'] ?? null, $json);
        self::assertSame('complete', $response['result']['resultType'] ?? null, $json);
    }
}
