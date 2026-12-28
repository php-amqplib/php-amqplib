# Choosing an exchange and a binding

The publisher chooses an exchange and a routing key. Each binding tells the exchange
when to route a copy to a queue. Consumers read from queues.

| Exchange type | What matches | Binding example |
| --- | --- | --- |
| `DIRECT` | Exact routing key | `invoice.paid` |
| `FANOUT` | Every bound queue, regardless of the key | Omit the key |
| `TOPIC` | Dot-separated words. `*` matches one word, `#` matches zero or more | `invoice.*` |
| `HEADERS` | Message headers against binding arguments | `format=pdf` |

With an open channel, try a topic binding on a temporary queue.

```php
use PhpAmqpLib\Exchange\AMQPExchangeType;
use PhpAmqpLib\Message\AMQPMessage;

$channel->exchange_declare('events', AMQPExchangeType::TOPIC, false, true, false);
list($queue) = $channel->queue_declare('', false, false, true, true);
$channel->queue_bind($queue, 'events', 'invoice.*');

$channel->confirm_select();
$channel->basic_publish(new AMQPMessage('42'), 'events', 'invoice.paid');
$channel->wait_for_pending_acks(5);
$message = $channel->basic_get($queue, true);
if ($message !== null) {
    echo $message->getBody(); // 42
}
```

Changing the key to `invoice.eu.paid` adds a word. The binding above will miss it
and `basic_get` can return `null`. Use `invoice.#` to include that key. The
[fanout example](../demo/amqp_consumer_fanout_1.php) shows how to give each
subscriber its own queue. Consumers sharing one queue compete for deliveries.

For a headers exchange, pass an `AMQPTable` as the fifth argument to `queue_bind`.
Set `x-match` to `all` or `any` to combine conditions. Match the types in
`application_headers` as well as the values. See the
[receiver](../demo/amqp_message_headers_recv.php) and
[sender](../demo/amqp_message_headers_snd.php).

## Forwarding between exchanges

In RabbitMQ, both `exchange_bind($destination, $source, $key)` and
`exchange_unbind($destination, $source, $key)` take the destination first.
Publish to the source. To remove that route, repeat the same destination,
source, key and binding arguments. See the [round trip](../demo/e2e_bindings.php).
