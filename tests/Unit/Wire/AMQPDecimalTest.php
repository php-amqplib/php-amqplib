<?php

namespace PhpAmqpLib\Tests\Unit\Wire;

use PhpAmqpLib\Wire\AMQPDecimal;
use PHPUnit\Framework\TestCase;

class AMQPDecimalTest extends TestCase
{
    /**
     * @test
     */
    public function as_bc_value()
    {
        $decimal = new AMQPDecimal(100, 2);

        $this->assertEquals($decimal->asBCvalue(), 1);
    }

    /**
     * @dataProvider asBcValueProvider
     * @test
     */
    public function as_bc_value_preserves_fraction($n, $e, $expected)
    {
        $decimal = new AMQPDecimal($n, $e);

        $this->assertSame($expected, $decimal->asBCvalue());
    }

    public function asBcValueProvider()
    {
        return [
            [12345, 2, '123.45'],
            [5, 2, '0.05'],
            [-12345, 2, '-123.45'],
            [100, 2, '1.00'],
            [7, 0, '7'],
        ];
    }

    /**
     * @test
     */
    public function get_n()
    {
        $decimal = new AMQPDecimal(100, 2);

        $this->assertEquals($decimal->getN(), 100);
    }

    /**
     * @test
     */
    public function get_e()
    {
        $decimal = new AMQPDecimal(100, 2);

        $this->assertEquals($decimal->getE(), 2);
    }

    /**
     * @test
     */
    public function negative_value()
    {
        $this->expectException(\PhpAmqpLib\Exception\AMQPOutOfBoundsException::class);

        new AMQPDecimal(100, -1);
    }
}
