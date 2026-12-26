# Checking whether a publish succeeded

A publisher confirm answers whether RabbitMQ took responsibility for a
publish. A mandatory return reports that a publish could not be routed to
any queue. Consumer acknowledgements happen separately, after delivery.

For example, use a fresh channel in a test virtual host. The queue below is
bound to the default exchange under its generated name. The second key
deliberately misses that queue.

```php
use PhpAmqpLib\Message\AMQPMessage;

list($queue) = $channel->queue_declare('', false, false, true, true);
$channel->set_ack_handler(function (AMQPMessage $message) {
    echo 'ack ', $message->getBody(), PHP_EOL;
});
$channel->set_nack_handler(function (AMQPMessage $message) {
    echo 'nack ', $message->getBody(), PHP_EOL;
});
$channel->set_return_listener(function ($code, $text, $exchange, $key, AMQPMessage $message) {
    echo 'return ', $message->getBody(), ' ', $code, ' ', $text, PHP_EOL;
});

$channel->confirm_select();
$channel->basic_publish(new AMQPMessage('routed'), '', $queue, true);
$channel->basic_publish(new AMQPMessage('miss'), '', $queue . '.missing', true);
$channel->wait_for_pending_acks_returns(5);
```

With a healthy broker and no queue named after the second key, expect an
ack for each publish and a return for `miss` before its ack. Keep track of
returned messages even when you see a later ack. No consumer is required
for this check.

* Enable confirms before publishing. Confirm mode and transactions are
  mutually exclusive on the same channel.
* Wait after a bounded batch to limit the number of outstanding messages.
  `wait_for_pending_acks()` handles confirms alone. Use
  `wait_for_pending_acks_returns()` for the mandatory example.
* A timeout leaves the outcome of outstanding publishes uncertain. Retrying
  may duplicate a successful publish. Give each logical message a stable
  identifier and make the consumer idempotent.

Compare [publishing with confirms](../demo/amqp_publisher_with_confirms.php)
with [requesting returns](../demo/amqp_publisher_with_confirms_mandatory.php).
See also [RabbitMQ publisher confirms](https://www.rabbitmq.com/docs/confirms).
