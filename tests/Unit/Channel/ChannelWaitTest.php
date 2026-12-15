<?php

namespace PhpAmqpLib\Tests\Unit\Channel;

use PhpAmqpLib\Channel\AbstractChannel;
use PhpAmqpLib\Channel\Frame;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPHeartbeatMissedException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Helper\Protocol\Protocol091;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Tests\Unit\Test\TestChannel;
use PhpAmqpLib\Wire\AMQPIOReader;
use PhpAmqpLib\Wire\IO\AbstractIO;
use PHPUnit\Framework\TestCase;

class ChannelWaitTest extends TestCase
{
    /**
     * @test
     * @dataProvider interrupted_delivery_provider
     */
    public function interrupted_delivery_is_processed_and_acknowledged_once(int $readIndex, float $readTimeout): void
    {
        $parts = $this->deliveryParts();
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn($readTimeout);
        $reads = 0;
        $interruptions = 0;
        $io->method('select')->willReturnCallback(function () use (
            &$reads,
            &$interruptions,
            $readIndex,
            $parts
        ) {
            if ($reads === count($parts)) {
                return 0;
            }
            if ($reads === $readIndex && $interruptions < 2) {
                ++$interruptions;
                return 0;
            }
            return 1;
        });
        $io->expects(self::exactly(count($parts)))->method('read')->willReturnCallback(function ($length) use (
            &$reads,
            $parts
        ) {
            $part = $parts[$reads++];
            self::assertSame(strlen($part), $length);
            return $part;
        });
        $events = [];
        $io->expects(self::once())->method('write')->willReturnCallback(function ($frame) use (&$events) {
            self::assertSame(['processed'], $events);
            list($class, $method, $args) = (new Protocol091())->basicAck(1, false);
            self::assertSame($this->frame(Frame::TYPE_METHOD, pack('nn', $class, $method) . $args->getvalue()), $frame);
            $events[] = 'acknowledged';
        });
        $io->expects(self::never())->method('close');

        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);
        $channel->callbacks['consumer'] = function (AMQPMessage $message) use (&$events) {
            self::assertSame([], $events);
            self::assertSame('hello world', $message->getBody());
            self::assertSame(11, $message->getBodySize());
            self::assertSame(1, $message->getDeliveryTag());
            $events[] = 'processed';
            $message->ack();
        };

        $channel->wait();
        $channel->wait(null, true);

        self::assertSame(2, $interruptions);
        self::assertSame(['processed', 'acknowledged'], $events);
        self::assertTrue($connection->isConnected());
    }

    public static function interrupted_delivery_provider(): array
    {
        return [
            'method payload' => [1, 3.0],
            'content header' => [2, 3.0],
            'content header payload' => [3, 3.0],
            'body frame' => [4, 3.0],
            'body frame payload' => [5, 3.0],
            'second body frame' => [6, 3.0],
            'second body frame payload' => [7, 3.0],
            'unlimited frame payload' => [1, 0.0],
            'unlimited content header' => [2, 0.0],
            'unlimited body frame' => [6, 0.0],
        ];
    }

    /**
     * @test
     * @dataProvider idle_wait_provider
     */
    public function idle_wait_returns_on_interruption_or_poll(bool $nonBlocking, $seconds): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->expects(self::once())->method('select')->with($seconds, 0)->willReturn(0);
        $io->expects(self::never())->method('read');
        $io->expects(self::never())->method('close');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);

        self::assertNull($channel->wait(null, $nonBlocking));
        self::assertTrue($connection->isConnected());
    }

    public static function idle_wait_provider(): array
    {
        return [
            'interrupted indefinite wait' => [false, null],
            'empty poll' => [true, 0],
        ];
    }

    /**
     * @test
     */
    public function polling_retains_header_until_payload_is_ready(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $selects = 0;
        $io->expects(self::exactly(3))->method('select')->willReturnCallback(function ($sec, $usec) use (&$selects) {
            self::assertSame(0, $sec);
            self::assertSame(0, $usec);
            ++$selects;
            return $selects === 2 ? 0 : 1;
        });
        $payload = pack('nn', 20, 11);
        $io->expects(self::exactly(2))->method('read')->willReturnOnConsecutiveCalls(
            pack('CnN', Frame::TYPE_METHOD, 1, strlen($payload)),
            $payload . chr(Frame::END)
        );
        $io->expects(self::never())->method('close');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);

        $channel->wait(null, true);
        self::assertFalse($channel->is_open());
        $channel->wait(null, true);

        self::assertTrue($connection->isConnected());
        self::assertTrue($channel->is_open());
    }

    /**
     * @test
     */
    public function idle_finite_timeout_keeps_the_connection_open(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $io->expects(self::atLeastOnce())->method('select')->willReturnCallback(function ($sec, $usec) {
            self::assertSame(0, $sec);
            self::assertGreaterThanOrEqual(0, $usec);
            self::assertLessThanOrEqual(1000, $usec);
            return 0;
        });
        $io->expects(self::never())->method('read');
        $io->expects(self::never())->method('close');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);

        try {
            $channel->wait(null, false, 0.001);
            self::fail('Expected the finite wait to time out');
        } catch (AMQPTimeoutException $e) {
            self::assertTrue($connection->isConnected());
            self::assertSame($connection, $channel->getConnection());
        }
    }

    /**
     * @test
     */
    public function finite_timeout_is_not_extended_after_a_frame_header(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $selects = 0;
        $io->method('select')->willReturnCallback(function ($sec, $usec) use (&$selects) {
            self::assertSame(0, $sec);
            self::assertLessThanOrEqual(1000, $usec);
            return ++$selects === 1 ? 1 : 0;
        });
        $io->expects(self::once())->method('read')->with(7)->willReturn(pack('CnN', Frame::TYPE_METHOD, 1, 4));
        $io->expects(self::atLeastOnce())->method('close');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);

        try {
            $channel->wait(null, false, 0.001);
            self::fail('Expected the incomplete frame to time out');
        } catch (AMQPConnectionClosedException $e) {
            self::assertInstanceOf(AMQPTimeoutException::class, $e->getPrevious());
            self::assertFalse($connection->isConnected());
            self::assertNull($channel->getConnection());
        }
    }

    /**
     * @test
     */
    public function time_spent_reading_a_header_reduces_the_payload_timeout(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $selects = [];
        $io->expects(self::exactly(2))->method('select')->willReturnCallback(function ($sec, $usec) use (&$selects) {
            $selects[] = $sec + $usec / 1000000;
            return 1;
        });
        $payload = pack('nn', 20, 11);
        $reads = 0;
        $io->expects(self::exactly(2))->method('read')->willReturnCallback(function () use (&$reads, $payload) {
            if (++$reads === 1) {
                usleep(1000);
                return pack('CnN', Frame::TYPE_METHOD, 1, strlen($payload));
            }
            return $payload . chr(Frame::END);
        });
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);

        $channel->wait(null, false, 1);

        self::assertLessThan($selects[0] - 0.0005, $selects[1]);
        self::assertTrue($channel->is_open());
    }

    /**
     * @test
     * @dataProvider unrelated_frame_provider
     */
    public function unrelated_frames_cannot_extend_a_stalled_delivery(int $type, int $channelId, string $payload): void
    {
        $parts = $this->deliveryParts();
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(0.005);
        $io->method('select')->willReturn(1);
        $reads = 0;
        $io->method('read')->willReturnCallback(function () use (&$reads, $parts, $type, $channelId, $payload) {
            if ($reads > 10000) {
                self::fail('Unrelated traffic must not extend the content wait indefinitely');
            }
            if ($reads < 2) {
                return $parts[$reads++];
            }
            if (++$reads % 2 === 1) {
                return pack('CnN', $type, $channelId, strlen($payload));
            }
            return $payload . chr(Frame::END);
        });
        $io->expects(self::atLeastOnce())->method('close');
        $io->expects(self::never())->method('write');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);
        $otherChannel = new TestChannel($connection, 2);
        $channel->callbacks['consumer'] = function () {
            self::fail('Incomplete messages must not be dispatched');
        };

        try {
            $channel->wait();
            self::fail('Expected the stalled delivery to time out');
        } catch (AMQPConnectionClosedException $e) {
            self::assertInstanceOf(AMQPTimeoutException::class, $e->getPrevious());
            self::assertFalse($connection->isConnected());
            self::assertNull($channel->getConnection());
            self::assertNull($otherChannel->getConnection());
            self::assertGreaterThan(2, $reads);
        }
    }

    public static function unrelated_frame_provider(): array
    {
        return [
            'heartbeat frames' => [Frame::TYPE_HEARTBEAT, 0, ''],
            'another channel' => [Frame::TYPE_METHOD, 2, pack('nn', 20, 11)],
        ];
    }

    /**
     * @test
     */
    public function missed_heartbeat_during_delivery_closes_the_transport_and_channels(): void
    {
        $parts = $this->deliveryParts();
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $reads = 0;
        $connection = $this->connection($io);
        $io->method('select')->willReturnCallback(function () use (&$reads, $connection) {
            if ($reads === 2) {
                foreach (['heartbeat' => 1, 'last_frame' => microtime(true) - 3] as $name => $value) {
                    $property = new \ReflectionProperty(AbstractConnection::class, $name);
                    if (PHP_VERSION_ID < 80100) {
                        $property->setAccessible(true);
                    }
                    $property->setValue($connection, $value);
                }
                throw new AMQPTimeoutException('Read timed out');
            }
            return 1;
        });
        $io->expects(self::exactly(2))->method('read')->willReturnCallback(function () use (&$reads, $parts) {
            return $parts[$reads++];
        });
        $io->expects(self::atLeastOnce())->method('close');
        $io->expects(self::never())->method('write');
        $channel = new TestChannel($connection, 1);

        try {
            $channel->wait();
            self::fail('Expected the missed heartbeat to close the connection');
        } catch (AMQPHeartbeatMissedException $e) {
            self::assertFalse($connection->isConnected());
            self::assertNull($channel->getConnection());
        }
    }

    /**
     * @test
     */
    public function disconnect_discards_the_header_retained_by_polling(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $selects = 0;
        $io->method('select')->willReturnCallback(function () use (&$selects) {
            ++$selects;
            if ($selects === 2) {
                return 0;
            }
            if ($selects === 3) {
                throw new AMQPConnectionClosedException('Disconnected');
            }
            return 1;
        });
        $io->expects(self::exactly(3))->method('read')->willReturnOnConsecutiveCalls(
            pack('CnN', Frame::TYPE_METHOD, 1, 100),
            pack('CnN', Frame::TYPE_METHOD, 1, 4),
            pack('nnC', 20, 11, Frame::END)
        );
        $io->expects(self::atLeastOnce())->method('close');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);
        $channel->wait(null, true);

        try {
            $channel->wait(null, true);
            self::fail('Expected the connection to close');
        } catch (AMQPConnectionClosedException $e) {
            self::assertFalse($connection->isConnected());
        }

        $connection->reconnect();
        $channel = new TestChannel($connection, 1);
        $channel->wait(null, true);

        self::assertTrue($channel->is_open());
    }

    /**
     * @test
     */
    public function unlimited_payload_wait_blocks_across_interruptions(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(0.0);
        $io->expects(self::exactly(3))->method('select')->with(null, 0)->willReturnOnConsecutiveCalls(1, 0, 1);
        $io->expects(self::exactly(2))->method('read')->willReturnOnConsecutiveCalls(
            pack('CnN', Frame::TYPE_METHOD, 1, 4),
            pack('nnC', 20, 11, Frame::END)
        );
        $io->expects(self::never())->method('close');
        $channel = new TestChannel($this->connection($io), 1);

        $channel->wait();

        self::assertTrue($channel->is_open());
    }

    /**
     * @test
     * @dataProvider incomplete_delivery_provider
     */
    public function incomplete_delivery_closes_without_dispatch_or_ack(int $readIndex, bool $disconnect): void
    {
        $parts = $this->deliveryParts();
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $reads = 0;
        $failure = $disconnect
            ? new AMQPConnectionClosedException('Disconnected')
            : new AMQPTimeoutException('Read timed out');
        $io->method('select')->willReturnCallback(function () use (&$reads, $readIndex, $failure) {
            if ($reads === $readIndex) {
                throw $failure;
            }
            return 1;
        });
        $io->expects(self::exactly($readIndex))->method('read')->willReturnCallback(function ($length) use (
            &$reads,
            $parts
        ) {
            $part = $parts[$reads++];
            self::assertSame(strlen($part), $length);
            return $part;
        });
        $io->expects(self::never())->method('write');
        $io->expects(self::atLeastOnce())->method('close');
        $connection = $this->connection($io);
        $channel = new class($connection, 1) extends TestChannel {
            public int $connectionClosedCalls = 0;

            protected function onConnectionClosed(): void
            {
                ++$this->connectionClosedCalls;
                parent::onConnectionClosed();
            }
        };
        $channel->callbacks['consumer'] = function () {
            self::fail('Incomplete messages must not be dispatched');
        };

        try {
            $channel->wait();
            self::fail('Expected the incomplete delivery to close the connection');
        } catch (AMQPConnectionClosedException $e) {
            self::assertSame($failure, $disconnect ? $e : $e->getPrevious());
            self::assertFalse($connection->isConnected());
            self::assertNull($channel->getConnection());
            self::assertSame(1, $channel->connectionClosedCalls);
        }
    }

    public static function incomplete_delivery_provider(): array
    {
        return [
            'stalled content header' => [2, false],
            'stalled content header payload' => [3, false],
            'stalled body' => [6, false],
            'stalled body payload' => [7, false],
            'disconnect before content' => [2, true],
            'disconnect during body' => [7, true],
        ];
    }

    /**
     * @test
     */
    public function callback_exception_does_not_invoke_the_connection_closed_hook(): void
    {
        $parts = $this->deliveryParts();
        $io = $this->createMock(AbstractIO::class);
        $io->method('getReadTimeout')->willReturn(3.0);
        $io->method('select')->willReturn(1);
        $io->expects(self::exactly(count($parts)))->method('read')->willReturnOnConsecutiveCalls(...$parts);
        $io->expects(self::never())->method('write');
        $io->expects(self::never())->method('close');
        $connection = $this->connection($io);
        $channel = $this->getMockBuilder(TestChannel::class)
            ->setConstructorArgs([$connection, 1])
            ->onlyMethods(['onConnectionClosed'])
            ->getMock();
        $channel->expects(self::never())->method('onConnectionClosed');
        $failure = new AMQPConnectionClosedException('Callback failure');
        $channel->callbacks['consumer'] = function () use ($failure) {
            throw $failure;
        };

        try {
            $channel->wait();
            self::fail('Expected the callback exception to propagate');
        } catch (AMQPConnectionClosedException $e) {
            self::assertSame($failure, $e);
            self::assertTrue($connection->isConnected());
            self::assertSame($connection, $channel->getConnection());
        }
    }

    /**
     * @test
     */
    public function timed_out_partial_read_cannot_be_retried(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->expects(self::once())->method('select')->willReturn(1);
        $failure = new AMQPTimeoutException('Timed out after consuming three bytes');
        $io->expects(self::once())->method('read')->with(7)->willThrowException($failure);
        $io->expects(self::atLeastOnce())->method('close');
        $io->expects(self::never())->method('write');
        $connection = $this->connection($io);
        $channel = new TestChannel($connection, 1);

        try {
            $channel->wait();
            self::fail('Expected the partial read to close the connection');
        } catch (AMQPConnectionClosedException $e) {
            self::assertSame($failure, $e->getPrevious());
            self::assertFalse($connection->isConnected());
        }

        $this->expectException(AMQPConnectionClosedException::class);
        $connection->wait();
    }

    private function connection(AbstractIO $io): AbstractConnection
    {
        return new class($io) extends AbstractConnection {
            public function __construct(AbstractIO $io)
            {
                parent::__construct('', '', '/', false, 'PLAIN', null, 'en_US', $io);
                $this->set_close_on_destruct(false);
            }

            protected function connect()
            {
                AbstractChannel::__construct($this, 0);
                $this->input = new AMQPIOReader($this->io);
                $this->setIsConnected(true);
            }
        };
    }

    private function deliveryParts(): array
    {
        list($class, $method, $args) = (new Protocol091())->basicDeliver('consumer', 1, false, '', 'queue');
        $frames = [
            $this->frame(Frame::TYPE_METHOD, pack('nn', $class, $method) . $args->getvalue()),
            $this->frame(Frame::TYPE_HEADER, pack('nnNNn', 60, 0, 0, 11, 0)),
            $this->frame(Frame::TYPE_BODY, 'hello '),
            $this->frame(Frame::TYPE_BODY, 'world'),
        ];
        $parts = [];
        foreach ($frames as $frame) {
            $parts[] = substr($frame, 0, 7);
            $parts[] = substr($frame, 7);
        }
        return $parts;
    }

    private function frame(int $type, string $payload): string
    {
        return pack('CnN', $type, 1, strlen($payload)) . $payload . chr(Frame::END);
    }
}
