# Acknowledging deliveries and stopping a consumer

Start the [quick start publisher](../demo/amqp_publisher.php) with a message
to create the `msgs` queue. On a fresh channel, this consumer processes one
unacknowledged message at a time. Send `quit` through the same publisher to
stop it.

```php
use PhpAmqpLib\Message\AMQPMessage;

$channel->basic_qos(0, 1, false);
$callback = function (AMQPMessage $message) {
    $body = $message->getBody();
    echo $body, PHP_EOL;
    $message->ack();

    if ($body === 'quit') {
        $message->getChannel()->basic_cancel($message->getConsumerTag());
    }
};
$channel->basic_consume('msgs', '', false, false, false, false, $callback);
$channel->consume();
```

The fourth argument to `basic_consume` is `no_ack`. Keep it false for manual
acknowledgements. Settle each delivery once, on its delivery channel.

* Call `ack()` after the work succeeds. If the connection drops before the
  broker receives the acknowledgement, handle a possible redelivery safely.
* Call `nack(true)` to request requeue. A permanently failing message can
  cycle immediately, so bound retries.
* Call `reject(false)` to discard a delivery or send it to a configured
  dead letter exchange. Pass the flag explicitly. `reject()` defaults to
  requeue, while `nack()` defaults to no requeue.

## Three ways to interrupt delivery

1. `basic_cancel` removes one subscription. Other consumers on the same
   channel can keep `consume()` running. Settle outstanding deliveries separately.
2. `stopConsume()` requests that the local consume loop return. It leaves
   subscriptions registered. Cancel them or close the channel during shutdown.
   See the [signal example](../demo/amqp_consumer_signals.php) for POSIX handling.
3. The broker can cancel a subscription, for example when a queue disappears.
   The [cancellation demo](../demo/basic_cancel.php) illustrates
   `AMQPBasicCancelException`. Use a disposable virtual host for this demo
   because it deletes its queue.

For an application with its own loop, [poll with `wait(null, true)`](../demo/amqp_consumer_non_blocking.php).
Yield between polls to avoid a busy loop and service the connection often enough
for heartbeats.
