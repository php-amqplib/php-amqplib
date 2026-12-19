<?php

namespace PhpAmqpLib\Wire;

use PhpAmqpLib\Exception\AMQPDataReadException;

class AMQPBufferReader extends AMQPReader
{
    /**
     * @var string
     */
    private $buffer;

    /**
     * @var int
     */
    private $length;

    public function __construct(string $buffer)
    {
        $this->buffer = $buffer;
        $this->length = strlen($buffer);
    }

    public function close(): void
    {
    }

    /**
     * Resets the object from the injected param
     *
     * Used to not need to create a new AMQPBufferReader instance every time.
     * when we can just pass a string and reset the object state.
     * NOTE: since we are working with strings we don't need to pass an AbstractIO
     *       or a timeout.
     *
     * @param string $str
     */
    public function reset(string $str): void
    {
        $this->buffer = $str;
        $this->length = strlen($this->buffer);
        $this->offset = 0;
        $this->resetCounters();
    }

    protected function rawread(int $n): string
    {
        if ($this->length < $n) {
            throw new AMQPDataReadException(sprintf(
                                                'Error reading data. Requested %s bytes while string buffer has only %s',
                                                $n,
                                                $this->length
                                            ));
        }

        $res = substr($this->buffer, $this->offset, $n);
        $this->length -= $n;
        $this->offset += $n;
        if ($this->length === 0) {
            $this->buffer = '';
        }

        return $res;
    }

}
