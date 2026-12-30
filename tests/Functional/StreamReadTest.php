<?php

namespace PhpAmqpLib\Tests\Functional;

use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPNoDataException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Wire\AMQPIOReader;
use PhpAmqpLib\Wire\IO\StreamIO;
use PHPUnit\Framework\TestCase;

/**
 * @group connection
 */
class StreamReadTest extends TestCase
{
    public function testPollTimeoutAndFragmentedRead(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) explode(':', stream_socket_get_name($server, false))[1];
        $io = new StreamIO('127.0.0.1', $port, 1, 1);
        $io->connect();
        $peer = stream_socket_accept($server, 1);
        fclose($server);

        try {
            $input = new AMQPIOReader($io, null);
            try {
                $input->read(1);
                self::fail('An empty poll must return immediately');
            } catch (AMQPNoDataException $e) {
                self::assertNull($input->getTimeout());
            }

            $input->setTimeout(0.02);
            try {
                $input->read(1);
                self::fail('Expected a read timeout');
            } catch (AMQPTimeoutException $e) {
                self::assertSame(0.02, $input->getTimeout());
            }

            // Force a single logical read to span multiple fread() calls.
            stream_set_chunk_size($io->getSocket(), 2);
            fwrite($peer, "abc\x00\xFFxyz");
            self::assertSame(1, $io->select(1));
            $input->setTimeout(null);
            self::assertSame("abc\x00\xFF", $input->read(5));
            self::assertSame('xyz', $input->read(3));

            stream_socket_shutdown($peer, STREAM_SHUT_WR);
            $input->setTimeout(1);
            $this->expectException(AMQPConnectionClosedException::class);
            $input->read(1);
        } finally {
            fclose($peer);
            $io->close();
        }
    }
}
