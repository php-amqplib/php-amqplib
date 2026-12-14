<?php

namespace PhpAmqpLib\Tests\Unit\Wire;

use PhpAmqpLib\Channel\Frame;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Exception\AMQPDataReadException;
use PhpAmqpLib\Exception\AMQPInvalidFrameException;
use PhpAmqpLib\Exception\AMQPNoDataException;
use PhpAmqpLib\Wire\AMQPBufferReader;
use PhpAmqpLib\Wire\AMQPIOReader;
use PhpAmqpLib\Wire\Constants091;
use PhpAmqpLib\Wire\IO\AbstractIO;
use PhpAmqpLib\Wire\IO\StreamIO;
use PHPUnit\Framework\TestCase;

class ConsumerReaderTest extends TestCase
{
    public function testBufferOffsetAndReset(): void
    {
        $reader = new AMQPBufferReader("\x02a\x00\xFF");
        self::assertSame("a\x00", $reader->read_shortstr());
        self::assertSame('', $reader->read(0));
        self::assertSame(255, $reader->read_octet());
        $reader->reset('abc');
        self::assertSame('ab', $reader->read(2));

        $this->expectException(AMQPDataReadException::class);
        $reader->read(2);
    }

    public function testStreamSubclassUsesSelectAndRead(): void
    {
        $io = $this->createMock(StreamIO::class);
        $io->expects(self::never())->method('readIfReady');
        $io->expects(self::once())->method('select')->with(0)->willReturn(1);
        $io->expects(self::once())->method('read')->with(3)->willReturn('abc');

        self::assertSame('abc', (new AMQPIOReader($io, null))->read(3));
    }

    public function testFrameBoundariesAndTimeoutRestoration(): void
    {
        $io = $this->createMock(AbstractIO::class);
        $io->method('select')->willReturnOnConsecutiveCalls(1, 1, 1, 1, 0, 1, 1);
        $io->method('read')->willReturnOnConsecutiveCalls(
            pack('CnN', Frame::TYPE_BODY, 2, 3),
            "\x00\xCE\xFF\xCE",
            pack('CnN', Frame::TYPE_HEARTBEAT, 0, 0),
            "\xCE",
            pack('CnN', Frame::TYPE_BODY, 2, 1),
            "x\x00"
        );
        $input = new AMQPIOReader($io, 7);
        $connection = new class ($input) extends AbstractConnection {
            public function __construct(AMQPIOReader $input)
            {
                $this->constants = new Constants091();
                $this->input = $input;
                $this->close_on_destruct = false;
            }

            public function poll(): Frame
            {
                return $this->wait_frame(null);
            }
        };

        self::assertSame("\x00\xCE\xFF", $connection->poll()->getPayload());
        self::assertSame(7, $input->getTimeout());
        self::assertSame('', $connection->poll()->getPayload());
        try {
            $connection->poll();
            self::fail('Expected an empty poll');
        } catch (AMQPNoDataException $e) {
            self::assertSame(7, $input->getTimeout());
        }
        $this->expectException(AMQPInvalidFrameException::class);
        $connection->poll();
    }
}
