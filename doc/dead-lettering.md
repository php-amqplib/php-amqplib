# Expiring a message and routing it to a queue

RabbitMQ can route a message to a dead letter exchange when it expires
in a queue. For a short delay with a fixed duration, give a holding queue
a message TTL, leave it without consumers and bind a destination queue
before publishing. This example uses the default exchange for both hops.

```php
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

list($ready) = $channel->queue_declare('', false, false, true, true);
$options = new AMQPTable(array(
    'x-message-ttl' => 5000,
    'x-dead-letter-exchange' => '',
    'x-dead-letter-routing-key' => $ready,
));
list($holding) = $channel->queue_declare('', false, false, true, true, false, $options);
$channel->basic_publish(new AMQPMessage('later'), '', $holding);

$channel->basic_consume($ready, '', false, false, false, false, function (AMQPMessage $message) {
    echo $message->getBody(), PHP_EOL;
    $message->ack();
    $message->getChannel()->basic_cancel($message->getConsumerTag());
});
$channel->consume();
```

Keep the connection open. Both queues belong to it. Expect `later` after
roughly five seconds, with possible additional broker and delivery latency.
The explicit dead letter routing key sends the message to the destination.
Without it the original key could send it back to the holding queue.

* `x-message-ttl` limits time in a queue, in milliseconds. `x-expires`
  controls the lifetime of an unused queue. Deleting a queue this way
  does not dead-letter its contents. See [queue arguments](../demo/queue_arguments.php).
* Rejecting a delivery without requeue can also trigger dead lettering.
  Avoid a cycle of immediate retries and route exhausted attempts to a
  separate queue for inspection.
* For long-lived deployments, prefer [broker policies](https://www.rabbitmq.com/docs/dlx)
  where supported. Changing hard-coded queue arguments may require recreating
  the queue. A missing dead letter destination can cause message loss.

[delayed_message.php](../demo/delayed_message.php) uses a different mechanism.
It requires a broker with the delayed message exchange plugin enabled. Its
`x-delay` header applies before routing through that exchange.
