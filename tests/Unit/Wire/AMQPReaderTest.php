<?php

namespace PhpAmqpLib\Tests\Unit\Wire;

use PhpAmqpLib\Wire;
use PhpAmqpLib\Wire\AMQPBufferReader;
use PhpAmqpLib\Wire\AMQPWriter;
use PhpAmqpLib\Tests\TestCaseCompat;
use PhpAmqpLib\Wire\AMQPAbstractCollection;

class AMQPReaderTest extends TestCaseCompat
{
    protected function setUpCompat()
    {
        $this->setProtoVersion(Wire\Constants091::VERSION);
    }

    protected function setProtoVersion($proto)
    {
        $r = $this->getClassProperty(AMQPAbstractCollection::class, 'protocol');
        $r->setValue(null, $proto);
    }

    public function testReadUppercaseLongLongInRabbitProtocol()
    {
        $this->setProtoVersion(AMQPAbstractCollection::PROTOCOL_RBT);
        // {"neg": L -5000000000, "pos": L 5000000000}, as written by py-amqp
        $data = hex2bin('0000001a' . '036e65674cfffffffed5fa0e00' . '03706f734c000000012a05f200');

        $reader = new AMQPBufferReader($data);
        $this->assertSame(
            ['neg' => ['L', -5000000000], 'pos' => ['L', 5000000000]],
            $reader->read_table()
        );

        $reader = new AMQPBufferReader($data);
        $this->assertSame(
            ['neg' => -5000000000, 'pos' => 5000000000],
            $reader->read_table(true)->getNativeData()
        );
    }

    public function testReadUppercaseLongLongInRabbitProtocolArray()
    {
        $this->setProtoVersion(AMQPAbstractCollection::PROTOCOL_RBT);
        $data = hex2bin('00000012' . '4cfffffffed5fa0e00' . '4c000000012a05f200');
        $reader = new AMQPBufferReader($data);

        $this->assertSame([-5000000000, 5000000000], $reader->read_array());
    }

    public function testRewriteUppercaseLongLongAsRabbitLongLong()
    {
        $this->setProtoVersion(AMQPAbstractCollection::PROTOCOL_RBT);
        $reader = new AMQPBufferReader(hex2bin('0000000d' . '036e65674cfffffffed5fa0e00'));
        $writer = new AMQPWriter();
        $writer->write_table($reader->read_table(true));

        $this->assertSame(hex2bin('0000000d' . '036e65676cfffffffed5fa0e00'), $writer->getvalue());
    }

    public function testReadBytes()
    {
        $expected = [
            'snowman' => ['x', "\x26\x03"]
        ];
        $data = hex2bin('0000000f07736e6f776d616e78000000022603');
        $reader = new AMQPBufferReader($data);
        $parsed = $reader->read_table();
        $this->assertEquals($expected, $parsed);
    }

    public function test32bitSignedIntegerOverflow()
    {
        $data = hex2bin('0000000080000000');
        $reader = new AMQPBufferReader($data);
        $parsed = $reader->read_signed_longlong();
        if (PHP_INT_SIZE === 8) {
            $this->assertIsInt($parsed);
            $this->assertEquals(0x80000000, $parsed);
        } else {
            $this->assertIsString($parsed);
            $this->assertEquals('2147483648', $parsed);
        }
    }

    public function test64bitUnsignedIntegerOverflow()
    {
        $data = hex2bin(str_repeat('f', 16));
        $reader = new AMQPBufferReader($data);
        $parsed = $reader->read_longlong();
        $this->assertIsString($parsed);
        $this->assertEquals('18446744073709551615', $parsed);
    }

    public function testDecodeFloatingPointValues()
    {
        $data = hex2bin('3a83126f');
        $reader = new AMQPBufferReader($data);
        $parsed = $reader->read_value(AMQPAbstractCollection::T_FLOAT);
        self::assertIsFloat($parsed);
        self::assertEquals(0.0010000000474974513, $parsed);

        $data = hex2bin('3feff7ced916872b');
        $reader = new AMQPBufferReader($data);
        $parsed = $reader->read_value(AMQPAbstractCollection::T_DOUBLE);
        self::assertIsFloat($parsed);
        self::assertEquals(0.999, $parsed);
    }
}
