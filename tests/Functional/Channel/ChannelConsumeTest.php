<?php

namespace PhpAmqpLib\Tests\Functional\Channel;

class ChannelConsumeTest extends ChannelTestCase
{
    /**
     * @test
     */
    public function basic_consume_same_tag_throws_exception()
    {
        $this->expectException(\InvalidArgumentException::class);
        list($queue, ,) = $this->channel->queue_declare('', false, true);
        $consumerTag = $this->channel->basic_consume($queue, '');
        $this->channel->basic_consume($queue, $consumerTag);
    }

    public function testZeroConsumerTagWithNoWait(): void
    {
        list($queue) = $this->channel->queue_declare('', false, false, true, true);
        $tag = $this->channel->basic_consume($queue, '0', false, false, false, true);

        self::assertSame('0', $tag);
        $this->channel->basic_cancel($tag);
    }

    public function testDuplicateZeroConsumerTagIsRejected(): void
    {
        list($queue) = $this->channel->queue_declare('', false, false, true, true);
        $this->channel->basic_consume($queue, '0');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This consumer tag is already registered.');
        $this->channel->basic_consume($queue, '0');
    }
}
