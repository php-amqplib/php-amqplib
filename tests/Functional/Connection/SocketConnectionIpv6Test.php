<?php

namespace PhpAmqpLib\Tests\Functional\Connection;

use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Tests\Functional\AbstractConnectionTestCase;
use PhpAmqpLib\Tests\Unit\Wire\IO\SocketFunctions;
use PhpAmqpLib\Wire\IO\SocketIO;

require_once __DIR__ . '/../../Unit/Wire/IO/SocketFunctions.php';

/**
 * @group connection
 * @see https://github.com/php-amqplib/php-amqplib/issues/1193
 */
class SocketConnectionIpv6Test extends AbstractConnectionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SocketFunctions::reset();
        // Not every DNS server answers for localhost, which is the only name with IPv6 in all environments.
        SocketFunctions::$hasIpv6Record = true;
    }

    protected function tearDown(): void
    {
        SocketFunctions::reset();
        parent::tearDown();
    }

    public static function ipv6HostDataProvider(): array
    {
        return [
            'address' => [HOST6, HOST6],
            'host name' => ['localhost', '[::1]'],
        ];
    }

    /**
     * @test
     * @dataProvider ipv6HostDataProvider
     */
    public function publish_and_get_over_ipv6(string $host, string $address)
    {
        $this->requireBrokerOnIpv6($address);

        $connection = $this->connection_create('socket', $host);

        $this->assertSame([AF_INET6], SocketFunctions::$families);
        $this->assertSame(inet_pton(trim($address, '[]')), inet_pton($this->peer($connection)));
        $this->assertPublishAndGet($connection);
        $connection->close();
    }

    /**
     * @test
     */
    public function falls_back_to_ipv4_when_nothing_listens_on_ipv6()
    {
        $this->requireBrokerOnIpv6('[::1]');

        $command = [PHP_BINARY, __DIR__ . '/../ipv4_relay.php', HOST, (string)PORT];
        $relay = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        try {
            $port = (int)substr(strrchr(fgets($pipes[1]), ':'), 1);

            $connection = $this->connection_create('socket', 'localhost', $port);

            $this->assertSame([AF_INET6, AF_INET], SocketFunctions::$families);
            $this->assertSame('127.0.0.1', $this->peer($connection));
            $this->assertPublishAndGet($connection);
            $connection->close();
        } finally {
            proc_terminate($relay);
            proc_close($relay);
        }
    }

    private function requireBrokerOnIpv6(string $address): void
    {
        $socket = @fsockopen($address, PORT, $errno, $error, 1);
        if ($socket) {
            fclose($socket);
            return;
        }

        $message = sprintf('No broker on IPv6 at %s:%s: %s', $address, PORT, $error);
        if (getenv('GITHUB_ACTIONS')) {
            $this->fail($message);
        }
        $this->markTestSkipped($message);
    }

    private function peer(AbstractConnection $connection): string
    {
        $socket = $this->getClassProperty(SocketIO::class, 'sock')->getValue($connection->getIO());
        socket_getpeername($socket, $address);

        return $address;
    }

    private function assertPublishAndGet(AbstractConnection $connection): void
    {
        $channel = $connection->channel();
        $this->queue_bind($channel, 'test_socket_ipv6', $queue);
        $channel->basic_publish(new AMQPMessage('over ' . $queue), 'test_socket_ipv6', $queue);

        // The broker routes a message before it handles the next method on the same channel.
        $this->assertSame('over ' . $queue, $channel->basic_get($queue, true)->getBody());
        $channel->exchange_delete('test_socket_ipv6');
    }
}
