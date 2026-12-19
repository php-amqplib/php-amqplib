<?php

namespace PhpAmqpLib\Tests\Unit\Connection;

use PhpAmqpLib\Channel\Frame;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Exception\AMQPConnectionClosedException;
use PhpAmqpLib\Exception\AMQPInvalidArgumentException;
use PhpAmqpLib\Tests\Unit\Test\TestConnection;
use PhpAmqpLib\Wire\AMQPWriter;
use PhpAmqpLib\Wire\IO\AbstractIO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AbstractConnectionTest extends TestCase
{
    /**
     * @test
     */
    public function connection_argument_io_not_empty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Argument $io cannot be null');

        new TestConnection('', '');
    }

    /**
     * @test
     */
    public function connection_login_method_external(): void
    {
        $config = new AMQPConnectionConfig();
        $config->setIsLazy(true);
        $config->setUser('');
        $config->setPassword('');
        $config->setLoginMethod(AMQPConnectionConfig::AUTH_EXTERNAL);
        $config->setLoginResponse($response = 'response');

        $connection = AMQPConnectionFactory::create($config);

        $reflection = new \ReflectionClass($connection);
        $property = $reflection->getProperty('login_response');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        self::assertEquals($response, $property->getValue($connection));
    }

    /**
     * @test
     */
    public function close_channels_if_disconnected(): void
    {
        $ioMock = $this->createMock(AbstractIO::class);
        $config = new AMQPConnectionConfig();
        $config->setIsLazy(false);

        $args = [
            $user = null,
            $password = null,
            $vhost = '/',
            $insist = false,
            $login_method = 'AMQPLAIN',
            $login_response = null,
            $locale = 'en_US',
            $ioMock,
            $heartbeat = 0,
            $connectionTimeout = 0,
            $channelRpcTimeout = 0.0,
            $config
        ];

        /** @var MockObject&AbstractConnection $connection */
        $connection = $this->getMockForAbstractClass(
            AbstractConnection::class,
            $args,
            $mockClassName = '',
            $callOriginalConstructor = true,
            $callOriginalClone = true,
            $callAutoload = true,
            $mockedMethods = [
                'connect',
                'send_channel_method_frame',
                'wait_channel',
            ]
        );

        // Emulate channel.open_ok
        $payload = pack('n2', 20, 11);
        $connection
            ->method('wait_channel')
            ->willReturn(new Frame(
                Frame::TYPE_METHOD,
                1,
                mb_strlen($payload),
                $payload
            ));
        $newChannel = $connection->channel(1);
        $this->assertTrue($newChannel->is_open());

        // Emulate error to call do_close
        $ioMock
            ->expects($this->once())
            ->method('select')
            ->willThrowException(new AMQPConnectionClosedException('test'));
        $ioMock
            ->expects($this->once())
            ->method('close');

        $exception = null;
        try {
            $connection->select(3);
        } catch (AMQPConnectionClosedException $exception) {
        }

        $this->assertInstanceOf(AMQPConnectionClosedException::class, $exception);
        $this->assertEquals('test', $exception->getMessage());

        // After do_close is called, channel must be inactive too
        $this->assertFalse($newChannel->is_open());
    }

    /**
     * @dataProvider contentBodies
     */
    public function testPrepareContent(array $frames): void
    {
        $config = new AMQPConnectionConfig();
        $config->setIsLazy(true);
        $connection = AMQPConnectionFactory::create($config);
        $packet = new AMQPWriter();
        $packet->write('prefix');
        $body = implode('', $frames);
        $properties = "\x80\x00\x03abc";

        $result = $connection->prepare_content(258, 60, 0, strlen($body), $properties, $body, $packet);

        $expected = 'prefix' . hex2bin('02010200000012003c000000000000')
            . pack('N', strlen($body)) . $properties . "\xCE";
        foreach ($frames as $frame) {
            $expected .= "\x03\x01\x02" . pack('N', strlen($frame)) . $frame . "\xCE";
        }
        self::assertSame($packet, $result);
        self::assertSame($expected, $packet->getvalue());
    }

    public static function contentBodies(): array
    {
        $full = str_repeat("\x00\xCE\xFF\x80", (131072 - 8) / 4);

        return [
            'empty' => [[]],
            'binary' => [["\x00\xFF\xCE"]],
            'exact frame' => [[$full]],
            'one byte over' => [[$full, 'x']],
            'two full frames' => [[$full, $full]],
            'partial final frame' => [[$full, $full, 'end']],
        ];
    }

    /**
     * @dataProvider invalidContentFields
     */
    public function testPrepareContentRejectsInvalidFields(int $channel, int $class, int $weight): void
    {
        $config = new AMQPConnectionConfig();
        $config->setIsLazy(true);
        $connection = AMQPConnectionFactory::create($config);
        $this->expectException(AMQPInvalidArgumentException::class);
        $connection->prepare_content($channel, $class, $weight, 0, "\x00\x00", '', null);
    }

    public static function invalidContentFields(): array
    {
        return [[65536, 60, 0], [1, -1, 0], [1, 60, 65536]];
    }

    public function testPrepareContentDoesNotLeakPropertiesThroughHeaderCache(): void
    {
        $config = new AMQPConnectionConfig();
        $config->setIsLazy(true);
        $connection = AMQPConnectionFactory::create($config);

        $first = $connection->prepare_content(1, 60, 0, 0, "\x00\x01", '', null)->getvalue();
        $second = $connection->prepare_content(1, 60, 0, 0, "\x00\x02", '', null)->getvalue();

        self::assertSame(substr($first, 0, 15), substr($second, 0, 15)); // same header (same length)
        self::assertNotSame($first, $second);
        self::assertStringEndsWith("\x00\x02\xCE", $second);            // properties are not cached
    }
}
