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

    /** How long an example may take to start, or to answer and exit. */
    private const int TIMEOUT_SECONDS = 10;

    /** @var resource|null The example, until it is closed. */
    private $process = null;

    /** The files that the example writes to. */
    private string $output;
    private string $errors;

    protected function setUp(): void
    {
        $this->output = tempnam(sys_get_temp_dir(), 'mcp');
        $this->errors = tempnam(sys_get_temp_dir(), 'mcp');
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        unlink($this->output);
        unlink($this->errors);
    }

    public function testTheStdioExampleAnswers(): void
    {
        $input = $this->start('stdio.php');
        foreach (self::METHODS as $id => $method) {
            fwrite($input, $this->message($id, $method) . "\n");
        }
        fclose($input);

        self::assertSame(0, $this->waitForExit(), file_get_contents($this->errors));
        $lines = file($this->output, FILE_IGNORE_NEW_LINES);
        self::assertCount(count(self::METHODS), $lines);
        foreach ($lines as $id => $line) {
            $this->assertIsResult($id, $line);
        }
    }

    public function testTheHttpExampleAnswers(): void
    {
        $address = $this->startWebServer();

        foreach (self::METHODS as $id => $method) {
            $this->assertIsResult($id, $this->post($address, $id, $method));
        }
    }

    public function testTheHttpExampleHasNoSubscriptionsThatWouldBlockIt(): void
    {
        $address = $this->startWebServer();

        $discovered = json_decode($this->post($address, 1, 'server/discover'), true);
        $answer = json_decode($this->post($address, 2, 'subscriptions/listen'), true);

        self::assertArrayNotHasKey('listChanged', $discovered['result']['capabilities']['tools']);
        self::assertSame(-32601, $answer['error']['code'] ?? null);
    }

    private function post(string $address, int $id, string $method): string
    {
        $body = file_get_contents("http://$address/", false, stream_context_create(['http' => [
            'method' => 'POST',
            'timeout' => self::TIMEOUT_SECONDS,
            'ignore_errors' => true,
            'header' => [
                'Content-Type: application/json',
                'Accept: application/json, text/event-stream',
                'MCP-Protocol-Version: 2026-07-28',
                "Mcp-Method: $method",
            ],
            'content' => $this->message($id, $method),
        ]]));
        self::assertIsString($body, file_get_contents($this->errors));

        return $body;
    }

    /**
     * Starts the HTTP example on a free port, and waits until it accepts connections.
     */
    private function startWebServer(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $this->start('-S', $address, 'http.php');
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        while (microtime(true) < $deadline) {
            $connection = @stream_socket_client("tcp://$address", $code, $message, 1);
            if ($connection !== false) {
                fclose($connection);

                return $address;
            }
            usleep(20_000);
        }

        self::fail('The web server did not start: ' . file_get_contents($this->errors));
    }

    /**
     * Starts PHP in the folder of the examples.
     *
     * @return resource The pipe to its stdin.
     */
    private function start(string ...$arguments)
    {
        // Files and no pipes for its output: a pipe that nobody reads gets full and blocks it.
        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [['pipe', 'r'], ['file', $this->output, 'a'], ['file', $this->errors, 'a']],
            $pipes,
            self::EXAMPLES,
            // The variable overrides the setting, so "-d xdebug.mode=off" would not be enough.
            ['XDEBUG_MODE' => 'off'] + getenv()
        );
        self::assertIsResource($process);
        $this->process = $process;

        return $pipes[0];
    }

    /**
     * Waits until the example ends by itself.
     *
     * @return int Its exit code.
     */
    private function waitForExit(): int
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                return $status['exitcode'];
            }
            usleep(20_000);
        }

        self::fail('The example did not exit: ' . file_get_contents($this->errors));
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

        self::assertIsArray($response, $json . file_get_contents($this->errors));
        self::assertSame($id, $response['id'] ?? null, $json);
        self::assertSame('complete', $response['result']['resultType'] ?? null, $json);
    }
}
