<?php

namespace PhpAmqpLib\Tests\Unit\Wire\IO;

use PhpAmqpLib\Exception\AMQPIOException;
use PhpAmqpLib\Tests\TestCaseCompat;
use PhpAmqpLib\Wire\IO\SocketIO;

require_once __DIR__ . '/SocketFunctions.php';

/**
 * checkdnsrr() reports an AAAA record for a host with an IPv6 address, and also for any CNAME.
 * Neither means that the host can be reached over IPv6 from here.
 *
 * @see https://github.com/php-amqplib/php-amqplib/issues/1193
 */
class SocketIOAddressFamilyTest extends TestCaseCompat
{
    protected function setUp(): void
    {
        parent::setUp();
        SocketFunctions::reset();
        SocketFunctions::$hasIpv6Record = true;
    }

    protected function tearDown(): void
    {
        SocketFunctions::reset();
        parent::tearDown();
    }

    /**
     * @test
     */
    public function falls_back_to_ipv4_when_ipv6_is_not_supported()
    {
        SocketFunctions::$ipv6Supported = false;
        [$server, $port] = $this->listen(AF_INET, '127.0.0.1');

        $io = new SocketIO('localhost', $port, 3);
        $io->connect();

        $this->assertSame('127.0.0.1', $this->peer($io));
        $this->assertSame([AF_INET6, AF_INET], SocketFunctions::$families);
        $io->close();
        socket_close($server);
    }

    /**
     * @test
     */
    public function connects_to_a_server_that_listens_on_ipv4_only()
    {
        [$server, $port] = $this->listen(AF_INET, '127.0.0.1');

        $io = new SocketIO('localhost', $port, 3);
        $io->connect();

        // Without ::1 in the hosts file the IPv6 socket itself reaches ::ffff:127.0.0.1.
        $this->assertStringEndsWith('127.0.0.1', $this->peer($io));
        $io->close();
        socket_close($server);
    }

    /**
     * @test
     */
    public function does_not_try_ipv4_when_ipv6_works()
    {
        if (!socket_addrinfo_lookup('localhost', null, ['ai_family' => AF_INET6, 'ai_flags' => AI_ADDRCONFIG])) {
            $this->markTestSkipped('No IPv6 on this machine');
        }
        [$server, $port] = $this->listen(AF_INET6, '::1');

        $io = new SocketIO('localhost', $port, 3);
        $io->connect();

        $this->assertSame([AF_INET6], SocketFunctions::$families);
        $io->close();
        socket_close($server);
    }

    /**
     * @test
     */
    public function reports_the_ipv4_error_when_both_fail()
    {
        SocketFunctions::$ipv6Supported = false;
        [$server, $port] = $this->listen(AF_INET, '127.0.0.1');
        socket_close($server);

        $this->expectException(AMQPIOException::class);
        $this->expectExceptionCode(SOCKET_ECONNREFUSED);

        (new SocketIO('localhost', $port, 3))->connect();
    }

    /**
     * @test
     * @testWith ["::1"]
     *           ["::ffff:127.0.0.1"]
     */
    public function does_not_try_ipv4_for_an_ipv6_address(string $host)
    {
        SocketFunctions::$ipv6Supported = false;
        SocketFunctions::$hasIpv4Address = true;

        try {
            (new SocketIO($host, 1, 3))->connect();
            $this->fail('Must not connect');
        } catch (AMQPIOException $exception) {
            $this->assertSame([AF_INET6], SocketFunctions::$families);
        }
    }

    /**
     * @test
     */
    public function does_not_try_ipv4_for_a_host_without_ipv4_address()
    {
        SocketFunctions::$ipv6Supported = false;
        SocketFunctions::$hasIpv4Address = false;

        try {
            (new SocketIO('localhost', 1, 3))->connect();
            $this->fail('Must not connect');
        } catch (AMQPIOException $exception) {
            $this->assertSame([AF_INET6], SocketFunctions::$families);
        }
    }

    /**
     * @return array{0: \Socket, 1: int}
     */
    private function listen(int $family, string $address): array
    {
        $server = @\socket_create($family, SOCK_STREAM, SOL_TCP);
        if (!$server || !@socket_bind($server, $address) || !socket_listen($server)) {
            $this->markTestSkipped("Can not listen on $address");
        }
        socket_getsockname($server, $address, $port);

        return [$server, $port];
    }

    private function peer(SocketIO $io): string
    {
        socket_getpeername($this->getClassProperty(SocketIO::class, 'sock')->getValue($io), $address);

        return $address;
    }
}
